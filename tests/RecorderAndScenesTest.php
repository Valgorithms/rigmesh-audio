<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Tests;

use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Valgorithms\Rigmesh\Audio\Dsp\AudioMixerEngine;
use Valgorithms\Rigmesh\Audio\Model\AudioSampleFormat;
use Valgorithms\Rigmesh\Audio\Recording\WavRecorder;
use Valgorithms\Rigmesh\Audio\Scene\AudioSceneManager;

final class RecorderAndScenesTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-audio-test-' . bin2hex(random_bytes(6));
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

    public function testWavRecorderMultiTrackS16AndFloatHeaders(): void
    {
        $root = $this->tmpDir . DIRECTORY_SEPARATOR . 'rec';
        $rec = new WavRecorder($root);

        $status = $rec->start('take-1', ['B1', 'B3'], 48_000, 2, AudioSampleFormat::S16le);
        self::assertTrue($status['active']);
        $frames = $rec->writeFloats('B1', array_fill(0, 480 * 2, 0.25));
        $rec->writeFloats('B3', array_fill(0, 240 * 2, -0.25));
        self::assertSame(480, $frames);
        $summary = $rec->stop();

        self::assertFalse($summary['active']);
        self::assertSame(44 + 480 * 4, $summary['tracks']['B1']['file_bytes']);
        self::assertSame(44 + 240 * 4, $summary['tracks']['B3']['file_bytes']);

        $b1Path = $rec->resolveTrackPathForRead('take-1/B1.wav');
        $bytes = (string) file_get_contents($b1Path);
        self::assertSame('RIFF', substr($bytes, 0, 4));
        self::assertSame('WAVE', substr($bytes, 8, 4));
        /** @var array<string, int> $hdr */
        $hdr = unpack('Vriff/a4wave/a4fmt/Vfmtsize/vaudiofmt/vch/Vsr/Vbr/vba/vbps/a4data/Vdatasize', substr($bytes, 4, 40));
        self::assertSame(1, $hdr['audiofmt']); // PCM
        self::assertSame(16, $hdr['bps']);
        self::assertSame(48_000, $hdr['sr']);
        self::assertSame(2, $hdr['ch']);
        self::assertSame(480 * 4, $hdr['datasize']);
        self::assertSame(36 + 480 * 4, $hdr['riff']);

        // 32-bit IEEE float format.
        $rec->start('take-f32', ['B3'], 48_000, 2, AudioSampleFormat::F32le);
        $rec->writeFloats('B3', array_fill(0, 100 * 2, 0.5));
        $rec->stop();
        $f32Bytes = (string) file_get_contents($rec->resolveTrackPathForRead('take-f32/B3.wav'));
        /** @var array<string, int> $fhdr */
        $fhdr = unpack('vaudiofmt/vch/Vsr/Vbr/vba/vbps/a4data/Vdatasize', substr($f32Bytes, 20, 24));
        self::assertSame(3, $fhdr['audiofmt']); // IEEE float
        self::assertSame(32, $fhdr['bps']);
        self::assertSame(100 * 8, $fhdr['datasize']);
    }

    public function testWavRecorderBlocksTraversalAndSymlinks(): void
    {
        $root = $this->tmpDir . DIRECTORY_SEPARATOR . 'rec-jail';
        $outside = $this->tmpDir . DIRECTORY_SEPARATOR . 'outside';
        mkdir($outside, 0750, true);
        $rec = new WavRecorder($root);

        try {
            $rec->start('../escape', ['B3']);
            self::fail('Expected traversal session name to be rejected.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        if (function_exists('symlink')) {
            $linkDir = $root . DIRECTORY_SEPARATOR . 'sym-session';
            if (@symlink($outside, $linkDir)) {
                try {
                    $rec->start('sym-session', ['B3']);
                    self::fail('Expected symlink session directory to be refused.');
                } catch (RuntimeException) {
                    self::assertTrue(true);
                }
            }
        }
    }

    public function testAudioSceneManagerBuiltinsAtomicRoundTripAndSafety(): void
    {
        $dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'scenes';
        $outside = $this->tmpDir . DIRECTORY_SEPARATOR . 'outside-scene.json';
        file_put_contents($outside, '{}');

        $mgr = new AudioSceneManager($dir);
        $names = array_column($mgr->listScenes(), 'name');
        foreach (['streaming', 'gaming', 'podcast', 'discord-call', 'privacy-mute'] as $builtin) {
            self::assertContains($builtin, $names);
        }

        $mixer = AudioMixerEngine::createDefaultStudio();
        $mgr->applyScene('privacy-mute', $mixer);
        self::assertTrue($mixer->isMasterMuted());
        self::assertTrue($mixer->getStrip('IN1')?->muted ?? false);

        $mgr->applyScene('streaming', $mixer);
        self::assertFalse($mixer->isMasterMuted());
        self::assertSame('streaming', $mixer->activeScene());

        $mixer->updateStrip('VIRT4', ['gain_db' => -9.5]);
        $saved = $mgr->saveScene('my-show_01', $mixer);
        self::assertSame('my-show_01', $saved['name']);

        $fresh = AudioMixerEngine::createDefaultStudio();
        $mgr->applyScene('my-show_01', $fresh);
        self::assertEqualsWithDelta(-9.5, $fresh->getStrip('VIRT4')?->gainDb ?? 0.0, 0.01);
        self::assertTrue($mgr->deleteScene('my-show_01'));

        try {
            $mgr->deleteScene('streaming');
            self::fail('Expected built-in delete to be rejected.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            $mgr->saveScene('../bad', $mixer);
            self::fail('Expected traversal scene name to be rejected.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        if (function_exists('symlink')) {
            $link = $dir . DIRECTORY_SEPARATOR . 'sym-scene.json';
            if (@symlink($outside, $link)) {
                $this->expectException(RuntimeException::class);
                $mgr->loadScene('sym-scene');
            }
        }
    }
}
