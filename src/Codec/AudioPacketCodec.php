<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Codec;

use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Audio\Model\AudioFrame;
use Valgorithms\Rigmesh\Audio\Model\AudioSampleFormat;

/**
 * 32-byte binary RMAD v1 packet codec for low-latency encrypted audio datagrams:
 *   4B ASCII 'RMAD'
 *   1B uint8  version (1)
 *   1B uint8  codec (0=s16le, 1=f32le, 2=ima_adpcm, 3=opus)
 *   1B uint8  channels (1..16)
 *   1B uint8  flags (0x01=SILENCE, 0x02=DISCONTINUITY, 0x04=AEAD_AUTH)
 *   4B uint32 BE stream_id
 *   4B uint32 BE seq
 *   4B uint32 BE sample_rate
 *   2B uint16 BE frame_count
 *   8B uint64 BE pts_us
 *   2B uint16 BE payload_len
 */
final class AudioPacketCodec
{
    public const string MAGIC = 'RMAD';
    public const int VERSION = 1;
    public const int HEADER_BYTES = 32;
    public const int MAX_PAYLOAD_BYTES = 65_535;
    public const int MAX_CHANNELS = 16;

    public static function isRmadPacket(string $bytes): bool
    {
        return strlen($bytes) >= self::HEADER_BYTES && substr($bytes, 0, 4) === self::MAGIC;
    }

    public static function encode(AudioFrame $frame): string
    {
        if ($frame->channels < 1 || $frame->channels > self::MAX_CHANNELS) {
            throw new InvalidArgumentException("Invalid channel count: {$frame->channels} (expected 1.." . self::MAX_CHANNELS . ').');
        }
        if ($frame->sampleRateHz < 8_000 || $frame->sampleRateHz > 384_000) {
            throw new InvalidArgumentException("Invalid sample rate: {$frame->sampleRateHz} Hz.");
        }
        if ($frame->frameCount < 0 || $frame->frameCount > 65_535) {
            throw new InvalidArgumentException("Invalid frame count: {$frame->frameCount} (expected 0..65535).");
        }
        $payloadLen = strlen($frame->payload);
        if ($payloadLen > self::MAX_PAYLOAD_BYTES) {
            throw new InvalidArgumentException("RMAD payload length {$payloadLen} exceeds max " . self::MAX_PAYLOAD_BYTES . ' bytes.');
        }

        return pack(
            'a4CCCCNNNnJn',
            self::MAGIC,
            self::VERSION,
            $frame->codec->packetCode(),
            $frame->channels,
            $frame->flags & 0xFF,
            $frame->streamId & 0xFFFFFFFF,
            $frame->seq & 0xFFFFFFFF,
            $frame->sampleRateHz & 0xFFFFFFFF,
            $frame->frameCount & 0xFFFF,
            $frame->ptsUs,
            $payloadLen,
        ) . $frame->payload;
    }

    public static function decode(string $packet): AudioFrame
    {
        $totalLen = strlen($packet);
        if ($totalLen < self::HEADER_BYTES) {
            throw new RuntimeException('Invalid RMAD packet: shorter than ' . self::HEADER_BYTES . '-byte header.');
        }
        if (substr($packet, 0, 4) !== self::MAGIC) {
            throw new RuntimeException('Invalid RMAD packet magic.');
        }

        /** @var array<string, int|string> $u */
        $u = unpack(
            'a4magic/Cver/Ccodec/Cchannels/Cflags/Nstream_id/Nseq/Nsample_rate/nframe_count/Jpts_us/npayload_len',
            substr($packet, 0, self::HEADER_BYTES),
        );

        $ver = (int) $u['ver'];
        if ($ver !== self::VERSION) {
            throw new RuntimeException("Unsupported RMAD version: {$ver}.");
        }

        $codec = AudioSampleFormat::fromPacketCode((int) $u['codec']);
        $channels = (int) $u['channels'];
        if ($channels < 1 || $channels > self::MAX_CHANNELS) {
            throw new RuntimeException("Invalid RMAD channel count: {$channels}.");
        }

        $payloadLen = (int) $u['payload_len'];
        if ($totalLen !== self::HEADER_BYTES + $payloadLen) {
            throw new RuntimeException(
                "Invalid RMAD packet length: expected " . (self::HEADER_BYTES + $payloadLen) . " bytes, got {$totalLen}."
            );
        }

        return new AudioFrame(
            streamId: (int) $u['stream_id'],
            seq: (int) $u['seq'],
            codec: $codec,
            sampleRateHz: (int) $u['sample_rate'],
            channels: $channels,
            frameCount: (int) $u['frame_count'],
            ptsUs: (int) $u['pts_us'],
            flags: (int) $u['flags'],
            payload: $payloadLen > 0 ? substr($packet, self::HEADER_BYTES, $payloadLen) : '',
        );
    }
}
