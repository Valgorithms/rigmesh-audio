<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Audio\Dsp\AudioMixerEngine;
use Valgorithms\Rigmesh\Audio\Dsp\BiquadFilter;
use Valgorithms\Rigmesh\Audio\Dsp\BrickwallLimiter;
use Valgorithms\Rigmesh\Audio\Dsp\ChannelDspChain;
use Valgorithms\Rigmesh\Audio\Dsp\DynamicsCompressor;
use Valgorithms\Rigmesh\Audio\Dsp\ImaAdpcmCodec;
use Valgorithms\Rigmesh\Audio\Dsp\NoiseGate;
use Valgorithms\Rigmesh\Audio\Dsp\PcmMath;
use Valgorithms\Rigmesh\Audio\Model\AudioBusState;
use Valgorithms\Rigmesh\Audio\Model\AudioChannelRole;
use Valgorithms\Rigmesh\Audio\Model\AudioDspConfig;
use Valgorithms\Rigmesh\Audio\Model\AudioStripState;
use Valgorithms\Rigmesh\Protocol\Dto\AudioMixerStateDescriptor;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

final class DspAndMixerTest extends TestCase
{
    public function testPcmMathConversionsMeteringPanAndResampling(): void
    {
        $floats = [0.0, 0.5, -0.5, 1.0, -1.0, 0.25];
        $s16 = PcmMath::floatsToS16le($floats);
        self::assertSame(12, strlen($s16));
        $backS16 = PcmMath::s16leToFloats($s16);
        foreach ($floats as $i => $expected) {
            self::assertEqualsWithDelta($expected, $backS16[$i], 0.001);
        }

        $f32 = PcmMath::floatsToF32le($floats);
        self::assertSame(24, strlen($f32));
        $backF32 = PcmMath::f32leToFloats($f32);
        foreach ($floats as $i => $expected) {
            self::assertEqualsWithDelta($expected, $backF32[$i], 1.0e-6);
        }

        self::assertEqualsWithDelta(1.0, PcmMath::dbToLinear(0.0), 1.0e-6);
        self::assertEqualsWithDelta(0.501187, PcmMath::dbToLinear(-6.0), 1.0e-4);
        self::assertSame(PcmMath::FLOOR_DB, PcmMath::linearToDb(0.0));
        self::assertEqualsWithDelta(-6.0206, PcmMath::linearToDb(0.5), 1.0e-3);

        $meter = PcmMath::measureInterleavedStereo([0.5, -0.25, 0.0, 0.25]);
        self::assertFalse($meter->clipping);
        self::assertSame(2, $meter->sampleCount);
        self::assertEqualsWithDelta(PcmMath::linearToDb(0.5), $meter->peakLeftDb, 0.01);
        self::assertEqualsWithDelta(PcmMath::linearToDb(0.25), $meter->peakRightDb, 0.01);

        $clipMeter = PcmMath::measureInterleavedStereo([1.0, 0.0]);
        self::assertTrue($clipMeter->clipping);

        [$lCenter, $rCenter] = PcmMath::constantPowerPan(0.0);
        self::assertEqualsWithDelta($lCenter, $rCenter, 1.0e-6);
        self::assertEqualsWithDelta(1.0, $lCenter * $lCenter + $rCenter * $rCenter, 1.0e-6);

        $src = self::sineStereo(44_100, 441, 440.0, 0.5);
        $resampled = PcmMath::resampleLinear($src, 2, 44_100, 48_000);
        self::assertSame(480 * 2, count($resampled));
    }

