<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Voice;

use Closure;
use InvalidArgumentException;
use Valgorithms\Rigmesh\Audio\Codec\AudioPacketCodec;
use Valgorithms\Rigmesh\Audio\Dsp\BiquadFilter;
use Valgorithms\Rigmesh\Audio\Dsp\BrickwallLimiter;
use Valgorithms\Rigmesh\Audio\Dsp\ImaAdpcmCodec;
use Valgorithms\Rigmesh\Audio\Dsp\PcmMath;
use Valgorithms\Rigmesh\Audio\Model\AudioFrame;
use Valgorithms\Rigmesh\Audio\Model\AudioSampleFormat;

/**
 * Server-authoritative proximity, radio, team, and occlusion voice router.
 *
 * Enforces audience confidentiality on the wire: audio frames are scaled,
 * low-pass filtered when occluded, limited, and re-encoded solely for
 * authorized listeners in the server's active hearing matrix. Unauthorized,
 * out-of-range, dead, observer, wrong-radio-frequency, expired, or revoked
 * participants receive zero bytes. Never logs audio content or session tokens.
 */
final class ProximityVoiceRouter
{
    public const int LEASE_SECONDS = 45;
    public const int MAX_MEMBERS = 500;
    public const int MAX_EDGES = 4096;
    public const int MAX_TTL_SECONDS = 86_400;

    public const string CHANNEL_PROXIMITY = 'proximity';
    public const string CHANNEL_RADIO = 'radio';
    public const string CHANNEL_TEAM = 'team';

    /** @var Closure(): int */
    private readonly Closure $clock;

    private int $nextStreamId = 1;
    private int $routedFrames = 0;
    private int $deliveredPackets = 0;
    private int $droppedFrames = 0;

    /**
     * @var array<string, array{
     *     gen: int,
     *     last_roster_at: int,
     *     members: array<string, array{ckey: string, team: string}>,
     *     edges: array<string, array<string, array<string, array{gain: int, muffle: int}>>>,
     *     sessions: array<string, array{ckey: string, user_id: string, stream_id: int, token_hash: string, expires_at: int, revoked: bool}>,
     * }>
     */
    private array $worlds = [];

    /** @var array<string, array{filters: list<BiquadFilter>, sample_rate: int, cutoff: float, limiter: BrickwallLimiter, adpcm: ImaAdpcmCodec}> */
    private array $pairDsp = [];

    /**
     * @param (Closure(): int)|null $clock unix-seconds clock for deterministic testing
     */
    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public static function normalizeChannel(string $channel): string
    {
        return match (strtolower(trim($channel))) {
            'p', 'proximity' => self::CHANNEL_PROXIMITY,
            'r', 'radio' => self::CHANNEL_RADIO,
            't', 'team' => self::CHANNEL_TEAM,
            default => throw new InvalidArgumentException("Unsupported voice channel '{$channel}'."),
        };
    }

    public static function channelByte(string $channel): string
    {
        return match (self::normalizeChannel($channel)) {
            self::CHANNEL_PROXIMITY => 'p',
            self::CHANNEL_RADIO => 'r',
            self::CHANNEL_TEAM => 't',
        };
    }

    /**
     * Apply an authoritative world roster and hearing matrix.
     *
     * Stale generations (strictly less than the world's current gen) are ignored
     * without extending the world-silence lease. Members absent from the new
     * roster are revoked immediately with zero grace.
     *
     * @param list<array<string, mixed>> $members [{ckey, user_id, team?}, ...]
     * @param list<array<string, mixed>> $matrix  [{s|speaker, l|listener, g|gain, m|muffle?, c|channel?}, ...]
     * @return array{accepted: bool, reason?: string, world: string, gen: int, members: int, edges: int, revoked: list<string>}
     */
    public function applyRoster(string $world, array $members, array $matrix, int $gen): array
    {
        self::assertWorldName($world);
        if ($gen < 0) {
            throw new InvalidArgumentException('Roster generation must be non-negative.');
        }
        if (count($members) > self::MAX_MEMBERS) {
            throw new InvalidArgumentException('Roster exceeds maximum of ' . self::MAX_MEMBERS . ' members.');
        }
        if (count($matrix) > self::MAX_EDGES) {
            throw new InvalidArgumentException('Hearing matrix exceeds maximum of ' . self::MAX_EDGES . ' edges.');
        }

        $now = ($this->clock)();
        $existing = $this->worlds[$world] ?? null;
        if ($existing !== null && $gen < $existing['gen']) {
            return [
                'accepted' => false,
                'reason' => 'stale_generation',
                'world' => $world,
                'gen' => $existing['gen'],
                'members' => count($existing['members']),
                'edges' => self::countEdges($existing['edges']),
                'revoked' => [],
            ];
        }

        $cleanMembers = [];
        foreach ($members as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException('Roster member entry must be an array.');
            }
            $ckey = self::assertIdentifier((string) ($row['ckey'] ?? ''), 'ckey');
            $userId = self::assertUserId((string) ($row['user_id'] ?? ''));
            $team = (string) ($row['team'] ?? '');
            if (strlen($team) > 64 || preg_match('/[\x00-\x1F\x7F]/', $team) === 1) {
                throw new InvalidArgumentException('Invalid team label.');
            }
            $cleanMembers[$userId] = ['ckey' => $ckey, 'team' => $team];
        }

