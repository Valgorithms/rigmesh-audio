<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Model;

final readonly class AudioRouteEntry
{
    public function __construct(
        public string $stripId,
        public string $busId,
        public bool $enabled = true,
        public float $sendGainDb = 0.0,
        public bool $preFader = false,
    ) {
    }

    /**
     * @return array<string, string|bool|float>
     */
    public function toArray(): array
    {
        $gain = is_finite($this->sendGainDb) ? max(-96.0, min(24.0, $this->sendGainDb)) : 0.0;

        return [
            'strip_id' => $this->stripId,
            'bus_id' => $this->busId,
            'enabled' => $this->enabled,
            'send_gain_db' => round($gain, 3),
            'pre_fader' => $this->preFader,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawGain = (float) ($data['send_gain_db'] ?? 0.0);

        return new self(
            stripId: (string) ($data['strip_id'] ?? ''),
            busId: (string) ($data['bus_id'] ?? ''),
            enabled: (bool) ($data['enabled'] ?? true),
            sendGainDb: is_finite($rawGain) ? max(-96.0, min(24.0, $rawGain)) : 0.0,
            preFader: (bool) ($data['pre_fader'] ?? false),
        );
    }
}
