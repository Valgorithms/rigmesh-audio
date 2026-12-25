<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Tests;

use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use Valgorithms\Rigmesh\Audio\AudioClient;
use Valgorithms\Rigmesh\Audio\AudioServer;
use Valgorithms\Rigmesh\Audio\Driver\NativeAudioBridgeDriver;
use Valgorithms\Rigmesh\Audio\Driver\VirtualAudioDriver;
use Valgorithms\Rigmesh\Audio\Dsp\AudioMixerEngine;
use Valgorithms\Rigmesh\Audio\Dsp\ImaAdpcmCodec;
use Valgorithms\Rigmesh\Audio\Dsp\PcmMath;
use Valgorithms\Rigmesh\Audio\Model\AudioFrame;
use Valgorithms\Rigmesh\Audio\Model\AudioSampleFormat;
use Valgorithms\Rigmesh\Audio\Recording\WavRecorder;
use Valgorithms\Rigmesh\Audio\Scene\AudioSceneManager;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Enum\NetworkScope;
use Valgorithms\Rigmesh\Protocol\Enum\PeerTrustTier;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Security\DeviceIdentity;
use Valgorithms\Rigmesh\Security\SharePolicy;
use Valgorithms\Rigmesh\Security\TrustStore;
use Valgorithms\Rigmesh\Transport\TcpTransportClient;
use Valgorithms\Rigmesh\Transport\Wan\BlindRelayServer;
use Valgorithms\Rigmesh\Transport\Wan\RelayedTransportClient;
use Valgorithms\Rigmesh\Transport\Wan\UdpTransportClient;

