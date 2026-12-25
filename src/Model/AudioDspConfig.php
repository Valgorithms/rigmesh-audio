<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Model;

final readonly class AudioDspConfig
{
    public function __construct(
        public bool $hpfEnabled = false,
        public float $hpfHz = 80.0,
        public bool $gateEnabled = false,
        public float $gateThresholdDb = -42.0,
        public float $gateAttackMs = 5.0,
        public float $gateReleaseMs = 120.0,
        public bool $eqEnabled = false,
        public float $lowGainDb = 0.0,
        public float $midGainDb = 0.0,
        public float $midFreqHz = 1_000.0,
        public float $midQ = 1.0,
        public float $highGainDb = 0.0,
        public bool $compEnabled = false,
        public float $compThresholdDb = -18.0,
        public float $compRatio = 3.0,
        public float $compAttackMs = 10.0,
        public float $compReleaseMs = 100.0,
        public float $compMakeupDb = 0.0,
        public bool $limiterEnabled = false,
        public float $limiterCeilingDb = -1.0,
    ) {
    }

    /**
     * @return array<string, bool|float>
     */
    public function toArray(): array
    {
        return [
            'hpf_enabled' => $this->hpfEnabled,
            'hpf_hz' => round(self::clampFinite($this->hpfHz, 20.0, 500.0, 80.0), 3),
            'gate_enabled' => $this->gateEnabled,
            'gate_threshold_db' => round(self::clampFinite($this->gateThresholdDb, -96.0, 0.0, -42.0), 3),
            'gate_attack_ms' => round(self::clampFinite($this->gateAttackMs, 0.1, 200.0, 5.0), 3),
            'gate_release_ms' => round(self::clampFinite($this->gateReleaseMs, 5.0, 2_000.0, 120.0), 3),
            'eq_enabled' => $this->eqEnabled,
            'low_gain_db' => round(self::clampFinite($this->lowGainDb, -24.0, 24.0, 0.0), 3),
            'mid_gain_db' => round(self::clampFinite($this->midGainDb, -24.0, 24.0, 0.0), 3),
            'mid_freq_hz' => round(self::clampFinite($this->midFreqHz, 100.0, 8_000.0, 1_000.0), 3),
            'mid_q' => round(self::clampFinite($this->midQ, 0.1, 12.0, 1.0), 3),
            'high_gain_db' => round(self::clampFinite($this->highGainDb, -24.0, 24.0, 0.0), 3),
            'comp_enabled' => $this->compEnabled,
            'comp_threshold_db' => round(self::clampFinite($this->compThresholdDb, -60.0, 0.0, -18.0), 3),
            'comp_ratio' => round(self::clampFinite($this->compRatio, 1.0, 20.0, 3.0), 3),
            'comp_attack_ms' => round(self::clampFinite($this->compAttackMs, 0.1, 200.0, 10.0), 3),
            'comp_release_ms' => round(self::clampFinite($this->compReleaseMs, 5.0, 2_000.0, 100.0), 3),
            'comp_makeup_db' => round(self::clampFinite($this->compMakeupDb, -12.0, 24.0, 0.0), 3),
            'limiter_enabled' => $this->limiterEnabled,
            'limiter_ceiling_db' => round(self::clampFinite($this->limiterCeilingDb, -24.0, 0.0, -1.0), 3),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            hpfEnabled: (bool) ($data['hpf_enabled'] ?? false),
            hpfHz: self::clampFinite((float) ($data['hpf_hz'] ?? 80.0), 20.0, 500.0, 80.0),
            gateEnabled: (bool) ($data['gate_enabled'] ?? false),
            gateThresholdDb: self::clampFinite((float) ($data['gate_threshold_db'] ?? -42.0), -96.0, 0.0, -42.0),
            gateAttackMs: self::clampFinite((float) ($data['gate_attack_ms'] ?? 5.0), 0.1, 200.0, 5.0),
            gateReleaseMs: self::clampFinite((float) ($data['gate_release_ms'] ?? 120.0), 5.0, 2_000.0, 120.0),
            eqEnabled: (bool) ($data['eq_enabled'] ?? false),
            lowGainDb: self::clampFinite((float) ($data['low_gain_db'] ?? 0.0), -24.0, 24.0, 0.0),
            midGainDb: self::clampFinite((float) ($data['mid_gain_db'] ?? 0.0), -24.0, 24.0, 0.0),
            midFreqHz: self::clampFinite((float) ($data['mid_freq_hz'] ?? 1_000.0), 100.0, 8_000.0, 1_000.0),
            midQ: self::clampFinite((float) ($data['mid_q'] ?? 1.0), 0.1, 12.0, 1.0),
            highGainDb: self::clampFinite((float) ($data['high_gain_db'] ?? 0.0), -24.0, 24.0, 0.0),
            compEnabled: (bool) ($data['comp_enabled'] ?? false),
            compThresholdDb: self::clampFinite((float) ($data['comp_threshold_db'] ?? -18.0), -60.0, 0.0, -18.0),
            compRatio: self::clampFinite((float) ($data['comp_ratio'] ?? 3.0), 1.0, 20.0, 3.0),
            compAttackMs: self::clampFinite((float) ($data['comp_attack_ms'] ?? 10.0), 0.1, 200.0, 10.0),
            compReleaseMs: self::clampFinite((float) ($data['comp_release_ms'] ?? 100.0), 5.0, 2_000.0, 100.0),
            compMakeupDb: self::clampFinite((float) ($data['comp_makeup_db'] ?? 0.0), -12.0, 24.0, 0.0),
            limiterEnabled: (bool) ($data['limiter_enabled'] ?? false),
            limiterCeilingDb: self::clampFinite((float) ($data['limiter_ceiling_db'] ?? -1.0), -24.0, 0.0, -1.0),
        );
    }

    /**
     * @param array<string, mixed> $updates
     */
    public function withUpdates(array $updates): self
    {
        return self::fromArray(array_merge($this->toArray(), $updates));
    }

    private static function clampFinite(float $value, float $min, float $max, float $fallback): float
    {
        if (!is_finite($value)) {
            return $fallback;
        }

        return max($min, min($max, $value));
    }
}
