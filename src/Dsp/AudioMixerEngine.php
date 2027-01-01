<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Dsp;

use InvalidArgumentException;
use Valgorithms\Rigmesh\Audio\Model\AudioBusState;
use Valgorithms\Rigmesh\Audio\Model\AudioChannelRole;
use Valgorithms\Rigmesh\Audio\Model\AudioDspConfig;
use Valgorithms\Rigmesh\Audio\Model\AudioMeterReading;
use Valgorithms\Rigmesh\Audio\Model\AudioRouteEntry;
use Valgorithms\Rigmesh\Audio\Model\AudioStripState;
use Valgorithms\Rigmesh\Protocol\Dto\AudioDeviceDescriptor;
use Valgorithms\Rigmesh\Protocol\Dto\AudioMixerStateDescriptor;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

/**
 * Multi-bus software audio mixer with per-strip/per-bus DSP, matrix routing,
 * solo/mute logic, mix-minus bus exclusion, panic mute, and stereo peak/RMS metering.
 */
final class AudioMixerEngine
{
    /** @var array<string, AudioStripState> */
    private array $strips = [];

    /** @var array<string, AudioBusState> */
    private array $buses = [];

    /** @var array<string, array<string, AudioRouteEntry>> stripId => [busId => entry] */
    private array $routes = [];

    /** @var array<string, ChannelDspChain> */
    private array $stripDsp = [];

    /** @var array<string, ChannelDspChain> */
    private array $busDsp = [];

    /** @var array<string, AudioMeterReading> */
    private array $stripMeters = [];

    /** @var array<string, AudioMeterReading> */
    private array $busMeters = [];

    private bool $masterMuted = false;
    private string $activeScene = 'default';

    public function __construct(
        private string $peerId = 'local',
        private int $sampleRateHz = 48_000,
        private int $blockSizeFrames = 480,
    ) {
        $this->sampleRateHz = max(8_000, min(384_000, $this->sampleRateHz));
        $this->blockSizeFrames = max(32, min(8_192, $this->blockSizeFrames));
    }

