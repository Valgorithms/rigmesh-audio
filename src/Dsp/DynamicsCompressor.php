<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Dsp;

/**
 * Stereo-linked feed-forward dynamics compressor with makeup gain.
 */
final class DynamicsCompressor
{
    private float $envelopeDb = PcmMath::FLOOR_DB;

    public function reset(): void
    {
        $this->envelopeDb = PcmMath::FLOOR_DB;
    }

    /**
     * @param list<float> $stereo interleaved stereo float samples
     * @return list<float>
     */
    public function processStereo(
        array $stereo,
        int $sampleRateHz,
        float $thresholdDb,
        float $ratio,
        float $attackMs,
        float $releaseMs,
        float $makeupDb = 0.0,
    ): array {
        $frames = intdiv(count($stereo), 2);
        if ($frames === 0) {
            return [];
        }

        $sr = max(8_000.0, (float) $sampleRateHz);
        $safeRatio = max(1.0, min(20.0, $ratio));
        $attackCoeff = exp(-1.0 / max(1.0, ($attackMs / 1000.0) * $sr));
        $releaseCoeff = exp(-1.0 / max(1.0, ($releaseMs / 1000.0) * $sr));
        $makeupLin = PcmMath::dbToLinear($makeupDb);

        $out = [];
        for ($i = 0; $i < $frames; $i++) {
            $l = is_finite($stereo[$i * 2]) ? $stereo[$i * 2] : 0.0;
            $r = is_finite($stereo[$i * 2 + 1]) ? $stereo[$i * 2 + 1] : 0.0;
            $levelDb = PcmMath::linearToDb(max(abs($l), abs($r)));

            $coeff = $levelDb > $this->envelopeDb ? $attackCoeff : $releaseCoeff;
            $this->envelopeDb = $levelDb + ($this->envelopeDb - $levelDb) * $coeff;

            $gainReductionDb = 0.0;
            if ($this->envelopeDb > $thresholdDb) {
                $overshoot = $this->envelopeDb - $thresholdDb;
                $gainReductionDb = $overshoot - ($overshoot / $safeRatio);
            }

            $gainLin = PcmMath::dbToLinear(-$gainReductionDb) * $makeupLin;
            $out[] = $l * $gainLin;
            $out[] = $r * $gainLin;
        }

        return $out;
    }
}
