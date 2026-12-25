<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Dsp;

use InvalidArgumentException;

/**
 * Bit-exact stereo and mono IMA-ADPCM codec matching rigmesh-stream's
 * ImaAdpcmStereoEncoder / ImaAdpcmStereoDecoder in stream_host_protocol.h.
 *
 * Stereo block format (8-byte header + 1 byte per stereo frame):
 *   [0..1] int16 LE left predictor
 *   [2]    uint8 left step index (0..88)
 *   [3]    reserved (0)
 *   [4..5] int16 LE right predictor
 *   [6]    uint8 right step index (0..88)
 *   [7]    reserved (0)
 *   [8+i]  (nibbleL & 0x0F) | ((nibbleR & 0x0F) << 4)
 */
final class ImaAdpcmCodec
{
    public const int STEREO_HEADER_BYTES = 8;
    public const int MONO_HEADER_BYTES = 4;

    /** @var list<int> */
    public const array STEP_TABLE = [
        7, 8, 9, 10, 11, 12, 13, 14, 16, 17,
        19, 21, 23, 25, 28, 31, 34, 37, 41, 45,
        50, 55, 60, 66, 73, 80, 88, 97, 107, 118,
        130, 143, 157, 173, 190, 209, 230, 253, 279, 307,
        337, 371, 408, 449, 494, 544, 598, 658, 724, 796,
        876, 963, 1060, 1166, 1282, 1411, 1552, 1707, 1878, 2066,
        2272, 2499, 2749, 3024, 3327, 3660, 4026, 4428, 4871, 5358,
        5894, 6484, 7132, 7845, 8630, 9493, 10442, 11487, 12635, 13899,
        15289, 16818, 18500, 20350, 22385, 24623, 27086, 29794, 32767,
    ];

    /** @var list<int> */
    public const array INDEX_TABLE = [
        -1, -1, -1, -1, 2, 4, 6, 8,
        -1, -1, -1, -1, 2, 4, 6, 8,
    ];

    private int $leftPredictor = 0;
    private int $leftIndex = 0;
    private int $rightPredictor = 0;
    private int $rightIndex = 0;
    private int $monoPredictor = 0;
    private int $monoIndex = 0;

    public function reset(): void
    {
        $this->leftPredictor = 0;
        $this->leftIndex = 0;
        $this->rightPredictor = 0;
        $this->rightIndex = 0;
        $this->monoPredictor = 0;
        $this->monoIndex = 0;
    }

    /**
     * Stateful stereo encoder matching ImaAdpcmStereoEncoder::encodeBlock().
     *
     * @param string $interleavedStereoS16le little-endian int16 stereo PCM (4 bytes per frame)
     */
    public function encodeStereoBlock(string $interleavedStereoS16le): string
    {
        $len = strlen($interleavedStereoS16le);
        if (($len % 4) !== 0) {
            throw new InvalidArgumentException('Stereo S16LE input length must be a multiple of 4 bytes.');
        }
        $numFrames = intdiv($len, 4);
        $predL = self::toInt16($this->leftPredictor);
        $predR = self::toInt16($this->rightPredictor);

        $out = chr($predL & 0xFF)
            . chr(($predL >> 8) & 0xFF)
            . chr($this->leftIndex & 0xFF)
            . "\x00"
            . chr($predR & 0xFF)
            . chr(($predR >> 8) & 0xFF)
            . chr($this->rightIndex & 0xFF)
            . "\x00";

        if ($numFrames === 0) {
            return $out;
        }

        /** @var array<int, int> $raw */
        $raw = unpack('v*', $interleavedStereoS16le);
        for ($i = 0; $i < $numFrames; $i++) {
            $uL = $raw[$i * 2 + 1];
            $uR = $raw[$i * 2 + 2];
            $sL = $uL >= 0x8000 ? $uL - 0x10000 : $uL;
            $sR = $uR >= 0x8000 ? $uR - 0x10000 : $uR;
            $nL = self::encodeSample($sL, $this->leftPredictor, $this->leftIndex);
            $nR = self::encodeSample($sR, $this->rightPredictor, $this->rightIndex);
            $out .= chr(($nL & 0x0F) | (($nR & 0x0F) << 4));
        }

        return $out;
    }

    /**
     * Stateless stereo decoder matching ImaAdpcmStereoDecoder::decodeBlock().
     *
     * @return string interleaved stereo S16LE PCM
     */
    public static function decodeStereoBlock(string $block): string
    {
        $len = strlen($block);
        if ($len < self::STEREO_HEADER_BYTES) {
            throw new InvalidArgumentException('Invalid IMA-ADPCM stereo block: shorter than 8-byte header.');
        }

        $rawL = ord($block[0]) | (ord($block[1]) << 8);
        $rawR = ord($block[4]) | (ord($block[5]) << 8);
        $predL = $rawL >= 0x8000 ? $rawL - 0x10000 : $rawL;
        $predR = $rawR >= 0x8000 ? $rawR - 0x10000 : $rawR;
        $idxL = max(0, min(88, ord($block[2])));
        $idxR = max(0, min(88, ord($block[6])));

        $numFrames = $len - self::STEREO_HEADER_BYTES;
        if ($numFrames === 0) {
            return '';
        }

        $samples = [];
        for ($i = 0; $i < $numFrames; $i++) {
            $packed = ord($block[self::STEREO_HEADER_BYTES + $i]);
            $samples[] = self::decodeNibble($packed & 0x0F, $predL, $idxL) & 0xFFFF;
            $samples[] = self::decodeNibble(($packed >> 4) & 0x0F, $predR, $idxR) & 0xFFFF;
        }

        return pack('v*', ...$samples);
    }