    public static function createDefaultStudio(
        string $peerId = 'local',
        int $sampleRateHz = 48_000,
        int $blockSizeFrames = 480,
    ): self {
        $mixer = new self($peerId, $sampleRateHz, $blockSizeFrames);

        $mixer->addStrip(new AudioStripState(
            channelId: 'IN1',
            label: 'Mic 1',
            role: AudioChannelRole::HardwareInput,
            sourceDeviceId: 'mic-1',
            mono: true,
            dsp: new AudioDspConfig(hpfEnabled: true, hpfHz: 80.0, gateEnabled: true, gateThresholdDb: -45.0, compEnabled: true, compThresholdDb: -20.0, compRatio: 3.0),
        ));
        $mixer->addStrip(new AudioStripState(
            channelId: 'IN2',
            label: 'Mic 2 / Headset',
            role: AudioChannelRole::HardwareInput,
            sourceDeviceId: 'headset-mic-1',
            mono: true,
            dsp: new AudioDspConfig(hpfEnabled: true, hpfHz: 90.0),
        ));
        $mixer->addStrip(new AudioStripState(
            channelId: 'IN3',
            label: 'Aux / Line-In / Misc',
            role: AudioChannelRole::HardwareInput,
            sourceDeviceId: 'line-in-1',
        ));
        $mixer->addStrip(new AudioStripState(
            channelId: 'VIRT1',
            label: 'System / VAIO',
            role: AudioChannelRole::VirtualInput,
            sourceDeviceId: 'virt-system',
        ));
        $mixer->addStrip(new AudioStripState(
            channelId: 'VIRT2',
            label: 'Game / AUX',
            role: AudioChannelRole::VirtualInput,
            sourceDeviceId: 'virt-game',
        ));
        $mixer->addStrip(new AudioStripState(
            channelId: 'VIRT3',
            label: 'Chat / Discord',
            role: AudioChannelRole::VirtualInput,
            sourceDeviceId: 'virt-chat',
        ));
        $mixer->addStrip(new AudioStripState(
            channelId: 'VIRT4',
            label: 'Music / Browser',
            role: AudioChannelRole::VirtualInput,
            sourceDeviceId: 'virt-music',
            gainDb: -3.0,
        ));
        $mixer->addStrip(new AudioStripState(
            channelId: 'NET1',
            label: 'Mesh Peer 1',
            role: AudioChannelRole::NetworkInput,
            sourceDeviceId: 'net-peer-1',
        ));
        $mixer->addStrip(new AudioStripState(
            channelId: 'NET2',
            label: 'Mesh Peer 2',
            role: AudioChannelRole::NetworkInput,
            sourceDeviceId: 'net-peer-2',
        ));
        $mixer->addStrip(new AudioStripState(
            channelId: 'SFX1',
            label: 'Soundboard / Generator',
            role: AudioChannelRole::Soundboard,
            sourceDeviceId: 'sfx-generator',
        ));

        $mixer->addBus(new AudioBusState(
            busId: 'A1',
            label: 'Headphones / Monitor',
            role: AudioChannelRole::HardwareBus,
            outputDeviceId: 'headphones-1',
            limiterEnabled: true,
        ));
        $mixer->addBus(new AudioBusState(
            busId: 'A2',
            label: 'Speakers',
            role: AudioChannelRole::HardwareBus,
            outputDeviceId: 'speakers-1',
            limiterEnabled: true,
        ));
        $mixer->addBus(new AudioBusState(
            busId: 'A3',
            label: 'Secondary / Misc Out',
            role: AudioChannelRole::HardwareBus,
            outputDeviceId: 'misc-out-1',
            limiterEnabled: true,
        ));
        $mixer->addBus(new AudioBusState(
            busId: 'B1',
            label: 'Stream / Broadcast Mix',
            role: AudioChannelRole::VirtualBus,
            outputDeviceId: 'virt-stream-out',
            limiterEnabled: true,
        ));
        $mixer->addBus(new AudioBusState(
            busId: 'B2',
            label: 'Chat / Virtual Mic Mix',
            role: AudioChannelRole::VirtualBus,
            outputDeviceId: 'virt-chat-mic',
            limiterEnabled: true,
            mixMinusExcludeStripId: 'VIRT3',
        ));
        $mixer->addBus(new AudioBusState(
            busId: 'B3',
            label: 'Recording Mix',
            role: AudioChannelRole::VirtualBus,
            outputDeviceId: 'virt-record-out',
            limiterEnabled: true,
        ));
        $mixer->addBus(new AudioBusState(
            busId: 'N1',
            label: 'Mesh Out',
            role: AudioChannelRole::NetworkBus,
            outputDeviceId: 'net-bus-out',
            limiterEnabled: true,
        ));

        $defaultMatrix = [
            'IN1' => ['B1', 'B2', 'B3', 'N1'],
            'IN2' => ['B1', 'B2', 'B3', 'N1'],
            'IN3' => ['A1', 'B1', 'B3'],
            'VIRT1' => ['A1', 'A2', 'B1', 'B3'],
            'VIRT2' => ['A1', 'B1', 'B3'],
            'VIRT3' => ['A1', 'B1', 'B3'],
            'VIRT4' => ['A1', 'B1', 'B3'],
            'NET1' => ['A1', 'B1', 'B3'],
            'NET2' => ['A1', 'B1', 'B3'],
            'SFX1' => ['A1', 'B1', 'B2', 'B3'],
        ];
        foreach ($defaultMatrix as $stripId => $busIds) {
            foreach ($busIds as $busId) {
                $mixer->setRoute($stripId, $busId, true);
            }
        }
        $mixer->applyMixMinus('B2', 'VIRT3');

        return $mixer;
    }

    public function peerId(): string
    {
        return $this->peerId;
    }

    public function sampleRateHz(): int
    {
        return $this->sampleRateHz;
    }

    public function blockSizeFrames(): int
    {
        return $this->blockSizeFrames;
    }

    public function addStrip(AudioStripState $strip): void
    {
        if ($strip->channelId === '') {
            throw new InvalidArgumentException('Strip channelId must not be empty.');
        }
        $this->strips[$strip->channelId] = $strip;
        $this->stripDsp[$strip->channelId] ??= new ChannelDspChain($this->sampleRateHz);
        $this->stripMeters[$strip->channelId] ??= AudioMeterReading::silent();
        $this->routes[$strip->channelId] ??= [];
    }

    public function removeStrip(string $channelId): bool
    {
        if (!isset($this->strips[$channelId])) {
            return false;
        }
        unset($this->strips[$channelId], $this->stripDsp[$channelId], $this->stripMeters[$channelId], $this->routes[$channelId]);
        foreach ($this->buses as $busId => $bus) {
            if ($bus->mixMinusExcludeStripId === $channelId) {
                $this->buses[$busId] = $bus->withUpdates(['mix_minus_exclude_strip_id' => null]);
            }
        }

        return true;
    }

    public function addBus(AudioBusState $bus): void
    {
        if ($bus->busId === '') {
            throw new InvalidArgumentException('Bus busId must not be empty.');
        }
        $this->buses[$bus->busId] = $bus;
        $this->busDsp[$bus->busId] ??= new ChannelDspChain($this->sampleRateHz);
        $this->busMeters[$bus->busId] ??= AudioMeterReading::silent();
    }

