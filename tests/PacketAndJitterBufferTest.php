<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Valgorithms\Rigmesh\Audio\Codec\AudioJitterBuffer;
use Valgorithms\Rigmesh\Audio\Codec\AudioPacketCodec;
use Valgorithms\Rigmesh\Audio\Dsp\PcmMath;
use Valgorithms\Rigmesh\Audio\Model\AudioFrame;
use Valgorithms\Rigmesh\Audio\Model\AudioSampleFormat;

final class PacketAndJitterBufferTest extends TestCase
{
    public function testRmadV1PacketHeaderLayoutAndRoundTrip(): void
    {
        $payload = str_repeat("\x11\x22\x33\x44", 120);
        $frame = new AudioFrame(
            streamId: 0x01020304,
            seq: 42,
            codec: AudioSampleFormat::ImaAdpcm,
            sampleRateHz: 48_000,
            channels: 2,
            frameCount: 480,
            ptsUs: 1_234_567_890,
            flags: AudioFrame::FLAG_AEAD_AUTH | AudioFrame::FLAG_DISCONTINUITY,
            payload: $payload,
        );

        $wire = AudioPacketCodec::encode($frame);
        self::assertSame(32 + strlen($payload), strlen($wire));
        self::assertTrue(AudioPacketCodec::isRmadPacket($wire));
        self::assertSame('RMAD', substr($wire, 0, 4));
        self::assertSame(1, ord($wire[4])); // version
        self::assertSame(2, ord($wire[5])); // ima_adpcm
        self::assertSame(2, ord($wire[6])); // channels
        self::assertSame(0x06, ord($wire[7])); // flags

        $decoded = AudioPacketCodec::decode($wire);
        self::assertSame(0x01020304, $decoded->streamId);
        self::assertSame(42, $decoded->seq);
        self::assertSame(AudioSampleFormat::ImaAdpcm, $decoded->codec);
        self::assertSame(48_000, $decoded->sampleRateHz);
        self::assertSame(2, $decoded->channels);
        self::assertSame(480, $decoded->frameCount);
        self::assertSame(1_234_567_890, $decoded->ptsUs);
        self::assertTrue($decoded->isAeadAuthenticated());
        self::assertTrue($decoded->isDiscontinuity());
        self::assertFalse($decoded->isSilent());
        self::assertSame($payload, $decoded->payload);

        foreach (AudioSampleFormat::cases() as $fmt) {
            self::assertSame($fmt, AudioSampleFormat::fromPacketCode($fmt->packetCode()));
        }
    }

    public function testRmadRejectsInvalidPackets(): void
    {
        self::assertFalse(AudioPacketCodec::isRmadPacket('short'));

        try {
            AudioPacketCodec::encode(new AudioFrame(1, 0, AudioSampleFormat::S16le, 48_000, 0, 1, 0, 0, ''));
            self::fail('Expected invalid channel count exception.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            AudioPacketCodec::decode('XXXX' . str_repeat("\x00", 28));
            self::fail('Expected invalid magic exception.');
        } catch (RuntimeException) {
            self::assertTrue(true);
        }

        $badVer = "RMAD\x02\x00\x02\x00" . str_repeat("\x00", 24);
        $this->expectException(RuntimeException::class);
        AudioPacketCodec::decode($badVer);
    }

    public function testJitterBufferReorderingDuplicateLateAndPlc(): void
    {
        $jb = new AudioJitterBuffer(capacity: 8, targetDepth: 2);
        $tonePayload = PcmMath::floatsToS16le([0.5, 0.5, 0.5, 0.5, 0.5, 0.5, 0.5, 0.5]);

        $f10 = new AudioFrame(7, 10, AudioSampleFormat::S16le, 48_000, 2, 4, 1000, 0, $tonePayload);
        $f12 = new AudioFrame(7, 12, AudioSampleFormat::S16le, 48_000, 2, 4, 1200, 0, $tonePayload);
        $f13 = new AudioFrame(7, 13, AudioSampleFormat::S16le, 48_000, 2, 4, 1300, 0, $tonePayload);

        self::assertTrue($jb->push($f12));
        self::assertFalse($jb->isReady());
        self::assertTrue($jb->push($f10));
        self::assertTrue($jb->isReady());
        // Duplicate seq 12 dropped.
        self::assertFalse($jb->push($f12));
        self::assertTrue($jb->push($f13));

        $out10 = $jb->pop();
        self::assertSame(10, $out10?->seq);

        // Late packet (seq 9) dropped.
        $f9 = new AudioFrame(7, 9, AudioSampleFormat::S16le, 48_000, 2, 4, 900, 0, $tonePayload);
        self::assertFalse($jb->push($f9));

        // Missing seq 11 triggers PLC fade-out packet with discontinuity flag.
        $plc11 = $jb->pop();
        self::assertSame(11, $plc11?->seq);
        self::assertTrue($plc11?->isDiscontinuity() ?? false);
        $plcSamples = PcmMath::s16leToFloats($plc11->payload);
        self::assertGreaterThan(0.1, $plcSamples[0]);
        self::assertLessThan($plcSamples[0], $plcSamples[count($plcSamples) - 1]);

        $out12 = $jb->pop();
        $out13 = $jb->pop();
        self::assertSame(12, $out12?->seq);
        self::assertSame(13, $out13?->seq);

        $stats = $jb->stats();
        self::assertSame(1, $stats['dropped_duplicates']);
        self::assertSame(1, $stats['dropped_late']);
        self::assertSame(1, $stats['concealed_packets']);
        self::assertSame(3, $stats['popped_packets']);
    }
}
