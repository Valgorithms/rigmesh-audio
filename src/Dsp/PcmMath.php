<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Dsp;

use Valgorithms\Rigmesh\Audio\Model\AudioMeterReading;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

final class PcmMath
{
    public const float FLOOR_DB = -96.0;
    public const float CLIP_THRESHOLD = 0.9999;

    /**
     * @return list<float>
     */
    public static function s16leToFloats(string $bytes): array
    {
        $len = intdiv(strlen($bytes), 2) * 2;
        if ($len === 0) {
            return [];
        }
        /** @var array<int, int> $samples */
        $samples = unpack('v*', substr($bytes, 0, $len));
        $out = [];
        foreach ($samples as $u16) {
            $s16 = $u16 >= 0x8000 ? $u16 - 0x10000 : $u16;
            $out[] = max(-1.0, min(1.0, $s16 / 32768.0));
        }

        return $out;
    }

    /**
     * @param list<float> $samples
     */
    public static function floatsToS16le(array $samples): string
    {
        if ($samples === []) {
            return '';
        }
        $ints = [];
        foreach ($samples as $s) {
            $clamped = is_finite($s) ? max(-1.0, min(1.0, $s)) : 0.0;
            $scaled = (int) round($clamped * 32767.0);
            if ($scaled < -32768) {
                $scaled = -32768;
            } elseif ($scaled > 32767) {
                $scaled = 32767;
            }
            $ints[] = $scaled & 0xFFFF;
        }

        return pack('v*', ...$ints);
    }

    /**
     * @return list<float>
     */
    public static function f32leToFloats(string $bytes): array
    {
        $len = intdiv(strlen($bytes), 4) * 4;
        if ($len === 0) {
            return [];
        }
        /** @var array<int, float> $samples */
        $samples = unpack('g*', substr($bytes, 0, $len));
        $out = [];
        foreach ($samples as $s) {
            $out[] = is_finite($s) ? $s : 0.0;
        }

        return $out;
    }

    /**
     * @param list<float> $samples
     */
    public static function floatsToF32le(array $samples): string
    {
        if ($samples === []) {
            return '';
        }
        $sanitized = [];
        foreach ($samples as $s) {
            $sanitized[] = is_finite($s) ? $s : 0.0;
        }

        return pack('g*', ...$sanitized);
    }

    public static function dbToLinear(float $db): float
    {
        if (!is_finite($db) || $db <= self::FLOOR_DB) {
            return 0.0;
        }

        return pow(10.0, $db / 20.0);
    }

    public static function linearToDb(float $linear): float
    {
        if (!is_finite($linear) || $linear <= 1.0e-12) {
            return self::FLOOR_DB;
        }

        return max(self::FLOOR_DB, 20.0 * log10($linear));
    }

    /**
     * @param list<float> $stereo
     */
    public static function measureInterleavedStereo(array $stereo, Provenance $provenance = Provenance::Measured): AudioMeterReading
    {
        $frames = intdiv(count($stereo), 2);
        if ($frames === 0) {
            return AudioMeterReading::silent($provenance);
        }

        $peakL = 0.0;
        $peakR = 0.0;
        $sumSqL = 0.0;
        $sumSqR = 0.0;
        $clipping = false;

        for ($i = 0; $i < $frames; $i++) {
            $l = $stereo[$i * 2];
            $r = $stereo[$i * 2 + 1];
            $l = is_finite($l) ? $l : 0.0;
            $r = is_finite($r) ? $r : 0.0;
            $al = abs($l);
            $ar = abs($r);
            if ($al > $peakL) {
                $peakL = $al;
            }
            if ($ar > $peakR) {
                $peakR = $ar;
            }
            if ($al >= self::CLIP_THRESHOLD || $ar >= self::CLIP_THRESHOLD) {
                $clipping = true;
            }
            $sumSqL += $l * $l;
            $sumSqR += $r * $r;
        }

        $rmsL = sqrt($sumSqL / $frames);
        $rmsR = sqrt($sumSqR / $frames);
        $peakMax = max($peakL, $peakR);
        $rmsAvg = sqrt(($sumSqL + $sumSqR) / ($frames * 2));

        return new AudioMeterReading(
            peakDb: self::linearToDb($peakMax),
            rmsDb: self::linearToDb($rmsAvg),
            clipping: $clipping,
            peakLeftDb: self::linearToDb($peakL),
            peakRightDb: self::linearToDb($peakR),
            rmsLeftDb: self::linearToDb($rmsL),
            rmsRightDb: self::linearToDb($rmsR),
            sampleCount: $frames,
            provenance: $provenance,
        );
    }

    /**
     * Constant-power stereo pan law (-1.0 = hard left, 0.0 = center, +1.0 = hard right).
     * Scaled by sqrt(2) * cos/sin? Standard -3 dB pan: center = (0.707, 0.707) -> normalized or unity.
     *
     * @return array{0: float, 1: float}
     */
    public static function constantPowerPan(float $pan): array
    {
        $p = is_finite($pan) ? max(-1.0, min(1.0, $pan)) : 0.0;
        $angle = ($p + 1.0) * (M_PI / 4.0);

        return [cos($angle), sin($angle)];
    }

    /**
     * Linearly resamples interleaved multi-channel float PCM between sample rates.
     *
     * @param list<float> $interleaved
     * @return list<float>
     */
    public static function resampleLinear(
        array $interleaved,
        int $channels,
        int $srcRateHz,
        int $dstRateHz,
    ): array {
        if ($channels <= 0 || $srcRateHz <= 0 || $dstRateHz <= 0 || $interleaved === []) {
            return [];
        }
        $srcFrames = intdiv(count($interleaved), $channels);
        if ($srcFrames === 0) {
            return [];
        }
        if ($srcRateHz === $dstRateHz) {
            return array_slice($interleaved, 0, $srcFrames * $channels);
        }

        $dstFrames = max(1, (int) round($srcFrames * ($dstRateHz / $srcRateHz)));
        $ratio = $srcRateHz / $dstRateHz;
        $out = [];

        for ($i = 0; $i < $dstFrames; $i++) {
            $pos = $i * $ratio;
            $idx0 = (int) floor($pos);
            $idx1 = min($srcFrames - 1, $idx0 + 1);
            $frac = $pos - $idx0;
            if ($idx0 >= $srcFrames) {
                $idx0 = $srcFrames - 1;
                $frac = 0.0;
            }
            for ($ch = 0; $ch < $channels; $ch++) {
                $s0 = $interleaved[$idx0 * $channels + $ch];
                $s1 = $interleaved[$idx1 * $channels + $ch];
                $out[] = $s0 + ($s1 - $s0) * $frac;
            }
        }

        return $out;
    }
}