    public function removeBus(string $busId): bool
    {
        if (!isset($this->buses[$busId])) {
            return false;
        }
        unset($this->buses[$busId], $this->busDsp[$busId], $this->busMeters[$busId]);
        foreach ($this->routes as $stripId => $busMap) {
            unset($this->routes[$stripId][$busId]);
        }

        return true;
    }

    public function getStrip(string $channelId): ?AudioStripState
    {
        return $this->strips[$channelId] ?? null;
    }

    public function getBus(string $busId): ?AudioBusState
    {
        return $this->buses[$busId] ?? null;
    }

    /**
     * @return array<string, AudioStripState>
     */
    public function strips(): array
    {
        return $this->strips;
    }

    /**
     * @return array<string, AudioBusState>
     */
    public function buses(): array
    {
        return $this->buses;
    }

    /**
     * @param array<string, mixed> $updates
     */
    public function updateStrip(string $channelId, array $updates): AudioStripState
    {
        $existing = $this->strips[$channelId] ?? throw new InvalidArgumentException("Unknown strip '{$channelId}'.");
        $updated = $existing->withUpdates($updates);
        $this->strips[$channelId] = $updated;

        return $updated;
    }

    /**
     * @param array<string, mixed> $updates
     */
    public function updateBus(string $busId, array $updates): AudioBusState
    {
        $existing = $this->buses[$busId] ?? throw new InvalidArgumentException("Unknown bus '{$busId}'.");
        $updated = $existing->withUpdates($updates);
        $this->buses[$busId] = $updated;
        if ($updated->mixMinusExcludeStripId !== null) {
            $this->applyMixMinus($busId, $updated->mixMinusExcludeStripId);
        }

        return $this->buses[$busId];
    }

    public function setRoute(
        string $stripId,
        string $busId,
        bool $enabled,
        float $sendGainDb = 0.0,
        bool $preFader = false,
    ): AudioRouteEntry {
        if (!isset($this->strips[$stripId])) {
            throw new InvalidArgumentException("Unknown strip '{$stripId}'.");
        }
        if (!isset($this->buses[$busId])) {
            throw new InvalidArgumentException("Unknown bus '{$busId}'.");
        }
        $effectiveEnabled = $enabled;
        if ($this->buses[$busId]->mixMinusExcludeStripId === $stripId) {
            $effectiveEnabled = false;
        }
        $entry = new AudioRouteEntry(
            stripId: $stripId,
            busId: $busId,
            enabled: $effectiveEnabled,
            sendGainDb: $sendGainDb,
            preFader: $preFader,
        );
        $this->routes[$stripId][$busId] = $entry;

        return $entry;
    }

    public function applyMixMinus(string $busId, ?string $excludeStripId): void
    {
        $bus = $this->buses[$busId] ?? throw new InvalidArgumentException("Unknown bus '{$busId}'.");
        $normalized = ($excludeStripId !== null && $excludeStripId !== '') ? $excludeStripId : null;
        $this->buses[$busId] = $bus->withUpdates(['mix_minus_exclude_strip_id' => $normalized]);
        if ($normalized !== null && isset($this->strips[$normalized])) {
            $existing = $this->routes[$normalized][$busId] ?? null;
            $this->routes[$normalized][$busId] = new AudioRouteEntry(
                stripId: $normalized,
                busId: $busId,
                enabled: false,
                sendGainDb: $existing?->sendGainDb ?? 0.0,
                preFader: $existing?->preFader ?? false,
            );
        }
    }

    public function setMasterMuted(bool $muted): void
    {
        $this->masterMuted = $muted;
    }

    public function isMasterMuted(): bool
    {
        return $this->masterMuted;
    }

    public function panicMuteAll(): void
    {
        $this->masterMuted = true;
        foreach ($this->strips as $id => $strip) {
            $this->strips[$id] = $strip->withUpdates(['muted' => true]);
        }
        foreach ($this->buses as $id => $bus) {
            $this->buses[$id] = $bus->withUpdates(['muted' => true]);
        }
    }

    public function setActiveScene(string $scene): void
    {
        $this->activeScene = $scene !== '' ? $scene : 'default';
    }

    public function activeScene(): string
    {
        return $this->activeScene;
    }