        $cleanEdges = [];
        $edgeCount = 0;
        foreach ($matrix as $edge) {
            if (!is_array($edge)) {
                throw new InvalidArgumentException('Matrix edge entry must be an array.');
            }
            $speaker = self::assertUserId((string) ($edge['s'] ?? $edge['speaker'] ?? ''));
            $listener = self::assertUserId((string) ($edge['l'] ?? $edge['listener'] ?? ''));
            if ($speaker === $listener) {
                continue; // strict mix-minus: never route speaker to self
            }
            if (!isset($cleanMembers[$speaker]) || !isset($cleanMembers[$listener])) {
                continue; // fail-closed: drop edges referencing non-roster users
            }
            $gain = (int) ($edge['g'] ?? $edge['gain'] ?? 0);
            $muffle = (int) ($edge['m'] ?? $edge['muffle'] ?? 0);
            $channel = self::normalizeChannel((string) ($edge['c'] ?? $edge['channel'] ?? self::CHANNEL_PROXIMITY));
            if ($gain < 0 || $gain > 100 || $muffle < 0 || $muffle > 100) {
                throw new InvalidArgumentException('Matrix gain and muffle must be within 0..100.');
            }
            if ($gain === 0) {
                continue;
            }
            $cleanEdges[$speaker][$listener][$channel] = ['gain' => $gain, 'muffle' => $muffle];
            $edgeCount++;
        }

        $sessions = $existing['sessions'] ?? [];
        $revoked = [];
        foreach (array_keys($sessions) as $userId) {
            if (!isset($cleanMembers[(string) $userId])) {
                unset($sessions[$userId]);
                $this->clearPairDsp($world, (string) $userId);
                $revoked[] = (string) $userId;
            }
        }

        $this->worlds[$world] = [
            'gen' => $gen,
            'last_roster_at' => $now,
            'members' => $cleanMembers,
            'edges' => $cleanEdges,
            'sessions' => $sessions,
        ];

