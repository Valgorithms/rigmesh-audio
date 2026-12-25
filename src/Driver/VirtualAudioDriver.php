<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Driver;

use InvalidArgumentException;
use Valgorithms\Rigmesh\Audio\Dsp\PcmMath;
use Valgorithms\Rigmesh\Protocol\Dto\AudioDeviceDescriptor;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

/**
 * In-memory virtual audio driver exposing simulated speakers, microphones,
 * headsets, loopbacks, virtual cables, soundboard, network streams, and misc devices
 * with ring buffers and an optional sine test-tone generator.
 */
final class VirtualAudioDriver implements AudioDriverInterface
{
    private const int MAX_RING_BYTES = 1_048_576; // 1 MiB per device

    /** @var array<string, AudioDeviceDescriptor> */
    private array $devices = [];

    /** @var array<string, string> deviceId => queued capture/render S16LE bytes */
    private array $ringBuffers = [];

    /** @var array<string, array{freq_hz: float, amplitude: float, phase: float}> */
    private array $toneGenerators = [];

    private int $nextVirtualSeq = 1;

    public function __construct(
        private readonly string $peerId = 'local',
        private readonly OsEnvironment $osEnv = OsEnvironment::Unknown,
    ) {
        $this->seedDefaultDevices();
    }

    public function driverName(): string
    {
        return 'virtual-audio';
    }

    public function provenance(): Provenance
    {
        return Provenance::Simulated;
    }

    /**
     * @return list<AudioDeviceDescriptor>
     */
    public function listDevices(): array
    {
        return array_values($this->devices);
    }

    public function findDevice(string $deviceId): ?AudioDeviceDescriptor
    {
        return $this->devices[$deviceId] ?? null;
    }

    public function setToneGenerator(string $deviceId, float $freqHz = 440.0, float $amplitude = 0.25): void
    {
        $this->toneGenerators[$deviceId] = [
            'freq_hz' => max(20.0, min(20_000.0, $freqHz)),
            'amplitude' => max(0.0, min(1.0, $amplitude)),
            'phase' => $this->toneGenerators[$deviceId]['phase'] ?? 0.0,
        ];
    }

    public function clearToneGenerator(string $deviceId): void
    {
        unset($this->toneGenerators[$deviceId]);
    }

    public function injectCapturePcm(string $deviceId, string $pcm16Bytes): void
    {
        $buf = ($this->ringBuffers[$deviceId] ?? '') . $pcm16Bytes;
        if (strlen($buf) > self::MAX_RING_BYTES) {
            $buf = substr($buf, strlen($buf) - self::MAX_RING_BYTES);
        }
        $this->ringBuffers[$deviceId] = $buf;
    }

    public function drainRenderedPcm(string $deviceId): string
    {
        $data = $this->ringBuffers[$deviceId] ?? '';
        $this->ringBuffers[$deviceId] = '';

        return $data;
    }

    public function readPcm(string $deviceId, int $frameCount, int $sampleRateHz = 48_000, int $channels = 2): string
    {
        if (!isset($this->devices[$deviceId])) {
            throw new InvalidArgumentException("Unknown audio device '{$deviceId}'.");
        }
        $frames = max(0, $frameCount);
        $ch = max(1, min(16, $channels));
        $neededBytes = $frames * $ch * 2;
        if ($neededBytes === 0) {
            return '';
        }

        $buf = $this->ringBuffers[$deviceId] ?? '';
        if (strlen($buf) >= $neededBytes) {
            $chunk = substr($buf, 0, $neededBytes);
            $this->ringBuffers[$deviceId] = substr($buf, $neededBytes);

            return $chunk;
        }

        $out = $buf;
        $this->ringBuffers[$deviceId] = '';
        $remainingFrames = intdiv($neededBytes - strlen($out), $ch * 2);

        if (isset($this->toneGenerators[$deviceId])) {
            $gen = &$this->toneGenerators[$deviceId];
            $sr = max(8_000, $sampleRateHz);
            $phaseInc = 2.0 * M_PI * $gen['freq_hz'] / $sr;
            $samples = [];
            for ($i = 0; $i < $remainingFrames; $i++) {
                $val = $gen['amplitude'] * sin($gen['phase']);
                $gen['phase'] += $phaseInc;
                if ($gen['phase'] >= 2.0 * M_PI) {
                    $gen['phase'] -= 2.0 * M_PI;
                }
                for ($c = 0; $c < $ch; $c++) {
                    $samples[] = $val;
                }
            }
            $out .= PcmMath::floatsToS16le($samples);
        } else {
            $out .= str_repeat("\x00", $remainingFrames * $ch * 2);
        }

        return $out;
    }