    /**
     * Process one interleaved stereo block across all strips and buses.
     *
     * @param array<string, list<float>> $inputFloatsByStrip stripId => interleaved stereo float samples
     * @return array<string, list<float>> busId => interleaved stereo float samples
     */
    public function processBlock(array $inputFloatsByStrip, int $frameCount): array
    {
        $frames = max(0, $frameCount);
        $sampleCount = $frames * 2;
        if ($frames === 0) {
            return array_fill_keys(array_keys($this->buses), []);
        }

        $busMix = [];
        foreach (array_keys($this->buses) as $busId) {
            $busMix[$busId] = array_fill(0, $sampleCount, 0.0);
        }

        $anyStripSolo = false;
        foreach ($this->strips as $strip) {
            if ($strip->solo) {
                $anyStripSolo = true;
                break;
            }
        }
        $anyBusSolo = false;
        foreach ($this->buses as $bus) {
            if ($bus->solo) {
                $anyBusSolo = true;
                break;
            }
        }

        foreach ($this->strips as $stripId => $strip) {
            $raw = $inputFloatsByStrip[$stripId] ?? [];
            $buf = array_fill(0, $sampleCount, 0.0);
            $copyLen = min($sampleCount, count($raw));
            for ($i = 0; $i < $copyLen; $i++) {
                $v = (float) $raw[$i];
                $buf[$i] = is_finite($v) ? $v : 0.0;
            }

            if ($strip->mono) {
                for ($i = 0; $i < $frames; $i++) {
                    $mid = 0.5 * ($buf[$i * 2] + $buf[$i * 2 + 1]);
                    $buf[$i * 2] = $mid;
                    $buf[$i * 2 + 1] = $mid;
                }
            }

            $dspChain = $this->stripDsp[$stripId] ??= new ChannelDspChain($this->sampleRateHz);
            $dspChain->setSampleRate($this->sampleRateHz);
            $preFader = $dspChain->processStereo($buf, $strip->dsp);

            $stripAudible = !$this->masterMuted && !$strip->muted && (!$anyStripSolo || $strip->solo);

            // Apply fader gain + constant-power pan (center normalized to unity).
            $gainLin = PcmMath::dbToLinear($strip->gainDb);
            [$panL, $panR] = PcmMath::constantPowerPan($strip->pan);
            $panNorm = M_SQRT2;
            $postFader = array_fill(0, $sampleCount, 0.0);
            if ($stripAudible) {
                for ($i = 0; $i < $frames; $i++) {
                    $postFader[$i * 2] = $preFader[$i * 2] * $gainLin * $panL * $panNorm;
                    $postFader[$i * 2 + 1] = $preFader[$i * 2 + 1] * $gainLin * $panR * $panNorm;
                }
            }

            $this->stripMeters[$stripId] = PcmMath::measureInterleavedStereo($postFader);

            if (!$stripAudible) {
                continue;
            }

            foreach ($this->routes[$stripId] ?? [] as $busId => $route) {
                if (!isset($this->buses[$busId]) || !$route->enabled) {
                    continue;
                }
                if ($this->buses[$busId]->mixMinusExcludeStripId === $stripId) {
                    continue;
                }
                if (self::isFeedbackLoopRoute($strip->sourceDeviceId, $this->buses[$busId])) {
                    continue;
                }
                $sendLin = PcmMath::dbToLinear($route->sendGainDb);
                if ($sendLin <= 0.0) {
                    continue;
                }
                $source = $route->preFader ? $preFader : $postFader;
                for ($i = 0; $i < $sampleCount; $i++) {
                    $busMix[$busId][$i] += $source[$i] * $sendLin;
                }
            }
        }

        $outputs = [];
        foreach ($this->buses as $busId => $bus) {
            $busAudible = !$this->masterMuted && !$bus->muted && (!$anyBusSolo || $bus->solo);
            if (!$busAudible) {
                $silence = array_fill(0, $sampleCount, 0.0);
                $this->busMeters[$busId] = PcmMath::measureInterleavedStereo($silence);
                $outputs[$busId] = $silence;
                continue;
            }

            $buf = $busMix[$busId];
            $gainLin = PcmMath::dbToLinear($bus->gainDb);
            [$panL, $panR] = PcmMath::constantPowerPan($bus->pan);
            $panNorm = M_SQRT2;
            for ($i = 0; $i < $frames; $i++) {
                $l = $buf[$i * 2] * $gainLin * $panL * $panNorm;
                $r = $buf[$i * 2 + 1] * $gainLin * $panR * $panNorm;
                if ($bus->mono) {
                    $mid = 0.5 * ($l + $r);
                    $l = $mid;
                    $r = $mid;
                }
                $buf[$i * 2] = $l;
                $buf[$i * 2 + 1] = $r;
            }

            $dspChain = $this->busDsp[$busId] ??= new ChannelDspChain($this->sampleRateHz);
            $dspChain->setSampleRate($this->sampleRateHz);
            $processed = $dspChain->processStereo($buf, $bus->dsp, forceLimiter: $bus->limiterEnabled);
            $this->busMeters[$busId] = PcmMath::measureInterleavedStereo($processed);
            $outputs[$busId] = $processed;
        }

        return $outputs;
    }

