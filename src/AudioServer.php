<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio;

use InvalidArgumentException;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use RuntimeException;
use Throwable;
use Valgorithms\Rigmesh\Audio\Codec\AudioJitterBuffer;
use Valgorithms\Rigmesh\Audio\Codec\AudioPacketCodec;
use Valgorithms\Rigmesh\Audio\Driver\AudioDriverInterface;
use Valgorithms\Rigmesh\Audio\Driver\NativeAudioBridgeDriver;
use Valgorithms\Rigmesh\Audio\Dsp\AudioMixerEngine;
use Valgorithms\Rigmesh\Audio\Dsp\ImaAdpcmCodec;
use Valgorithms\Rigmesh\Audio\Dsp\PcmMath;
use Valgorithms\Rigmesh\Audio\Model\AudioBusState;
use Valgorithms\Rigmesh\Audio\Model\AudioChannelRole;
use Valgorithms\Rigmesh\Audio\Model\AudioSampleFormat;
use Valgorithms\Rigmesh\Audio\Model\AudioStripState;
use Valgorithms\Rigmesh\Audio\Recording\WavRecorder;
use Valgorithms\Rigmesh\Audio\Scene\AudioSceneManager;
use Valgorithms\Rigmesh\Protocol\Dto\AudioDeviceDescriptor;
use Valgorithms\Rigmesh\Protocol\Dto\IceCandidate;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Enum\NetworkScope;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;
use Valgorithms\Rigmesh\Security\DeviceIdentity;
use Valgorithms\Rigmesh\Security\SharePolicy;
use Valgorithms\Rigmesh\Security\TrustStore;
use Valgorithms\Rigmesh\Transport\TcpTransportServer;
use Valgorithms\Rigmesh\Transport\Wan\RelayPeerEndpoint;
use Valgorithms\Rigmesh\Transport\Wan\UdpTransportServer;

/**
 * Policy-guarded LAN/WAN audio routing and mixer host server.
 *
 * Supports:
 * - Encrypted TCP (NetworkScope::Lan) via listenTcp()
 * - Encrypted UDP RPC + 32-byte binary RMAD v1 datagrams (NetworkScope::WanDirect) via listenUdp()
 * - End-to-end encrypted blind relay (NetworkScope::WanRelayed) via connectRelay()
 *
 * Enforces SharePolicy, TrustStore, split audio_* scopes, allowedAudioDevices,
 * default-disabled remote microphone capture (allowRemoteMicCapture), bitrate caps,
 * emergency stop, and panic mute.
 */
final class AudioServer
{
    private ?TcpTransportServer $tcpServer = null;
    private ?UdpTransportServer $udpServer = null;
    private ?RelayPeerEndpoint $relayEndpoint = null;

    private int $nextStreamId = 1;

    /** @var array<int, array{stream_id: int, peer_id: string, device_id: string, device_kind: string, direction: string, codec: AudioSampleFormat, sample_rate_hz: int, channels: int, bitrate_kbps: int, created_unix: int}> */
    private array $activeStreams = [];

    /** @var array<int, AudioJitterBuffer> */
    private array $jitterBuffers = [];

    /** @var array<int, ImaAdpcmCodec> */
    private array $streamEncoders = [];

    private int $acceptedDatagrams = 0;
    private int $rejectedDatagrams = 0;
    private int $panicTriggers = 0;

    /** @var (callable(string): void)|null */
    private $onPanic;

    /** @var (callable(): void)|null */
    private $onStateChange;

    /**
     * @param (callable(string): void)|null $onPanic invoked with triggering peerId on panic mute
     * @param (callable(): void)|null $onStateChange invoked whenever mixer state mutates via handleFrame()
     */
    public function __construct(
        public readonly AudioDriverInterface $driver,
        public readonly AudioMixerEngine $mixer,
        private readonly SharePolicy $policy,
        private readonly TrustStore $trustStore,
        private readonly ?WavRecorder $recorder = null,
        private readonly ?AudioSceneManager $scenes = null,
        private readonly string $localPeerId = 'local',
        private readonly OsEnvironment $osEnv = OsEnvironment::Unknown,
        ?callable $onPanic = null,
        ?callable $onStateChange = null,
    ) {
        $this->onPanic = $onPanic;
        $this->onStateChange = $onStateChange;
    }

    public function listenTcp(DeviceIdentity $identity, string $uri = '127.0.0.1:0', ?LoopInterface $loop = null): string
    {
        if (!$this->policy->networkEnabled) {
            throw new RuntimeException('Cannot start audio TCP listener: SharePolicy disables network sharing.');
        }

        $server = new TcpTransportServer(
            identity: $identity,
            trustStore: $this->trustStore,
            handler: fn (Frame $frame, string $peerId): Frame => $this->handleFrame($frame, $peerId, NetworkScope::Lan),
            loop: $loop,
        );
        $addr = $server->listen($uri);
        $this->tcpServer = $server;

        return $addr;
    }

