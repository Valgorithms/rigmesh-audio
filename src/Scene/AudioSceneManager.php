<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Scene;

use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Audio\Dsp\AudioMixerEngine;

/**
 * Manages built-in audio mixer scenes and atomic JSON user scenes
 * inside a symlink-safe jailed directory.
 */
final class AudioSceneManager
{
    public const string SCENE_NAME_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,47}$/i';

    /** @var list<string> */
    public const array BUILTIN_SCENES = [
        'streaming',
        'gaming',
        'podcast',
        'discord-call',
        'privacy-mute',
    ];

    private readonly string $realDir;

    public function __construct(string $scenesDir)
    {
        if ($scenesDir === '') {
            throw new InvalidArgumentException('Scenes directory must not be empty.');
        }
        if (is_link($scenesDir)) {
            throw new RuntimeException('Refusing symlink as scenes directory.');
        }
        if (!is_dir($scenesDir) && !@mkdir($scenesDir, 0750, true) && !is_dir($scenesDir)) {
            throw new RuntimeException('Failed to create scenes directory.');
        }
        $real = realpath($scenesDir);
        if ($real === false || !is_dir($real)) {
            throw new RuntimeException('Failed to resolve canonical scenes directory.');
        }
        $this->realDir = $real;
    }

    /**
     * @return list<array{name: string, builtin: bool}>
     */
    public function listScenes(): array
    {
        $out = [];
        $seen = [];
        foreach (self::BUILTIN_SCENES as $name) {
            $out[] = ['name' => $name, 'builtin' => true];
            $seen[$name] = true;
        }

        $entries = @scandir($this->realDir);
        if (is_array($entries)) {
            sort($entries);
            foreach ($entries as $entry) {
                if (!str_ends_with($entry, '.json')) {
                    continue;
                }
                $full = $this->realDir . DIRECTORY_SEPARATOR . $entry;
                if (is_link($full) || !is_file($full)) {
                    continue;
                }
                $name = substr($entry, 0, -5);
                if (preg_match(self::SCENE_NAME_PATTERN, $name) !== 1 || isset($seen[$name])) {
                    continue;
                }
                $out[] = ['name' => $name, 'builtin' => false];
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function saveScene(string $name, AudioMixerEngine $mixer): array
    {
        $validated = self::validateSceneName($name);
        if (in_array($validated, self::BUILTIN_SCENES, true)) {
            throw new InvalidArgumentException("Cannot overwrite built-in scene '{$validated}'.");
        }

        $target = $this->realDir . DIRECTORY_SEPARATOR . $validated . '.json';
        if (is_link($target)) {
            throw new RuntimeException("Refusing symlink scene target '{$validated}'.");
        }

        $snapshot = $mixer->exportSnapshot();
        $snapshot['scene_name'] = $validated;
        $snapshot['schema'] = 'rigmesh.audio.scene.v1';
        $encoded = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

        $tmp = $this->realDir . DIRECTORY_SEPARATOR . '.' . $validated . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($tmp, $encoded, LOCK_EX) === false) {
            @unlink($tmp);
            throw new RuntimeException("Failed to write temporary scene file for '{$validated}'.");
        }
        if (!@rename($tmp, $target)) {
            @unlink($tmp);
            throw new RuntimeException("Failed to atomically persist scene '{$validated}'.");
        }
        $this->assertInsideJail($target);

        return [
            'name' => $validated,
            'builtin' => false,
            'bytes' => strlen($encoded),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function loadScene(string $name): array
    {
        $validated = self::validateSceneName($name);
        if (in_array($validated, self::BUILTIN_SCENES, true)) {
            return $this->buildBuiltinPreset($validated);
        }

        $target = $this->realDir . DIRECTORY_SEPARATOR . $validated . '.json';
        if (is_link($target)) {
            throw new RuntimeException("Refusing symlink scene file '{$validated}'.");
        }
        if (!is_file($target)) {
            throw new RuntimeException("Scene '{$validated}' not found.");
        }
        $realTarget = $this->assertInsideJail($target);
        $raw = file_get_contents($realTarget);
        if ($raw === false) {
            throw new RuntimeException("Failed to read scene '{$validated}'.");
        }

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException("Scene '{$validated}' is malformed.");
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    public function applyScene(string $name, AudioMixerEngine $mixer): array
    {
        $validated = self::validateSceneName($name);
        if (in_array($validated, self::BUILTIN_SCENES, true)) {
            $this->applyBuiltin($validated, $mixer);
            $mixer->setActiveScene($validated);

            return [
                'scene' => $validated,
                'builtin' => true,
                'master_muted' => $mixer->isMasterMuted(),
            ];
        }

        $snapshot = $this->loadScene($validated);
        $mixer->importSnapshot($snapshot);
        $mixer->setActiveScene($validated);

        return [
            'scene' => $validated,
            'builtin' => false,
            'master_muted' => $mixer->isMasterMuted(),
        ];
    }

    public function deleteScene(string $name): bool
    {
        $validated = self::validateSceneName($name);
        if (in_array($validated, self::BUILTIN_SCENES, true)) {
            throw new InvalidArgumentException("Cannot delete built-in scene '{$validated}'.");
        }
        $target = $this->realDir . DIRECTORY_SEPARATOR . $validated . '.json';
        if (is_link($target)) {
            throw new RuntimeException("Refusing symlink scene file '{$validated}'.");
        }
        if (!is_file($target)) {
            return false;
        }
        $realTarget = $this->assertInsideJail($target);

        return @unlink($realTarget);
    }

    public static function validateSceneName(string $name): string
    {
        $trimmed = trim($name);
        if (preg_match(self::SCENE_NAME_PATTERN, $trimmed) !== 1) {
            throw new InvalidArgumentException('Invalid scene name: use 1..48 alphanumeric, dot, underscore, or hyphen characters.');
        }

        return $trimmed;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBuiltinPreset(string $name): array
    {
        $tmpMixer = AudioMixerEngine::createDefaultStudio();
        $this->applyBuiltin($name, $tmpMixer);
        $tmpMixer->setActiveScene($name);
        $snapshot = $tmpMixer->exportSnapshot();
        $snapshot['scene_name'] = $name;
        $snapshot['schema'] = 'rigmesh.audio.scene.v1';
        $snapshot['builtin'] = true;

        return $snapshot;
    }

    private function applyBuiltin(string $name, AudioMixerEngine $mixer): void
    {
        $setStripIfExists = static function (AudioMixerEngine $m, string $id, array $updates): void {
            if ($m->getStrip($id) !== null) {
                $m->updateStrip($id, $updates);
            }
        };
        $setBusIfExists = static function (AudioMixerEngine $m, string $id, array $updates): void {
            if ($m->getBus($id) !== null) {
                $m->updateBus($id, $updates);
            }
        };

        $mixer->setMasterMuted(false);
        foreach ($mixer->strips() as $id => $_) {
            $mixer->updateStrip($id, ['muted' => false, 'solo' => false]);
        }
        foreach ($mixer->buses() as $id => $_) {
            $mixer->updateBus($id, ['muted' => false, 'solo' => false]);
        }
        if ($mixer->getBus('B2') !== null && $mixer->getStrip('VIRT3') !== null) {
            $mixer->applyMixMinus('B2', 'VIRT3');
        }

        switch ($name) {
            case 'streaming':
                $setStripIfExists($mixer, 'IN1', [
                    'gain_db' => 2.0,
                    'dsp' => [
                        'hpf_enabled' => true,
                        'hpf_hz' => 85.0,
                        'gate_enabled' => true,
                        'gate_threshold_db' => -44.0,
                        'eq_enabled' => true,
                        'low_gain_db' => -2.0,
                        'mid_gain_db' => 2.5,
                        'mid_freq_hz' => 2_800.0,
                        'high_gain_db' => 2.0,
                        'comp_enabled' => true,
                        'comp_threshold_db' => -20.0,
                        'comp_ratio' => 3.5,
                        'comp_makeup_db' => 2.0,
                    ],
                ]);
                $setStripIfExists($mixer, 'VIRT1', ['gain_db' => -4.0]);
                $setStripIfExists($mixer, 'VIRT2', ['gain_db' => -3.0]);
                $setStripIfExists($mixer, 'VIRT3', ['gain_db' => -2.0]);
                $setStripIfExists($mixer, 'VIRT4', ['gain_db' => -12.0]);
                $setBusIfExists($mixer, 'B1', ['limiter_enabled' => true, 'dsp' => ['limiter_ceiling_db' => -1.0]]);
                break;

            case 'gaming':
                $setStripIfExists($mixer, 'IN1', ['gain_db' => 0.0]);
                $setStripIfExists($mixer, 'VIRT2', ['gain_db' => 0.0]);
                $setStripIfExists($mixer, 'VIRT3', ['gain_db' => 1.5]);
                $setStripIfExists($mixer, 'VIRT4', ['gain_db' => -15.0]);
                break;

            case 'podcast':
                foreach (['IN1', 'IN2'] as $mic) {
                    $setStripIfExists($mixer, $mic, [
                        'gain_db' => 3.0,
                        'dsp' => [
                            'hpf_enabled' => true,
                            'hpf_hz' => 90.0,
                            'gate_enabled' => true,
                            'gate_threshold_db' => -42.0,
                            'eq_enabled' => true,
                            'low_gain_db' => 1.5,
                            'mid_gain_db' => 2.0,
                            'mid_freq_hz' => 3_000.0,
                            'high_gain_db' => 1.5,
                            'comp_enabled' => true,
                            'comp_threshold_db' => -22.0,
                            'comp_ratio' => 4.0,
                            'comp_makeup_db' => 3.0,
                            'limiter_enabled' => true,
                            'limiter_ceiling_db' => -1.0,
                        ],
                    ]);
                }
                $setStripIfExists($mixer, 'VIRT4', ['muted' => true]);
                $setStripIfExists($mixer, 'SFX1', ['gain_db' => -6.0]);
                $setBusIfExists($mixer, 'B3', ['limiter_enabled' => true, 'dsp' => ['limiter_ceiling_db' => -1.0]]);
                break;

            case 'discord-call':
                $setStripIfExists($mixer, 'IN1', ['gain_db' => 1.0]);
                $setStripIfExists($mixer, 'VIRT2', ['gain_db' => -10.0]);
                $setStripIfExists($mixer, 'VIRT3', ['gain_db' => 0.0]);
                $setStripIfExists($mixer, 'VIRT4', ['gain_db' => -18.0]);
                break;

            case 'privacy-mute':
                $mixer->setMasterMuted(true);
                $setStripIfExists($mixer, 'IN1', ['muted' => true]);
                $setStripIfExists($mixer, 'IN2', ['muted' => true]);
                $setStripIfExists($mixer, 'IN3', ['muted' => true]);
                $setBusIfExists($mixer, 'B2', ['muted' => true]);
                $setBusIfExists($mixer, 'N1', ['muted' => true]);
                break;
        }
    }

    private function assertInsideJail(string $path): string
    {
        if (is_link($path)) {
            throw new RuntimeException('Refusing symlink inside scenes directory.');
        }
        $real = realpath($path);
        if ($real === false) {
            throw new RuntimeException('Scene file does not exist inside scenes directory.');
        }
        $rootPrefix = rtrim($this->realDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $cmpReal = DIRECTORY_SEPARATOR === '\\' ? strtolower($real) : $real;
        $cmpRoot = DIRECTORY_SEPARATOR === '\\' ? strtolower($rootPrefix) : $rootPrefix;
        if (!str_starts_with($cmpReal, $cmpRoot)) {
            throw new RuntimeException('Scene path escapes scenes directory jail.');
        }

        return $real;
    }
}
