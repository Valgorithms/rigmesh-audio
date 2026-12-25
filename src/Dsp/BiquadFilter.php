<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Dsp;

/**
 * RBJ Audio EQ Cookbook second-order IIR biquad filter (Direct Form II Transposed).
 */
final class BiquadFilter
{
    private float $b0 = 1.0;
    private float $b1 = 0.0;
    private float $b2 = 0.0;
    private float $a1 = 0.0;
    private float $a2 = 0.0;
    private float $z1 = 0.0;
    private float $z2 = 0.0;

    public function __construct(
        float $b0 = 1.0,
        float $b1 = 0.0,
        float $b2 = 0.0,
        float $a1 = 0.0,
        float $a2 = 0.0,
    ) {
        $this->setCoefficients($b0, $b1, $b2, $a1, $a2);
    }

    public function setCoefficients(float $b0, float $b1, float $b2, float $a1, float $a2): void
    {
        $this->b0 = $b0;
        $this->b1 = $b1;
        $this->b2 = $b2;
        $this->a1 = $a1;
        $this->a2 = $a2;
    }

    public function configureHighPass(int $sampleRateHz, float $freqHz, float $q = 0.7071067811865476): void
    {
        $sr = max(8_000.0, (float) $sampleRateHz);
        $f0 = max(10.0, min($sr * 0.45, $freqHz));
        $qSafe = max(0.1, min(18.0, $q));
        $w0 = 2.0 * M_PI * $f0 / $sr;
        $cosW0 = cos($w0);
        $alpha = sin($w0) / (2.0 * $qSafe);

        $b0 = (1.0 + $cosW0) / 2.0;
        $b1 = -(1.0 + $cosW0);
        $b2 = (1.0 + $cosW0) / 2.0;
        $a0 = 1.0 + $alpha;
        $a1 = -2.0 * $cosW0;
        $a2 = 1.0 - $alpha;

        $this->setCoefficients($b0 / $a0, $b1 / $a0, $b2 / $a0, $a1 / $a0, $a2 / $a0);
    }

    public function configureLowPass(int $sampleRateHz, float $freqHz, float $q = 0.7071067811865476): void
    {
        $sr = max(8_000.0, (float) $sampleRateHz);
        $f0 = max(20.0, min($sr * 0.45, $freqHz));
        $qSafe = max(0.1, min(18.0, $q));
        $w0 = 2.0 * M_PI * $f0 / $sr;
        $cosW0 = cos($w0);
        $alpha = sin($w0) / (2.0 * $qSafe);

        $b0 = (1.0 - $cosW0) / 2.0;
        $b1 = 1.0 - $cosW0;
        $b2 = (1.0 - $cosW0) / 2.0;
        $a0 = 1.0 + $alpha;
        $a1 = -2.0 * $cosW0;
        $a2 = 1.0 - $alpha;

        $this->setCoefficients($b0 / $a0, $b1 / $a0, $b2 / $a0, $a1 / $a0, $a2 / $a0);
    }

    public function configureLowShelf(int $sampleRateHz, float $freqHz, float $gainDb, float $slope = 1.0): void
    {
        $sr = max(8_000.0, (float) $sampleRateHz);
        $f0 = max(20.0, min($sr * 0.45, $freqHz));
        $a = pow(10.0, max(-24.0, min(24.0, $gainDb)) / 40.0);
        $w0 = 2.0 * M_PI * $f0 / $sr;
        $cosW0 = cos($w0);
        $sinW0 = sin($w0);
        $s = max(0.1, min(4.0, $slope));
        $alpha = ($sinW0 / 2.0) * sqrt(($a + 1.0 / $a) * (1.0 / $s - 1.0) + 2.0);
        $twoSqrtAAlpha = 2.0 * sqrt($a) * $alpha;

        $b0 = $a * (($a + 1.0) - ($a - 1.0) * $cosW0 + $twoSqrtAAlpha);
        $b1 = 2.0 * $a * (($a - 1.0) - ($a + 1.0) * $cosW0);
        $b2 = $a * (($a + 1.0) - ($a - 1.0) * $cosW0 - $twoSqrtAAlpha);
        $a0 = ($a + 1.0) + ($a - 1.0) * $cosW0 + $twoSqrtAAlpha;
        $a1 = -2.0 * (($a - 1.0) + ($a + 1.0) * $cosW0);
        $a2 = ($a + 1.0) + ($a - 1.0) * $cosW0 - $twoSqrtAAlpha;

        $this->setCoefficients($b0 / $a0, $b1 / $a0, $b2 / $a0, $a1 / $a0, $a2 / $a0);
    }

