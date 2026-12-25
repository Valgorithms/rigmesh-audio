<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use Valgorithms\Rigmesh\Audio\Codec\AudioPacketCodec;
use Valgorithms\Rigmesh\Audio\Dsp\PcmMath;
use Valgorithms\Rigmesh\Audio\Model\AudioFrame;
use Valgorithms\Rigmesh\Audio\Model\AudioSampleFormat;
use Valgorithms\Rigmesh\Audio\Voice\ProximityVoiceRouter;
use Valgorithms\Rigmesh\Audio\Voice\ProximityVoiceServer;

final class ProximityVoiceRouterTest extends TestCase
{
    private function sineFrame(int $sampleRate = 48_000, int $frames = 480, float $freqHz = 440.0, float $amp = 0.5, int $seq = 1): AudioFrame
    {
        $samples = [];
        for ($i = 0; $i < $frames; $i++) {
            $samples[] = $amp * sin(2.0 * M_PI * $freqHz * $i / $sampleRate);
        }

        return new AudioFrame(
            streamId: 1,
            seq: $seq,
            codec: AudioSampleFormat::S16le,
            sampleRateHz: $sampleRate,
            channels: 1,
            frameCount: $frames,
            ptsUs: $seq * 10_000,
            flags: 0,
            payload: PcmMath::floatsToS16le($samples),
        );
    }

    private function rms(string $encodedRmad): float
    {
        $decoded = AudioPacketCodec::decode($encodedRmad);
        $floats = PcmMath::s16leToFloats($decoded->payload);
        if ($floats === []) {
            return 0.0;
        }
        $sum = 0.0;
        foreach ($floats as $s) {
            $sum += $s * $s;
        }

        return sqrt($sum / count($floats));
    }

    public function testAdversarialReceiverConfidentialityAndMixMinus(): void
    {
        $now = 1_000;
        $router = new ProximityVoiceRouter(static function () use (&$now): int {
            return $now;
        });

        $members = [
            ['ckey' => 'alice', 'user_id' => '1001', 'team' => 'red'],
            ['ckey' => 'bob', 'user_id' => '1002', 'team' => 'red'],
            ['ckey' => 'eve', 'user_id' => '1003', 'team' => 'blue'],
        ];
        $matrix = [
            ['s' => '1001', 'l' => '1002', 'g' => 50, 'm' => 0, 'c' => 'p'],
            // Self-edge must be ignored by strict mix-minus.
            ['s' => '1001', 'l' => '1001', 'g' => 100, 'm' => 0, 'c' => 'p'],
        ];
        $router->applyRoster('tdm', $members, $matrix, 1);
        $router->grantSession('tdm', 'alice', '1001', str_repeat('a', 32));
        $router->grantSession('tdm', 'bob', '1002', str_repeat('b', 32));
        $router->grantSession('tdm', 'eve', '1003', str_repeat('e', 32));

        $frame = $this->sineFrame(amp: 0.6);
        $routed = $router->routeFrame('tdm', '1001', $frame, 'proximity');

        self::assertSame(['1002'], array_map('strval', array_keys($routed)));
        self::assertArrayNotHasKey('1001', $routed);
        self::assertArrayNotHasKey('1003', $routed);

        $rawRms = $this->rms(AudioPacketCodec::encode($frame));
        $bobRms = $this->rms($routed['1002']);
        self::assertGreaterThan(0.1, $bobRms);
        self::assertLessThan($rawRms * 0.65, $bobRms);
    }

    public function testImmediateRevocationAndZeroGrace(): void
    {
        $now = 2_000;
        $router = new ProximityVoiceRouter(static function () use (&$now): int {
            return $now;
        });

        $members = [
            ['ckey' => 'alice', 'user_id' => '1001', 'team' => 'red'],
            ['ckey' => 'bob', 'user_id' => '1002', 'team' => 'red'],
        ];
        $matrix = [
            ['s' => '1001', 'l' => '1002', 'g' => 100, 'm' => 0, 'c' => 'p'],
        ];
        $router->applyRoster('tdm', $members, $matrix, 1);
        $router->grantSession('tdm', 'alice', '1001', str_repeat('a', 32));
        $router->grantSession('tdm', 'bob', '1002', str_repeat('b', 32));

        self::assertArrayHasKey('1002', $router->routeFrame('tdm', '1001', $this->sineFrame(), 'proximity'));
        self::assertTrue($router->revokeMember('tdm', '1002'));
        self::assertSame([], $router->routeFrame('tdm', '1001', $this->sineFrame(seq: 2), 'proximity'));
        self::assertNull($router->authenticate('tdm', '1002', str_repeat('b', 32)));
    }

