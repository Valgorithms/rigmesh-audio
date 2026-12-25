<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio;

use React\Promise\PromiseInterface;
use RuntimeException;
use Valgorithms\Rigmesh\Audio\Codec\AudioPacketCodec;
use Valgorithms\Rigmesh\Audio\Model\AudioFrame;
use Valgorithms\Rigmesh\Audio\Model\AudioSampleFormat;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Transport\TransportInterface;
use Valgorithms\Rigmesh\Transport\Wan\UdpTransportClient;

/**
 * Transport-agnostic remote audio mixer and streaming client supporting
 * LAN TCP, WAN direct UDP (with binary RMAD v1 datagram fast-path), and blind relay.
 */
final class AudioClient
{
    public function __construct(private readonly TransportInterface $transport)
    {
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function listDevices(): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame(['op' => 'audio_devices']))
            ->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function state(): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame(['op' => 'audio_state']))
            ->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function meters(): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame(['op' => 'audio_meters']))
            ->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @param array<string, mixed> $updates
     * @return PromiseInterface<array<string, mixed>>
     */
    public function setStrip(string $channelId, array $updates): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame([
            'op' => 'audio_strip_set',
            'channel_id' => $channelId,
            'updates' => $updates,
        ]))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @param array<string, mixed> $updates
     * @return PromiseInterface<array<string, mixed>>
     */
    public function setBus(string $busId, array $updates): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame([
            'op' => 'audio_bus_set',
            'bus_id' => $busId,
            'updates' => $updates,
        ]))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function setRoute(
        string $stripId,
        string $busId,
        bool $enabled,
        float $sendGainDb = 0.0,
        bool $preFader = false,
    ): PromiseInterface {
        return $this->transport->sendFrame(new Frame([
            'op' => 'audio_route_set',
            'strip_id' => $stripId,
            'bus_id' => $busId,
            'enabled' => $enabled,
            'send_gain_db' => $sendGainDb,
            'pre_fader' => $preFader,
        ]))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function setMixMinus(string $busId, ?string $excludeStripId): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame([
            'op' => 'audio_mix_minus',
            'bus_id' => $busId,
            'exclude_strip_id' => $excludeStripId,
        ]))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @param array<string, mixed> $config
     * @return PromiseInterface<array<string, mixed>>
     */
    public function createChannel(string $kind, array $config): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame([
            'op' => 'audio_channel_create',
            'kind' => $kind,
            'config' => $config,
        ]))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function deleteChannel(string $kind, string $channelId): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame([
            'op' => 'audio_channel_delete',
            'kind' => $kind,
            'channel_id' => $channelId,
        ]))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function listScenes(): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame(['op' => 'audio_scene_list']))
            ->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function saveScene(string $name): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame([
            'op' => 'audio_scene_save',
            'name' => $name,
        ]))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function loadScene(string $name): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame([
            'op' => 'audio_scene_load',
            'name' => $name,
        ]))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @param list<string> $trackIds
     * @return PromiseInterface<array<string, mixed>>
     */
    public function startRecording(
        string $sessionName,
        array $trackIds = ['B3'],
        int $sampleRateHz = 48_000,
        int $channels = 2,
        AudioSampleFormat $format = AudioSampleFormat::S16le,
    ): PromiseInterface {
        return $this->transport->sendFrame(new Frame([
            'op' => 'audio_record_start',
            'session_name' => $sessionName,
            'tracks' => $trackIds,
            'sample_rate_hz' => $sampleRateHz,
            'channels' => $channels,
            'format' => $format->value,
        ]))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function stopRecording(): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame(['op' => 'audio_record_stop']))
            ->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function openStream(
        string $deviceId,
        string $direction = 'read',
        AudioSampleFormat $codec = AudioSampleFormat::ImaAdpcm,
        int $sampleRateHz = 48_000,
        int $channels = 2,
        ?int $bitrateKbps = null,
    ): PromiseInterface {
        $header = [
            'op' => 'audio_stream_open',
            'device_id' => $deviceId,
            'direction' => $direction,
            'codec' => $codec->value,
            'sample_rate_hz' => $sampleRateHz,
            'channels' => $channels,
        ];
        if ($bitrateKbps !== null) {
            $header['bitrate_kbps'] = $bitrateKbps;
        }

        return $this->transport->sendFrame(new Frame($header))
            ->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function closeStream(int $streamId): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame([
            'op' => 'audio_stream_close',
            'stream_id' => $streamId,
        ]))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<Frame>
     */
    public function readAudio(
        string $deviceId,
        int $frameCount = 480,
        int $sampleRateHz = 48_000,
        int $channels = 2,
        AudioSampleFormat $codec = AudioSampleFormat::ImaAdpcm,
        ?int $bitrateKbps = null,
    ): PromiseInterface {
        $header = [
            'op' => 'audio_read',
            'device_id' => $deviceId,
            'frame_count' => $frameCount,
            'sample_rate_hz' => $sampleRateHz,
            'channels' => $channels,
            'codec' => $codec->value,
        ];
        if ($bitrateKbps !== null) {
            $header['bitrate_kbps'] = $bitrateKbps;
        }

        return $this->transport->sendFrame(new Frame($header));
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function writeAudio(
        string $deviceId,
        string $payloadBytes,
        int $sampleRateHz = 48_000,
        int $channels = 2,
        AudioSampleFormat $codec = AudioSampleFormat::ImaAdpcm,
        int $frameCount = 0,
        ?int $bitrateKbps = null,
    ): PromiseInterface {
        $header = [
            'op' => 'audio_write',
            'device_id' => $deviceId,
            'sample_rate_hz' => $sampleRateHz,
            'channels' => $channels,
            'codec' => $codec->value,
            'frame_count' => $frameCount,
        ];
        if ($bitrateKbps !== null) {
            $header['bitrate_kbps'] = $bitrateKbps;
        }

        return $this->transport->sendFrame(new Frame($header, $payloadBytes))
            ->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<void>
     */
    public function sendAudioDatagram(AudioFrame $frame): PromiseInterface
    {
        if (!$this->transport instanceof UdpTransportClient) {
            throw new RuntimeException('RMAD binary audio datagrams require UdpTransportClient.');
        }

        return $this->transport->sendDatagram(AudioPacketCodec::encode($frame));
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function panicMute(): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame(['op' => 'audio_panic_mute']))
            ->then(static fn (Frame $r): array => $r->header);
    }
}