    public function testImaAdpcmStereoAndMonoRoundTrip(): void
    {
        $enc = new ImaAdpcmCodec();
        $pcm1 = PcmMath::floatsToS16le(self::sineStereo(48_000, 480, 440.0, 0.6));
        $pcm2 = PcmMath::floatsToS16le(self::sineStereo(48_000, 480, 440.0, 0.6, 480));

        $blk1 = $enc->encodeStereoBlock($pcm1);
        $blk2 = $enc->encodeStereoBlock($pcm2);
        self::assertSame(8 + 480, strlen($blk1));
        self::assertSame(8 + 480, strlen($blk2));

        // Second block header carries non-zero predictor/index state from block 1.
        self::assertNotSame("\x00\x00\x00\x00\x00\x00\x00\x00", substr($blk2, 0, 8));

        $dec1 = ImaAdpcmCodec::decodeStereoBlock($blk1);
        $dec2 = ImaAdpcmCodec::decodeStereoBlock($blk2);
        self::assertSame(strlen($pcm1), strlen($dec1));
        self::assertSame(strlen($pcm2), strlen($dec2));

        $orig = PcmMath::s16leToFloats($pcm1 . $pcm2);
        $reco = PcmMath::s16leToFloats($dec1 . $dec2);
        $sigEnergy = 0.0;
        $errEnergy = 0.0;
        foreach ($orig as $i => $s) {
            $e = $s - $reco[$i];
            $sigEnergy += $s * $s;
            $errEnergy += $e * $e;
        }
        $snrDb = 10.0 * log10($sigEnergy / max(1.0e-12, $errEnergy));
        self::assertGreaterThan(25.0, $snrDb);

        // Mono block test (odd sample count too).
        $monoFloats = [];
        for ($i = 0; $i < 101; $i++) {
            $monoFloats[] = 0.5 * sin(2.0 * M_PI * 500.0 * $i / 48_000.0);
        }
        $monoPcm = PcmMath::floatsToS16le($monoFloats);
        $monoBlock = $enc->encodeMonoBlock($monoPcm);
        self::assertSame(4 + 51, strlen($monoBlock));
        $monoDec = ImaAdpcmCodec::decodeMonoBlock($monoBlock, 101);
        self::assertSame(202, strlen($monoDec));

        $this->expectException(InvalidArgumentException::class);
        ImaAdpcmCodec::decodeStereoBlock("\x00\x01\x02");
    }

    public function testBiquadGateCompressorLimiterAndDspChain(): void
    {
        // HPF attenuates 30 Hz rumble far more than 2 kHz signal.
        $hpfLow = BiquadFilter::highPass(48_000, 200.0);
        $lowOut = [];
        for ($i = 0; $i < 2_400; $i++) {
            $lowOut[] = $hpfLow->processSample(0.8 * sin(2.0 * M_PI * 30.0 * $i / 48_000.0));
        }
        $hpfHigh = BiquadFilter::highPass(48_000, 200.0);
        $highOut = [];
        for ($i = 0; $i < 2_400; $i++) {
            $highOut[] = $hpfHigh->processSample(0.8 * sin(2.0 * M_PI * 2_000.0 * $i / 48_000.0));
        }
        $lowTail = max(array_map('abs', array_slice($lowOut, 1_200)));
        $highTail = max(array_map('abs', array_slice($highOut, 1_200)));
        self::assertLessThan(0.1, $lowTail);
        self::assertGreaterThan(0.7, $highTail);

        // NaN safety.
        $hpfHigh->processSample(NAN);
        self::assertTrue(is_finite($hpfHigh->processSample(0.25)));

        // NoiseGate closes on quiet signal.
        $gate = new NoiseGate();
        $quiet = array_fill(0, 4_800 * 2, 0.0005); // ~ -66 dBFS
        $gated = $gate->processStereo($quiet, 48_000, -40.0, 2.0, 20.0);
        self::assertLessThan(0.0001, abs($gated[count($gated) - 1]));

        // DynamicsCompressor reduces loud signal above threshold.
        $comp = new DynamicsCompressor();
        $loud = self::sineStereo(48_000, 2_400, 1_000.0, 0.8);
        $compOut = $comp->processStereo($loud, 48_000, -20.0, 6.0, 1.0, 50.0, 0.0);
        $tailPeak = PcmMath::measureInterleavedStereo(array_slice($compOut, 2_400))->peakDb;
        self::assertLessThan(-6.0, $tailPeak);

        // BrickwallLimiter strictly holds ceiling.
        $lim = new BrickwallLimiter();
        $hot = array_fill(0, 480 * 2, 3.5);
        $limited = $lim->processStereo($hot, 48_000, -1.0);
        $ceilingLin = PcmMath::dbToLinear(-1.0);
        foreach ($limited as $sample) {
            self::assertLessThanOrEqual($ceilingLin + 1.0e-6, abs($sample));
        }

        // Full chain runs cleanly with every stage enabled.
        $chain = new ChannelDspChain(48_000);
        $cfg = new AudioDspConfig(
            hpfEnabled: true,
            gateEnabled: true,
            eqEnabled: true,
            lowGainDb: 2.0,
            midGainDb: -1.5,
            highGainDb: 2.5,
            compEnabled: true,
            limiterEnabled: true,
            limiterCeilingDb: -1.0,
        );
        $out = $chain->processStereo($loud, $cfg);
        self::assertSame(count($loud), count($out));
        self::assertLessThanOrEqual($ceilingLin + 1.0e-5, max(array_map('abs', $out)));
    }