final class AudioServerClientTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-audio-srv-' . bin2hex(random_bytes(6));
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

    public function testDefaultClosedPolicyAndMicCaptureDenial(): void
    {
        $driver = new VirtualAudioDriver();
        $mixer = AudioMixerEngine::createDefaultStudio();
        $hostId = DeviceIdentity::generate('host');
        $peerId = DeviceIdentity::generate('peer');
        $trust = new TrustStore();
        $trust->trust($peerId->publicKey, 'owner-peer', [
            CapabilityScope::AudioObserve,
            CapabilityScope::AudioRead,
            CapabilityScope::AudioWrite,
            CapabilityScope::AudioControl,
        ]);

        // Default-closed localOnly refuses TCP listener.
        $closedServer = new AudioServer($driver, $mixer, SharePolicy::localOnly(), $trust);
        try {
            $closedServer->listenTcp($hostId);
            self::fail('Expected localOnly SharePolicy to block TCP listener.');
        } catch (RuntimeException) {
            self::assertTrue(true);
        }

        // Network enabled, remote mic capture still OFF by default, bitrate cap 512 kbps.
        $policy = new SharePolicy(
            networkEnabled: true,
            enabledScopes: [
                CapabilityScope::AudioObserve,
                CapabilityScope::AudioRead,
                CapabilityScope::AudioWrite,
                CapabilityScope::AudioControl,
            ],
            allowedAudioDevices: ['mic-1', 'virt-stream-out', 'virt-chat-mic'],
            allowRemoteMicCapture: false,
            maxAudioStreamBitrateKbps: 512,
        );
        $server = new AudioServer($driver, $mixer, $policy, $trust);

        // Remote mic read denied by default.
        $micRead = $server->handleFrame(new Frame([
            'op' => 'audio_read',
            'device_id' => 'mic-1',
            'codec' => 'ima_adpcm',
        ]), $peerId->peerId);
        self::assertStringContainsString('microphone', (string) ($micRead->header['error'] ?? ''));

        // Non-allowlisted device denied.
        $blockedDev = $server->handleFrame(new Frame([
            'op' => 'audio_read',
            'device_id' => 'speakers-1',
            'codec' => 'ima_adpcm',
        ]), $peerId->peerId);
        self::assertStringContainsString('allowlisted', (string) ($blockedDev->header['error'] ?? ''));

        // Uncompressed stereo 48kHz S16LE (1536 kbps) exceeds default 512 kbps cap.
        $tooWide = $server->handleFrame(new Frame([
            'op' => 'audio_read',
            'device_id' => 'virt-stream-out',
            'codec' => 's16le',
            'sample_rate_hz' => 48_000,
            'channels' => 2,
        ]), $peerId->peerId);
        self::assertStringContainsString('exceeds cap', (string) ($tooWide->header['error'] ?? ''));

        // IMA-ADPCM (384 kbps) on allowlisted non-mic device succeeds.
        $okRead = $server->handleFrame(new Frame([
            'op' => 'audio_read',
            'device_id' => 'virt-stream-out',
            'codec' => 'ima_adpcm',
            'frame_count' => 480,
        ]), $peerId->peerId);
        self::assertTrue($okRead->header['ok'] ?? false);
        self::assertSame(8 + 480, strlen($okRead->payload));

        // Observe-only peer cannot control or read.
        $obsId = DeviceIdentity::generate('obs');
        $trust->trust($obsId->publicKey, 'observer', [CapabilityScope::AudioObserve]);
        $obsDenied = $server->handleFrame(new Frame(['op' => 'audio_panic_mute']), $obsId->peerId);
        self::assertArrayHasKey('error', $obsDenied->header);

        // Guest cannot use AudioControl.
        $guestId = DeviceIdentity::generate('guest');
        $trust->trust($guestId->publicKey, 'guest', [CapabilityScope::AudioControl], PeerTrustTier::TimeBoxedGuest);
        $guestDenied = $server->handleFrame(new Frame(['op' => 'audio_panic_mute']), $guestId->peerId);
        self::assertArrayHasKey('error', $guestDenied->header);

        // Revoked peer rejected.
        $trust->revoke($peerId->peerId);
        $revokedReply = $server->handleFrame(new Frame(['op' => 'audio_devices']), $peerId->peerId);
        self::assertArrayHasKey('error', $revokedReply->header);
    }

    public function testLoopbackTcpRpcAndPanicMute(): void
    {
        $loop = new StreamSelectLoop();
        $hostId = DeviceIdentity::generate('audio-host');
        $clientId = DeviceIdentity::generate('audio-client');

        $hostTrust = new TrustStore();
        $hostTrust->trust($clientId->publicKey, 'client', [
            CapabilityScope::AudioObserve,
            CapabilityScope::AudioRead,
            CapabilityScope::AudioWrite,
            CapabilityScope::AudioControl,
        ]);
        $clientTrust = new TrustStore();
        $clientTrust->trust($hostId->publicKey, 'host');

        $policy = new SharePolicy(
            networkEnabled: true,
            enabledScopes: [
                CapabilityScope::AudioObserve,
                CapabilityScope::AudioRead,
                CapabilityScope::AudioWrite,
                CapabilityScope::AudioControl,
            ],
            allowRemoteMicCapture: true,
            maxAudioStreamBitrateKbps: 2_048,
        );
        $driver = new VirtualAudioDriver();
        $driver->setToneGenerator('mic-1', 440.0, 0.35);
        $mixer = AudioMixerEngine::createDefaultStudio('audio-host');
        $recorder = new WavRecorder($this->tmpDir . DIRECTORY_SEPARATOR . 'rec');
        $scenes = new AudioSceneManager($this->tmpDir . DIRECTORY_SEPARATOR . 'scenes');
        $panickedBy = null;

        $server = new AudioServer($driver, $mixer, $policy, $hostTrust, $recorder, $scenes, 'audio-host', onPanic: function (string $peer) use (&$panickedBy): void {
            $panickedBy = $peer;
        });
        $addr = $server->listenTcp($hostId, '127.0.0.1:0', $loop);
        $transport = new TcpTransportClient($addr, $clientId, $clientTrust, 3.0, $loop);
        $client = new AudioClient($transport);

        $results = [];
        $error = null;
        $done = false;
        $loop->addTimer(4.0, static function () use ($loop, &$error): void {
            $error ??= new RuntimeException('TCP audio test timed out.');
            $loop->stop();
        });

        $client->listDevices()
            ->then(static function (array $r) use (&$results, $client): mixed {
                $results['devices'] = $r;

                return $client->setStrip('IN1', ['gain_db' => 3.5]);
            })
            ->then(static function (array $r) use (&$results, $client): mixed {
                $results['strip'] = $r;

                return $client->setMixMinus('B2', 'VIRT3');
            })
            ->then(static function (array $r) use (&$results, $client): mixed {
                $results['mix_minus'] = $r;

                return $client->saveScene('tcp-scene');
            })
            ->then(static function (array $r) use (&$results, $client): mixed {
                $results['scene_save'] = $r;

                return $client->startRecording('tcp-rec', ['B3']);
            })
            ->then(static function (array $r) use (&$results, $client): mixed {
                $results['rec_start'] = $r;

                return $client->readAudio('mic-1', 480, 48_000, 2, AudioSampleFormat::ImaAdpcm);
            })
            ->then(static function (Frame $f) use (&$results, $client): mixed {
                $results['read'] = ['ok' => $f->header['ok'] ?? false, 'bytes' => strlen($f->payload)];

                return $client->stopRecording();
            })
            ->then(static function (array $r) use (&$results, $client): mixed {
                $results['rec_stop'] = $r;

                return $client->createChannel('strip', ['channel_id' => 'AUX9', 'label' => 'Aux 9']);
            })
            ->then(static function (array $r) use (&$results, $client): mixed {
                $results['create_ch'] = $r;

                return $client->deleteChannel('strip', 'AUX9');
            })
            ->then(static function (array $r) use (&$results, $client): mixed {
                $results['delete_ch'] = $r;

                return $client->panicMute();
            })
            ->then(static function (array $r) use (&$results, &$done, $loop): void {
                $results['panic'] = $r;
                $done = true;
                $loop->stop();
            })
            ->catch(static function (Throwable $e) use (&$error, $loop): void {
                $error = $e;
                $loop->stop();
            });

        $loop->run();
        $transport->close();
        $server->close();

        self::assertNull($error, $error?->getMessage() ?? '');
        self::assertTrue($done);
        self::assertTrue($results['devices']['ok']);
        self::assertEqualsWithDelta(3.5, $results['strip']['strip']['gain_db'], 0.01);
        self::assertSame('VIRT3', $results['mix_minus']['bus']['mix_minus_exclude_strip_id']);
        self::assertSame('tcp-scene', $results['scene_save']['scene']['name']);
        self::assertTrue($results['rec_start']['recorder']['active']);
        self::assertSame(8 + 480, $results['read']['bytes']);
        self::assertFalse($results['rec_stop']['recorder']['active']);
        self::assertTrue($results['create_ch']['ok']);
        self::assertTrue($results['delete_ch']['deleted']);
        self::assertTrue($results['panic']['emergency_stopped']);
        self::assertSame($clientId->peerId, $panickedBy);
        self::assertTrue($policy->isEmergencyStopped());
    }

    public function testLoopbackUdpRmadDatagramsAndRelay(): void
    {
        $loop = new StreamSelectLoop();
        $hostId = DeviceIdentity::generate('udp-host');
        $clientId = DeviceIdentity::generate('udp-client');

        $hostTrust = new TrustStore();
        $hostTrust->trust($clientId->publicKey, 'client', [
            CapabilityScope::AudioObserve,
            CapabilityScope::AudioRead,
            CapabilityScope::AudioWrite,
        ]);
        $clientTrust = new TrustStore();
        $clientTrust->trust($hostId->publicKey, 'host');

        $policy = new SharePolicy(
            networkEnabled: true,
            wanEnabled: true,
            enabledScopes: [
                CapabilityScope::AudioObserve,
                CapabilityScope::AudioRead,
                CapabilityScope::AudioWrite,
            ],
            maxAudioStreamBitrateKbps: 1_024,
        );

        $driver = new VirtualAudioDriver();
        $server = new AudioServer($driver, AudioMixerEngine::createDefaultStudio(), $policy, $hostTrust);
        $udpAddr = $server->listenUdp($hostId, '127.0.0.1:0', $loop);
        $udpClient = new UdpTransportClient($udpAddr, $clientId, $clientTrust, 3.0, $loop);
        $client = new AudioClient($udpClient);

        $streamId = 0;
        $error = null;
        $loop->addTimer(4.0, static function () use ($loop, &$error): void {
            $error ??= new RuntimeException('UDP RMAD test timed out.');
            $loop->stop();
        });

        $pcm = PcmMath::floatsToS16le(array_fill(0, 480 * 2, 0.25));
        $enc = new ImaAdpcmCodec();
        $adpcm0 = $enc->encodeStereoBlock($pcm);
        $adpcm1 = $enc->encodeStereoBlock($pcm);

        $client->openStream('virt-chat-mic', 'write', AudioSampleFormat::ImaAdpcm, 48_000, 2)
            ->then(static function (array $r) use (&$streamId, $client, $adpcm0, $adpcm1, $loop): void {
                $streamId = (int) ($r['stream']['stream_id'] ?? 0);
                $f0 = new AudioFrame($streamId, 0, AudioSampleFormat::ImaAdpcm, 48_000, 2, 480, 0, AudioFrame::FLAG_AEAD_AUTH, $adpcm0);
                $f1 = new AudioFrame($streamId, 1, AudioSampleFormat::ImaAdpcm, 48_000, 2, 480, 10_000, AudioFrame::FLAG_AEAD_AUTH, $adpcm1);
                $client->sendAudioDatagram($f0)->then(static fn () => $client->sendAudioDatagram($f1));
                $loop->addTimer(0.15, static function () use ($loop): void {
                    $loop->stop();
                });
            })
            ->catch(static function (Throwable $e) use (&$error, $loop): void {
                $error = $e;
                $loop->stop();
            });

        $loop->run();
        $udpClient->close();
        $server->close();

        self::assertNull($error, $error?->getMessage() ?? '');
        self::assertGreaterThan(0, $streamId);
        self::assertGreaterThanOrEqual(480 * 4 * 2, strlen($driver->drainRenderedPcm('virt-chat-mic')));

        // Blind relay round-trip (WanRelayed).
        $relayLoop = new StreamSelectLoop();
        $relay = new BlindRelayServer(loop: $relayLoop);
        $relayAddr = $relay->listen('127.0.0.1:0');

        $relayPolicy = new SharePolicy(
            networkEnabled: true,
            wanEnabled: true,
            enabledScopes: [CapabilityScope::AudioObserve],
        );
        $relayServer = new AudioServer(new VirtualAudioDriver(), AudioMixerEngine::createDefaultStudio(), $relayPolicy, $hostTrust);
        $relayClient = new RelayedTransportClient($relayAddr, $hostId->peerId, $clientId, $clientTrust, 3.0, $relayLoop);
        $audioRelayClient = new AudioClient($relayClient);

        $relayState = null;
        $relayErr = null;
        $relayLoop->addTimer(4.0, static function () use ($relayLoop, &$relayErr): void {
            $relayErr ??= new RuntimeException('Relay audio test timed out.');
            $relayLoop->stop();
        });

        $relayServer->connectRelay($relayAddr, $hostId, [], $relayLoop)
            ->then(static fn () => $audioRelayClient->state())
            ->then(static function (array $r) use (&$relayState, $relayLoop): void {
                $relayState = $r;
                $relayLoop->stop();
            })
            ->catch(static function (Throwable $e) use (&$relayErr, $relayLoop): void {
                $relayErr = $e;
                $relayLoop->stop();
            });

        $relayLoop->run();
        $relayClient->close();
        $relayServer->close();
        $relay->close();

        self::assertNull($relayErr, $relayErr?->getMessage() ?? '');
        self::assertTrue($relayState['ok'] ?? false);
        self::assertSame('rigmesh.audio.mixer_state.v1', $relayState['state']['schema'] ?? null);
    }

    public function testNativeAudioBridgeFallbackAndLineProtocol(): void
    {
        $fallback = new VirtualAudioDriver();
        $missing = new NativeAudioBridgeDriver($this->tmpDir . DIRECTORY_SEPARATOR . 'nonexistent-bin', fallback: $fallback);
        self::assertNotEmpty($missing->listDevices());
        self::assertTrue($missing->isUsingFallback());
        self::assertSame(Provenance::Simulated, $missing->provenance());

        try {
            $missing->readPcm("bad id\nQUIT", 10);
            self::fail('Expected invalid deviceId token exception.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        // Mock native engine using PHP script invoked via proc_open (cross-OS safe).
        $mock = $this->tmpDir . DIRECTORY_SEPARATOR . 'mock-engine.php';
        $script = <<<'PHP'
<?php
while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === 'PING') {
        echo "OK pong\n";
    } elseif ($line === 'DEVICES') {
        echo 'OK {"devices":[{"device_id":"nat-1","name":"Mock Native","direction":"duplex","kind":"headset","backend":"mock","sample_rate_hz":48000,"channels":2,"bit_depth":16,"provenance":"measured"}]}' . "\n";
    } elseif (str_starts_with($line, 'READ_PCM ')) {
        echo 'OK ' . base64_encode(str_repeat("\x01\x00", 8)) . "\n";
    } elseif (str_starts_with($line, 'WRITE_PCM ')) {
        echo "OK 16\n";
    } elseif (str_starts_with($line, 'CREATE_VIRTUAL ')) {
        echo 'OK {"device_id":"nat-v1","name":"Virt Bus","direction":"duplex","kind":"virtual_output","backend":"mock","sample_rate_hz":48000,"channels":2,"bit_depth":16,"provenance":"measured"}' . "\n";
    } elseif (str_starts_with($line, 'METERS ')) {
        echo 'OK {"peak_db":-12.5,"rms_db":-18.0}' . "\n";
    } elseif ($line === 'QUIT') {
        echo "OK bye\n";
        break;
    } else {
        echo "ERR unknown\n";
    }
    fflush(STDOUT);
}
PHP;
        file_put_contents($mock, $script);

        $bridge = new NativeAudioBridgeDriver(PHP_BINARY, [$mock]);
        self::assertTrue($bridge->ping());
        $devices = $bridge->listDevices();
        self::assertCount(1, $devices);
        self::assertSame('nat-1', $devices[0]->deviceId);
        self::assertSame(16, strlen($bridge->readPcm('nat-1', 4, 48_000, 2)));
        self::assertTrue($bridge->writePcm('nat-1', str_repeat("\x00\x00", 8), 48_000, 2));
        $virt = $bridge->createVirtualDevice('Virt Bus', 'duplex', 2);
        self::assertSame('nat-v1', $virt->deviceId);
        $meters = $bridge->meters('nat-1');
        self::assertSame(-12.5, $meters['peak_db']);
        $bridge->close();
    }
}
