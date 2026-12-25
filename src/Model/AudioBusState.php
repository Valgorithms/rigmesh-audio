<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Model;

use Valgorithms\Rigmesh\Protocol\Dto\AudioChannelDescriptor;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

final readonly class AudioBusState
{
    public function __construct(
        public string $busId,
        public string $label,
        public AudioChannelRole $role = AudioChannelRole::HardwareBus,
        public ?string $outputDeviceId = null,
        public float $gainDb = 0.0,
        public float $pan = 0.0,
        public bool $muted = false,
        public bool $solo = false,
        public bool $mono = false,
        public bool $limiterEnabled = true,
        public ?string $mixMinusExcludeStripId = null,
        public AudioDspConfig $dsp = new AudioDspConfig(),
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'bus_id' => $this->busId,
            'label' => $this->label,
            'role' => $this->role->value,
            'output_device_id' => $this->outputDeviceId,
            'gain_db' => round(self::clampGain($this->gainDb), 3),
            'pan' => round(self::clampPan($this->pan), 3),
            'muted' => $this->muted,
            'solo' => $this->solo,
            'mono' => $this->mono,
            'limiter_enabled' => $this->limiterEnabled,
            'mix_minus_exclude_strip_id' => $this->mixMinusExcludeStripId,
            'dsp' => $this->dsp->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $role = AudioChannelRole::tryFrom((string) ($data['role'] ?? 'hardware_bus')) ?? AudioChannelRole::HardwareBus;
        $outputId = isset($data['output_device_id']) && is_string($data['output_device_id']) && $data['output_device_id'] !== ''
            ? $data['output_device_id']
            : null;
        $excludeStripId = isset($data['mix_minus_exclude_strip_id']) && is_string($data['mix_minus_exclude_strip_id']) && $data['mix_minus_exclude_strip_id'] !== ''
            ? $data['mix_minus_exclude_strip_id']
            : null;
        $dsp = isset($data['dsp']) && is_array($data['dsp'])
            ? AudioDspConfig::fromArray($data['dsp'])
            : new AudioDspConfig();

        return new self(
            busId: (string) ($data['bus_id'] ?? ''),
            label: (string) ($data['label'] ?? ''),
            role: $role,
            outputDeviceId: $outputId,
            gainDb: self::clampGain((float) ($data['gain_db'] ?? 0.0)),
            pan: self::clampPan((float) ($data['pan'] ?? 0.0)),
            muted: (bool) ($data['muted'] ?? false),
            solo: (bool) ($data['solo'] ?? false),
            mono: (bool) ($data['mono'] ?? false),
            limiterEnabled: (bool) ($data['limiter_enabled'] ?? true),
            mixMinusExcludeStripId: $excludeStripId,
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
        $dspPayload = $this->dsp->toArray();
        $dspPayload['limiter_enabled'] = $this->limiterEnabled;
        if ($this->mixMinusExcludeStripId !== null) {
            $dspPayload['mix_minus_exclude_strip_id'] = $this->mixMinusExcludeStripId;
        }

        return new AudioChannelDescriptor(
            channelId: $this->busId,
            label: $this->label,
            role: $this->role->value,
            sourceDeviceId: $this->outputDeviceId,
            gainDb: self::clampGain($this->gainDb),
            pan: self::clampPan($this->pan),
            muted: $this->muted,
            solo: $this->solo,
            mono: $this->mono,
            routes: $routes,
            dsp: $dspPayload,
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
        $outputDeviceId = array_key_exists('output_device_id', $updates)
            ? (is_string($updates['output_device_id']) && $updates['output_device_id'] !== '' ? $updates['output_device_id'] : null)
            : $this->outputDeviceId;
        $mixMinusExclude = array_key_exists('mix_minus_exclude_strip_id', $updates)
            ? (is_string($updates['mix_minus_exclude_strip_id']) && $updates['mix_minus_exclude_strip_id'] !== '' ? $updates['mix_minus_exclude_strip_id'] : null)
            : $this->mixMinusExcludeStripId;
        $role = isset($updates['role'])
            ? (AudioChannelRole::tryFrom((string) $updates['role']) ?? $this->role)
            : $this->role;

        return new self(
            busId: $this->busId,
            label: isset($updates['label']) ? (string) $updates['label'] : $this->label,
            role: $role,
            outputDeviceId: $outputDeviceId,
            gainDb: isset($updates['gain_db']) ? self::clampGain((float) $updates['gain_db']) : $this->gainDb,
            pan: isset($updates['pan']) ? self::clampPan((float) $updates['pan']) : $this->pan,
            muted: isset($updates['muted']) ? (bool) $updates['muted'] : $this->muted,
            solo: isset($updates['solo']) ? (bool) $updates['solo'] : $this->solo,
            mono: isset($updates['mono']) ? (bool) $updates['mono'] : $this->mono,
            limiterEnabled: isset($updates['limiter_enabled']) ? (bool) $updates['limiter_enabled'] : $this->limiterEnabled,
            mixMinusExcludeStripId: $mixMinusExclude,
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