    public function configurePeaking(int $sampleRateHz, float $freqHz, float $gainDb, float $q = 1.0): void
    {
        $sr = max(8_000.0, (float) $sampleRateHz);
        $f0 = max(20.0, min($sr * 0.45, $freqHz));
        $a = pow(10.0, max(-24.0, min(24.0, $gainDb)) / 40.0);
        $qSafe = max(0.1, min(18.0, $q));
        $w0 = 2.0 * M_PI * $f0 / $sr;
        $cosW0 = cos($w0);
        $alpha = sin($w0) / (2.0 * $qSafe);

        $b0 = 1.0 + $alpha * $a;
        $b1 = -2.0 * $cosW0;
        $b2 = 1.0 - $alpha * $a;
        $a0 = 1.0 + $alpha / $a;
        $a1 = -2.0 * $cosW0;
        $a2 = 1.0 - $alpha / $a;

        $this->setCoefficients($b0 / $a0, $b1 / $a0, $b2 / $a0, $a1 / $a0, $a2 / $a0);
    }

    public function configureHighShelf(int $sampleRateHz, float $freqHz, float $gainDb, float $slope = 1.0): void
    {
        $sr = max(8_000.0, (float) $sampleRateHz);
        $f0 = max(20.0, min($sr * 0.45, $freqHz));
        $a = pow(10.0, max(-24.0, min(24.0, $gainDb)) / 40.0);
        $w0 = 2.0 * M_PI * $f0 / $sr;
        $cosW0 = cos($w0);
        $sinW0 = sin($w0);
        $s = max(0.1, min(4.0, $slope));
        $alpha = ($sinW0 / 2.0) * sqrt(($a + 1.0 / $a) * (1.0 / $s - 1.0) + 2.0);
        $twoSqrtAAlpha = 2.0 * sqrt($a) * $alpha;

        $b0 = $a * (($a + 1.0) + ($a - 1.0) * $cosW0 + $twoSqrtAAlpha);
        $b1 = -2.0 * $a * (($a - 1.0) + ($a + 1.0) * $cosW0);
        $b2 = $a * (($a + 1.0) + ($a - 1.0) * $cosW0 - $twoSqrtAAlpha);
        $a0 = ($a + 1.0) - ($a - 1.0) * $cosW0 + $twoSqrtAAlpha;
        $a1 = 2.0 * (($a - 1.0) - ($a + 1.0) * $cosW0);
        $a2 = ($a + 1.0) - ($a - 1.0) * $cosW0 - $twoSqrtAAlpha;

        $this->setCoefficients($b0 / $a0, $b1 / $a0, $b2 / $a0, $a1 / $a0, $a2 / $a0);
    }

    public static function highPass(int $sampleRateHz, float $freqHz, float $q = 0.7071067811865476): self
    {
        $f = new self();
        $f->configureHighPass($sampleRateHz, $freqHz, $q);

        return $f;
    }

    public static function lowPass(int $sampleRateHz, float $freqHz, float $q = 0.7071067811865476): self
    {
        $f = new self();
        $f->configureLowPass($sampleRateHz, $freqHz, $q);

        return $f;
    }

    public static function lowShelf(int $sampleRateHz, float $freqHz, float $gainDb, float $slope = 1.0): self
    {
        $f = new self();
        $f->configureLowShelf($sampleRateHz, $freqHz, $gainDb, $slope);

        return $f;
    }

    public static function peaking(int $sampleRateHz, float $freqHz, float $gainDb, float $q = 1.0): self
    {
        $f = new self();
        $f->configurePeaking($sampleRateHz, $freqHz, $gainDb, $q);

        return $f;
    }

    public static function highShelf(int $sampleRateHz, float $freqHz, float $gainDb, float $slope = 1.0): self
    {
        $f = new self();
        $f->configureHighShelf($sampleRateHz, $freqHz, $gainDb, $slope);

        return $f;
    }

    public function processSample(float $x): float
    {
        if (!is_finite($x)) {
            $x = 0.0;
        }
        $y = $this->b0 * $x + $this->z1;
        $this->z1 = $this->b1 * $x - $this->a1 * $y + $this->z2;
        $this->z2 = $this->b2 * $x - $this->a2 * $y;

        if (!is_finite($y)) {
            $this->reset();

            return 0.0;
        }

        return $y;
    }

    public function reset(): void
    {
        $this->z1 = 0.0;
        $this->z2 = 0.0;
    }
}