    public function listenUdp(
        DeviceIdentity $identity,
        string $uri = '127.0.0.1:0',
        ?LoopInterface $loop = null,
        bool $enableStunResponder = false,
    ): string {
        if (!$this->policy->networkEnabled || !$this->policy->wanEnabled) {
            throw new RuntimeException('Cannot start audio UDP listener: SharePolicy disables WAN/network sharing.');
        }

        $server = new UdpTransportServer(
            identity: $identity,
            trustStore: $this->trustStore,
            handler: fn (Frame $frame, string $peerId): Frame => $this->handleFrame($frame, $peerId, NetworkScope::WanDirect),
            loop: $loop,
            codec: null,
            datagramHandler: function (string $payload, string $peerId): void {
                $this->handleDatagram($payload, $peerId, NetworkScope::WanDirect);
            },
            enableStunResponder: $enableStunResponder,
        );
        $addr = $server->listen($uri);
        $this->udpServer = $server;

        return $addr;
    }

    /**
     * @param list<IceCandidate> $candidates
     * @return PromiseInterface<void>
     */
    public function connectRelay(
        string $relayUri,
        DeviceIdentity $identity,
        array $candidates = [],
        ?LoopInterface $loop = null,
    ): PromiseInterface {
        if (!$this->policy->networkEnabled || !$this->policy->wanEnabled) {
            throw new RuntimeException('Cannot connect audio server to blind relay: SharePolicy disables WAN/network sharing.');
        }

        $endpoint = new RelayPeerEndpoint(
            relayUri: $relayUri,
            identity: $identity,
            trustStore: $this->trustStore,
            handler: fn (Frame $frame, string $peerId): Frame => $this->handleFrame($frame, $peerId, NetworkScope::WanRelayed),
            timeoutSeconds: 5.0,
            loop: $loop,
        );
        $this->relayEndpoint = $endpoint;

        return $endpoint->connect($candidates);
    }

    public function isListening(): bool
    {
        return ($this->tcpServer !== null && $this->tcpServer->address() !== null)
            || ($this->udpServer !== null && $this->udpServer->address() !== null)
            || $this->relayEndpoint !== null;
    }

    public function tcpAddress(): ?string
    {
        return $this->tcpServer?->address();
    }

    public function udpAddress(): ?string
    {
        return $this->udpServer?->address();
    }

    public function handleDatagram(
        string $payload,
        string $remotePeerId,
        NetworkScope $networkScope = NetworkScope::WanDirect,
    ): bool {
        if ($this->policy->isEmergencyStopped()) {
            $this->rejectedDatagrams++;

            return false;
        }
        $peer = $this->trustStore->get($remotePeerId);
        if ($peer === null || $peer->revoked || $peer->isExpired()) {
            $this->rejectedDatagrams++;

            return false;
        }

        try {
            $frame = AudioPacketCodec::decode($payload);
        } catch (Throwable) {
            $this->rejectedDatagrams++;

            return false;
        }

        $stream = $this->activeStreams[$frame->streamId] ?? null;
        if ($stream === null || $stream['peer_id'] !== $remotePeerId || $stream['direction'] !== 'write') {
            $this->rejectedDatagrams++;

            return false;
        }

        $decision = $this->policy->authorize($peer, CapabilityScope::AudioWrite, [
            'network_scope' => $networkScope,
            'audio_device_id' => $stream['device_id'],
            'audio_device_kind' => $stream['device_kind'],
            'audio_bitrate_kbps' => $stream['bitrate_kbps'],
        ]);
        if (!$decision->allowed) {
            $this->rejectedDatagrams++;

            return false;
        }

        $jb = $this->jitterBuffers[$frame->streamId] ??= new AudioJitterBuffer();
        if (!$jb->push($frame)) {
            return false;
        }

        while ($jb->isReady()) {
            $ready = $jb->pop();
            if ($ready === null) {
                break;
            }
            $pcm16 = $this->decodePayloadToS16le($ready->codec, $ready->payload, $ready->channels, $ready->frameCount);
            if ($pcm16 !== '') {
                $this->driver->writePcm($stream['device_id'], $pcm16, $ready->sampleRateHz, $ready->channels);
            }
        }

        $this->acceptedDatagrams++;

        return true;
    }

