<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Dsp;

/**
 * Stereo-linked brickwall peak limiter guaranteeing output magnitude never exceeds ceiling.
 */
final class BrickwallLimiter
{
    private float $gain = 1.0;

    public function reset(): void
    {
        $this->gain = 1.0;
    }

    /**
     * @param list<float> $stereo interleaved stereo float samples
     * @return list<float>
     */
    public function processStereo(array $stereo, int $sampleRateHz, float $ceilingDb = -1.0, float $releaseMs = 60.0): array
    {
        $frames = intdiv(count($stereo), 2);
        if ($frames === 0) {
            return [];
        }

        $sr = max(8_000.0, (float) $sampleRateHz);
        $ceiling = max(1.0e-4, min(1.0, PcmMath::dbToLinear($ceilingDb)));
        $releaseCoeff = exp(-1.0 / max(1.0, ($releaseMs / 1000.0) * $sr));

        $out = [];
        for ($i = 0; $i < $frames; $i++) {
            $l = is_finite($stereo[$i * 2]) ? $stereo[$i * 2] : 0.0;
            $r = is_finite($stereo[$i * 2 + 1]) ? $stereo[$i * 2 + 1] : 0.0;
            $peak = max(abs($l), abs($r));

            $targetGain = $peak > $ceiling ? ($ceiling / $peak) : 1.0;
            if ($targetGain < $this->gain) {
                $this->gain = $targetGain;
            } else {
                $this->gain = $targetGain + ($this->gain - $targetGain) * $releaseCoeff;
            }

            $ol = max(-$ceiling, min($ceiling, $l * $this->gain));
            $or = max(-$ceiling, min($ceiling, $r * $this->gain));
            $out[] = $ol;
            $out[] = $or;
        }

        return $out;
    }
}
