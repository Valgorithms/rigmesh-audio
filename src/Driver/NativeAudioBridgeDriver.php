<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Driver;

use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Protocol\Dto\AudioDeviceDescriptor;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

/**
 * Cross-OS proc_open(..., ['bypass_shell' => true]) wrapper for the native C++17
 * rigmesh_audio_engine binary. Uses synchronous line-oriented pipes with no POSIX-only signals.
 *
 * Line protocol:
 *   PING
 *   DEVICES
 *   READ_PCM <deviceId> <frames> <rate> <ch>
 *   WRITE_PCM <deviceId> <rate> <ch> <base64>
 *   CREATE_VIRTUAL <direction> <ch> <name>
 *   METERS <deviceId>
 *   QUIT
 */
final class NativeAudioBridgeDriver implements AudioDriverInterface
{
    /** @var resource|null */
    private $proc = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private bool $usingFallback = false;

    /**
     * @param list<string> $extraArgs
     */
    public function __construct(
        private readonly string $binaryPath,
        private readonly array $extraArgs = [],
        private readonly ?AudioDriverInterface $fallback = null,
    ) {
    }

    public function __destruct()
    {
        $this->close();
    }

    public function driverName(): string
    {
        if ($this->usingFallback && $this->fallback !== null) {
            return $this->fallback->driverName();
        }

        return 'native-audio-engine';
    }

    public function provenance(): Provenance
    {
        if ($this->usingFallback && $this->fallback !== null) {
            return $this->fallback->provenance();
        }

        return Provenance::Measured;
    }

    public function isUsingFallback(): bool
    {
        return $this->usingFallback;
    }

    public function ping(): bool
    {
        $reply = $this->sendCommand('PING', allowFallback: false);

        return $reply !== null && str_starts_with($reply, 'OK');
    }

    /**
     * @return list<AudioDeviceDescriptor>
     */
    public function listDevices(): array
    {
        if ($this->useFallbackIfUnavailable()) {
            return $this->fallback->listDevices();
        }

        $line = $this->sendCommand('DEVICES');
        if ($line === null) {
            return $this->fallback?->listDevices() ?? [];
        }
        $json = self::stripOkPrefix($line);
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Native audio engine returned malformed DEVICES response.');
        }