    public function handleFrame(Frame $frame, string $remotePeerId, NetworkScope $networkScope = NetworkScope::Lan): Frame
    {
        if ($this->policy->isEmergencyStopped()) {
            return new Frame(['error' => 'Emergency stop is active on this machine.']);
        }
        $peer = $this->trustStore->get($remotePeerId);
        if ($peer === null || $peer->revoked || $peer->isExpired()) {
            return new Frame(['error' => 'untrusted, expired, or revoked peer']);
        }

        $op = (string) ($frame->header['op'] ?? '');
        try {
            $response = match ($op) {
                'audio_devices' => $this->handleDevices($peer->peerId, $networkScope),
                'audio_state' => $this->handleState($peer->peerId, $networkScope),
                'audio_meters' => $this->handleMeters($peer->peerId, $networkScope),
                'audio_strip_set' => $this->handleStripSet($frame, $peer->peerId, $networkScope),
                'audio_bus_set' => $this->handleBusSet($frame, $peer->peerId, $networkScope),
                'audio_route_set' => $this->handleRouteSet($frame, $peer->peerId, $networkScope),
                'audio_mix_minus' => $this->handleMixMinus($frame, $peer->peerId, $networkScope),
                'audio_channel_create' => $this->handleChannelCreate($frame, $peer->peerId, $networkScope),
                'audio_channel_delete' => $this->handleChannelDelete($frame, $peer->peerId, $networkScope),
                'audio_scene_list' => $this->handleSceneList($peer->peerId, $networkScope),
                'audio_scene_save' => $this->handleSceneSave($frame, $peer->peerId, $networkScope),
                'audio_scene_load' => $this->handleSceneLoad($frame, $peer->peerId, $networkScope),
                'audio_record_start' => $this->handleRecordStart($frame, $peer->peerId, $networkScope),
                'audio_record_stop' => $this->handleRecordStop($peer->peerId, $networkScope),
                'audio_stream_open' => $this->handleStreamOpen($frame, $peer->peerId, $networkScope),
                'audio_stream_close' => $this->handleStreamClose($frame, $peer->peerId),
                'audio_read' => $this->handleRead($frame, $peer->peerId, $networkScope),
                'audio_write' => $this->handleWrite($frame, $peer->peerId, $networkScope),
                'audio_panic_mute' => $this->handlePanicMute($peer->peerId, $networkScope),
                default => new Frame(['error' => "unsupported audio op: {$op}"]),
            };
            if (($response->header['ok'] ?? false) === true) {
                if (in_array($op, [
                    'audio_strip_set',
                    'audio_bus_set',
                    'audio_route_set',
                    'audio_mix_minus',
                    'audio_scene_load',
                    'audio_channel_create',
                    'audio_channel_delete',
                ], true)) {
                    $this->syncNativeEngine();
                    if ($this->onStateChange !== null) {
                        ($this->onStateChange)();
                    }
                } elseif ($op === 'audio_panic_mute' && $this->onStateChange !== null) {
                    ($this->onStateChange)();
                }
            }

            return $response;
        } catch (Throwable $e) {
            return new Frame(['error' => PrivacySanitizer::sanitizeString($e->getMessage())]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function syncNativeEngine(): array
    {
        if ($this->driver instanceof NativeAudioBridgeDriver && !$this->driver->isUsingFallback()) {
            return $this->driver->syncMixer($this->mixer->exportSnapshot());
        }

        return [
            'synced' => false,
            'running' => false,
            'driver' => $this->driver->driverName(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function startNativeEngine(): array
    {
        if ($this->driver instanceof NativeAudioBridgeDriver && !$this->driver->isUsingFallback()) {
            $this->driver->syncMixer($this->mixer->exportSnapshot());

            return $this->driver->startMixer();
        }

        return [
            'running' => false,
            'driver' => $this->driver->driverName(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function stopNativeEngine(): array
    {
        if ($this->driver instanceof NativeAudioBridgeDriver && !$this->driver->isUsingFallback()) {
            return $this->driver->stopMixer();
        }

        return [
            'running' => false,
            'driver' => $this->driver->driverName(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function liveMeters(): array
    {
        if ($this->driver instanceof NativeAudioBridgeDriver && !$this->driver->isUsingFallback()) {
            $live = $this->driver->mixerMeters();
            if (is_array($live)) {
                $base = $this->mixer->meters();

                return [
                    ...$live,
                    'strips' => isset($live['strips']) && is_array($live['strips']) ? $live['strips'] : $base['strips'],
                    'buses' => isset($live['buses']) && is_array($live['buses']) ? $live['buses'] : $base['buses'],
                    'master_muted' => isset($live['master_muted']) ? (bool) $live['master_muted'] : $base['master_muted'],
                    'running' => isset($live['running']) ? (bool) $live['running'] : false,
                    'blocks_processed' => isset($live['blocks_processed']) ? (int) $live['blocks_processed'] : 0,
                    'underruns' => isset($live['underruns']) ? (int) $live['underruns'] : 0,
                    'feedback_blocked' => isset($live['feedback_blocked']) ? (int) $live['feedback_blocked'] : 0,
                    'provenance' => $this->driver->provenance()->value,
                ];
            }
        }

        return [
            ...$this->mixer->meters(),
            'running' => false,
            'blocks_processed' => 0,
            'underruns' => 0,
            'feedback_blocked' => 0,
            'provenance' => $this->driver->provenance()->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return [
            'driver' => $this->driver->driverName(),
            'provenance' => $this->driver->provenance()->value,
            'listening' => $this->isListening(),
            'master_muted' => $this->mixer->isMasterMuted(),
            'active_scene' => $this->mixer->activeScene(),
            'active_streams' => count($this->activeStreams),
            'accepted_datagrams' => $this->acceptedDatagrams,
            'rejected_datagrams' => $this->rejectedDatagrams,
            'panic_triggers' => $this->panicTriggers,
            'emergency_stopped' => $this->policy->isEmergencyStopped(),
            'recording_active' => $this->recorder?->isActive() ?? false,
        ];
    }

    /**
     * @return array<string, int>|null
     */
    public function jitterStats(int $streamId): ?array
    {
        return isset($this->jitterBuffers[$streamId]) ? $this->jitterBuffers[$streamId]->stats() : null;
    }

    public function close(): void
    {
        $this->activeStreams = [];
        $this->jitterBuffers = [];
        $this->streamEncoders = [];
        if ($this->recorder !== null && $this->recorder->isActive()) {
            $this->recorder->stop();
        }
        if ($this->tcpServer !== null) {
            $this->tcpServer->close();
            $this->tcpServer = null;
        }
        if ($this->udpServer !== null) {
            $this->udpServer->close();
            $this->udpServer = null;
        }
        if ($this->relayEndpoint !== null) {
            $this->relayEndpoint->close();
            $this->relayEndpoint = null;
        }
    }

    /**
     * @param array<string, mixed> $extraContext
     */
    private function authorize(
        string $peerId,
        CapabilityScope $scope,
        NetworkScope $networkScope,
        array $extraContext = [],
    ): ?Frame {
        $peer = $this->trustStore->get($peerId);
        if ($peer === null) {
            return new Frame(['error' => 'untrusted peer']);
        }
        $context = array_merge(['network_scope' => $networkScope], $extraContext);
        $decision = $this->policy->authorize($peer, $scope, $context);
        if (!$decision->allowed) {
            return new Frame(['error' => PrivacySanitizer::sanitizeString($decision->reason)]);
        }

        return null;
    }

    private function handleDevices(string $peerId, NetworkScope $networkScope): Frame
    {
        if (($err = $this->authorize($peerId, CapabilityScope::AudioObserve, $networkScope)) !== null) {
            return $err;
        }
        $devices = array_map(
            static fn (AudioDeviceDescriptor $d): array => $d->toArray(),
            $this->driver->listDevices(),
        );

        return new Frame([
            'ok' => true,
            'driver' => $this->driver->driverName(),
            'provenance' => $this->driver->provenance()->value,
            'devices' => $devices,
        ]);
    }

    private function handleState(string $peerId, NetworkScope $networkScope): Frame
    {
        if (($err = $this->authorize($peerId, CapabilityScope::AudioObserve, $networkScope)) !== null) {
            return $err;
        }
        $state = $this->mixer->stateDescriptor(
            devices: $this->driver->listDevices(),
            recorderState: $this->recorder?->status() ?? ['active' => false],
            networkStreams: $this->exportNetworkStreams(),
            provenance: $this->driver->provenance(),
            osEnv: $this->osEnv,
        );

        return new Frame(['ok' => true, 'state' => $state->toArray()]);
    }

    private function handleMeters(string $peerId, NetworkScope $networkScope): Frame
    {
        if (($err = $this->authorize($peerId, CapabilityScope::AudioObserve, $networkScope)) !== null) {
            return $err;
        }

        return new Frame(['ok' => true, 'meters' => $this->mixer->meters()]);
    }

    private function handleStripSet(Frame $frame, string $peerId, NetworkScope $networkScope): Frame
    {
        $channelId = (string) ($frame->header['channel_id'] ?? '');
        $strip = $this->mixer->getStrip($channelId);
        if ($strip === null) {
            return new Frame(['error' => "Unknown strip '{$channelId}'."]);
        }
        $updates = is_array($frame->header['updates'] ?? null) ? $frame->header['updates'] : [];
        $ctx = [];
        if ($strip->sourceDeviceId !== null) {
            $ctx['audio_device_id'] = $strip->sourceDeviceId;
        }
        if (($err = $this->authorize($peerId, CapabilityScope::AudioControl, $networkScope, $ctx)) !== null) {
            return $err;
        }
        if (isset($updates['source_device_id']) && is_string($updates['source_device_id']) && $updates['source_device_id'] !== '') {
            if (($err = $this->authorize($peerId, CapabilityScope::AudioControl, $networkScope, ['audio_device_id' => $updates['source_device_id']])) !== null) {
                return $err;
            }
        }

        $updated = $this->mixer->updateStrip($channelId, $updates);

        return new Frame(['ok' => true, 'strip' => $updated->toArray()]);
    }

    private function handleBusSet(Frame $frame, string $peerId, NetworkScope $networkScope): Frame
    {
        $busId = (string) ($frame->header['bus_id'] ?? '');
        $bus = $this->mixer->getBus($busId);
        if ($bus === null) {
            return new Frame(['error' => "Unknown bus '{$busId}'."]);
        }
        $updates = is_array($frame->header['updates'] ?? null) ? $frame->header['updates'] : [];
        $ctx = [];
        if ($bus->outputDeviceId !== null) {
            $ctx['audio_device_id'] = $bus->outputDeviceId;
        }
        if (($err = $this->authorize($peerId, CapabilityScope::AudioControl, $networkScope, $ctx)) !== null) {
            return $err;
        }
        if (isset($updates['output_device_id']) && is_string($updates['output_device_id']) && $updates['output_device_id'] !== '') {
            if (($err = $this->authorize($peerId, CapabilityScope::AudioControl, $networkScope, ['audio_device_id' => $updates['output_device_id']])) !== null) {
                return $err;
            }
        }

        $updated = $this->mixer->updateBus($busId, $updates);

        return new Frame(['ok' => true, 'bus' => $updated->toArray()]);
    }

    private function handleRouteSet(Frame $frame, string $peerId, NetworkScope $networkScope): Frame
    {
        if (($err = $this->authorize($peerId, CapabilityScope::AudioControl, $networkScope)) !== null) {
            return $err;
        }
        $stripId = (string) ($frame->header['strip_id'] ?? '');
        $busId = (string) ($frame->header['bus_id'] ?? '');
        $enabled = (bool) ($frame->header['enabled'] ?? true);
        $sendGainDb = (float) ($frame->header['send_gain_db'] ?? 0.0);
        $preFader = (bool) ($frame->header['pre_fader'] ?? false);

        $route = $this->mixer->setRoute($stripId, $busId, $enabled, $sendGainDb, $preFader);

        return new Frame(['ok' => true, 'route' => $route->toArray()]);
    }

    private function handleMixMinus(Frame $frame, string $peerId, NetworkScope $networkScope): Frame
    {
        if (($err = $this->authorize($peerId, CapabilityScope::AudioControl, $networkScope)) !== null) {
            return $err;
        }
        $busId = (string) ($frame->header['bus_id'] ?? '');
        $exclude = isset($frame->header['exclude_strip_id']) && is_string($frame->header['exclude_strip_id'])
            ? $frame->header['exclude_strip_id']
            : null;
        $this->mixer->applyMixMinus($busId, $exclude);

        return new Frame(['ok' => true, 'bus' => $this->mixer->getBus($busId)?->toArray()]);
    }

    private function handleChannelCreate(Frame $frame, string $peerId, NetworkScope $networkScope): Frame
    {
        $kind = strtolower((string) ($frame->header['kind'] ?? 'strip'));
        $config = is_array($frame->header['config'] ?? null) ? $frame->header['config'] : [];
        $ctx = [];
        $devId = $kind === 'bus' ? ($config['output_device_id'] ?? null) : ($config['source_device_id'] ?? null);
        if (is_string($devId) && $devId !== '') {
            $ctx['audio_device_id'] = $devId;
        }
        if (($err = $this->authorize($peerId, CapabilityScope::AudioControl, $networkScope, $ctx)) !== null) {
            return $err;
        }

        if ($kind === 'bus') {
            $bus = AudioBusState::fromArray($config);
            if ($bus->busId === '') {
                return new Frame(['error' => 'bus_id is required.']);
            }
            $this->mixer->addBus($bus);

            return new Frame(['ok' => true, 'kind' => 'bus', 'channel' => $bus->toArray()]);
        }

        if ($kind === 'virtual_device') {
            $name = (string) ($config['name'] ?? '');
            $direction = (string) ($config['direction'] ?? 'duplex');
            $channels = (int) ($config['channels'] ?? 2);
            $dev = $this->driver->createVirtualDevice($name, $direction, $channels);

            return new Frame(['ok' => true, 'kind' => 'virtual_device', 'device' => $dev->toArray()]);
        }

        if (!isset($config['role'])) {
            $config['role'] = AudioChannelRole::HardwareInput->value;
        }
        $strip = AudioStripState::fromArray($config);
        if ($strip->channelId === '') {
            return new Frame(['error' => 'channel_id is required.']);
        }
        $this->mixer->addStrip($strip);

        return new Frame(['ok' => true, 'kind' => 'strip', 'channel' => $strip->toArray()]);
    }

    private function handleChannelDelete(Frame $frame, string $peerId, NetworkScope $networkScope): Frame
    {
        if (($err = $this->authorize($peerId, CapabilityScope::AudioControl, $networkScope)) !== null) {
            return $err;
        }
        $kind = strtolower((string) ($frame->header['kind'] ?? 'strip'));
        $channelId = (string) ($frame->header['channel_id'] ?? '');
        $deleted = $kind === 'bus'
            ? $this->mixer->removeBus($channelId)
            : $this->mixer->removeStrip($channelId);

        return new Frame(['ok' => true, 'kind' => $kind, 'channel_id' => $channelId, 'deleted' => $deleted]);
    }

    private function handleSceneList(string $peerId, NetworkScope $networkScope): Frame
    {
        if (($err = $this->authorize($peerId, CapabilityScope::AudioObserve, $networkScope)) !== null) {
            return $err;
        }
        $list = $this->scenes !== null
            ? $this->scenes->listScenes()
            : array_map(static fn (string $n): array => ['name' => $n, 'builtin' => true], AudioSceneManager::BUILTIN_SCENES);

        return new Frame([
            'ok' => true,
            'active_scene' => $this->mixer->activeScene(),
            'scenes' => $list,
        ]);
    }

    private function handleSceneSave(Frame $frame, string $peerId, NetworkScope $networkScope): Frame
    {
        if (($err = $this->authorize($peerId, CapabilityScope::AudioControl, $networkScope)) !== null) {
            return $err;
        }
        if ($this->scenes === null) {
            return new Frame(['error' => 'Scene storage is not configured on this host.']);
        }
        $name = (string) ($frame->header['name'] ?? '');
        $saved = $this->scenes->saveScene($name, $this->mixer);

        return new Frame(['ok' => true, 'scene' => $saved]);
    }

    private function handleSceneLoad(Frame $frame, string $peerId, NetworkScope $networkScope): Frame
    {
        if (($err = $this->authorize($peerId, CapabilityScope::AudioControl, $networkScope)) !== null) {
            return $err;
        }
        if ($this->scenes === null) {
            return new Frame(['error' => 'Scene storage is not configured on this host.']);
        }
        $name = (string) ($frame->header['name'] ?? '');
        $applied = $this->scenes->applyScene($name, $this->mixer);

        return new Frame(['ok' => true, 'applied' => $applied]);
    }

    private function handleRecordStart(Frame $frame, string $peerId, NetworkScope $networkScope): Frame
    {
        if (($err = $this->authorize($peerId, CapabilityScope::AudioControl, $networkScope)) !== null) {
            return $err;
        }
        if ($this->recorder === null) {
            return new Frame(['error' => 'Audio recorder is not configured on this host.']);
        }
        $session = (string) ($frame->header['session_name'] ?? 'session');
        $rawTracks = is_array($frame->header['tracks'] ?? null) ? $frame->header['tracks'] : ['B3'];
        $tracks = array_values(array_map('strval', $rawTracks));
        $sampleRate = (int) ($frame->header['sample_rate_hz'] ?? $this->mixer->sampleRateHz());
        $channels = (int) ($frame->header['channels'] ?? 2);
        $format = AudioSampleFormat::tryFrom((string) ($frame->header['format'] ?? 's16le')) ?? AudioSampleFormat::S16le;

        $status = $this->recorder->start($session, $tracks, $sampleRate, $channels, $format);

        return new Frame(['ok' => true, 'recorder' => $status]);
    }

    private function handleRecordStop(string $peerId, NetworkScope $networkScope): Frame
    {
        if (($err = $this->authorize($peerId, CapabilityScope::AudioControl, $networkScope)) !== null) {
            return $err;
        }
        if ($this->recorder === null) {
            return new Frame(['error' => 'Audio recorder is not configured on this host.']);
        }
        $summary = $this->recorder->stop();

        return new Frame(['ok' => true, 'recorder' => $summary]);
    }

    private function handleStreamOpen(Frame $frame, string $peerId, NetworkScope $networkScope): Frame
    {
        $deviceId = (string) ($frame->header['device_id'] ?? '');
        $device = $this->findDevice($deviceId);
        if ($device === null) {
            return new Frame(['error' => "Unknown audio device '{$deviceId}'."]);
        }

        $direction = strtolower((string) ($frame->header['direction'] ?? 'read'));
        if ($direction !== 'read' && $direction !== 'write') {
            return new Frame(['error' => "Invalid stream direction '{$direction}' (expected 'read' or 'write')."]);
        }

        $codec = AudioSampleFormat::tryFrom((string) ($frame->header['codec'] ?? 'ima_adpcm')) ?? AudioSampleFormat::ImaAdpcm;
        $sampleRate = max(8_000, min(384_000, (int) ($frame->header['sample_rate_hz'] ?? 48_000)));
        $channels = max(1, min(16, (int) ($frame->header['channels'] ?? 2)));
        $bitrateKbps = isset($frame->header['bitrate_kbps'])
            ? max(8, (int) $frame->header['bitrate_kbps'])
            : self::estimateBitrateKbps($codec, $sampleRate, $channels);

        $scope = $direction === 'read' ? CapabilityScope::AudioRead : CapabilityScope::AudioWrite;
        $err = $this->authorize($peerId, $scope, $networkScope, [
            'audio_device_id' => $device->deviceId,
            'audio_device_kind' => $device->kind,
            'audio_bitrate_kbps' => $bitrateKbps,
        ]);
        if ($err !== null) {
            return $err;
        }

        $streamId = $this->nextStreamId++;
        $stream = [
            'stream_id' => $streamId,
            'peer_id' => $peerId,
            'device_id' => $device->deviceId,
            'device_kind' => $device->kind,
            'direction' => $direction,
            'codec' => $codec,
            'sample_rate_hz' => $sampleRate,
            'channels' => $channels,
            'bitrate_kbps' => $bitrateKbps,
            'created_unix' => time(),
        ];
        $this->activeStreams[$streamId] = $stream;
        if ($direction === 'write') {
            $this->jitterBuffers[$streamId] = new AudioJitterBuffer();
        } else {
            $this->streamEncoders[$streamId] = new ImaAdpcmCodec();
        }

        return new Frame([
            'ok' => true,
            'stream' => $this->formatStreamPublic($stream),
        ]);
    }

    private function handleStreamClose(Frame $frame, string $peerId): Frame
    {
        $streamId = (int) ($frame->header['stream_id'] ?? 0);
        $stream = $this->activeStreams[$streamId] ?? null;
        if ($stream === null) {
            return new Frame(['ok' => true, 'closed' => false, 'stream_id' => $streamId]);
        }
        if ($stream['peer_id'] !== $peerId) {
            return new Frame(['error' => 'Cannot close stream owned by another peer.']);
        }
        unset($this->activeStreams[$streamId], $this->jitterBuffers[$streamId], $this->streamEncoders[$streamId]);

        return new Frame(['ok' => true, 'closed' => true, 'stream_id' => $streamId]);
    }

    private function handleRead(Frame $frame, string $peerId, NetworkScope $networkScope): Frame
    {
        $deviceId = (string) ($frame->header['device_id'] ?? '');
        if (str_starts_with($deviceId, 'bus:')) {
            $busId = substr($deviceId, 4);
            $bus = $this->mixer->getBus($busId);
            if ($bus === null) {
                return new Frame(['error' => "Unknown audio bus '{$busId}'."]);
            }

            $frameCount = max(1, min(16_384, (int) ($frame->header['frame_count'] ?? 480)));
            $sampleRate = max(8_000, min(384_000, (int) ($frame->header['sample_rate_hz'] ?? $this->mixer->sampleRateHz())));
            $channels = max(1, min(16, (int) ($frame->header['channels'] ?? 2)));
            $codec = AudioSampleFormat::tryFrom((string) ($frame->header['codec'] ?? 'ima_adpcm')) ?? AudioSampleFormat::ImaAdpcm;
            $bitrateKbps = isset($frame->header['bitrate_kbps'])
                ? max(8, (int) $frame->header['bitrate_kbps'])
                : self::estimateBitrateKbps($codec, $sampleRate, $channels);
            $deviceKind = $bus->role === AudioChannelRole::NetworkBus ? 'network_stream' : 'virtual_output';

            $err = $this->authorize($peerId, CapabilityScope::AudioRead, $networkScope, [
                'audio_device_id' => $deviceId,
                'audio_device_kind' => $deviceKind,
                'audio_bitrate_kbps' => $bitrateKbps,
            ]);
            if ($err !== null) {
                return $err;
            }

            $pcm16 = $this->driver instanceof NativeAudioBridgeDriver
                ? $this->driver->readBusPcm($busId, $frameCount, $sampleRate, $channels)
                : str_repeat("\x00", $frameCount * $channels * 2);
            $payload = $this->encodeS16leToCodec($codec, $pcm16, $channels);

            return new Frame([
                'ok' => true,
                'device_id' => $deviceId,
                'codec' => $codec->value,
                'sample_rate_hz' => $sampleRate,
                'channels' => $channels,
                'frame_count' => $frameCount,
                'bitrate_kbps' => $bitrateKbps,
                'payload_bytes' => strlen($payload),
            ], $payload);
        }

        $device = $this->findDevice($deviceId);
        if ($device === null) {
            return new Frame(['error' => "Unknown audio device '{$deviceId}'."]);
        }

        $frameCount = max(1, min(16_384, (int) ($frame->header['frame_count'] ?? 480)));
        $sampleRate = max(8_000, min(384_000, (int) ($frame->header['sample_rate_hz'] ?? $device->sampleRateHz)));
        $channels = max(1, min(16, (int) ($frame->header['channels'] ?? $device->channels)));
        $codec = AudioSampleFormat::tryFrom((string) ($frame->header['codec'] ?? 'ima_adpcm')) ?? AudioSampleFormat::ImaAdpcm;
        $bitrateKbps = isset($frame->header['bitrate_kbps'])
            ? max(8, (int) $frame->header['bitrate_kbps'])
            : self::estimateBitrateKbps($codec, $sampleRate, $channels);

        $err = $this->authorize($peerId, CapabilityScope::AudioRead, $networkScope, [
            'audio_device_id' => $device->deviceId,
            'audio_device_kind' => $device->kind,
            'audio_bitrate_kbps' => $bitrateKbps,
        ]);
        if ($err !== null) {
            return $err;
        }

        $pcm16 = $this->driver->readPcm($device->deviceId, $frameCount, $sampleRate, $channels);
        $payload = $this->encodeS16leToCodec($codec, $pcm16, $channels);

        return new Frame([
            'ok' => true,
            'device_id' => $device->deviceId,
            'codec' => $codec->value,
            'sample_rate_hz' => $sampleRate,
            'channels' => $channels,
            'frame_count' => $frameCount,
            'bitrate_kbps' => $bitrateKbps,
            'payload_bytes' => strlen($payload),
        ], $payload);
    }

    private function handleWrite(Frame $frame, string $peerId, NetworkScope $networkScope): Frame
    {
        $deviceId = (string) ($frame->header['device_id'] ?? '');
        $device = $this->findDevice($deviceId);
        if ($device === null) {
            return new Frame(['error' => "Unknown audio device '{$deviceId}'."]);
        }

        $sampleRate = max(8_000, min(384_000, (int) ($frame->header['sample_rate_hz'] ?? $device->sampleRateHz)));
        $channels = max(1, min(16, (int) ($frame->header['channels'] ?? $device->channels)));
        $codec = AudioSampleFormat::tryFrom((string) ($frame->header['codec'] ?? 'ima_adpcm')) ?? AudioSampleFormat::ImaAdpcm;
        $frameCount = max(0, (int) ($frame->header['frame_count'] ?? 0));
        $bitrateKbps = isset($frame->header['bitrate_kbps'])
            ? max(8, (int) $frame->header['bitrate_kbps'])
            : self::estimateBitrateKbps($codec, $sampleRate, $channels);

        $err = $this->authorize($peerId, CapabilityScope::AudioWrite, $networkScope, [
            'audio_device_id' => $device->deviceId,
            'audio_device_kind' => $device->kind,
            'audio_bitrate_kbps' => $bitrateKbps,
        ]);
        if ($err !== null) {
            return $err;
        }

        $pcm16 = $this->decodePayloadToS16le($codec, $frame->payload, $channels, $frameCount);
        $ok = $this->driver->writePcm($device->deviceId, $pcm16, $sampleRate, $channels);

        return new Frame([
            'ok' => $ok,
            'device_id' => $device->deviceId,
            'written_bytes' => strlen($pcm16),
        ]);
    }

    private function handlePanicMute(string $peerId, NetworkScope $networkScope): Frame
    {
        if (($err = $this->authorize($peerId, CapabilityScope::AudioControl, $networkScope)) !== null) {
            return $err;
        }
        $this->panicTriggers++;
        if ($this->driver instanceof NativeAudioBridgeDriver) {
            $this->driver->panicMuteNative();
        }
        $this->mixer->panicMuteAll();
        if ($this->recorder !== null && $this->recorder->isActive()) {
            $this->recorder->stop();
        }
        $this->policy->triggerEmergencyStop();
        if ($this->onPanic !== null) {
            ($this->onPanic)($peerId);
        }

        return new Frame([
            'ok' => true,
            'master_muted' => true,
            'emergency_stopped' => true,
            'panic_triggers' => $this->panicTriggers,
        ]);
    }

    private function findDevice(string $deviceId): ?AudioDeviceDescriptor
    {
        foreach ($this->driver->listDevices() as $dev) {
            if ($dev->deviceId === $deviceId) {
                return $dev;
            }
        }

        return null;
    }

    private function encodeS16leToCodec(AudioSampleFormat $codec, string $pcm16, int $channels): string
    {
        return match ($codec) {
            AudioSampleFormat::S16le => $pcm16,
            AudioSampleFormat::F32le => PcmMath::floatsToF32le(PcmMath::s16leToFloats($pcm16)),
            AudioSampleFormat::ImaAdpcm => $channels === 2
                ? (new ImaAdpcmCodec())->encodeStereoBlock($pcm16)
                : ($channels === 1
                    ? (new ImaAdpcmCodec())->encodeMonoBlock($pcm16)
                    : throw new InvalidArgumentException("IMA-ADPCM encoding supports 1 or 2 channels, got {$channels}.")),
            AudioSampleFormat::Opus => throw new RuntimeException('Opus encoding requires an external libopus binding; use ima_adpcm, s16le, or f32le.'),
        };
    }

    private function decodePayloadToS16le(AudioSampleFormat $codec, string $payload, int $channels, int $frameCount): string
    {
        if ($payload === '') {
            return '';
        }

        return match ($codec) {
            AudioSampleFormat::S16le => $payload,
            AudioSampleFormat::F32le => PcmMath::floatsToS16le(PcmMath::f32leToFloats($payload)),
            AudioSampleFormat::ImaAdpcm => $channels === 2
                ? ImaAdpcmCodec::decodeStereoBlock($payload)
                : ($channels === 1
                    ? ImaAdpcmCodec::decodeMonoBlock($payload, $frameCount > 0 ? $frameCount : null)
                    : throw new InvalidArgumentException("IMA-ADPCM decoding supports 1 or 2 channels, got {$channels}.")),
            AudioSampleFormat::Opus => throw new RuntimeException('Opus decoding requires an external libopus binding; use ima_adpcm, s16le, or f32le.'),
        };
    }

    private static function estimateBitrateKbps(AudioSampleFormat $codec, int $sampleRateHz, int $channels): int
    {
        return match ($codec) {
            AudioSampleFormat::S16le => (int) ceil(($sampleRateHz * $channels * 16) / 1000.0),
            AudioSampleFormat::F32le => (int) ceil(($sampleRateHz * $channels * 32) / 1000.0),
            AudioSampleFormat::ImaAdpcm => (int) ceil(($sampleRateHz * $channels * 4) / 1000.0),
            AudioSampleFormat::Opus => min(510, max(32, 64 * $channels)),
        };
    }

    /**
     * @param array<string, mixed> $stream
     * @return array<string, mixed>
     */
    private function formatStreamPublic(array $stream): array
    {
        return [
            'stream_id' => $stream['stream_id'],
            'peer_id' => $stream['peer_id'],
            'device_id' => $stream['device_id'],
            'device_kind' => $stream['device_kind'],
            'direction' => $stream['direction'],
            'codec' => $stream['codec'] instanceof AudioSampleFormat ? $stream['codec']->value : (string) $stream['codec'],
            'sample_rate_hz' => $stream['sample_rate_hz'],
            'channels' => $stream['channels'],
            'bitrate_kbps' => $stream['bitrate_kbps'],
            'created_unix' => $stream['created_unix'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function exportNetworkStreams(): array
    {
        $out = [];
        foreach ($this->activeStreams as $stream) {
            $out[] = $this->formatStreamPublic($stream);
        }

        return $out;
    }
}
