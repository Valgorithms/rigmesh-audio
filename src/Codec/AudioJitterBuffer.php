<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Codec;

use Valgorithms\Rigmesh\Audio\Dsp\PcmMath;
use Valgorithms\Rigmesh\Audio\Model\AudioFrame;
use Valgorithms\Rigmesh\Audio\Model\AudioSampleFormat;

/**
 * Sequence-ordered jitter buffer with duplicate/too-late rejection
 * and graceful PLC fade-to-zero concealment on missing packets.
 */
final class AudioJitterBuffer
{
    /** @var array<int, AudioFrame> seq => frame */
    private array $buffer = [];

    private ?int $nextExpectedSeq = null;
    private bool $started = false;
    private int $receivedPackets = 0;
    private int $poppedPackets = 0;
    private int $droppedDuplicates = 0;
    private int $droppedLate = 0;
    private int $droppedOverflow = 0;
    private int $concealedPackets = 0;

    /** @var list<float> */
    private array $lastStereoFloats = [];
    private float $plcFade = 0.0;
    private int $lastSampleRateHz = 48_000;
    private int $lastChannels = 2;
    private int $lastFrameCount = 480;
    private int $lastStreamId = 0;

    public function __construct(
        private readonly int $capacity = 64,
        private readonly int $targetDepth = 2,
    ) {
    }

    public function push(AudioFrame $frame): bool
    {
        $this->receivedPackets++;

        if ($this->nextExpectedSeq === null) {
            $this->nextExpectedSeq = $frame->seq;
            $this->lastStreamId = $frame->streamId;
            $this->lastSampleRateHz = $frame->sampleRateHz;
            $this->lastChannels = $frame->channels;
            $this->lastFrameCount = max(1, $frame->frameCount);
        } elseif (!$this->started && $frame->seq < $this->nextExpectedSeq && ($this->nextExpectedSeq - $frame->seq) < $this->capacity) {
            // During pre-playout priming, accept earlier out-of-order packets.
            $this->nextExpectedSeq = $frame->seq;
        }

        if ($frame->seq < $this->nextExpectedSeq) {
            $this->droppedLate++;

            return false;
        }
        if (isset($this->buffer[$frame->seq])) {
            $this->droppedDuplicates++;

            return false;
        }

        if (count($this->buffer) >= $this->capacity) {
            ksort($this->buffer);
            $oldestKey = array_key_first($this->buffer);
            if ($oldestKey !== null && $frame->seq > $oldestKey) {
                unset($this->buffer[$oldestKey]);
                $this->nextExpectedSeq = $oldestKey + 1;
                $this->droppedOverflow++;
            } else {
                $this->droppedLate++;

                return false;
            }
        }

        $this->buffer[$frame->seq] = $frame;

        return true;
    }

    public function isReady(): bool
    {
        if (!$this->started) {
            return count($this->buffer) >= $this->targetDepth;
        }

        return count($this->buffer) >= $this->targetDepth || ($this->nextExpectedSeq !== null && isset($this->buffer[$this->nextExpectedSeq]));
    }

    public function pop(bool $allowConcealment = true): ?AudioFrame
    {
        if ($this->nextExpectedSeq === null) {
            return null;
        }

        $seq = $this->nextExpectedSeq;
        if (isset($this->buffer[$seq])) {
            $this->started = true;
            $frame = $this->buffer[$seq];
            unset($this->buffer[$seq]);
            $this->nextExpectedSeq = $seq + 1;
            $this->poppedPackets++;
            $this->lastStreamId = $frame->streamId;
            $this->lastSampleRateHz = $frame->sampleRateHz;
            $this->lastChannels = $frame->channels;
            $this->lastFrameCount = max(1, $frame->frameCount);
            if ($frame->codec === AudioSampleFormat::S16le) {
                $this->lastStereoFloats = PcmMath::s16leToFloats($frame->payload);
                $this->plcFade = 1.0;
            } elseif ($frame->codec === AudioSampleFormat::F32le) {
                $this->lastStereoFloats = PcmMath::f32leToFloats($frame->payload);
                $this->plcFade = 1.0;
            } else {
                $this->lastStereoFloats = [];
                $this->plcFade = 0.0;
            }

            return $frame;
        }

        if (!$allowConcealment || $this->buffer === []) {
            return null;
        }

        $this->nextExpectedSeq = $seq + 1;
        $this->concealedPackets++;
        $sampleCount = $this->lastFrameCount * $this->lastChannels;

        if ($this->lastStereoFloats !== [] && $this->plcFade > 0.01) {
            $concealed = [];
            $len = count($this->lastStereoFloats);
            for ($i = 0; $i < $sampleCount; $i++) {
                $frac = $sampleCount > 1 ? $i / ($sampleCount - 1) : 1.0;
                $gain = $this->plcFade * (1.0 - 0.5 * $frac);
                $concealed[] = $i < $len ? $this->lastStereoFloats[$i] * $gain : 0.0;
            }
            $this->plcFade *= 0.5;
            $payload = PcmMath::floatsToS16le($concealed);
            $flags = AudioFrame::FLAG_DISCONTINUITY;
        } else {
            $this->plcFade = 0.0;
            $payload = str_repeat("\x00", $sampleCount * 2);
            $flags = AudioFrame::FLAG_SILENCE | AudioFrame::FLAG_DISCONTINUITY;
        }

        return new AudioFrame(
            streamId: $this->lastStreamId,
            seq: $seq,
            codec: AudioSampleFormat::S16le,
            sampleRateHz: $this->lastSampleRateHz,
            channels: $this->lastChannels,
            frameCount: $this->lastFrameCount,
            ptsUs: 0,
            flags: $flags,
            payload: $payload,
        );
    }

    public function reset(): void
    {
        $this->buffer = [];
        $this->nextExpectedSeq = null;
        $this->started = false;
        $this->lastStereoFloats = [];
        $this->plcFade = 0.0;
    }

    /**
     * @return array<string, int>
     */
    public function stats(): array
    {
        return [
            'buffered' => count($this->buffer),
            'received_packets' => $this->receivedPackets,
            'popped_packets' => $this->poppedPackets,
            'dropped_duplicates' => $this->droppedDuplicates,
            'dropped_late' => $this->droppedLate,
            'dropped_overflow' => $this->droppedOverflow,
            'concealed_packets' => $this->concealedPackets,
        ];
    }
}
