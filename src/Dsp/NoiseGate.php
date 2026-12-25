<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Dsp;

/**
 * Stereo-linked feed-forward noise gate with smooth attack/release envelope.
 */
final class NoiseGate
{
    private float $envelope = 0.0;
    private float $gain = 1.0;

    public function reset(): void
    {
        $this->envelope = 0.0;
        $this->gain = 1.0;
    }

    /**
     * @param list<float> $stereo interleaved stereo float samples
     * @return list<float>
     */
    public function processStereo(
        array $stereo,
        int $sampleRateHz,
        float $thresholdDb,
        float $attackMs,
        float $releaseMs,
    ): array {
        $frames = intdiv(count($stereo), 2);
        if ($frames === 0) {
            return [];
        }

        $sr = max(8_000.0, (float) $sampleRateHz);
        $threshold = PcmMath::dbToLinear($thresholdDb);
        $attackCoeff = exp(-1.0 / max(1.0, ($attackMs / 1000.0) * $sr));
        $releaseCoeff = exp(-1.0 / max(1.0, ($releaseMs / 1000.0) * $sr));
        $envDecay = exp(-1.0 / max(1.0, 0.015 * $sr));

        $out = [];
        for ($i = 0; $i < $frames; $i++) {
            $l = $stereo[$i * 2];
            $r = $stereo[$i * 2 + 1];
            $peak = max(abs(is_finite($l) ? $l : 0.0), abs(is_finite($r) ? $r : 0.0));
            if ($peak > $this->envelope) {
                $this->envelope = $peak;
            } else {
                $this->envelope = $peak + ($this->envelope - $peak) * $envDecay;
            }

            $targetGain = $this->envelope >= $threshold ? 1.0 : 0.0;
            $coeff = $targetGain > $this->gain ? $attackCoeff : $releaseCoeff;
            $this->gain = $targetGain + ($this->gain - $targetGain) * $coeff;

            $out[] = $l * $this->gain;
            $out[] = $r * $this->gain;
        }

        return $out;
    }
}