        $rows = isset($decoded['devices']) && is_array($decoded['devices']) ? $decoded['devices'] : $decoded;
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = AudioDeviceDescriptor::fromArray($row);
            }
        }

        return $out;
    }

    public function readPcm(string $deviceId, int $frameCount, int $sampleRateHz = 48_000, int $channels = 2): string
    {
        self::assertSafeToken($deviceId, 'deviceId');
        $frames = max(0, min(65_536, $frameCount));
        $rate = max(8_000, min(384_000, $sampleRateHz));
        $ch = max(1, min(16, $channels));

        if ($this->useFallbackIfUnavailable()) {
            return $this->fallback->readPcm($deviceId, $frames, $rate, $ch);
        }

        $line = $this->sendCommand("READ_PCM {$deviceId} {$frames} {$rate} {$ch}");
        if ($line === null) {
            if ($this->fallback !== null) {
                return $this->fallback->readPcm($deviceId, $frames, $rate, $ch);
            }
            throw new RuntimeException('Native audio engine READ_PCM failed.');
        }

        $payload = trim(self::stripOkPrefix($line));
        if ($payload === '') {
            return str_repeat("\x00", $frames * $ch * 2);
        }
        $bytes = base64_decode($payload, true);
        if ($bytes === false) {
            throw new RuntimeException('Native audio engine returned invalid base64 PCM.');
        }

        return $bytes;
    }

    public function writePcm(string $deviceId, string $pcm16Bytes, int $sampleRateHz = 48_000, int $channels = 2): bool
    {
        self::assertSafeToken($deviceId, 'deviceId');
        $rate = max(8_000, min(384_000, $sampleRateHz));
        $ch = max(1, min(16, $channels));

        if ($this->useFallbackIfUnavailable()) {
            return $this->fallback->writePcm($deviceId, $pcm16Bytes, $rate, $ch);
        }

        $b64 = base64_encode($pcm16Bytes);
        $line = $this->sendCommand("WRITE_PCM {$deviceId} {$rate} {$ch} {$b64}");
        if ($line === null) {
            return $this->fallback?->writePcm($deviceId, $pcm16Bytes, $rate, $ch) ?? false;
        }

        return str_starts_with($line, 'OK');
    }

    public function createVirtualDevice(string $name, string $direction = 'duplex', int $channels = 2): AudioDeviceDescriptor
    {
        self::assertSafeToken($direction, 'direction');
        $cleanName = self::sanitizeSingleLine($name);
        if ($cleanName === '') {
            throw new InvalidArgumentException('Virtual device name must not be empty.');
        }
        $ch = max(1, min(16, $channels));

        if ($this->useFallbackIfUnavailable()) {
            return $this->fallback->createVirtualDevice($cleanName, $direction, $ch);
        }

        $line = $this->sendCommand("CREATE_VIRTUAL {$direction} {$ch} {$cleanName}");
        if ($line === null) {
            if ($this->fallback !== null) {
                return $this->fallback->createVirtualDevice($cleanName, $direction, $ch);
            }
            throw new RuntimeException('Native audio engine CREATE_VIRTUAL failed.');
        }
        $decoded = json_decode(self::stripOkPrefix($line), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Native audio engine returned malformed CREATE_VIRTUAL response.');
        }

        return AudioDeviceDescriptor::fromArray($decoded);
    }

    /**
     * @return array<string, mixed>
     */
    public function meters(string $deviceId): array
    {
        self::assertSafeToken($deviceId, 'deviceId');
        if ($this->useFallbackIfUnavailable()) {
            return ['device_id' => $deviceId, 'peak_db' => -96.0, 'rms_db' => -96.0, 'provenance' => $this->fallback->provenance()->value];
        }

        $line = $this->sendCommand("METERS {$deviceId}");
        if ($line === null) {
            return ['device_id' => $deviceId, 'peak_db' => -96.0, 'rms_db' => -96.0, 'provenance' => Provenance::Untested->value];
        }
        $decoded = json_decode(self::stripOkPrefix($line), true);

        return is_array($decoded) ? $decoded : ['device_id' => $deviceId, 'raw' => self::stripOkPrefix($line)];
    }

    public function close(): void
    {
        if (is_resource($this->proc)) {
            if (isset($this->pipes[0]) && is_resource($this->pipes[0])) {
                @fwrite($this->pipes[0], "QUIT\n");
                @fflush($this->pipes[0]);
                @fclose($this->pipes[0]);
            }
            foreach ([1, 2] as $idx) {
                if (isset($this->pipes[$idx]) && is_resource($this->pipes[$idx])) {
                    @fclose($this->pipes[$idx]);
                }
            }
            @proc_close($this->proc);
        }
        $this->proc = null;
        $this->pipes = [];
    }

    private function useFallbackIfUnavailable(): bool
    {
        if ($this->usingFallback) {
            return $this->fallback !== null;
        }
        if (is_resource($this->proc)) {
            return false;
        }
        if ($this->binaryPath === '' || !is_file($this->binaryPath)) {
            if ($this->fallback !== null) {
                $this->usingFallback = true;

                return true;
            }
            throw new RuntimeException('Native audio engine binary not found.');
        }

        return false;
    }

    private function ensureStarted(): bool
    {
        if (is_resource($this->proc)) {
            $status = @proc_get_status($this->proc);
            if (is_array($status) && ($status['running'] ?? false) === true) {
                return true;
            }
            $this->close();
        }

        if ($this->binaryPath === '' || !is_file($this->binaryPath)) {
            if ($this->fallback !== null) {
                $this->usingFallback = true;

                return false;
            }
            throw new RuntimeException('Native audio engine binary not found.');
        }

        $cmd = [$this->binaryPath, ...$this->extraArgs];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $proc = @proc_open($cmd, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            if ($this->fallback !== null) {
                $this->usingFallback = true;

                return false;
            }
            throw new RuntimeException('Failed to launch native audio engine process.');
        }

        $this->proc = $proc;
        $this->pipes = $pipes;

        return true;
    }

    private function sendCommand(string $command, bool $allowFallback = true): ?string
    {
        if (!$this->ensureStarted()) {
            return null;
        }
        $clean = str_replace(["\r", "\n", "\0"], '', $command);
        $written = @fwrite($this->pipes[0], $clean . "\n");
        if ($written === false) {
            $this->close();
            if ($allowFallback && $this->fallback !== null) {
                $this->usingFallback = true;

                return null;
            }
            throw new RuntimeException('Failed to write command to native audio engine.');
        }
        @fflush($this->pipes[0]);

        $line = @fgets($this->pipes[1]);
        if ($line === false) {
            $this->close();
            if ($allowFallback && $this->fallback !== null) {
                $this->usingFallback = true;

                return null;
            }
            throw new RuntimeException('Native audio engine closed stdout unexpectedly.');
        }

        $trimmed = trim($line);
        if (str_starts_with($trimmed, 'ERR')) {
            throw new RuntimeException('Native audio engine error: ' . trim(substr($trimmed, 3)));
        }

        return $trimmed;
    }

    private static function stripOkPrefix(string $line): string
    {
        if (str_starts_with($line, 'OK ')) {
            return substr($line, 3);
        }
        if ($line === 'OK') {
            return '';
        }

        return $line;
    }

    private static function assertSafeToken(string $token, string $label): void
    {
        if ($token === '' || preg_match('/[\s\r\n\0]/', $token) === 1) {
            throw new InvalidArgumentException("Invalid {$label}: must be a non-empty token without whitespace or control characters.");
        }
    }

    private static function sanitizeSingleLine(string $text): string
    {
        return trim((string) preg_replace('/[\r\n\0]+/', ' ', $text));
    }
}
