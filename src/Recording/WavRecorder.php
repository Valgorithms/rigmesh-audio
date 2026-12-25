<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Recording;

use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Audio\Dsp\PcmMath;
use Valgorithms\Rigmesh\Audio\Model\AudioSampleFormat;

/**
 * Multi-track RIFF/WAVE recorder supporting 16-bit PCM and 32-bit IEEE float.
 * Enforces a strict root-directory jail and refuses symlinks on every path component.
 */
final class WavRecorder
{
    private const string NAME_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,47}$/i';
    private const string TRACK_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,31}$/i';
    private const int MAX_WAV_DATA_BYTES = 0xFFFF_FFD0; // Leaves room for 44-byte RIFF header in uint32

    private readonly string $realRoot;
    private bool $active = false;
    private ?string $sessionName = null;
    private int $sampleRateHz = 48_000;
    private int $channels = 2;
    private AudioSampleFormat $format = AudioSampleFormat::S16le;

    /** @var array<string, array{handle: resource, relative_path: string, bytes: int, frames: int}> */
    private array $tracks = [];

    /** @var array<string, mixed> */
    private array $lastSummary = [];

    public function __construct(string $rootDir)
    {
        if ($rootDir === '') {
            throw new InvalidArgumentException('Recording root directory must not be empty.');
        }
        if (is_link($rootDir)) {
            throw new RuntimeException('Refusing symlink as recording root directory.');
        }
        if (!is_dir($rootDir) && !@mkdir($rootDir, 0750, true) && !is_dir($rootDir)) {
            throw new RuntimeException('Failed to create recording root directory.');
        }
        $real = realpath($rootDir);
        if ($real === false || !is_dir($real)) {
            throw new RuntimeException('Failed to resolve canonical recording root directory.');
        }
        $this->realRoot = $real;
    }

    public function __destruct()
    {
        if ($this->active) {
            try {
                $this->stop();
            } catch (\Throwable) {
                // Best-effort cleanup on shutdown.
            }
        }
    }

    /**
     * @param list<string> $trackIds
     * @return array<string, mixed>
     */
    public function start(
        string $sessionName,
        array $trackIds = ['B3'],
        int $sampleRateHz = 48_000,
        int $channels = 2,
        AudioSampleFormat $format = AudioSampleFormat::S16le,
    ): array {
        if ($this->active) {
            throw new RuntimeException('A recording session is already active.');
        }
        if (preg_match(self::NAME_PATTERN, $sessionName) !== 1) {
            throw new InvalidArgumentException('Invalid recording session name.');
        }
        if ($trackIds === []) {
            throw new InvalidArgumentException('At least one track id is required.');
        }
        if ($format !== AudioSampleFormat::S16le && $format !== AudioSampleFormat::F32le) {
            throw new InvalidArgumentException("WavRecorder supports only s16le and f32le, got '{$format->value}'.");
        }
        $sr = max(8_000, min(384_000, $sampleRateHz));
        $ch = max(1, min(16, $channels));

        $sessionDir = $this->realRoot . DIRECTORY_SEPARATOR . $sessionName;
        if (is_link($sessionDir)) {
            throw new RuntimeException('Refusing symlink recording session directory.');
        }
        if (!is_dir($sessionDir) && !@mkdir($sessionDir, 0750, false) && !is_dir($sessionDir)) {
            throw new RuntimeException('Failed to create recording session directory.');
        }
        $realSession = $this->assertInsideJail($sessionDir);

        $opened = [];
        try {
            foreach (array_values(array_unique($trackIds)) as $trackId) {
                if (preg_match(self::TRACK_PATTERN, $trackId) !== 1) {
                    throw new InvalidArgumentException("Invalid track id '{$trackId}'.");
                }
                $wavPath = $realSession . DIRECTORY_SEPARATOR . $trackId . '.wav';
                if (is_link($wavPath)) {
                    throw new RuntimeException("Refusing symlink WAV target for track '{$trackId}'.");
                }
                $fh = @fopen($wavPath, 'wb');
                if ($fh === false) {
                    throw new RuntimeException("Failed to open WAV output for track '{$trackId}'.");
                }
                // Re-verify canonical target after creation.
                try {
                    $this->assertInsideJail($wavPath);
                } catch (\Throwable $e) {
                    fclose($fh);
                    @unlink($wavPath);
                    throw $e;
                }
                $header = self::buildWavHeader(0, $sr, $ch, $format);
                if (fwrite($fh, $header) !== strlen($header)) {
                    fclose($fh);
                    throw new RuntimeException("Failed to write WAV header for track '{$trackId}'.");
                }
                $opened[$trackId] = [
                    'handle' => $fh,
                    'relative_path' => $sessionName . '/' . $trackId . '.wav',
                    'bytes' => 0,
                    'frames' => 0,
                ];
            }
        } catch (\Throwable $e) {
            foreach ($opened as $entry) {
                fclose($entry['handle']);
            }
            throw $e;
        }

        $this->tracks = $opened;
        $this->sessionName = $sessionName;
        $this->sampleRateHz = $sr;
        $this->channels = $ch;
        $this->format = $format;
        $this->active = true;

        return $this->status();
    }

    public function writeTrack(string $trackId, string $pcmBytes): int
    {
        if (!$this->active) {
            throw new RuntimeException('No active recording session.');
        }
        if (!isset($this->tracks[$trackId])) {
            throw new InvalidArgumentException("Track '{$trackId}' is not part of the active recording session.");
        }
        $bytesPerSample = $this->format === AudioSampleFormat::F32le ? 4 : 2;
        $frameBytes = $bytesPerSample * $this->channels;
        $len = intdiv(strlen($pcmBytes), $frameBytes) * $frameBytes;
        if ($len === 0) {
            return 0;
        }
        if ($this->tracks[$trackId]['bytes'] + $len > self::MAX_WAV_DATA_BYTES) {
            throw new RuntimeException("Track '{$trackId}' exceeded maximum 32-bit RIFF/WAVE size.");
        }

        $payload = substr($pcmBytes, 0, $len);
        $written = fwrite($this->tracks[$trackId]['handle'], $payload);
        if ($written !== $len) {
            throw new RuntimeException("Short write on track '{$trackId}'.");
        }
        $frames = intdiv($len, $frameBytes);
        $this->tracks[$trackId]['bytes'] += $len;
        $this->tracks[$trackId]['frames'] += $frames;

        return $frames;
    }

    /**
     * @param list<float> $samples interleaved float samples matching session channel count
     */
    public function writeFloats(string $trackId, array $samples): int
    {
        $bytes = $this->format === AudioSampleFormat::F32le
            ? PcmMath::floatsToF32le($samples)
            : PcmMath::floatsToS16le($samples);

        return $this->writeTrack($trackId, $bytes);
    }

    /**
     * @return array<string, mixed>
     */
    public function stop(): array
    {
        if (!$this->active) {
            return $this->status();
        }

        $files = [];
        $totalBytes = 0;
        $totalFrames = 0;

        foreach ($this->tracks as $trackId => $entry) {
            $fh = $entry['handle'];
            $dataBytes = $entry['bytes'];
            if (fseek($fh, 0, SEEK_SET) === 0) {
                $header = self::buildWavHeader($dataBytes, $this->sampleRateHz, $this->channels, $this->format);
                fwrite($fh, $header);
            }
            fflush($fh);
            fclose($fh);

            $files[$trackId] = [
                'path' => $entry['relative_path'],
                'data_bytes' => $dataBytes,
                'file_bytes' => 44 + $dataBytes,
                'frames' => $entry['frames'],
                'duration_seconds' => round($entry['frames'] / max(1, $this->sampleRateHz), 4),
            ];
            $totalBytes += $dataBytes;
            $totalFrames += $entry['frames'];
        }

        $summary = [
            'active' => false,
            'session_name' => $this->sessionName,
            'sample_rate_hz' => $this->sampleRateHz,
            'channels' => $this->channels,
            'format' => $this->format->value,
            'root_jailed' => true,
            'total_data_bytes' => $totalBytes,
            'total_frames' => $totalFrames,
            'tracks' => $files,
        ];

        $this->tracks = [];
        $this->active = false;
        $this->lastSummary = $summary;

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        if (!$this->active) {
            return $this->lastSummary !== [] ? $this->lastSummary : [
                'active' => false,
                'session_name' => null,
                'sample_rate_hz' => $this->sampleRateHz,
                'channels' => $this->channels,
                'format' => $this->format->value,
                'root_jailed' => true,
                'total_data_bytes' => 0,
                'total_frames' => 0,
                'tracks' => [],
            ];
        }

        $tracks = [];
        $totalBytes = 0;
        $totalFrames = 0;
        foreach ($this->tracks as $trackId => $entry) {
            $tracks[$trackId] = [
                'path' => $entry['relative_path'],
                'data_bytes' => $entry['bytes'],
                'frames' => $entry['frames'],
                'duration_seconds' => round($entry['frames'] / max(1, $this->sampleRateHz), 4),
            ];
            $totalBytes += $entry['bytes'];
            $totalFrames += $entry['frames'];
        }

        return [
            'active' => true,
            'session_name' => $this->sessionName,
            'sample_rate_hz' => $this->sampleRateHz,
            'channels' => $this->channels,
            'format' => $this->format->value,
            'root_jailed' => true,
            'total_data_bytes' => $totalBytes,
            'total_frames' => $totalFrames,
            'tracks' => $tracks,
        ];
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function resolveTrackPathForRead(string $relativePath): string
    {
        $normalized = str_replace('\\', '/', trim($relativePath));
        $parts = explode('/', $normalized);
        if (count($parts) !== 2) {
            throw new InvalidArgumentException('Invalid relative WAV path.');
        }
        $session = $parts[0];
        $file = $parts[1];
        if (preg_match(self::NAME_PATTERN, $session) !== 1 || !str_ends_with($file, '.wav')) {
            throw new InvalidArgumentException('Invalid relative WAV path.');
        }
        $track = substr($file, 0, -4);
        if (preg_match(self::TRACK_PATTERN, $track) !== 1) {
            throw new InvalidArgumentException('Invalid relative WAV path.');
        }
        $full = $this->realRoot . DIRECTORY_SEPARATOR . $session . DIRECTORY_SEPARATOR . $file;
        if (is_link($this->realRoot . DIRECTORY_SEPARATOR . $session) || is_link($full)) {
            throw new RuntimeException('Refusing symlink WAV path.');
        }

        return $this->assertInsideJail($full);
    }

    public static function buildWavHeader(
        int $dataBytes,
        int $sampleRateHz,
        int $channels,
        AudioSampleFormat $format,
    ): string {
        $isFloat = $format === AudioSampleFormat::F32le;
        $audioFormat = $isFloat ? 3 : 1; // 3 = IEEE_FLOAT, 1 = PCM
        $bitsPerSample = $isFloat ? 32 : 16;
        $bytesPerSample = intdiv($bitsPerSample, 8);
        $blockAlign = $channels * $bytesPerSample;
        $byteRate = $sampleRateHz * $blockAlign;
        $riffSize = 36 + $dataBytes;

        return 'RIFF'
            . pack('V', $riffSize)
            . 'WAVE'
            . 'fmt '
            . pack('VvvVVvv', 16, $audioFormat, $channels, $sampleRateHz, $byteRate, $blockAlign, $bitsPerSample)
            . 'data'
            . pack('V', $dataBytes);
    }

    private function assertInsideJail(string $path): string
    {
        if (is_link($path)) {
            throw new RuntimeException('Refusing symlink inside recording root.');
        }
        $real = realpath($path);
        if ($real === false) {
            throw new RuntimeException('Target path does not exist inside recording root.');
        }
        $rootPrefix = rtrim($this->realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $cmpReal = DIRECTORY_SEPARATOR === '\\' ? strtolower($real) : $real;
        $cmpRoot = DIRECTORY_SEPARATOR === '\\' ? strtolower($rootPrefix) : $rootPrefix;
        if (!str_starts_with($cmpReal, $cmpRoot)) {
            throw new RuntimeException('Path escapes recording root jail.');
        }

        return $real;
    }
}