    public function testWorldSilenceLeaseExpiryAndStaleGenerationReplay(): void
    {
        $now = 5_000;
        $router = new ProximityVoiceRouter(static function () use (&$now): int {
            return $now;
        });

        $members = [
            ['ckey' => 'alice', 'user_id' => '1001'],
            ['ckey' => 'bob', 'user_id' => '1002'],
        ];
        $matrix = [
            ['s' => '1001', 'l' => '1002', 'g' => 100, 'c' => 'p'],
        ];
        $router->applyRoster('tdm', $members, $matrix, 5);
        $router->grantSession('tdm', 'alice', '1001', str_repeat('a', 32));
        $router->grantSession('tdm', 'bob', '1002', str_repeat('b', 32));

        // Stale gen replay must not extend the 45-second lease.
        $now = 5_040;
        $replayed = $router->applyRoster('tdm', $members, $matrix, 4);
        self::assertFalse($replayed['accepted']);
        self::assertSame('stale_generation', $replayed['reason']);

        // Still valid at t = 5045 (45s elapsed).
        $now = 5_045;
        self::assertCount(1, $router->routeFrame('tdm', '1001', $this->sineFrame(), 'proximity'));

        // Expired at t = 5046 (46s > 45s lease).
        $now = 5_046;
        $expired = $router->tick();
        self::assertCount(2, $expired);
        self::assertSame([], $router->routeFrame('tdm', '1001', $this->sineFrame(seq: 2), 'proximity'));
        self::assertNull($router->authenticate('tdm', '1001', str_repeat('a', 32)));
    }

    public function testWallOcclusionMufflingAttenuatesHighFrequencies(): void
    {
        $now = 3_000;
        $router = new ProximityVoiceRouter(static function () use (&$now): int {
            return $now;
        });
        $members = [
            ['ckey' => 'alice', 'user_id' => '1001'],
            ['ckey' => 'clear', 'user_id' => '1002'],
            ['ckey' => 'muffled', 'user_id' => '1003'],
        ];
        $matrix = [
            ['s' => '1001', 'l' => '1002', 'g' => 100, 'm' => 0, 'c' => 'p'],
            ['s' => '1001', 'l' => '1003', 'g' => 100, 'm' => 70, 'c' => 'p'],
        ];
        $router->applyRoster('tdm', $members, $matrix, 1);
        $router->grantSession('tdm', 'alice', '1001', str_repeat('a', 32));
        $router->grantSession('tdm', 'clear', '1002', str_repeat('c', 32));
        $router->grantSession('tdm', 'muffled', '1003', str_repeat('m', 32));

        // 4 kHz tone sits well above the occluded low-pass cutoff (~1210 Hz).
        $highTone = $this->sineFrame(freqHz: 4_000.0, amp: 0.5);
        $router->routeFrame('tdm', '1001', $highTone, 'proximity');
        $routed = $router->routeFrame('tdm', '1001', $this->sineFrame(freqHz: 4_000.0, amp: 0.5, seq: 2), 'proximity');

        $clearRms = $this->rms($routed['1002']);
        $muffledRms = $this->rms($routed['1003']);
        self::assertGreaterThan(0.25, $clearRms);
        self::assertLessThan($clearRms * 0.25, $muffledRms);
    }

    public function testRadioFrequencyChannelIsolation(): void
    {
        $now = 4_000;
        $router = new ProximityVoiceRouter(static function () use (&$now): int {
            return $now;
        });
        $members = [
            ['ckey' => 'alice', 'user_id' => '1001'],
            ['ckey' => 'radio_mate', 'user_id' => '1002'],
            ['ckey' => 'bystander', 'user_id' => '1003'],
        ];
        $matrix = [
            ['s' => '1001', 'l' => '1002', 'g' => 100, 'c' => 'r'],
            ['s' => '1001', 'l' => '1003', 'g' => 100, 'c' => 'p'],
        ];
        $router->applyRoster('tdm', $members, $matrix, 1);
        $router->grantSession('tdm', 'alice', '1001', str_repeat('a', 32));
        $router->grantSession('tdm', 'radio_mate', '1002', str_repeat('r', 32));
        $router->grantSession('tdm', 'bystander', '1003', str_repeat('b', 32));

        $radioRouted = $router->routeFrame('tdm', '1001', $this->sineFrame(), 'radio');
        self::assertSame(['1002'], array_map('strval', array_keys($radioRouted)));

        $proxRouted = $router->routeFrame('tdm', '1001', $this->sineFrame(seq: 2), 'proximity');
        self::assertSame(['1003'], array_map('strval', array_keys($proxRouted)));
    }

