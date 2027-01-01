<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Tests;

use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Valgorithms\Rigmesh\Audio\AudioServer;
use Valgorithms\Rigmesh\Audio\Driver\NativeAudioBridgeDriver;
use Valgorithms\Rigmesh\Audio\Driver\VirtualAudioDriver;
use Valgorithms\Rigmesh\Audio\Dsp\AudioMixerEngine;
use Valgorithms\Rigmesh\Audio\Scene\AudioSceneManager;
use Valgorithms\Rigmesh\Protocol\Dto\AudioDeviceDescriptor;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Security\DeviceIdentity;
use Valgorithms\Rigmesh\Security\SharePolicy;
use Valgorithms\Rigmesh\Security\TrustStore;

final class AutoBindAndLiveEngineTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-audio-live-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0750, true);
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tmpDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $entry) {
                if ($entry->isLink() || !$entry->isDir()) {
                    @unlink($entry->getPathname());
                } else {
                    @rmdir($entry->getPathname());
                }
            }
            @rmdir($this->tmpDir);
        }
    }

    public function testAutoBindHardwareDefaultsSelectsDevicesAndClearsPlaceholders(): void
    {
        $mixer = AudioMixerEngine::createDefaultStudio('test-peer');
        $devices = self::sampleHardwareDevices();

        $result = $mixer->autoBindHardwareDefaults($devices);

        self::assertSame('wasapi:mic-default', $mixer->getStrip('IN1')?->sourceDeviceId);
        self::assertSame('wasapi:mic-headset', $mixer->getStrip('IN2')?->sourceDeviceId);
        self::assertNull($mixer->getStrip('IN3')?->sourceDeviceId);
        self::assertSame('wasapi:app:1001', $mixer->getStrip('VIRT1')?->sourceDeviceId);
        self::assertSame('wasapi:app:1002', $mixer->getStrip('VIRT2')?->sourceDeviceId);
        self::assertSame('virt:pipewire-in', $mixer->getStrip('VIRT3')?->sourceDeviceId);
        self::assertNull($mixer->getStrip('VIRT4')?->sourceDeviceId);
        self::assertNull($mixer->getStrip('NET1')?->sourceDeviceId);
        self::assertNull($mixer->getStrip('NET2')?->sourceDeviceId);
        self::assertNull($mixer->getStrip('SFX1')?->sourceDeviceId);

        self::assertSame('wasapi:spk-default', $mixer->getBus('A1')?->outputDeviceId);
        self::assertSame('wasapi:headset-1', $mixer->getBus('A2')?->outputDeviceId);
        self::assertSame('wasapi:hdmi-out', $mixer->getBus('A3')?->outputDeviceId);
        self::assertSame('wasapi:vb-cable-a', $mixer->getBus('B1')?->outputDeviceId);
        self::assertSame('wasapi:vb-cable-b', $mixer->getBus('B2')?->outputDeviceId);
        self::assertNull($mixer->getBus('B3')?->outputDeviceId);
        self::assertNull($mixer->getBus('N1')?->outputDeviceId);

        self::assertContains('IN1', $result['updated_strips']);
        self::assertContains('IN3', $result['updated_strips']);
        self::assertContains('VIRT1', $result['updated_strips']);
        self::assertContains('NET1', $result['updated_strips']);
        self::assertContains('SFX1', $result['updated_strips']);
        self::assertContains('A1', $result['updated_buses']);
        self::assertContains('B1', $result['updated_buses']);
        self::assertContains('B3', $result['updated_buses']);
        self::assertContains('N1', $result['updated_buses']);

        // App loopback strips (VIRT1, VIRT2) must NOT monitor back out A1..A3 hardware buses,
        // while virtual cable inputs (VIRT3) preserve their A1 monitor route and B1/B3 sends stay active.
        $snap = $mixer->exportSnapshot();
        $routeIndex = [];
        foreach ($snap['matrix'] as $r) {
            $routeIndex[$r['strip_id'] . '->' . $r['bus_id']] = $r['enabled'];
        }
        self::assertFalse($routeIndex['VIRT1->A1'] ?? true);
        self::assertFalse($routeIndex['VIRT1->A2'] ?? true);
        self::assertTrue($routeIndex['VIRT1->B1'] ?? false);
        self::assertTrue($routeIndex['VIRT1->B3'] ?? false);
        self::assertFalse($routeIndex['VIRT2->A1'] ?? true);
        self::assertTrue($routeIndex['VIRT2->B1'] ?? false);
        self::assertTrue($routeIndex['VIRT3->A1'] ?? false);

        // Calling again with the same devices is a no-op.
        $second = $mixer->autoBindHardwareDefaults($devices);
        self::assertSame([], $second['updated_strips']);
        self::assertSame([], $second['updated_buses']);
    }

    public function testAutoBindPreservesValidBindingsAndFallsBackForCapture(): void
    {
        $mixer = AudioMixerEngine::createDefaultStudio('test-peer');
        $mixer->updateStrip('IN1', ['source_device_id' => 'wasapi:mic-headset']);
        $mixer->updateStrip('VIRT2', ['source_device_id' => 'wasapi:app:1001']);
        $mixer->updateBus('A1', ['output_device_id' => 'wasapi:hdmi-out']);
        $mixer->updateBus('B1', ['output_device_id' => 'wasapi:vb-cable-b']);

        $result = $mixer->autoBindHardwareDefaults(self::sampleHardwareDevices());

        // Existing valid user bindings are never overwritten.
        self::assertSame('wasapi:mic-headset', $mixer->getStrip('IN1')?->sourceDeviceId);
        self::assertNotContains('IN1', $result['updated_strips']);
        self::assertSame('wasapi:mic-default', $mixer->getStrip('IN2')?->sourceDeviceId);

        self::assertSame('wasapi:app:1001', $mixer->getStrip('VIRT2')?->sourceDeviceId);
        self::assertNotContains('VIRT2', $result['updated_strips']);
        self::assertSame('wasapi:app:1002', $mixer->getStrip('VIRT1')?->sourceDeviceId);
        self::assertSame('virt:pipewire-in', $mixer->getStrip('VIRT3')?->sourceDeviceId);

        self::assertSame('wasapi:hdmi-out', $mixer->getBus('A1')?->outputDeviceId);
        self::assertNotContains('A1', $result['updated_buses']);
        self::assertSame('wasapi:headset-1', $mixer->getBus('A2')?->outputDeviceId);
        self::assertSame('wasapi:spk-default', $mixer->getBus('A3')?->outputDeviceId);

        self::assertSame('wasapi:vb-cable-b', $mixer->getBus('B1')?->outputDeviceId);
        self::assertNotContains('B1', $result['updated_buses']);
        self::assertSame('wasapi:vb-cable-a', $mixer->getBus('B2')?->outputDeviceId);

        // When only a loopback capture device exists, IN1 falls back to it and IN2 stays null.
        $fallbackMixer = AudioMixerEngine::createDefaultStudio('fallback-peer');
        $fallbackMixer->autoBindHardwareDefaults([
            new AudioDeviceDescriptor('wasapi:sys-loop', 'System Loopback', 'capture', 'loopback', 'wasapi', isDefault: true, metadata: ['is_virtual' => true]),
        ]);
        self::assertSame('wasapi:sys-loop', $fallbackMixer->getStrip('IN1')?->sourceDeviceId);
        self::assertNull($fallbackMixer->getStrip('IN2')?->sourceDeviceId);
    }

    public function testNativeBridgeFailSoftOnMissingBinaryAndUnknownCommand(): void
    {
        $missingPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'does-not-exist';

        // Even with no fallback driver, all new live-mixer methods fail soft.
        $noFallback = new NativeAudioBridgeDriver($missingPath);
        self::assertSame(['synced' => false, 'running' => false, 'fallback' => true], $noFallback->syncMixer(['strips' => []]));
        self::assertSame(['running' => false, 'fallback' => true], $noFallback->startMixer());
        self::assertSame(['running' => false, 'fallback' => true], $noFallback->stopMixer());
        self::assertNull($noFallback->mixerMeters());
        self::assertFalse($noFallback->panicMuteNative());
        self::assertSame(str_repeat("\x00", 4 * 2 * 2), $noFallback->readBusPcm('B1', 4, 48_000, 2));
        self::assertSame([], $noFallback->listAudioApps());

        // Token validation still rejects whitespace/control characters on readBusPcm.
        try {
            $noFallback->readBusPcm("B1\nQUIT", 4);
            self::fail('Expected InvalidArgumentException for unsafe busId token.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        // With VirtualAudioDriver fallback, missing binary switches to fallback without throwing.
        $withFallback = new NativeAudioBridgeDriver($missingPath, fallback: new VirtualAudioDriver());
        self::assertSame(['synced' => false, 'running' => false, 'fallback' => true], $withFallback->syncMixer(['strips' => []]));
        self::assertTrue($withFallback->isUsingFallback());
        self::assertSame(['running' => false, 'fallback' => true], $withFallback->startMixer());
        self::assertSame(['running' => false, 'fallback' => true], $withFallback->stopMixer());
        self::assertNull($withFallback->mixerMeters());
        self::assertFalse($withFallback->panicMuteNative());
        self::assertSame(str_repeat("\x00", 8 * 2 * 2), $withFallback->readBusPcm('B2', 8, 48_000, 2));
        self::assertSame([], $withFallback->listAudioApps());

        // Older native binary replying ERR unknown_command keeps connection alive and never throws.
        $oldMock = $this->tmpDir . DIRECTORY_SEPARATOR . 'old-engine.php';
        file_put_contents($oldMock, <<<'PHP'
<?php
while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === 'PING') {
        echo "OK pong\n";
    } elseif ($line === 'QUIT') {
        echo "OK bye\n";
        break;
    } else {
        echo "ERR unknown_command\n";
    }
    fflush(STDOUT);
}
PHP);
        $oldBridge = new NativeAudioBridgeDriver(PHP_BINARY, [$oldMock]);
        self::assertTrue($oldBridge->ping());
        self::assertSame(['synced' => false, 'running' => false, 'fallback' => true], $oldBridge->syncMixer(['strips' => []]));
        self::assertSame(['running' => false, 'fallback' => true], $oldBridge->startMixer());
        self::assertSame(['running' => false, 'fallback' => true], $oldBridge->stopMixer());
        self::assertNull($oldBridge->mixerMeters());
        self::assertFalse($oldBridge->panicMuteNative());
        self::assertSame(str_repeat("\x00", 6 * 2 * 2), $oldBridge->readBusPcm('B1', 6, 48_000, 2));
        self::assertSame([], $oldBridge->listAudioApps());
        self::assertFalse($oldBridge->isUsingFallback());
        self::assertTrue($oldBridge->ping());
        $oldBridge->close();
    }

    public function testAudioServerLiveEngineSyncAutoSyncMetersBusReadAndPanicMute(): void
    {
        $logFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'cmds.log';
        $mock = $this->tmpDir . DIRECTORY_SEPARATOR . 'live-engine.php';
        $samplePcm = str_repeat("\x20\x00\xE0\xFF", 4); // 4 stereo frames = 16 bytes
        $sampleB64 = base64_encode($samplePcm);
        $script = <<<'PHP'
<?php
$logFile = $argv[1];
$sampleB64 = $argv[2];
$running = false;
$muted = false;
while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    file_put_contents($logFile, $line . "\n", FILE_APPEND);
    if ($line === 'PING') {
        echo "OK pong\n";
    } elseif (str_starts_with($line, 'SYNC_MIXER ')) {
        $json = substr($line, 11);
        $data = json_decode($json, true);
        echo 'OK ' . json_encode(['synced' => is_array($data), 'running' => $running, 'strips' => count($data['strips'] ?? [])]) . "\n";
    } elseif ($line === 'MIXER_START') {
        $running = true;
        echo 'OK {"running":true,"blocks_processed":1}' . "\n";
    } elseif ($line === 'MIXER_STOP') {
        $running = false;
        echo 'OK {"running":false}' . "\n";
    } elseif ($line === 'MIXER_METERS') {
        echo 'OK ' . json_encode([
            'running' => $running,
            'master_muted' => $muted,
            'blocks_processed' => 42,
            'underruns' => 1,
            'feedback_blocked' => 2,
            'strips' => ['IN1' => ['peak_db' => -6.0, 'rms_db' => -12.0, 'clipping' => false]],
            'buses' => ['B2' => ['peak_db' => -9.0, 'rms_db' => -15.0, 'clipping' => false]],
        ]) . "\n";
    } elseif ($line === 'MIXER_PANIC') {
        $muted = true;
        echo "OK muted\n";
    } elseif (str_starts_with($line, 'READ_BUS ')) {
        echo 'OK ' . $sampleB64 . "\n";
    } elseif ($line === 'APPS') {
        echo 'OK {"apps":[{"device_id":"wasapi:app:4242","name":"Example App","direction":"loopback","kind":"app_loopback","backend":"wasapi","sample_rate_hz":48000,"channels":2,"bit_depth":16,"provenance":"measured"}]}' . "\n";
    } elseif ($line === 'QUIT') {
        echo "OK bye\n";
        break;
    } else {
        echo "ERR unknown_command\n";
    }
    fflush(STDOUT);
}
PHP;
        file_put_contents($mock, $script);

        $bridge = new NativeAudioBridgeDriver(PHP_BINARY, [$mock, $logFile, $sampleB64]);
        $apps = $bridge->listAudioApps();
        self::assertCount(1, $apps);
        self::assertSame('wasapi:app:4242', $apps[0]->deviceId);
        self::assertSame('app_loopback', $apps[0]->kind);

        $mixer = AudioMixerEngine::createDefaultStudio('live-host');
        $scenes = new AudioSceneManager($this->tmpDir . DIRECTORY_SEPARATOR . 'scenes');
        $scenes->saveScene('unit-scene', $mixer);
        $peer = DeviceIdentity::generate('peer');
        $trust = new TrustStore();
        $trust->trust($peer->publicKey, 'peer', [
            CapabilityScope::AudioObserve,
            CapabilityScope::AudioRead,
            CapabilityScope::AudioWrite,
            CapabilityScope::AudioControl,
        ]);
        $policy = new SharePolicy(
            networkEnabled: true,
            enabledScopes: [
                CapabilityScope::AudioObserve,
                CapabilityScope::AudioRead,
                CapabilityScope::AudioWrite,
                CapabilityScope::AudioControl,
            ],
            maxAudioStreamBitrateKbps: 2_048,
        );
        $server = new AudioServer($bridge, $mixer, $policy, $trust, scenes: $scenes, localPeerId: 'live-host');

        $started = $server->startNativeEngine();
        self::assertTrue($started['running']);

        $meters = $server->liveMeters();
        self::assertSame(Provenance::Measured->value, $meters['provenance']);
        self::assertTrue($meters['running']);
        self::assertSame(42, $meters['blocks_processed']);
        self::assertSame(1, $meters['underruns']);
        self::assertSame(2, $meters['feedback_blocked']);
        self::assertArrayHasKey('IN1', $meters['strips']);
        self::assertArrayHasKey('B2', $meters['buses']);
        self::assertFalse($meters['master_muted']);

        // Every state-mutating op triggers SYNC_MIXER.
        $countSync = static function () use ($logFile): int {
            $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $count = 0;
            foreach ($lines as $l) {
                if (str_starts_with($l, 'SYNC_MIXER ')) {
                    $count++;
                }
            }

            return $count;
        };

        $beforeSyncs = $countSync();
        $ops = [
            new Frame(['op' => 'audio_strip_set', 'channel_id' => 'IN1', 'updates' => ['gain_db' => 2.0]]),
            new Frame(['op' => 'audio_bus_set', 'bus_id' => 'A1', 'updates' => ['gain_db' => -1.5]]),
            new Frame(['op' => 'audio_route_set', 'strip_id' => 'IN1', 'bus_id' => 'A1', 'enabled' => true]),
            new Frame(['op' => 'audio_mix_minus', 'bus_id' => 'B2', 'exclude_strip_id' => 'VIRT3']),
            new Frame(['op' => 'audio_channel_create', 'kind' => 'strip', 'config' => ['channel_id' => 'AUX1', 'label' => 'Aux']]),
            new Frame(['op' => 'audio_channel_delete', 'kind' => 'strip', 'channel_id' => 'AUX1']),
            new Frame(['op' => 'audio_scene_load', 'name' => 'unit-scene']),
        ];
        foreach ($ops as $frame) {
            $resp = $server->handleFrame($frame, $peer->peerId);
            self::assertTrue($resp->header['ok'] ?? false, (string) ($resp->header['error'] ?? ''));
        }
        self::assertSame($beforeSyncs + count($ops), $countSync());

        // Live bus read on bus:B2 returns mixed PCM bytes from READ_BUS.
        $busRead = $server->handleFrame(new Frame([
            'op' => 'audio_read',
            'device_id' => 'bus:B2',
            'frame_count' => 4,
            'sample_rate_hz' => 48_000,
            'channels' => 2,
            'codec' => 's16le',
        ]), $peer->peerId);
        self::assertTrue($busRead->header['ok'] ?? false);
        self::assertSame($samplePcm, $busRead->payload);

        // Unknown bus returns error.
        $unknownBus = $server->handleFrame(new Frame([
            'op' => 'audio_read',
            'device_id' => 'bus:NOPE',
            'codec' => 's16le',
        ]), $peer->peerId);
        self::assertArrayHasKey('error', $unknownBus->header);

        // Panic mute sends MIXER_PANIC and triggers emergency stop.
        $panic = $server->handleFrame(new Frame(['op' => 'audio_panic_mute']), $peer->peerId);
        self::assertTrue($panic->header['ok'] ?? false);
        self::assertTrue($mixer->isMasterMuted());
        self::assertTrue($policy->isEmergencyStopped());
        $logContent = (string) file_get_contents($logFile);
        self::assertStringContainsString("MIXER_PANIC\n", $logContent);

        $stopped = $server->stopNativeEngine();
        self::assertFalse($stopped['running']);
        $bridge->close();
    }

    public function testAudioServerVirtualDriverFailSoftAndBusSilence(): void
    {
        $driver = new VirtualAudioDriver();
        $mixer = AudioMixerEngine::createDefaultStudio('virt-host');
        $peer = DeviceIdentity::generate('peer');
        $trust = new TrustStore();
        $trust->trust($peer->publicKey, 'peer', [CapabilityScope::AudioRead]);
        $policy = new SharePolicy(
            networkEnabled: true,
            enabledScopes: [CapabilityScope::AudioRead],
            maxAudioStreamBitrateKbps: 2_048,
        );
        $server = new AudioServer($driver, $mixer, $policy, $trust, localPeerId: 'virt-host');

        $sync = $server->syncNativeEngine();
        self::assertFalse($sync['synced']);
        self::assertFalse($sync['running']);
        self::assertSame('virtual-audio', $sync['driver']);

        $start = $server->startNativeEngine();
        self::assertFalse($start['running']);

        $stop = $server->stopNativeEngine();
        self::assertFalse($stop['running']);

        $meters = $server->liveMeters();
        self::assertFalse($meters['running']);
        self::assertSame(0, $meters['blocks_processed']);
        self::assertSame(0, $meters['underruns']);
        self::assertSame(0, $meters['feedback_blocked']);
        self::assertSame(Provenance::Simulated->value, $meters['provenance']);
        self::assertArrayHasKey('strips', $meters);
        self::assertArrayHasKey('buses', $meters);

        $read = $server->handleFrame(new Frame([
            'op' => 'audio_read',
            'device_id' => 'bus:B2',
            'frame_count' => 10,
            'sample_rate_hz' => 48_000,
            'channels' => 2,
            'codec' => 's16le',
        ]), $peer->peerId);
        self::assertTrue($read->header['ok'] ?? false);
        self::assertSame(str_repeat("\x00", 10 * 2 * 2), $read->payload);
    }

    /**
     * @return list<AudioDeviceDescriptor>
     */
    private static function sampleHardwareDevices(): array
    {
        return [
            new AudioDeviceDescriptor('wasapi:mic-headset', 'Headset Mic', 'capture', 'headset', 'wasapi', isDefault: false),
            new AudioDeviceDescriptor('wasapi:mic-default', 'Studio USB Mic', 'capture', 'microphone', 'wasapi', isDefault: true),
            new AudioDeviceDescriptor('wasapi:sys-loop', 'Loopback Capture', 'capture', 'loopback', 'wasapi', isDefault: false, metadata: ['is_virtual' => true]),
            new AudioDeviceDescriptor('wasapi:app:1001', 'Game App', 'loopback', 'app_loopback', 'wasapi'),
            new AudioDeviceDescriptor('wasapi:app:1002', 'Chat App', 'loopback', 'app_loopback', 'wasapi'),
            new AudioDeviceDescriptor('virt:pipewire-in', 'Virtual Mic In', 'virtual', 'virtual_input', 'pipewire', metadata: ['is_virtual' => true]),
            new AudioDeviceDescriptor('wasapi:vb-cable-a', 'CABLE Input', 'render', 'virtual_output', 'wasapi', metadata: ['is_virtual' => true]),
            new AudioDeviceDescriptor('wasapi:vb-cable-b', 'CABLE-B Input', 'render', 'speaker', 'wasapi', metadata: ['is_virtual' => true]),
            new AudioDeviceDescriptor('wasapi:headset-1', 'USB Headset', 'render', 'headset', 'wasapi', isDefault: false),
            new AudioDeviceDescriptor('wasapi:spk-default', 'Desktop Speakers', 'render', 'speaker', 'wasapi', isDefault: true),
            new AudioDeviceDescriptor('wasapi:hdmi-out', 'Monitor HDMI', 'render', 'line_out', 'wasapi', isDefault: false),
        ];
    }
}