        return [
            'accepted' => true,
            'world' => $world,
            'gen' => $gen,
            'members' => count($cleanMembers),
            'edges' => $edgeCount,
            'revoked' => $revoked,
        ];
    }

    /**
     * Grant or rotate an authenticated voice session token for a roster member.
     * Stores only the SHA-256 hash of the token.
     *
     * @return array{world: string, user_id: string, ckey: string, stream_id: int, expires_at: int}
     */
    public function grantSession(
        string $world,
        string $ckey,
        string $userId,
        string $sessionToken,
        int $ttlSeconds = 300,
    ): array {
        self::assertWorldName($world);
        $ckey = self::assertIdentifier($ckey, 'ckey');
        $userId = self::assertUserId($userId);
        if (strlen($sessionToken) < 16 || strlen($sessionToken) > 256) {
            throw new InvalidArgumentException('Session token must be 16..256 bytes.');
        }

        $now = ($this->clock)();
        $ttl = max(1, min(self::MAX_TTL_SECONDS, $ttlSeconds));
        $expiresAt = $now + $ttl;
        $streamId = $this->nextStreamId++;

        if (!isset($this->worlds[$world])) {
            $this->worlds[$world] = [
                'gen' => 0,
                'last_roster_at' => $now,
                'members' => [],
                'edges' => [],
                'sessions' => [],
            ];
        }

        $this->worlds[$world]['sessions'][$userId] = [
            'ckey' => $ckey,
            'user_id' => $userId,
            'stream_id' => $streamId,
            'token_hash' => hash('sha256', $sessionToken),
            'expires_at' => $expiresAt,
            'revoked' => false,
        ];

        return [
            'world' => $world,
            'user_id' => $userId,
            'ckey' => $ckey,
            'stream_id' => $streamId,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Verify a client's session token in constant time. Returns stream_id or null.
     */
    public function authenticate(string $world, string $userId, string $sessionToken): ?int
    {
        $this->tick();
        $state = $this->worlds[$world] ?? null;
        if ($state === null) {
            return null;
        }
        $session = $state['sessions'][$userId] ?? null;
        if ($session === null || $session['revoked'] || $session['expires_at'] <= ($this->clock)()) {
            return null;
        }
        if (!isset($state['members'][$userId])) {
            return null;
        }
        $candidate = hash('sha256', $sessionToken);
        if (!hash_equals($session['token_hash'], $candidate)) {
            return null;
        }

        return $session['stream_id'];
    }

    /**
     * Immediately revoke a member with zero grace, clearing session, edges, and DSP state.
     */
    public function revokeMember(string $world, string $userId): bool
    {
        if (!isset($this->worlds[$world])) {
            return false;
        }
        $existed = isset($this->worlds[$world]['members'][$userId])
            || isset($this->worlds[$world]['sessions'][$userId]);

        unset($this->worlds[$world]['members'][$userId], $this->worlds[$world]['sessions'][$userId], $this->worlds[$world]['edges'][$userId]);
        foreach ($this->worlds[$world]['edges'] as $speaker => $listeners) {
            if (isset($listeners[$userId])) {
                unset($this->worlds[$world]['edges'][$speaker][$userId]);
                if ($this->worlds[$world]['edges'][$speaker] === []) {
                    unset($this->worlds[$world]['edges'][$speaker]);
                }
            }
        }
        $this->clearPairDsp($world, $userId);

        return $existed;
    }

    /**
     * Expire stale worlds (past LEASE_SECONDS without a valid roster refresh)
     * and expired member sessions fail-closed.
     *
     * @return list<array{world: string, user_id: string, reason: string}>
     */
    public function tick(): array
    {
        $now = ($this->clock)();
        $expired = [];
        foreach (array_keys($this->worlds) as $world) {
            $state = $this->worlds[$world];
            if ($now - $state['last_roster_at'] > self::LEASE_SECONDS) {
                foreach (array_keys($state['sessions']) as $userId) {
                    $expired[] = ['world' => $world, 'user_id' => (string) $userId, 'reason' => 'world_lease_expired'];
                }
                unset($this->worlds[$world]);
                $this->clearWorldDsp($world);
                continue;
            }
            foreach ($state['sessions'] as $userId => $session) {
                if ($session['revoked'] || $session['expires_at'] <= $now) {
                    unset($this->worlds[$world]['sessions'][$userId]);
                    $this->clearPairDsp($world, (string) $userId);
                    $expired[] = [
                        'world' => $world,
                        'user_id' => (string) $userId,
                        'reason' => $session['revoked'] ? 'revoked' : 'session_expired',
                    ];
                }
            }
        }

        return $expired;
    }

    /**
     * Route one speaker audio frame solely to authorized listeners for $channel.
     *
     * Returns [listenerUserId => encoded RMAD v1 packet bytes]. Unauthorized,
     * self, out-of-range, wrong-channel, revoked, or expired listeners are omitted.
     *
     * @return array<string, string>
     */
    public function routeFrame(
        string $world,
        string $speakerUserId,
        AudioFrame $frame,
        string $channel = self::CHANNEL_PROXIMITY,
    ): array {
        $channel = self::normalizeChannel($channel);
        $this->tick();

        $state = $this->worlds[$world] ?? null;
        if ($state === null) {
            $this->droppedFrames++;

            return [];
        }
        if (!isset($state['members'][$speakerUserId]) || !isset($state['sessions'][$speakerUserId])) {
            $this->droppedFrames++;

            return [];
        }
        $listenerEdges = $state['edges'][$speakerUserId] ?? [];
        if ($listenerEdges === []) {
            return [];
        }
        if ($frame->channels < 1 || $frame->channels > AudioPacketCodec::MAX_CHANNELS) {
            $this->droppedFrames++;

            return [];
        }

        $floats = $this->decodeToFloats($frame);
        if ($floats === null) {
            $this->droppedFrames++;

            return [];
        }

        $out = [];
        foreach ($listenerEdges as $listenerId => $channels) {
            $listenerId = (string) $listenerId;
            if ($listenerId === $speakerUserId) {
                continue;
            }
            $edge = $channels[$channel] ?? null;
            if ($edge === null || $edge['gain'] <= 0) {
                continue;
            }
            if (!isset($state['members'][$listenerId]) || !isset($state['sessions'][$listenerId])) {
                continue;
            }

            $processed = $this->applyMixAndOcclusion(
                $world,
                $speakerUserId,
                $listenerId,
                $channel,
                $floats,
                $frame->sampleRateHz,
                $frame->channels,
                $edge['gain'],
                $edge['muffle'],
            );
            $encodedPayload = $this->encodeFromFloats(
                $world,
                $speakerUserId,
                $listenerId,
                $channel,
                $processed,
                $frame->codec,
                $frame->channels,
            );
            $outFrame = new AudioFrame(
                streamId: $state['sessions'][$speakerUserId]['stream_id'],
                seq: $frame->seq,
                codec: $frame->codec,
                sampleRateHz: $frame->sampleRateHz,
                channels: $frame->channels,
                frameCount: $frame->frameCount,
                ptsUs: $frame->ptsUs,
                flags: $frame->flags,
                payload: $encodedPayload,
            );
            $out[$listenerId] = AudioPacketCodec::encode($outFrame);
            $this->deliveredPackets++;
        }

        if ($out !== []) {
            $this->routedFrames++;
        }

        return $out;
    }

    /**
     * Summary state for IPC diagnostics (never contains tokens or audio).
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $this->tick();
        $now = ($this->clock)();
        $worlds = [];
        foreach ($this->worlds as $world => $state) {
            $worlds[$world] = [
                'gen' => $state['gen'],
                'lease_remaining_seconds' => max(0, self::LEASE_SECONDS - ($now - $state['last_roster_at'])),
                'members' => count($state['members']),
                'sessions' => count($state['sessions']),
                'edges' => self::countEdges($state['edges']),
            ];
        }

        return [
            'ok' => true,
            'lease_seconds' => self::LEASE_SECONDS,
            'routed_frames' => $this->routedFrames,
            'delivered_packets' => $this->deliveredPackets,
            'dropped_frames' => $this->droppedFrames,
            'worlds' => $worlds,
        ];
    }

    /**
     * @return list<float>|null
     */
    private function decodeToFloats(AudioFrame $frame): ?array
    {
        return match ($frame->codec) {
            AudioSampleFormat::S16le => PcmMath::s16leToFloats($frame->payload),
            AudioSampleFormat::F32le => PcmMath::f32leToFloats($frame->payload),
            AudioSampleFormat::ImaAdpcm => match ($frame->channels) {
                1 => PcmMath::s16leToFloats(ImaAdpcmCodec::decodeMonoBlock($frame->payload, $frame->frameCount > 0 ? $frame->frameCount : null)),
                2 => PcmMath::s16leToFloats(ImaAdpcmCodec::decodeStereoBlock($frame->payload)),
                default => null,
            },
            AudioSampleFormat::Opus => null,
        };
    }

    /**
     * @param list<float> $samples
     * @return list<float>
     */
    private function applyMixAndOcclusion(
        string $world,
        string $speaker,
        string $listener,
        string $channel,
        array $samples,
        int $sampleRateHz,
        int $channels,
        int $gainPercent,
        int $mufflePercent,
    ): array {
        $count = count($samples);
        if ($count === 0) {
            return [];
        }
        $scale = max(0.0, min(1.0, $gainPercent / 100.0));
        $scaled = [];
        foreach ($samples as $s) {
            $scaled[] = $s * $scale;
        }

        $key = "{$world}\0{$speaker}\0{$listener}\0{$channel}";
        if (!isset($this->pairDsp[$key])) {
            $this->pairDsp[$key] = [
                'filters' => [],
                'sample_rate' => $sampleRateHz,
                'cutoff' => 0.0,
                'limiter' => new BrickwallLimiter(),
                'adpcm' => new ImaAdpcmCodec(),
            ];
        }
        $dsp = &$this->pairDsp[$key];

        if ($mufflePercent > 0) {
            $cutoff = max(700.0, min(2400.0, 2400.0 - ($mufflePercent / 100.0) * 1700.0));
            if (count($dsp['filters']) !== $channels || $dsp['sample_rate'] !== $sampleRateHz || abs($dsp['cutoff'] - $cutoff) > 1.0) {
                $dsp['filters'] = [];
                for ($c = 0; $c < $channels; $c++) {
                    $dsp['filters'][] = BiquadFilter::lowPass($sampleRateHz, $cutoff);
                }
                $dsp['sample_rate'] = $sampleRateHz;
                $dsp['cutoff'] = $cutoff;
            }
            for ($i = 0; $i < $count; $i++) {
                $ch = $i % $channels;
                $scaled[$i] = $dsp['filters'][$ch]->processSample($scaled[$i]);
            }
        }

        if ($channels === 1) {
            $stereo = [];
            foreach ($scaled as $s) {
                $stereo[] = $s;
                $stereo[] = $s;
            }
            $limited = $dsp['limiter']->processStereo($stereo, $sampleRateHz);
            $out = [];
            for ($i = 0; $i < count($limited); $i += 2) {
                $out[] = $limited[$i];
            }

            return $out;
        }
        if ($channels === 2) {
            return $dsp['limiter']->processStereo($scaled, $sampleRateHz);
        }

        foreach ($scaled as $i => $s) {
            $scaled[$i] = max(-0.89125, min(0.89125, $s));
        }

        return $scaled;
    }

    /**
     * @param list<float> $samples
     */
    private function encodeFromFloats(
        string $world,
        string $speaker,
        string $listener,
        string $channel,
        array $samples,
        AudioSampleFormat $codec,
        int $channels,
    ): string {
        if ($codec === AudioSampleFormat::F32le) {
            return PcmMath::floatsToF32le($samples);
        }
        $s16 = PcmMath::floatsToS16le($samples);
        if ($codec === AudioSampleFormat::S16le) {
            return $s16;
        }
        if ($codec === AudioSampleFormat::ImaAdpcm) {
            $key = "{$world}\0{$speaker}\0{$listener}\0{$channel}";
            $adpcm = $this->pairDsp[$key]['adpcm'] ??= new ImaAdpcmCodec();

            return $channels === 1 ? $adpcm->encodeMonoBlock($s16) : $adpcm->encodeStereoBlock($s16);
        }

        return $s16;
    }

    private function clearPairDsp(string $world, string $userId): void
    {
        $prefix = $world . "\0";
        foreach (array_keys($this->pairDsp) as $key) {
            if (!str_starts_with($key, $prefix)) {
                continue;
            }
            $parts = explode("\0", $key);
            if (($parts[1] ?? '') === $userId || ($parts[2] ?? '') === $userId) {
                unset($this->pairDsp[$key]);
            }
        }
    }

    private function clearWorldDsp(string $world): void
    {
        $prefix = $world . "\0";
        foreach (array_keys($this->pairDsp) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->pairDsp[$key]);
            }
        }
    }

    /**
     * @param array<string, array<string, array<string, array{gain: int, muffle: int}>>> $edges
     */
    private static function countEdges(array $edges): int
    {
        $count = 0;
        foreach ($edges as $listeners) {
            foreach ($listeners as $channels) {
                $count += count($channels);
            }
        }

        return $count;
    }

    private static function assertWorldName(string $world): void
    {
        if (preg_match('/^[A-Za-z0-9._\/-]{1,80}$/D', $world) !== 1) {
            throw new InvalidArgumentException("Invalid voice world name '{$world}'.");
        }
    }

    private static function assertIdentifier(string $value, string $label): string
    {
        $value = trim($value);
        if (preg_match('/^[a-z0-9_-]{1,32}$/D', $value) !== 1) {
            throw new InvalidArgumentException("Invalid {$label}.");
        }

        return $value;
    }

    private static function assertUserId(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^[A-Za-z0-9:_-]{1,64}$/D', $value) !== 1) {
            throw new InvalidArgumentException('Invalid voice user_id.');
        }

        return $value;
    }
}
