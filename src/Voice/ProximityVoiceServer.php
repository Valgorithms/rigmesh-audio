<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Voice;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;
use Throwable;
use Valgorithms\Rigmesh\Audio\Codec\AudioPacketCodec;

/**
 * ReactPHP TCP streaming server exposing {@see ProximityVoiceRouter}.
 *
 * Wire protocol shared with civ13-voice.exe:
 *   1. Handshake line (<= 512 bytes, 5s timeout):
 *        HELLO <world> <user_id> <channel> <token>\n
 *      where <channel> is proximity|radio|team|all (or p|r|t|*).
 *      Response:
 *        OK <stream_id>\n
 *      or:
 *        ERR <reason>\n  (connection closed immediately)
 *   2. Binary streaming frames (both directions):
 *        [4B uint32 BE len] [1B channel byte 'p'|'r'|'t'] [len-1 bytes RMAD v1]
 *
 * Zero audio or tokens are logged. Revoked or expired sessions are dropped
 * immediately on each frame and by a 5-second periodic lease tick timer.
 */
final class ProximityVoiceServer
{
    public const int MAX_HANDSHAKE_BYTES = 512;
    public const int MAX_FRAME_BYTES = 65_600;
    public const float HANDSHAKE_TIMEOUT_SECONDS = 5.0;
    public const float TICK_INTERVAL_SECONDS = 5.0;

    private readonly LoopInterface $loop;
    private ?SocketServer $server = null;
    private ?TimerInterface $tickTimer = null;

    /** @var array<int, array{conn: ConnectionInterface, world: string, user_id: string, channel: string, stream_id: int, buffer: string}> */
    private array $clients = [];

    public function __construct(
        public readonly ProximityVoiceRouter $router,
        ?LoopInterface $loop = null,
    ) {
        $this->loop = $loop ?? Loop::get();
    }

    public function listen(string $uri = '127.0.0.1:0'): string
    {
        if ($this->server !== null) {
            return (string) $this->server->getAddress();
        }
        $server = new SocketServer($uri, [], $this->loop);
        $server->on('connection', function (ConnectionInterface $conn): void {
            $this->handleConnection($conn);
        });
        $this->server = $server;
        $this->tickTimer = $this->loop->addPeriodicTimer(
            self::TICK_INTERVAL_SECONDS,
            function (): void {
                $this->pruneExpired();
            },
        );

        return (string) $server->getAddress();
    }

    public function address(): ?string
    {
        return $this->server?->getAddress();
    }

    public function close(): void
    {
        if ($this->tickTimer !== null) {
            $this->loop->cancelTimer($this->tickTimer);
            $this->tickTimer = null;
        }
        foreach ($this->clients as $entry) {
            $entry['conn']->close();
        }
        $this->clients = [];
        if ($this->server !== null) {
            $this->server->close();
            $this->server = null;
        }
    }

    public function pruneExpired(): int
    {
        $expired = $this->router->tick();
        if ($expired === []) {
            return 0;
        }
        $lookup = [];
        foreach ($expired as $item) {
            $lookup[$item['world'] . "\0" . $item['user_id']] = true;
        }
        $closed = 0;
        foreach ($this->clients as $id => $entry) {
            if (isset($lookup[$entry['world'] . "\0" . $entry['user_id']])) {
                $entry['conn']->end();
                unset($this->clients[$id]);
                $closed++;
            }
        }

        return $closed;
    }

    /**
     * Disconnect any active socket for a revoked user immediately.
     */
    public function disconnectUser(string $world, string $userId): int
    {
        $closed = 0;
        foreach ($this->clients as $id => $entry) {
            if ($entry['world'] === $world && $entry['user_id'] === $userId) {
                $entry['conn']->end();
                unset($this->clients[$id]);
                $closed++;
            }
        }

        return $closed;
    }