    public function testLoopbackServerDeliversOnlyToAuthorizedReceiver(): void
    {
        $loop = Loop::get();
        $now = time();
        $router = new ProximityVoiceRouter(static function () use (&$now): int {
            return $now;
        });
        $router->applyRoster('tdm', [
            ['ckey' => 'alice', 'user_id' => '1001'],
            ['ckey' => 'bob', 'user_id' => '1002'],
            ['ckey' => 'eve', 'user_id' => '1003'],
        ], [
            ['s' => '1001', 'l' => '1002', 'g' => 80, 'm' => 0, 'c' => 'p'],
        ], 1);
        $tokA = str_repeat('a', 32);
        $tokB = str_repeat('b', 32);
        $tokE = str_repeat('e', 32);
        $router->grantSession('tdm', 'alice', '1001', $tokA);
        $router->grantSession('tdm', 'bob', '1002', $tokB);
        $router->grantSession('tdm', 'eve', '1003', $tokE);

        $server = new ProximityVoiceServer($router, $loop);
        $uri = $server->listen('127.0.0.1:0');
        $connector = new Connector(['tls' => false, 'dns' => false], $loop);

        $bobData = '';
        $eveData = '';
        $aliceReady = false;
        $bobReady = false;
        $eveReady = false;
        $conns = [];
        $sent = false;
        $frameBytes = AudioPacketCodec::encode($this->sineFrame(frames: 160, amp: 0.5));
        $wireFrame = pack('N', 1 + strlen($frameBytes)) . 'p' . $frameBytes;

        $maybeSend = static function () use (&$aliceReady, &$bobReady, &$eveReady, &$sent, &$conns, $wireFrame): void {
            if ($aliceReady && $bobReady && $eveReady && !$sent) {
                $sent = true;
                $conns['alice']->write($wireFrame);
            }
        };

        $connectRole = static function (string $role, string $userId, string $token, string &$sink, bool &$readyFlag) use ($connector, $uri, &$conns, $maybeSend): void {
            $connector->connect($uri)->then(static function (ConnectionInterface $conn) use ($role, $userId, $token, &$sink, &$readyFlag, &$conns, $maybeSend): void {
                $conns[$role] = $conn;
                $buf = '';
                $conn->on('data', static function (string $chunk) use (&$buf, &$sink, &$readyFlag, $maybeSend): void {
                    if (!$readyFlag) {
                        $buf .= $chunk;
                        if (($nl = strpos($buf, "\n")) !== false) {
                            $readyFlag = str_starts_with($buf, 'OK ');
                            $sink .= substr($buf, $nl + 1);
                            $maybeSend();
                        }

                        return;
                    }
                    $sink .= $chunk;
                });
                $conn->write("HELLO tdm {$userId} all {$token}\n");
            });
        };

        $aliceSink = '';
        $connectRole('alice', '1001', $tokA, $aliceSink, $aliceReady);
        $connectRole('bob', '1002', $tokB, $bobData, $bobReady);
        $connectRole('eve', '1003', $tokE, $eveData, $eveReady);

        $loop->addTimer(0.4, static function () use ($loop, $server, &$conns): void {
            foreach ($conns as $conn) {
                $conn->close();
            }
            $server->close();
            $loop->stop();
        });
        $loop->run();

        self::assertTrue($aliceReady && $bobReady && $eveReady, 'All clients should authenticate.');
        self::assertSame('', $aliceSink, 'Strict mix-minus: speaker must not receive own audio.');
        self::assertSame('', $eveData, 'Adversarial out-of-range receiver must receive zero bytes.');
        self::assertGreaterThan(37, strlen($bobData), 'Authorized listener must receive mixed RMAD frame.');
        self::assertSame('p', $bobData[4]);
        $decoded = AudioPacketCodec::decode(substr($bobData, 5));
        self::assertSame(160, $decoded->frameCount);
    }
}