    /**
     * Stateful mono encoder (4-byte header + 2 samples per byte, low nibble first).
     */
    public function encodeMonoBlock(string $monoS16le): string
    {
        $len = strlen($monoS16le);
        if (($len % 2) !== 0) {
            throw new InvalidArgumentException('Mono S16LE input length must be a multiple of 2 bytes.');
        }
        $numSamples = intdiv($len, 2);
        $pred = self::toInt16($this->monoPredictor);

        $out = chr($pred & 0xFF)
            . chr(($pred >> 8) & 0xFF)
            . chr($this->monoIndex & 0xFF)
            . "\x00";

        if ($numSamples === 0) {
            return $out;
        }

        /** @var array<int, int> $raw */
        $raw = unpack('v*', $monoS16le);
        for ($i = 0; $i < $numSamples; $i += 2) {
            $u0 = $raw[$i + 1];
            $s0 = $u0 >= 0x8000 ? $u0 - 0x10000 : $u0;
            $n0 = self::encodeSample($s0, $this->monoPredictor, $this->monoIndex);
            $n1 = 0;
            if ($i + 1 < $numSamples) {
                $u1 = $raw[$i + 2];
                $s1 = $u1 >= 0x8000 ? $u1 - 0x10000 : $u1;
                $n1 = self::encodeSample($s1, $this->monoPredictor, $this->monoIndex);
            }
            $out .= chr(($n0 & 0x0F) | (($n1 & 0x0F) << 4));
        }

        return $out;
    }

    /**
     * Stateless mono decoder (4-byte header + 2 samples per byte, low nibble first).
     */
    public static function decodeMonoBlock(string $block, ?int $expectedSamples = null): string
    {
        $len = strlen($block);
        if ($len < self::MONO_HEADER_BYTES) {
            throw new InvalidArgumentException('Invalid IMA-ADPCM mono block: shorter than 4-byte header.');
        }

        $rawP = ord($block[0]) | (ord($block[1]) << 8);
        $pred = $rawP >= 0x8000 ? $rawP - 0x10000 : $rawP;
        $idx = max(0, min(88, ord($block[2])));

        $payloadBytes = $len - self::MONO_HEADER_BYTES;
        if ($payloadBytes === 0) {
            return '';
        }

        $maxSamples = $payloadBytes * 2;
        $target = $expectedSamples !== null ? max(0, min($maxSamples, $expectedSamples)) : $maxSamples;
        $samples = [];
        for ($i = 0; $i < $payloadBytes && count($samples) < $target; $i++) {
            $packed = ord($block[self::MONO_HEADER_BYTES + $i]);
            $samples[] = self::decodeNibble($packed & 0x0F, $pred, $idx) & 0xFFFF;
            if (count($samples) < $target) {
                $samples[] = self::decodeNibble(($packed >> 4) & 0x0F, $pred, $idx) & 0xFFFF;
            }
        }

        return $samples === [] ? '' : pack('v*', ...$samples);
    }

    private static function encodeSample(int $sample, int &$predictor, int &$index): int
    {
        $diff = $sample - $predictor;
        $nibble = 0;
        if ($diff < 0) {
            $nibble = 8;
            $diff = -$diff;
        }
        $step = self::STEP_TABLE[$index];
        $vpdiff = $step >> 3;
        if ($diff >= $step) {
            $nibble |= 4;
            $diff -= $step;
            $vpdiff += $step;
        }
        $halfStep = $step >> 1;
        if ($diff >= $halfStep) {
            $nibble |= 2;
            $diff -= $halfStep;
            $vpdiff += $halfStep;
        }
        $quarterStep = $step >> 2;
        if ($diff >= $quarterStep) {
            $nibble |= 1;
            $vpdiff += $quarterStep;
        }
        $predictor = ($nibble & 8) !== 0 ? ($predictor - $vpdiff) : ($predictor + $vpdiff);
        $predictor = max(-32768, min(32767, $predictor));
        $index = max(0, min(88, $index + self::INDEX_TABLE[$nibble]));

        return $nibble;
    }

    private static function decodeNibble(int $nibble, int &$predictor, int &$index): int
    {
        $nibble &= 0x0F;
        $step = self::STEP_TABLE[$index];
        $vpdiff = $step >> 3;
        if (($nibble & 4) !== 0) {
            $vpdiff += $step;
        }
        if (($nibble & 2) !== 0) {
            $vpdiff += ($step >> 1);
        }
        if (($nibble & 1) !== 0) {
            $vpdiff += ($step >> 2);
        }
        $predictor = ($nibble & 8) !== 0 ? ($predictor - $vpdiff) : ($predictor + $vpdiff);
        $predictor = max(-32768, min(32767, $predictor));
        $index = max(0, min(88, $index + self::INDEX_TABLE[$nibble]));

        return $predictor;
    }

    private static function toInt16(int $value): int
    {
        $clamped = max(-32768, min(32767, $value));

        return $clamped;
    }
}