    private function handleConnection(ConnectionInterface $conn): void
    {
        $connId = spl_object_id($conn);
        $authenticated = false;
        $buffer = '';

        $handshakeTimer = $this->loop->addTimer(
            self::HANDSHAKE_TIMEOUT_SECONDS,
            function () use (&$authenticated, $conn): void {
                if (!$authenticated) {
                    $conn->end("ERR handshake_timeout\n");
                }
            },
        );

        $conn->on('data', function (string $chunk) use ($conn, $connId, &$authenticated, &$buffer, $handshakeTimer): void {
            if (!$authenticated) {
                $buffer .= $chunk;
                $nl = strpos($buffer, "\n");
                if ($nl === false) {
                    if (strlen($buffer) > self::MAX_HANDSHAKE_BYTES) {
                        $this->loop->cancelTimer($handshakeTimer);
                        $conn->end("ERR handshake_too_large\n");
                    }

                    return;
                }
                $this->loop->cancelTimer($handshakeTimer);
                $line = trim(substr($buffer, 0, $nl));
                $rest = substr($buffer, $nl + 1);
                $buffer = '';

                $auth = $this->parseAndAuthHello($line);
                if ($auth === null) {
                    $conn->end("ERR unauthorized\n");

                    return;
                }
                $authenticated = true;
                $this->clients[$connId] = [
                    'conn' => $conn,
                    'world' => $auth['world'],
                    'user_id' => $auth['user_id'],
                    'channel' => $auth['channel'],
                    'stream_id' => $auth['stream_id'],
                    'buffer' => $rest,
                ];
                $conn->write("OK {$auth['stream_id']}\n");
                if ($rest !== '') {
                    $this->drainFrames($connId);
                }

                return;
            }

            if (!isset($this->clients[$connId])) {
                return;
            }
            $this->clients[$connId]['buffer'] .= $chunk;
            $this->drainFrames($connId);
        });

        $conn->on('close', function () use ($connId, $handshakeTimer): void {
            $this->loop->cancelTimer($handshakeTimer);
            unset($this->clients[$connId]);
        });
    }

    /**
     * @return array{world: string, user_id: string, channel: string, stream_id: int}|null
     */
    private function parseAndAuthHello(string $line): ?array
    {
        if (strlen($line) > self::MAX_HANDSHAKE_BYTES) {
            return null;
        }
        $parts = explode(' ', $line);
        if (count($parts) !== 5 || $parts[0] !== 'HELLO') {
            return null;
        }
        [, $world, $userId, $channel, $token] = $parts;
        $ch = strtolower($channel);
        if ($ch === 'all' || $ch === '*') {
            $normalizedChannel = 'all';
        } else {
            try {
                $normalizedChannel = ProximityVoiceRouter::normalizeChannel($ch);
            } catch (Throwable) {
                return null;
            }
        }
        $streamId = $this->router->authenticate($world, $userId, $token);
        if ($streamId === null) {
            return null;
        }

        return [
            'world' => $world,
            'user_id' => $userId,
            'channel' => $normalizedChannel,
            'stream_id' => $streamId,
        ];
    }

    private function drainFrames(int $connId): void
    {
        if (!isset($this->clients[$connId])) {
            return;
        }
        $entry = &$this->clients[$connId];
        while (strlen($entry['buffer']) >= 4) {
            /** @var array{len: int} $hdr */
            $hdr = unpack('Nlen', substr($entry['buffer'], 0, 4));
            $len = (int) $hdr['len'];
            if ($len < 1 + AudioPacketCodec::HEADER_BYTES || $len > self::MAX_FRAME_BYTES) {
                $entry['conn']->end();
                unset($this->clients[$connId]);

                return;
            }
            if (strlen($entry['buffer']) < 4 + $len) {
                return;
            }
            $chByte = $entry['buffer'][4];
            $rmad = substr($entry['buffer'], 5, $len - 1);
            $entry['buffer'] = substr($entry['buffer'], 4 + $len);

            try {
                $channel = ProximityVoiceRouter::normalizeChannel($chByte);
                $frame = AudioPacketCodec::decode($rmad);
            } catch (Throwable) {
                continue;
            }

            $routed = $this->router->routeFrame($entry['world'], $entry['user_id'], $frame, $channel);
            if ($routed === []) {
                continue;
            }
            foreach ($this->clients as $target) {
                if ($target['world'] !== $entry['world']) {
                    continue;
                }
                if (!isset($routed[$target['user_id']])) {
                    continue;
                }
                if ($target['channel'] !== 'all' && $target['channel'] !== $channel) {
                    continue;
                }
                $packet = $routed[$target['user_id']];
                $target['conn']->write(pack('N', 1 + strlen($packet)) . $chByte . $packet);
            }
        }
    }
}