    /**
     * Convenience wrapper processing interleaved stereo S16LE byte buffers.
     *
     * @param array<string, string> $inputPcm16ByStrip
     * @return array<string, string>
     */
    public function processPcm16Block(array $inputPcm16ByStrip, int $frameCount): array
    {
        $floatsByStrip = [];
        foreach ($inputPcm16ByStrip as $stripId => $bytes) {
            $floatsByStrip[$stripId] = PcmMath::s16leToFloats($bytes);
        }
        $outFloats = $this->processBlock($floatsByStrip, $frameCount);
        $outBytes = [];
        foreach ($outFloats as $busId => $samples) {
            $outBytes[$busId] = PcmMath::floatsToS16le($samples);
        }

        return $outBytes;
    }

    /**
     * @return array{strips: array<string, array<string, int|float|bool|string>>, buses: array<string, array<string, int|float|bool|string>>, master_muted: bool}
     */
    public function meters(): array
    {
        $stripOut = [];
        foreach ($this->strips as $id => $_) {
            $stripOut[$id] = ($this->stripMeters[$id] ?? AudioMeterReading::silent())->toArray();
        }
        $busOut = [];
        foreach ($this->buses as $id => $_) {
            $busOut[$id] = ($this->busMeters[$id] ?? AudioMeterReading::silent())->toArray();
        }

        return [
            'strips' => $stripOut,
            'buses' => $busOut,
            'master_muted' => $this->masterMuted,
        ];
    }

