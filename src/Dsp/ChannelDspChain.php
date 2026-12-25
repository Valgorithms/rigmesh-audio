<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Dsp;

use Valgorithms\Rigmesh\Audio\Model\AudioDspConfig;

/**
 * Per-channel stereo DSP chain: HPF -> Noise Gate -> 3-band EQ -> Compressor -> Brickwall Limiter.
 */
final class ChannelDspChain
{
    private BiquadFilter $hpfL;
    private BiquadFilter $hpfR;
    private BiquadFilter $lowL;
    private BiquadFilter $lowR;
    private BiquadFilter $midL;
    private BiquadFilter $midR;
    private BiquadFilter $highL;
    private BiquadFilter $highR;
    private NoiseGate $gate;
    private DynamicsCompressor $compressor;
    private BrickwallLimiter $limiter;

    private string $lastSignature = '';

    public function __construct(private int $sampleRateHz = 48_000)
    {
        $this->hpfL = new BiquadFilter();
        $this->hpfR = new BiquadFilter();
        $this->lowL = new BiquadFilter();
        $this->lowR = new BiquadFilter();
        $this->midL = new BiquadFilter();
        $this->midR = new BiquadFilter();
        $this->highL = new BiquadFilter();
        $this->highR = new BiquadFilter();
        $this->gate = new NoiseGate();
        $this->compressor = new DynamicsCompressor();
        $this->limiter = new BrickwallLimiter();
    }

    public function setSampleRate(int $sampleRateHz): void
    {
        $clamped = max(8_000, min(384_000, $sampleRateHz));
        if ($clamped !== $this->sampleRateHz) {
            $this->sampleRateHz = $clamped;
            $this->lastSignature = '';
        }
    }

    public function reset(): void
    {
        $this->hpfL->reset();
        $this->hpfR->reset();
        $this->lowL->reset();
        $this->lowR->reset();
        $this->midL->reset();
        $this->midR->reset();
        $this->highL->reset();
        $this->highR->reset();
        $this->gate->reset();
        $this->compressor->reset();
        $this->limiter->reset();
    }

    /**
     * @param list<float> $stereo interleaved stereo float samples
     * @return list<float>
     */
    public function processStereo(array $stereo, AudioDspConfig $config, bool $forceLimiter = false): array
    {
        $frames = intdiv(count($stereo), 2);
        if ($frames === 0) {
            return [];
        }

        $out = array_slice($stereo, 0, $frames * 2);
        $this->syncFilters($config);

        if ($config->hpfEnabled) {
            for ($i = 0; $i < $frames; $i++) {
                $out[$i * 2] = $this->hpfL->processSample($out[$i * 2]);
                $out[$i * 2 + 1] = $this->hpfR->processSample($out[$i * 2 + 1]);
            }
        }

        if ($config->gateEnabled) {
            $out = $this->gate->processStereo(
                $out,
                $this->sampleRateHz,
                $config->gateThresholdDb,
                $config->gateAttackMs,
                $config->gateReleaseMs,
            );
        }

        if ($config->eqEnabled) {
            for ($i = 0; $i < $frames; $i++) {
                $l = $this->lowL->processSample($out[$i * 2]);
                $r = $this->lowR->processSample($out[$i * 2 + 1]);
                $l = $this->midL->processSample($l);
                $r = $this->midR->processSample($r);
                $out[$i * 2] = $this->highL->processSample($l);
                $out[$i * 2 + 1] = $this->highR->processSample($r);
            }
        }

        if ($config->compEnabled) {
            $out = $this->compressor->processStereo(
                $out,
                $this->sampleRateHz,
                $config->compThresholdDb,
                $config->compRatio,
                $config->compAttackMs,
                $config->compReleaseMs,
                $config->compMakeupDb,
            );
        }

        if ($config->limiterEnabled || $forceLimiter) {
            $out = $this->limiter->processStereo($out, $this->sampleRateHz, $config->limiterCeilingDb);
        }

        return $out;
    }

    private function syncFilters(AudioDspConfig $config): void
    {
        $sig = sprintf(
            '%d:%.2f:%.2f:%.2f:%.2f:%.2f:%.2f',
            $this->sampleRateHz,
            $config->hpfHz,
            $config->lowGainDb,
            $config->midGainDb,
            $config->midFreqHz,
            $config->midQ,
            $config->highGainDb,
        );
        if ($sig === $this->lastSignature) {
            return;
        }
        $this->lastSignature = $sig;

        $this->hpfL->configureHighPass($this->sampleRateHz, $config->hpfHz);
        $this->hpfR->configureHighPass($this->sampleRateHz, $config->hpfHz);
        $this->lowL->configureLowShelf($this->sampleRateHz, 120.0, $config->lowGainDb);
        $this->lowR->configureLowShelf($this->sampleRateHz, 120.0, $config->lowGainDb);
        $this->midL->configurePeaking($this->sampleRateHz, $config->midFreqHz, $config->midGainDb, $config->midQ);
        $this->midR->configurePeaking($this->sampleRateHz, $config->midFreqHz, $config->midGainDb, $config->midQ);
        $this->highL->configureHighShelf($this->sampleRateHz, 6_000.0, $config->highGainDb);
        $this->highR->configureHighShelf($this->sampleRateHz, 6_000.0, $config->highGainDb);
    }
}
