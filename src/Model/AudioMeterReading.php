<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Model;

use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

final readonly class AudioMeterReading
{
    public function __construct(
        public float $peakDb = -96.0,
        public float $rmsDb = -96.0,
        public bool $clipping = false,
        public float $peakLeftDb = -96.0,
        public float $peakRightDb = -96.0,
        public float $rmsLeftDb = -96.0,
        public float $rmsRightDb = -96.0,
        public int $sampleCount = 0,
        public Provenance $provenance = Provenance::Measured,
    ) {
    }

    public static function silent(Provenance $provenance = Provenance::Measured): self
    {
        return new self(provenance: $provenance);
    }

    /**
     * @return array<string, int|float|bool|string>
     */
    public function toArray(): array
    {
        return [
            'peak_db' => round(is_finite($this->peakDb) ? $this->peakDb : -96.0, 3),
            'rms_db' => round(is_finite($this->rmsDb) ? $this->rmsDb : -96.0, 3),
            'clipping' => $this->clipping,
            'peak_left_db' => round(is_finite($this->peakLeftDb) ? $this->peakLeftDb : -96.0, 3),
            'peak_right_db' => round(is_finite($this->peakRightDb) ? $this->peakRightDb : -96.0, 3),
            'rms_left_db' => round(is_finite($this->rmsLeftDb) ? $this->rmsLeftDb : -96.0, 3),
            'rms_right_db' => round(is_finite($this->rmsRightDb) ? $this->rmsRightDb : -96.0, 3),
            'sample_count' => max(0, $this->sampleCount),
            'provenance' => $this->provenance->value,
        ];
    }
}
