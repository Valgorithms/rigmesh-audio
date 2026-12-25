<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Model;

use Valgorithms\Rigmesh\Protocol\Dto\AudioChannelDescriptor;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

final readonly class AudioStripState
{
    public function __construct(
        public string $channelId,
        public string $label,
        public AudioChannelRole $role = AudioChannelRole::HardwareInput,
        public ?string $sourceDeviceId = null,
        public float $gainDb = 0.0,
        public float $pan = 0.0,
        public bool $muted = false,
        public bool $solo = false,
        public bool $mono = false,
        public AudioDspConfig $dsp = new AudioDspConfig(),
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'channel_id' => $this->channelId,
            'label' => $this->label,
            'role' => $this->role->value,
            'source_device_id' => $this->sourceDeviceId,
            'gain_db' => round(self::clampGain($this->gainDb), 3),
            'pan' => round(self::clampPan($this->pan), 3),
            'muted' => $this->muted,
            'solo' => $this->solo,
            'mono' => $this->mono,
            'dsp' => $this->dsp->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $role = AudioChannelRole::tryFrom((string) ($data['role'] ?? 'hardware_input')) ?? AudioChannelRole::HardwareInput;
        $sourceId = isset($data['source_device_id']) && is_string($data['source_device_id']) && $data['source_device_id'] !== ''
            ? $data['source_device_id']
            : null;
        $dsp = isset($data['dsp']) && is_array($data['dsp'])
            ? AudioDspConfig::fromArray($data['dsp'])
            : new AudioDspConfig();

        return new self(
            channelId: (string) ($data['channel_id'] ?? ''),
            label: (string) ($data['label'] ?? ''),
            role: $role,
            sourceDeviceId: $sourceId,
            gainDb: self::clampGain((float) ($data['gain_db'] ?? 0.0)),
            pan: self::clampPan((float) ($data['pan'] ?? 0.0)),
            muted: (bool) ($data['muted'] ?? false),
            solo: (bool) ($data['solo'] ?? false),
            mono: (bool) ($data['mono'] ?? false),
            dsp: $dsp,
        );
    }

    /**
     * @param list<array<string, mixed>> $routes
     */
    public function toDescriptor(
        array $routes = [],
        ?AudioMeterReading $meter = null,
        Provenance $provenance = Provenance::Measured,
    ): AudioChannelDescriptor {
        $reading = $meter ?? AudioMeterReading::silent($provenance);

        return new AudioChannelDescriptor(
            channelId: $this->channelId,
            label: $this->label,
            role: $this->role->value,
            sourceDeviceId: $this->sourceDeviceId,
            gainDb: self::clampGain($this->gainDb),
            pan: self::clampPan($this->pan),
            muted: $this->muted,
            solo: $this->solo,
            mono: $this->mono,
            routes: $routes,
            dsp: $this->dsp->toArray(),
            peakDb: $reading->peakDb,
            rmsDb: $reading->rmsDb,
            clipping: $reading->clipping,
            provenance: $meter !== null ? $reading->provenance : $provenance,
        );
    }

    /**
     * @param array<string, mixed> $updates
     */
    public function withUpdates(array $updates): self
    {
        $dsp = $this->dsp;
        if (isset($updates['dsp']) && is_array($updates['dsp'])) {
            $dsp = $dsp->withUpdates($updates['dsp']);
        }
        $sourceDeviceId = array_key_exists('source_device_id', $updates)
            ? (is_string($updates['source_device_id']) && $updates['source_device_id'] !== '' ? $updates['source_device_id'] : null)
            : $this->sourceDeviceId;
        $role = isset($updates['role'])
            ? (AudioChannelRole::tryFrom((string) $updates['role']) ?? $this->role)
            : $this->role;

        return new self(
            channelId: $this->channelId,
            label: isset($updates['label']) ? (string) $updates['label'] : $this->label,
            role: $role,
            sourceDeviceId: $sourceDeviceId,
            gainDb: isset($updates['gain_db']) ? self::clampGain((float) $updates['gain_db']) : $this->gainDb,
            pan: isset($updates['pan']) ? self::clampPan((float) $updates['pan']) : $this->pan,
            muted: isset($updates['muted']) ? (bool) $updates['muted'] : $this->muted,
            solo: isset($updates['solo']) ? (bool) $updates['solo'] : $this->solo,
            mono: isset($updates['mono']) ? (bool) $updates['mono'] : $this->mono,
            dsp: $dsp,
        );
    }

    private static function clampGain(float $db): float
    {
        return is_finite($db) ? max(-96.0, min(24.0, $db)) : 0.0;
    }

    private static function clampPan(float $pan): float
    {
        return is_finite($pan) ? max(-1.0, min(1.0, $pan)) : 0.0;
    }
}