    /**
     * @param list<AudioDeviceDescriptor> $devices
     * @param array<string, mixed> $recorderState
     * @param list<array<string, mixed>> $networkStreams
     */
    public function stateDescriptor(
        array $devices = [],
        array $recorderState = [],
        array $networkStreams = [],
        Provenance $provenance = Provenance::Measured,
        OsEnvironment $osEnv = OsEnvironment::Unknown,
    ): AudioMixerStateDescriptor {
        $inputs = [];
        $matrix = [];
        foreach ($this->strips as $stripId => $strip) {
            $stripRoutes = [];
            foreach ($this->routes[$stripId] ?? [] as $route) {
                $rArr = $route->toArray();
                $stripRoutes[] = $rArr;
                $matrix[] = $rArr;
            }
            $inputs[] = $strip->toDescriptor($stripRoutes, $this->stripMeters[$stripId] ?? null, $provenance);
        }

        $buses = [];
        foreach ($this->buses as $busId => $bus) {
            $busRoutes = [];
            foreach ($this->routes as $stripId => $busMap) {
                if (isset($busMap[$busId]) && $busMap[$busId]->enabled) {
                    $busRoutes[] = $busMap[$busId]->toArray();
                }
            }
            $buses[] = $bus->toDescriptor($busRoutes, $this->busMeters[$busId] ?? null, $provenance);
        }

        return new AudioMixerStateDescriptor(
            nodePeerId: $this->peerId,
            sampleRateHz: $this->sampleRateHz,
            blockSizeFrames: $this->blockSizeFrames,
            masterMuted: $this->masterMuted,
            activeScene: $this->activeScene,
            devices: $devices,
            inputs: $inputs,
            buses: $buses,
            matrix: $matrix,
            recorderState: $recorderState,
            networkStreams: $networkStreams,
            provenance: $provenance,
            osEnv: $osEnv,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function exportSnapshot(): array
    {
        $strips = [];
        foreach ($this->strips as $strip) {
            $strips[] = $strip->toArray();
        }
        $buses = [];
        foreach ($this->buses as $bus) {
            $buses[] = $bus->toArray();
        }
        $matrix = [];
        foreach ($this->routes as $busMap) {
            foreach ($busMap as $route) {
                $matrix[] = $route->toArray();
            }
        }

        return [
            'peer_id' => $this->peerId,
            'sample_rate_hz' => $this->sampleRateHz,
            'block_size_frames' => $this->blockSizeFrames,
            'master_muted' => $this->masterMuted,
            'active_scene' => $this->activeScene,
            'strips' => $strips,
            'buses' => $buses,
            'matrix' => $matrix,
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function importSnapshot(array $snapshot): void
    {
        if (isset($snapshot['sample_rate_hz'])) {
            $this->sampleRateHz = max(8_000, min(384_000, (int) $snapshot['sample_rate_hz']));
        }
        if (isset($snapshot['block_size_frames'])) {
            $this->blockSizeFrames = max(32, min(8_192, (int) $snapshot['block_size_frames']));
        }
        if (isset($snapshot['master_muted'])) {
            $this->masterMuted = (bool) $snapshot['master_muted'];
        }
        if (isset($snapshot['active_scene'])) {
            $this->setActiveScene((string) $snapshot['active_scene']);
        }

        if (isset($snapshot['strips']) && is_array($snapshot['strips'])) {
            $this->strips = [];
            $this->stripDsp = [];
            $this->stripMeters = [];
            $this->routes = [];
            foreach ($snapshot['strips'] as $row) {
                if (is_array($row)) {
                    $strip = AudioStripState::fromArray($row);
                    if ($strip->channelId !== '') {
                        $this->addStrip($strip);
                    }
                }
            }
        }

        if (isset($snapshot['buses']) && is_array($snapshot['buses'])) {
            $this->buses = [];
            $this->busDsp = [];
            $this->busMeters = [];
            foreach ($snapshot['buses'] as $row) {
                if (is_array($row)) {
                    $bus = AudioBusState::fromArray($row);
                    if ($bus->busId !== '') {
                        $this->addBus($bus);
                    }
                }
            }
        }

        if (isset($snapshot['matrix']) && is_array($snapshot['matrix'])) {
            $this->routes = [];
            foreach ($this->strips as $stripId => $_) {
                $this->routes[$stripId] = [];
            }
            foreach ($snapshot['matrix'] as $row) {
                if (is_array($row)) {
                    $entry = AudioRouteEntry::fromArray($row);
                    if (isset($this->strips[$entry->stripId], $this->buses[$entry->busId])) {
                        $this->setRoute($entry->stripId, $entry->busId, $entry->enabled, $entry->sendGainDb, $entry->preFader);
                    }
                }
            }
        }
    }

    /**
     * Bind strips and buses that are unset or reference missing/placeholder device IDs
     * to discovered hardware, loopback, and virtual cable endpoints without overwriting
     * any existing valid binding present in $devices.
     *
     * @param list<AudioDeviceDescriptor> $devices
     * @return array{updated_strips: list<string>, updated_buses: list<string>}
     */
    public function autoBindHardwareDefaults(array $devices): array
    {
        $validIds = [];
        $deviceById = [];
        foreach ($devices as $device) {
            if ($device->deviceId !== '') {
                $validIds[$device->deviceId] = true;
                $deviceById[$device->deviceId] = $device;
            }
        }

        $hasValidStripBinding = function (string $channelId) use ($validIds): bool {
            $strip = $this->strips[$channelId] ?? null;
            if ($strip === null) {
                return false;
            }

            return $strip->sourceDeviceId !== null
                && $strip->sourceDeviceId !== ''
                && isset($validIds[$strip->sourceDeviceId]);
        };

        $hasValidBusBinding = function (string $busId) use ($validIds): bool {
            $bus = $this->buses[$busId] ?? null;
            if ($bus === null) {
                return false;
            }

            return $bus->outputDeviceId !== null
                && $bus->outputDeviceId !== ''
                && isset($validIds[$bus->outputDeviceId]);
        };

        $updatedStrips = [];
        $updatedBuses = [];

        $disableHardwareMonitorSends = function (string $channelId): void {
            foreach ($this->buses as $busId => $bus) {
                if ($bus->role !== AudioChannelRole::HardwareBus) {
                    continue;
                }
                $existing = $this->routes[$channelId][$busId] ?? null;
                if ($existing !== null && $existing->enabled) {
                    $this->routes[$channelId][$busId] = new AudioRouteEntry(
                        stripId: $channelId,
                        busId: $busId,
                        enabled: false,
                        sendGainDb: $existing->sendGainDb,
                        preFader: $existing->preFader,
                    );
                }
            }
        };

        $assignStrip = function (string $channelId, ?string $deviceId) use (&$updatedStrips, $deviceById, $disableHardwareMonitorSends): void {
            $strip = $this->strips[$channelId] ?? null;
            if ($strip === null || $strip->sourceDeviceId === $deviceId) {
                return;
            }
            $this->strips[$channelId] = $strip->withUpdates(['source_device_id' => $deviceId]);
            if ($deviceId !== null && isset($deviceById[$deviceId])) {
                $bound = $deviceById[$deviceId];
                $bDir = strtolower($bound->direction);
                $bKind = strtolower($bound->kind);
                if ($bDir === 'loopback' || $bKind === 'loopback' || $bKind === 'app_loopback') {
                    // Loopback/process-loopback sources are already audible on the host's hardware output;
                    // disable A1..A3 hardware monitoring sends by default so auto-bind never mirrors local audio.
                    $disableHardwareMonitorSends($channelId);
                }
            }
            $updatedStrips[] = $channelId;
        };

        $assignBus = function (string $busId, ?string $deviceId) use (&$updatedBuses): void {
            $bus = $this->buses[$busId] ?? null;
            if ($bus === null || $bus->outputDeviceId === $deviceId) {
                return;
            }
            $this->buses[$busId] = $bus->withUpdates(['output_device_id' => $deviceId]);
            $updatedBuses[] = $busId;
        };

        $captureAll = [];
        $captureNonVirtual = [];
        $captureSecondary = [];
        $virtInputs = [];
        $renderPhysical = [];
        $renderVirtualCables = [];

        foreach ($devices as $device) {
            if ($device->deviceId === '') {
                continue;
            }
            $dir = strtolower($device->direction);
            $kind = strtolower($device->kind);
            $isVirtualCable = ($device->metadata['is_virtual'] ?? false) === true;
            $isLoopback = $dir === 'loopback' || $kind === 'loopback' || $kind === 'app_loopback';
            $isNonPhysical = self::isVirtualForHardware($device);

            if ($dir === 'capture' || $dir === 'input') {
                $captureAll[] = $device;
                if (!$isNonPhysical) {
                    $captureNonVirtual[] = $device;
                }
                if (!$isLoopback) {
                    $captureSecondary[] = $device;
                }
            }

            if ($kind === 'app_loopback' || $kind === 'virtual_input') {
                $virtInputs[] = $device;
            }

            if ($dir === 'render' || $dir === 'output') {
                if ($isVirtualCable) {
                    $renderVirtualCables[] = $device;
                } elseif (!$isNonPhysical) {
                    $renderPhysical[] = $device;
                }
            }
        }

        // Seed used capture IDs from any valid existing IN1/IN2 bindings.
        $usedCaptureIds = [];
        foreach (['IN1', 'IN2'] as $id) {
            if ($hasValidStripBinding($id)) {
                $usedCaptureIds[$this->strips[$id]->sourceDeviceId] = true;
            }
        }

        // IN1: default non-virtual capture preferred, else first non-virtual, else default/first any capture.
        if (isset($this->strips['IN1']) && !$hasValidStripBinding('IN1')) {
            $chosenIn1 = self::pickDefaultOrFirst($captureNonVirtual, $usedCaptureIds)
                ?? self::pickDefaultOrFirst($captureAll, $usedCaptureIds)
                ?? self::pickDefaultOrFirst($captureNonVirtual, [])
                ?? self::pickDefaultOrFirst($captureAll, []);
            $assignStrip('IN1', $chosenIn1);
            if ($chosenIn1 !== null) {
                $usedCaptureIds[$chosenIn1] = true;
            }
        }

        // IN2: secondary non-loopback capture distinct from IN1 (non-virtual preferred).
        if (isset($this->strips['IN2']) && !$hasValidStripBinding('IN2')) {
            $in1Id = $this->strips['IN1']->sourceDeviceId ?? null;
            $excludeForIn2 = $usedCaptureIds;
            if ($in1Id !== null && $in1Id !== '') {
                $excludeForIn2[$in1Id] = true;
            }
            $secondaryNonVirtual = array_values(array_filter(
                $captureNonVirtual,
                static fn (AudioDeviceDescriptor $d): bool => $d->direction !== 'loopback'
                    && $d->kind !== 'loopback'
                    && $d->kind !== 'app_loopback',
            ));
            $chosenIn2 = self::pickFirstUnused($secondaryNonVirtual, $excludeForIn2)
                ?? self::pickFirstUnused($captureSecondary, $excludeForIn2);
            $assignStrip('IN2', $chosenIn2);
        }

        // IN3: clear unresolvable placeholder.
        if (isset($this->strips['IN3']) && !$hasValidStripBinding('IN3')) {
            $assignStrip('IN3', null);
        }

        // VIRT1..VIRT4: bind sequentially to discovered app_loopback / virtual_input devices.
        $usedVirtIds = [];
        $virtStripIds = ['VIRT1', 'VIRT2', 'VIRT3', 'VIRT4'];
        foreach ($virtStripIds as $id) {
            if ($hasValidStripBinding($id)) {
                $usedVirtIds[$this->strips[$id]->sourceDeviceId] = true;
            }
        }
        foreach ($virtStripIds as $id) {
            if (!isset($this->strips[$id]) || $hasValidStripBinding($id)) {
                continue;
            }
            $chosen = self::pickFirstUnused($virtInputs, $usedVirtIds);
            $assignStrip($id, $chosen);
            if ($chosen !== null) {
                $usedVirtIds[$chosen] = true;
            }
        }

        // NET1..NET2 and SFX1: clear unresolvable placeholders.
        foreach (['NET1', 'NET2', 'SFX1'] as $id) {
            if (isset($this->strips[$id]) && !$hasValidStripBinding($id)) {
                $assignStrip($id, null);
            }
        }

        // Seed used physical render IDs from any valid existing A1..A3 bindings.
        $usedRenderIds = [];
        $hwBusIds = ['A1', 'A2', 'A3'];
        foreach ($hwBusIds as $id) {
            if ($hasValidBusBinding($id)) {
                $usedRenderIds[$this->buses[$id]->outputDeviceId] = true;
            }
        }

        // A1: default non-virtual render device (headset/speaker preferred), else first non-virtual render.
        if (isset($this->buses['A1']) && !$hasValidBusBinding('A1')) {
            $preferredA1 = array_values(array_filter(
                $renderPhysical,
                static fn (AudioDeviceDescriptor $d): bool => in_array(strtolower($d->kind), ['headset', 'speaker'], true),
            ));
            $chosenA1 = self::pickDefaultOnly($preferredA1, $usedRenderIds)
                ?? self::pickDefaultOnly($renderPhysical, $usedRenderIds)
                ?? self::pickFirstUnused($renderPhysical, $usedRenderIds);
            $assignBus('A1', $chosenA1);
            if ($chosenA1 !== null) {
                $usedRenderIds[$chosenA1] = true;
            }
        }

        // A2 and A3: distinct secondary/tertiary non-virtual render devices.
        foreach (['A2', 'A3'] as $id) {
            if (!isset($this->buses[$id]) || $hasValidBusBinding($id)) {
                continue;
            }
            $chosen = self::pickFirstUnused($renderPhysical, $usedRenderIds);
            $assignBus($id, $chosen);
            if ($chosen !== null) {
                $usedRenderIds[$chosen] = true;
            }
        }

        // B1..B3: bind sequentially to discovered virtual render cables (metadata.is_virtual === true).
        $usedCableIds = [];
        $virtBusIds = ['B1', 'B2', 'B3'];
        foreach ($virtBusIds as $id) {
            if ($hasValidBusBinding($id)) {
                $usedCableIds[$this->buses[$id]->outputDeviceId] = true;
            }
        }
        foreach ($virtBusIds as $id) {
            if (!isset($this->buses[$id]) || $hasValidBusBinding($id)) {
                continue;
            }
            $chosen = self::pickFirstUnused($renderVirtualCables, $usedCableIds);
            $assignBus($id, $chosen);
            if ($chosen !== null) {
                $usedCableIds[$chosen] = true;
            }
        }

        // N1: clear unresolvable placeholder.
        if (isset($this->buses['N1']) && !$hasValidBusBinding('N1')) {
            $assignBus('N1', null);
        }

        return [
            'updated_strips' => $updatedStrips,
            'updated_buses' => $updatedBuses,
        ];
    }

    private static function isFeedbackLoopRoute(?string $stripSourceId, AudioBusState $bus): bool
    {
        if ($stripSourceId === null || $stripSourceId === '' || $bus->outputDeviceId === null || $bus->outputDeviceId === '') {
            return false;
        }
        if (!str_starts_with($bus->outputDeviceId, 'wasapi:render:')) {
            return false;
        }
        if ($bus->role === AudioChannelRole::HardwareBus && str_starts_with($stripSourceId, 'wasapi:app:')) {
            return true;
        }
        if (str_starts_with($stripSourceId, 'wasapi:loopback:')) {
            return substr($stripSourceId, strlen('wasapi:loopback:')) === substr($bus->outputDeviceId, strlen('wasapi:render:'));
        }

        return false;
    }

    private static function isVirtualForHardware(AudioDeviceDescriptor $device): bool
    {
        if (($device->metadata['is_virtual'] ?? false) === true) {
            return true;
        }
        $dir = strtolower($device->direction);
        $kind = strtolower($device->kind);

        return in_array($dir, ['loopback', 'virtual', 'network'], true)
            || in_array($kind, ['loopback', 'app_loopback', 'virtual_input', 'virtual_output', 'soundboard', 'network_stream'], true);
    }

    /**
     * @param list<AudioDeviceDescriptor> $candidates
     * @param array<string, bool> $excludedIds
     */
    private static function pickDefaultOnly(array $candidates, array $excludedIds): ?string
    {
        foreach ($candidates as $device) {
            if ($device->isDefault && !isset($excludedIds[$device->deviceId])) {
                return $device->deviceId;
            }
        }

        return null;
    }

    /**
     * @param list<AudioDeviceDescriptor> $candidates
     * @param array<string, bool> $excludedIds
     */
    private static function pickFirstUnused(array $candidates, array $excludedIds): ?string
    {
        foreach ($candidates as $device) {
            if (!isset($excludedIds[$device->deviceId])) {
                return $device->deviceId;
            }
        }

        return null;
    }

    /**
     * @param list<AudioDeviceDescriptor> $candidates
     * @param array<string, bool> $excludedIds
     */
    private static function pickDefaultOrFirst(array $candidates, array $excludedIds): ?string
    {
        return self::pickDefaultOnly($candidates, $excludedIds)
            ?? self::pickFirstUnused($candidates, $excludedIds);
    }
}