    public function writePcm(string $deviceId, string $pcm16Bytes, int $sampleRateHz = 48_000, int $channels = 2): bool
    {
        if (!isset($this->devices[$deviceId])) {
            return false;
        }
        $buf = ($this->ringBuffers[$deviceId] ?? '') . $pcm16Bytes;
        if (strlen($buf) > self::MAX_RING_BYTES) {
            $buf = substr($buf, strlen($buf) - self::MAX_RING_BYTES);
        }
        $this->ringBuffers[$deviceId] = $buf;

        return true;
    }

    public function createVirtualDevice(string $name, string $direction = 'duplex', int $channels = 2): AudioDeviceDescriptor
    {
        $cleanName = trim($name);
        if ($cleanName === '') {
            throw new InvalidArgumentException('Virtual device name must not be empty.');
        }
        $normDir = in_array(strtolower($direction), AudioDeviceDescriptor::ALLOWED_DIRECTIONS, true)
            ? strtolower($direction)
            : 'duplex';
        $kind = $normDir === 'capture' ? 'virtual_input' : ($normDir === 'render' ? 'virtual_output' : 'virtual_output');
        $id = 'virt-custom-' . $this->nextVirtualSeq++;

        $desc = new AudioDeviceDescriptor(
            deviceId: $id,
            name: $cleanName,
            direction: $normDir,
            kind: $kind,
            backend: 'virtual-audio',
            sampleRateHz: 48_000,
            channels: max(1, min(16, $channels)),
            bitDepth: 16,
            isDefault: false,
            isExclusiveCapable: false,
            peerId: $this->peerId,
            provenance: Provenance::Simulated,
            osEnv: $this->osEnv,
            metadata: ['virtual' => true],
        );
        $this->devices[$id] = $desc;
        $this->ringBuffers[$id] = '';

        return $desc;
    }

    public function close(): void
    {
        $this->ringBuffers = [];
        $this->toneGenerators = [];
    }

    private function seedDefaultDevices(): void
    {
        $defs = [
            ['speakers-1', 'Virtual Speakers', 'render', 'speaker', true],
            ['headphones-1', 'Virtual Headphones / Monitor', 'render', 'headset', false],
            ['mic-1', 'Virtual Microphone 1', 'capture', 'microphone', true],
            ['headset-mic-1', 'Virtual Headset Mic', 'capture', 'headset', false],
            ['line-in-1', 'Virtual Line-In', 'capture', 'line_in', false],
            ['misc-out-1', 'Virtual Secondary / Misc Output', 'render', 'misc', false],
            ['virt-system', 'Virtual System Loopback (VAIO)', 'loopback', 'loopback', false],
            ['virt-game', 'Virtual Game Loopback (AUX)', 'virtual', 'app_loopback', false],
            ['virt-chat', 'Virtual Chat Loopback', 'virtual', 'app_loopback', false],
            ['virt-music', 'Virtual Music Loopback', 'virtual', 'app_loopback', false],
            ['virt-stream-out', 'Virtual Stream Bus Output', 'duplex', 'virtual_output', false],
            ['virt-chat-mic', 'Virtual Chat Mic Cable', 'duplex', 'virtual_input', false],
            ['virt-record-out', 'Virtual Recording Bus Output', 'render', 'virtual_output', false],
            ['sfx-generator', 'Virtual Soundboard / Generator', 'capture', 'soundboard', false],
            ['net-peer-1', 'Mesh Peer 1 Audio Stream', 'network', 'network_stream', false],
            ['net-peer-2', 'Mesh Peer 2 Audio Stream', 'network', 'network_stream', false],
            ['net-bus-out', 'Mesh Network Bus Output', 'network', 'network_stream', false],
        ];

        foreach ($defs as [$id, $name, $dir, $kind, $isDefault]) {
            $this->devices[$id] = new AudioDeviceDescriptor(
                deviceId: $id,
                name: $name,
                direction: $dir,
                kind: $kind,
                backend: 'virtual-audio',
                sampleRateHz: 48_000,
                channels: 2,
                bitDepth: 16,
                isDefault: $isDefault,
                isExclusiveCapable: false,
                peerId: $this->peerId,
                provenance: Provenance::Simulated,
                osEnv: $this->osEnv,
                metadata: ['virtual' => true],
            );
            $this->ringBuffers[$id] = '';
        }
    }
}