    public function testMixerDefaultStudioMixMinusPreFaderSoloAndPanicMute(): void
    {
        $mixer = AudioMixerEngine::createDefaultStudio('peer-a', 48_000, 480);

        foreach (['IN1', 'IN2', 'IN3', 'VIRT1', 'VIRT2', 'VIRT3', 'VIRT4', 'NET1', 'NET2', 'SFX1'] as $id) {
            self::assertNotNull($mixer->getStrip($id));
        }
        foreach (['A1', 'A2', 'A3', 'B1', 'B2', 'B3', 'N1'] as $id) {
            self::assertNotNull($mixer->getBus($id));
        }
        self::assertSame('VIRT3', $mixer->getBus('B2')?->mixMinusExcludeStripId);

        // Even forcing setRoute('VIRT3', 'B2', true) keeps mix-minus enforced.
        $forced = $mixer->setRoute('VIRT3', 'B2', true);
        self::assertFalse($forced->enabled);

        $chatTone = self::sineStereo(48_000, 480, 1_000.0, 0.5);
        $out = $mixer->processBlock(['VIRT3' => $chatTone], 480);
        self::assertGreaterThan(-20.0, PcmMath::measureInterleavedStereo($out['B1'])->peakDb);
        self::assertSame(PcmMath::FLOOR_DB, PcmMath::measureInterleavedStereo($out['B2'])->peakDb);

        // Pre-fader vs post-fader send.
        $mixer->addStrip(new AudioStripState('TEST_IN', 'Test', AudioChannelRole::VirtualInput, gainDb: -24.0));
        $mixer->addBus(new AudioBusState('PRE_BUS', 'Pre Bus', AudioChannelRole::VirtualBus));
        $mixer->addBus(new AudioBusState('POST_BUS', 'Post Bus', AudioChannelRole::VirtualBus));
        $mixer->setRoute('TEST_IN', 'PRE_BUS', true, 0.0, preFader: true);
        $mixer->setRoute('TEST_IN', 'POST_BUS', true, 0.0, preFader: false);
        $pfOut = $mixer->processBlock(['TEST_IN' => $chatTone], 480);
        $preDb = PcmMath::measureInterleavedStereo($pfOut['PRE_BUS'])->peakDb;
        $postDb = PcmMath::measureInterleavedStereo($pfOut['POST_BUS'])->peakDb;
        self::assertGreaterThan($postDb + 20.0, $preDb);

        // Strip solo isolates TEST_IN.
        $mixer->updateStrip('TEST_IN', ['solo' => true]);
        $soloOut = $mixer->processBlock(['VIRT3' => $chatTone], 480);
        self::assertSame(PcmMath::FLOOR_DB, PcmMath::measureInterleavedStereo($soloOut['B1'])->peakDb);
        $mixer->updateStrip('TEST_IN', ['solo' => false]);

        // Process PCM16 wrapper + state descriptor round-trip.
        $pcmOut = $mixer->processPcm16Block(['VIRT3' => PcmMath::floatsToS16le($chatTone)], 480);
        self::assertSame(480 * 4, strlen($pcmOut['B1']));

        $desc = $mixer->stateDescriptor(provenance: Provenance::Simulated);
        $restoredDesc = AudioMixerStateDescriptor::fromArray($desc->toArray());
        self::assertSame('peer-a', $restoredDesc->nodePeerId);
        self::assertSame(count($desc->inputs), count($restoredDesc->inputs));

        // Snapshot export / import round-trip.
        $snap = $mixer->exportSnapshot();
        $copy = new AudioMixerEngine();
        $copy->importSnapshot($snap);
        self::assertSame('VIRT3', $copy->getBus('B2')?->mixMinusExcludeStripId);

        // Panic mute silences master, every strip, and every bus.
        $mixer->panicMuteAll();
        self::assertTrue($mixer->isMasterMuted());
        self::assertTrue($mixer->getStrip('IN1')?->muted ?? false);
        self::assertTrue($mixer->getBus('A1')?->muted ?? false);
        $mutedOut = $mixer->processBlock(['VIRT3' => $chatTone], 480);
        self::assertSame(PcmMath::FLOOR_DB, PcmMath::measureInterleavedStereo($mutedOut['B1'])->peakDb);

        self::assertTrue($mixer->removeStrip('TEST_IN'));
        self::assertTrue($mixer->removeBus('PRE_BUS'));
    }

    /**
     * @return list<float>
     */
    private static function sineStereo(int $sr, int $frames, float $freqHz, float $amp, int $offset = 0): array
    {
        $out = [];
        for ($i = 0; $i < $frames; $i++) {
            $s = $amp * sin(2.0 * M_PI * $freqHz * ($i + $offset) / $sr);
            $out[] = $s;
            $out[] = $s;
        }

        return $out;
    }
}
