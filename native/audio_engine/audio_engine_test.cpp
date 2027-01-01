#include "audio_engine_protocol.h"
#include "realtime_mixer.h"

#include <cmath>
#include <cstdint>
#include <cstdio>
#include <cstring>
#include <map>
#include <string>
#include <tuple>
#include <vector>

using namespace rigmesh::audio_engine;

namespace {

int g_failures = 0;

void check(bool cond, const char* expr, int line) {
    if (!cond) {
        std::fprintf(stderr, "FAIL [line %d]: %s\n", line, expr);
        ++g_failures;
    }
}

#define CHECK(expr) check((expr), #expr, __LINE__)

void testImaAdpcmRoundtripAndBounds() {
    std::vector<int16_t> input(kAudioBlockSamples * 2, 0);
    for (size_t i = 0; i < kAudioBlockSamples; ++i) {
        const double t = static_cast<double>(i) / static_cast<double>(kAudioSampleRate);
        input[i * 2] = floatToS16(static_cast<float>(0.5 * std::sin(2.0 * kPi * 440.0 * t)));
        input[i * 2 + 1] = floatToS16(static_cast<float>(0.35 * std::cos(2.0 * kPi * 880.0 * t)));
    }

    ImaAdpcmStereoEncoder enc;
    const auto block1 = enc.encodeBlock(input.data(), kAudioBlockSamples);
    CHECK(block1.size() == kAudioBlockHeaderBytes + kAudioBlockSamples);
    CHECK(block1[3] == 0 && block1[7] == 0);
    CHECK(block1[0] == 0 && block1[1] == 0 && block1[2] == 0); // initial zero predictor/index
    CHECK(block1[4] == 0 && block1[5] == 0 && block1[6] == 0);

    std::vector<int16_t> decoded;
    CHECK(ImaAdpcmStereoDecoder::decodeBlock(block1.data(), block1.size(), decoded));
    CHECK(decoded.size() == input.size());

    double mse = 0.0;
    for (size_t i = 0; i < input.size(); ++i) {
        const double d = static_cast<double>(input[i]) - static_cast<double>(decoded[i]);
        mse += d * d;
    }
    const double rmse = std::sqrt(mse / static_cast<double>(input.size()));
    CHECK(rmse < 1500.0);

    // Continuity into block 2
    const auto block2 = enc.encodeBlock(input.data(), kAudioBlockSamples);
    CHECK(block2.size() == kAudioBlockHeaderBytes + kAudioBlockSamples);
    CHECK(block2[0] != 0 || block2[1] != 0 || block2[2] != 0);
    std::vector<int16_t> decoded2;
    CHECK(ImaAdpcmStereoDecoder::decodeBlock(block2.data(), block2.size(), decoded2));
    CHECK(decoded2.size() == input.size());

    // Bounds checks
    CHECK(!ImaAdpcmStereoDecoder::decodeBlock(nullptr, 16, decoded));
    CHECK(!ImaAdpcmStereoDecoder::decodeBlock(block1.data(), kAudioBlockHeaderBytes - 1, decoded));

    // Index > 88 is clamped cleanly without out-of-bounds read
    std::array<uint8_t, kAudioBlockHeaderBytes + 4> badIdx{};
    badIdx[2] = 255;
    badIdx[6] = 200;
    CHECK(ImaAdpcmStereoDecoder::decodeBlock(badIdx.data(), badIdx.size(), decoded));
    CHECK(decoded.size() == 8);
}

void testRmadHeaderEncodeDecodeAndBounds() {
    RmadHeader hdr{};
    hdr.version = kRmadVersion;
    hdr.codec = kRmadCodecFloat32Le;
    hdr.channels = 6;
    hdr.flags = kRmadFlagSilence | kRmadFlagDiscontinuity;
    hdr.streamId = 0xCAFEBABEu;
    hdr.sequence = 0x12345678u;
    hdr.sampleRate = 96000;
    hdr.frameCount = 960;
    hdr.ptsUs = 0x0102030405060708ULL;
    hdr.payloadLen = 23040;

    const auto encoded = encodeRmadHeader(hdr);
    static_assert(std::tuple_size_v<decltype(encoded)> == 32);
    CHECK(encoded[0] == 'R' && encoded[1] == 'M' && encoded[2] == 'A' && encoded[3] == 'D');
    CHECK(encoded[4] == 1);
    CHECK(encoded[5] == kRmadCodecFloat32Le);
    CHECK(encoded[6] == 6);
    CHECK(encoded[7] == (kRmadFlagSilence | kRmadFlagDiscontinuity));
    CHECK(encoded[8] == 0xCA && encoded[11] == 0xBE);  // stream_id BE
    CHECK(encoded[12] == 0x12 && encoded[15] == 0x78); // seq BE
    CHECK(encoded[20] == 0x03 && encoded[21] == 0xC0); // frame_count 960 BE
    CHECK(encoded[22] == 0x01 && encoded[29] == 0x08); // pts_us 64-bit BE
    CHECK(encoded[30] == 0x5A && encoded[31] == 0x00); // payload_len 23040 BE

    RmadHeader out{};
    CHECK(decodeRmadHeader(encoded.data(), encoded.size(), out));
    CHECK(out.version == hdr.version);
    CHECK(out.codec == hdr.codec);
    CHECK(out.channels == hdr.channels);
    CHECK(out.flags == hdr.flags);
    CHECK(out.streamId == hdr.streamId);
    CHECK(out.sequence == hdr.sequence);
    CHECK(out.sampleRate == hdr.sampleRate);
    CHECK(out.frameCount == hdr.frameCount);
    CHECK(out.ptsUs == hdr.ptsUs);
    CHECK(out.payloadLen == hdr.payloadLen);

    // Invalid bounds & field checks
    CHECK(!decodeRmadHeader(nullptr, 32, out));
    CHECK(!decodeRmadHeader(encoded.data(), 31, out));

    auto mutated = encoded;
    mutated[0] = 'X';
    CHECK(!decodeRmadHeader(mutated.data(), mutated.size(), out));

    mutated = encoded;
    mutated[4] = 2; // version
    CHECK(!decodeRmadHeader(mutated.data(), mutated.size(), out));

    mutated = encoded;
    mutated[5] = 4; // invalid codec (> opus=3)
    CHECK(!decodeRmadHeader(mutated.data(), mutated.size(), out));

    mutated = encoded;
    mutated[6] = 0; // channels
    CHECK(!decodeRmadHeader(mutated.data(), mutated.size(), out));
    mutated[6] = 17;
    CHECK(!decodeRmadHeader(mutated.data(), mutated.size(), out));

    mutated = encoded;
    writeBe32(mutated.data() + 16, 7999);
    CHECK(!decodeRmadHeader(mutated.data(), mutated.size(), out));
    writeBe32(mutated.data() + 16, 384001);
    CHECK(!decodeRmadHeader(mutated.data(), mutated.size(), out));

    // Packet with payload shorter than header.payloadLen must fail
    std::vector<uint8_t> shortPacket(encoded.begin(), encoded.end());
    shortPacket.resize(kRmadHeaderSize + 10, 0);
    CHECK(!decodeRmadHeader(shortPacket.data(), shortPacket.size(), out));
}

void testBase64Roundtrip() {
    const std::pair<const char*, const char*> vectors[] = {
        {"", ""},
        {"f", "Zg=="},
        {"fo", "Zm8="},
        {"foo", "Zm9v"},
        {"foob", "Zm9vYg=="},
        {"fooba", "Zm9vYmE="},
        {"foobar", "Zm9vYmFy"},
    };
    for (const auto& [plain, expected] : vectors) {
        const std::string enc = base64Encode(
            reinterpret_cast<const uint8_t*>(plain), std::strlen(plain));
        CHECK(enc == expected);
        std::vector<uint8_t> dec;
        CHECK(base64Decode(enc, dec));
        CHECK(dec.size() == std::strlen(plain));
        if (!dec.empty()) {
            CHECK(std::memcmp(dec.data(), plain, dec.size()) == 0);
        }
    }

    // All byte values 0..255
    std::vector<uint8_t> allBytes(256);
    for (size_t i = 0; i < 256; ++i) allBytes[i] = static_cast<uint8_t>(i);
    const std::string enc = base64Encode(allBytes.data(), allBytes.size());
    std::vector<uint8_t> dec;
    CHECK(base64Decode(enc, dec));
    CHECK(dec == allBytes);

    // Reject malformed inputs
    CHECK(!base64Decode("abc", dec));
    CHECK(!base64Decode("a", dec));
    CHECK(!base64Decode("ab=c", dec));
    CHECK(!base64Decode("====", dec));
    CHECK(!base64Decode("aa==aaaa", dec));
    CHECK(!base64Decode("ab$d", dec));
}

void testBiquadHighPassAttenuation() {
    constexpr double sr = 48000.0;
    constexpr size_t n = 4800;

    BiquadFilter hpfLow;
    hpfLow.configure(BiquadType::HighPass, sr, 200.0, 0.7071);
    std::vector<float> low(n);
    for (size_t i = 0; i < n; ++i) {
        low[i] = static_cast<float>(0.5 * std::sin(2.0 * kPi * 30.0 * static_cast<double>(i) / sr));
    }
    const MeterSnapshot lowIn = measureFloat(low.data() + n / 2, n / 2);
    hpfLow.processBlock(low.data(), low.size());
    const MeterSnapshot lowOut = measureFloat(low.data() + n / 2, n / 2);
    CHECK((lowIn.rmsDb - lowOut.rmsDb) > 25.0);

    BiquadFilter hpfHigh;
    hpfHigh.configure(BiquadType::HighPass, sr, 200.0, 0.7071);
    std::vector<float> high(n);
    for (size_t i = 0; i < n; ++i) {
        high[i] = static_cast<float>(0.5 * std::sin(2.0 * kPi * 4000.0 * static_cast<double>(i) / sr));
    }
    const MeterSnapshot highIn = measureFloat(high.data() + n / 2, n / 2);
    hpfHigh.processBlock(high.data(), high.size());
    const MeterSnapshot highOut = measureFloat(high.data() + n / 2, n / 2);
    CHECK(std::abs(highIn.rmsDb - highOut.rmsDb) < 1.0);
}

void testNoiseGate() {
    NoiseGate gate;
    gate.configure(48000.0, -30.0, 2.0, 5.0, 30.0);

    // Below threshold (-60 dBFS) should stay closed
    float lastQuiet = 0.0f;
    for (size_t i = 0; i < 4800; ++i) {
        lastQuiet = gate.processSample(0.001f);
    }
    CHECK(std::abs(lastQuiet) < 0.0001f);
    CHECK(gate.currentGain() < 0.05);

    // Above threshold (-6 dBFS) should open cleanly
    float lastLoud = 0.0f;
    for (size_t i = 0; i < 4800; ++i) {
        lastLoud = gate.processSample(0.5f);
    }
    CHECK(gate.currentGain() > 0.95);
    CHECK(lastLoud > 0.45f);
}

void testCompressorGainReduction() {
    Compressor comp;
    comp.configure(48000.0, -18.0, 4.0, 2.0, 60.0, 0.0);

    // Below threshold (-30 dBFS ~= 0.0316): virtually no reduction
    for (size_t i = 0; i < 2400; ++i) {
        (void)comp.processSample(0.03f);
    }
    CHECK(comp.currentGainReductionDb() < 0.2);

    // Above threshold (-3 dBFS ~= 0.7079): ~15 dB over * (1 - 1/4) = ~11.25 dB GR
    comp.reset();
    float out = 0.0f;
    for (size_t i = 0; i < 4800; ++i) {
        out = comp.processSample(static_cast<float>(dbToLinear(-3.0)));
    }
    CHECK(comp.currentGainReductionDb() > 10.0 && comp.currentGainReductionDb() < 12.5);
    CHECK(out < static_cast<float>(dbToLinear(-12.0)));
}

void testBrickwallLimiter() {
    BrickwallLimiter lim;
    lim.configure(48000.0, -1.0, 50.0);
    const float ceil = static_cast<float>(lim.ceilingLinear());

    // Quiet signal passes unchanged
    lim.reset();
    const float q = lim.processSample(0.1f);
    CHECK(std::abs(q - 0.1f) < 1e-4f);

    // Hot signal never overshoots ceiling on any sample
    lim.reset();
    for (size_t i = 0; i < 960; ++i) {
        const float hot = static_cast<float>(3.5 * std::sin(2.0 * kPi * 1000.0 * static_cast<double>(i) / 48000.0));
        const float y = lim.processSample(hot);
        CHECK(std::abs(y) <= ceil + 1e-6f);
    }
}

void testMeters() {
    std::vector<int16_t> silence(480, 0);
    const MeterSnapshot ms = measureS16(silence.data(), silence.size());
    CHECK(ms.peakDb == kMinDb);
    CHECK(ms.rmsDb == kMinDb);
    CHECK(!ms.clipping);

    std::vector<int16_t> clip(480, 32767);
    const MeterSnapshot mc = measureS16(clip.data(), clip.size());
    CHECK(mc.peakDb > -0.01 && mc.peakDb <= 0.0);
    CHECK(mc.rmsDb > -0.01 && mc.rmsDb <= 0.0);
    CHECK(mc.clipping);

    std::vector<int16_t> sine(4800, 0);
    double phase = 0.0;
    generateSyntheticSineS16(sine.data(), sine.size(), 1, 48000, phase, 1000.0, 0.5);
    const MeterSnapshot mn = measureS16(sine.data(), sine.size());
    CHECK(std::abs(mn.peakDb - (-6.02)) < 0.15);
    CHECK(std::abs(mn.rmsDb - (-9.03)) < 0.15);
    CHECK(!mn.clipping);

    const std::string mj = meterToJson(mn);
    CHECK(mj.find("\"peak_db\":") != std::string::npos);
    CHECK(mj.find("\"rms_db\":") != std::string::npos);
    CHECK(mj.find("\"clipping\":false") != std::string::npos);
}

void testRingBufferClassifierAndHelpers() {
    PcmRingBuffer ring(8);
    const int16_t first[4] = {100, 200, 300, 400};
    const int16_t second[6] = {10, 20, 30, 40, 50, 60};
    // Capacity is clamped to >= 1024, verify exact FIFO read
    ring.write(first, 4);
    ring.write(second, 6);
    int16_t out[12] = {};
    const size_t got = ring.read(out, 12);
    CHECK(got == 10);
    CHECK(out[0] == 100 && out[3] == 400 && out[4] == 10 && out[9] == 60);
    CHECK(out[10] == 0 && out[11] == 0);

    bool isVirt = false;
    CHECK(classifyAudioDeviceKind("CABLE Input (VB-Audio Virtual Cable)", "render", isVirt) == "virtual_output");
    CHECK(isVirt);
    CHECK(classifyAudioDeviceKind("Realtek USB Headset", "capture", isVirt) == "headset");
    CHECK(!isVirt);
    CHECK(classifyAudioDeviceKind("alsa_output.pci.monitor", "loopback", isVirt) == "loopback");
    CHECK(classifyAudioDeviceKind("Dynamic Studio Speaker", "render", isVirt) == "speaker");
    CHECK(!isVirt);

    float dst[2] = {0.2f, 0.3f};
    const float src[2] = {0.4f, 0.2f};
    mixAdd(dst, src, 2, 0.5f);
    CHECK(std::abs(dst[0] - 0.4f) < 1e-6f && std::abs(dst[1] - 0.4f) < 1e-6f);

    int val = 0;
    CHECK(parseBoundedInt("48000", 8000, 384000, val) && val == 48000);
    CHECK(!parseBoundedInt("48000x", 8000, 384000, val));
    CHECK(!parseBoundedInt("100", 8000, 384000, val));

    AudioDeviceRecord d{};
    d.id = "virtual:1";
    d.name = "Studio Bus";
    d.direction = "duplex";
    d.kind = "virtual_output";
    d.backend = "virtual";
    d.sampleRate = 48000;
    d.channels = 2;
    d.isVirtual = true;
    d.provenance = "simulated";
    d.osEnv = "linux-native";
    const std::string dj = deviceToJson(d);
    CHECK(dj.find("\"device_id\":\"virtual:1\"") != std::string::npos);
    CHECK(dj.find("\"sample_rate_hz\":48000") != std::string::npos);
    CHECK(dj.find("\"bit_depth\":16") != std::string::npos);
    CHECK(dj.find("\"is_exclusive_capable\":false") != std::string::npos);
    CHECK(dj.find("\"peer_id\":\"local\"") != std::string::npos);
    CHECK(dj.find("\"os_env\":\"linux-native\"") != std::string::npos);
    CHECK(dj.find("\"metadata\":{\"is_virtual\":true}") != std::string::npos);
}

void testStereoMetersAndVirtualClassifier() {
    std::vector<float> silent(480 * 2, 0.0f);
    const StereoMeterSnapshot ms = measureInterleavedStereoFloat(silent.data(), 480);
    CHECK(ms.peakLeftDb == kMinDb);
    CHECK(ms.peakRightDb == kMinDb);
    CHECK(ms.peakDb == kMinDb);
    CHECK(ms.rmsDb == kMinDb);
    CHECK(!ms.clipping);

    // Asymmetric stereo: L = 0.5 (-6.02 dB), R = 0.125 (-18.06 dB)
    std::vector<float> asym(480 * 2, 0.0f);
    for (size_t i = 0; i < 480; ++i) {
        asym[i * 2] = 0.5f;
        asym[i * 2 + 1] = 0.125f;
    }
    const StereoMeterSnapshot ma = measureInterleavedStereoFloat(asym.data(), 480);
    CHECK(std::abs(ma.peakLeftDb - (-6.02)) < 0.05);
    CHECK(std::abs(ma.peakRightDb - (-18.06)) < 0.05);
    CHECK(std::abs(ma.peakDb - (-6.02)) < 0.05);
    CHECK(!ma.clipping);

    const std::string sj = stereoMeterToJson(ma);
    CHECK(sj.find("\"peak_db\":") != std::string::npos);
    CHECK(sj.find("\"peak_left_db\":") != std::string::npos);
    CHECK(sj.find("\"peak_right_db\":") != std::string::npos);
    CHECK(sj.find("\"rms_db\":") != std::string::npos);
    CHECK(sj.find("\"clipping\":false") != std::string::npos);

    // Clipping detection on R channel only
    asym[1] = 1.0f;
    const StereoMeterSnapshot mc = measureInterleavedStereoFloat(asym.data(), 480);
    CHECK(mc.clipping);

    // Virtual routing app classification
    bool isVirt = false;
    CHECK(classifyAudioDeviceKind("R\xc3\x98" "DE UNIFY Game", "render", isVirt) == "virtual_output");
    CHECK(isVirt);
    isVirt = false;
    CHECK(classifyAudioDeviceKind("r\xc3\xb8" "de unify Chat", "capture", isVirt) == "virtual_input");
    CHECK(isVirt);
    isVirt = false;
    CHECK(classifyAudioDeviceKind("RODE UNIFY System", "render", isVirt) == "virtual_output");
    CHECK(isVirt);
    isVirt = false;
    CHECK(classifyAudioDeviceKind("Steam Streaming Speakers", "render", isVirt) == "virtual_output");
    CHECK(isVirt);
    isVirt = false;
    CHECK(classifyAudioDeviceKind("Oculus Virtual Audio Device", "render", isVirt) == "virtual_output");
    CHECK(isVirt);
    isVirt = false;
    CHECK(classifyAudioDeviceKind("Wave Link System", "render", isVirt) == "virtual_output");
    CHECK(isVirt);
    isVirt = false;
    CHECK(classifyAudioDeviceKind("SteelSeries Sonar - Gaming", "render", isVirt) == "virtual_output");
    CHECK(isVirt);
    isVirt = false;
    CHECK(classifyAudioDeviceKind("Elgato Wave:3", "capture", isVirt) == "virtual_input");
    CHECK(isVirt);
}

void testParseMixerConfigJson() {
    // Matches PHP AudioMixerEngine::exportSnapshot() shape verbatim.
    const std::string snapshot = R"JSON({
        "peer_id": "node-1",
        "sample_rate_hz": 48000,
        "block_size_frames": 480,
        "master_muted": false,
        "active_scene": "live",
        "strips": [
            {
                "channel_id": "IN1",
                "label": "Mic \"Main\" \u0041",
                "role": "hardware_input",
                "source_device_id": "wasapi:capture:mic-1",
                "gain_db": -3.5,
                "pan": -0.25,
                "muted": false,
                "solo": false,
                "mono": true,
                "dsp": {
                    "hpf_enabled": true,
                    "hpf_hz": 120.0,
                    "gate_enabled": true,
                    "gate_threshold_db": -40.0,
                    "gate_attack_ms": 4.0,
                    "gate_release_ms": 110.0,
                    "eq_enabled": true,
                    "low_gain_db": -2.0,
                    "mid_gain_db": 1.5,
                    "mid_freq_hz": 1200.0,
                    "mid_q": 1.4,
                    "high_gain_db": 3.0,
                    "comp_enabled": true,
                    "comp_threshold_db": -16.0,
                    "comp_ratio": 4.0,
                    "comp_attack_ms": 8.0,
                    "comp_release_ms": 90.0,
                    "comp_makeup_db": 2.0,
                    "limiter_enabled": true,
                    "limiter_ceiling_db": -1.5
                }
            }
        ],
        "buses": [
            {
                "bus_id": "B2",
                "label": "Chat Mix",
                "role": "virtual_bus",
                "output_device_id": null,
                "gain_db": 0.0,
                "pan": 0.0,
                "muted": false,
                "solo": false,
                "mono": false,
                "limiter_enabled": true,
                "mix_minus_exclude_strip_id": "IN1",
                "dsp": {"limiter_ceiling_db": -1.0}
            }
        ],
        "matrix": [
            {"strip_id": "IN1", "bus_id": "B2", "enabled": true, "send_gain_db": -6.0, "pre_fader": true}
        ]
    })JSON";

    MixerConfig cfg;
    std::string err;
    CHECK(parseMixerConfigJson(snapshot, cfg, &err));
    CHECK(cfg.sampleRateHz == 48000);
    CHECK(cfg.blockSizeFrames == 480);
    CHECK(!cfg.masterMuted);
    CHECK(cfg.strips.size() == 1);
    CHECK(cfg.strips[0].channelId == "IN1");
    CHECK(cfg.strips[0].sourceDeviceId == "wasapi:capture:mic-1");
    CHECK(std::abs(cfg.strips[0].gainDb - (-3.5)) < 1e-6);
    CHECK(std::abs(cfg.strips[0].pan - (-0.25)) < 1e-6);
    CHECK(cfg.strips[0].mono);
    CHECK(cfg.strips[0].dsp.hpfEnabled && std::abs(cfg.strips[0].dsp.hpfHz - 120.0) < 1e-6);
    CHECK(cfg.strips[0].dsp.gateEnabled && std::abs(cfg.strips[0].dsp.gateThresholdDb - (-40.0)) < 1e-6);
    CHECK(cfg.strips[0].dsp.eqEnabled && std::abs(cfg.strips[0].dsp.highGainDb - 3.0) < 1e-6);
    CHECK(cfg.strips[0].dsp.compEnabled && std::abs(cfg.strips[0].dsp.compRatio - 4.0) < 1e-6);
    CHECK(cfg.strips[0].dsp.limiterEnabled && std::abs(cfg.strips[0].dsp.limiterCeilingDb - (-1.5)) < 1e-6);
    CHECK(cfg.buses.size() == 1);
    CHECK(cfg.buses[0].busId == "B2");
    CHECK(cfg.buses[0].outputDeviceId.empty());
    CHECK(cfg.buses[0].limiterEnabled);
    CHECK(cfg.buses[0].mixMinusExcludeStripId == "IN1");
    CHECK(cfg.routes.size() == 1);
    CHECK(cfg.routes[0].stripId == "IN1" && cfg.routes[0].busId == "B2");
    CHECK(cfg.routes[0].enabled && cfg.routes[0].preFader);
    CHECK(std::abs(cfg.routes[0].sendGainDb - (-6.0)) < 1e-6);

    // Alias keys: inputs, routes, strip_id inside strip
    const std::string aliasJson =
        R"({"inputs":[{"strip_id":"S1","source_device_id":"sim:input:mic"}],"buses":[{"bus_id":"A1"}],"routes":[{"strip_id":"S1","bus_id":"A1","enabled":true}]})";
    MixerConfig aliasCfg;
    CHECK(parseMixerConfigJson(aliasJson, aliasCfg, &err));
    CHECK(aliasCfg.strips.size() == 1 && aliasCfg.strips[0].channelId == "S1");
    CHECK(aliasCfg.routes.size() == 1 && aliasCfg.routes[0].stripId == "S1");

    // Malformed rejections
    CHECK(!parseMixerConfigJson("", cfg, &err));
    CHECK(!parseMixerConfigJson("[]", cfg, &err));
    CHECK(!parseMixerConfigJson("{", cfg, &err));
    CHECK(!parseMixerConfigJson("{} garbage", cfg, &err));
    CHECK(!parseMixerConfigJson("{\"strips\":{}}", cfg, &err));
    CHECK(!parseMixerConfigJson("{\"sample_rate_hz\":01}", cfg, &err));
    CHECK(!parseMixerConfigJson("{\"sample_rate_hz\":+48000}", cfg, &err));
    CHECK(!parseMixerConfigJson("{\"sample_rate_hz\":48.}", cfg, &err));
    CHECK(!parseMixerConfigJson("{\"master_muted\":\"yes\"}", cfg, &err));
    CHECK(!parseMixerConfigJson("{\"strips\":[{\"channel_id\":\"bad\\q\"}]}", cfg, &err));

    // Oversized rejection (> 256 KiB)
    std::string huge(kMaxMixerJsonBytes + 16, ' ');
    huge[0] = '{';
    huge.back() = '}';
    CHECK(!parseMixerConfigJson(huge, cfg, &err));

    // Depth limit rejection (> 16 nested containers)
    std::string deep = "{\"a\":";
    for (int i = 0; i < 18; ++i) deep.push_back('[');
    for (int i = 0; i < 18; ++i) deep.push_back(']');
    deep.push_back('}');
    CHECK(!parseMixerConfigJson(deep, cfg, &err));
}

void testRealtimeMixerDspRoutingAndGuards() {
    constexpr size_t kFrames = 480;
    std::vector<float> sine(kFrames * 2, 0.0f);
    for (size_t i = 0; i < kFrames; ++i) {
        const float v = static_cast<float>(0.25 * std::sin(2.0 * kPi * 1000.0 * static_cast<double>(i) / 48000.0));
        sine[i * 2] = v;
        sine[i * 2 + 1] = v;
    }

    // 1. Unity center pan, hard-left pan, Mix-Minus, and feedback-loop guard
    MixerConfig cfg;
    cfg.sampleRateHz = 48000;
    cfg.blockSizeFrames = kFrames;

    StripConfig sCenter{};
    sCenter.channelId = "S1";
    sCenter.sourceDeviceId = "sim:input:mic";

    StripConfig sLoopback{};
    sLoopback.channelId = "LB1";
    sLoopback.sourceDeviceId = "wasapi:loopback:{ep-same}";

    BusConfig bMain{};
    bMain.busId = "A1";
    bMain.outputDeviceId = "wasapi:render:{ep-same}";
    bMain.limiterEnabled = false;

    BusConfig bOther{};
    bOther.busId = "A2";
    bOther.outputDeviceId = "wasapi:render:{ep-other}";
    bOther.limiterEnabled = false;

    BusConfig bMixMinus{};
    bMixMinus.busId = "B2";
    bMixMinus.outputDeviceId = "virt:chat";
    bMixMinus.mixMinusExcludeStripId = "S1";
    bMixMinus.limiterEnabled = false;

    cfg.strips = {sCenter, sLoopback};
    cfg.buses = {bMain, bOther, bMixMinus};
    cfg.routes = {
        {"S1", "A1", true, 0.0, false},
        {"S1", "B2", true, 0.0, false},
        {"LB1", "A1", true, 0.0, false}, // MUST be blocked by feedback-loop guard!
        {"LB1", "A2", true, 0.0, false}, // Different endpoint: MUST pass!
    };

    RealtimeAudioMixer mixer;
    mixer.applyConfig(cfg);
    CHECK(mixer.sampleRateHz() == 48000);
    CHECK(mixer.blockSizeFrames() == kFrames);
    CHECK(mixer.stripIds().size() == 2);
    CHECK(mixer.busIds().size() == 3);
    CHECK(mixer.snapshotStripBindings().at("LB1") == "wasapi:loopback:{ep-same}");
    CHECK(mixer.snapshotBusBindings().at("A1") == "wasapi:render:{ep-same}");

    std::map<std::string, std::vector<float>> inputs;
    inputs["S1"] = sine;
    inputs["LB1"] = sine;
    std::map<std::string, std::vector<float>> outputs;
    mixer.processStereoBlock(inputs, kFrames, outputs);

    CHECK(mixer.blocksProcessed() == 1);
    CHECK(mixer.feedbackBlocked() == 1);

    // A1 received S1 at unity (LB1 was blocked by feedback-loop guard!)
    const StereoMeterSnapshot mA1 = measureInterleavedStereoFloat(outputs["A1"].data(), kFrames);
    const StereoMeterSnapshot mIn = measureInterleavedStereoFloat(sine.data(), kFrames);
    CHECK(std::abs(mA1.rmsDb - mIn.rmsDb) < 0.05);

    // A2 received LB1 (different endpoint)
    const StereoMeterSnapshot mA2 = measureInterleavedStereoFloat(outputs["A2"].data(), kFrames);
    CHECK(std::abs(mA2.rmsDb - mIn.rmsDb) < 0.05);

    // B2 excluded S1 via Mix-Minus
    const StereoMeterSnapshot mB2 = measureInterleavedStereoFloat(outputs["B2"].data(), kFrames);
    CHECK(mB2.peakDb == kMinDb);

    // 2. VU ballistics decay slowly on silent block (~0.24 dB per 10 ms block, NOT instant -120 dB)
    inputs.clear();
    mixer.processStereoBlock(inputs, kFrames, outputs);
    const std::string metersJson = mixer.allMetersJson(true);
    CHECK(metersJson.find("\"strips\":{") != std::string::npos);
    CHECK(metersJson.find("\"buses\":{") != std::string::npos);
    CHECK(metersJson.find("\"master_muted\":false") != std::string::npos);
    CHECK(metersJson.find("\"running\":true") != std::string::npos);
    CHECK(metersJson.find("\"blocks_processed\":2") != std::string::npos);
    CHECK(metersJson.find("\"feedback_blocked\":2") != std::string::npos);
    CHECK(metersJson.find("\"underruns\":0") != std::string::npos);
    CHECK(metersJson.find("\"peak_left_db\":-12.") != std::string::npos);
    mixer.recordUnderrun();
    CHECK(mixer.underruns() == 1);

    // 3. Hard-left pan, solo, pre-fader vs post-fader, HPF + DSP state preservation, and panicMute
    MixerConfig panCfg;
    StripConfig sPan{};
    sPan.channelId = "P1";
    sPan.gainDb = -24.0;
    sPan.pan = -1.0;
    sPan.dsp.hpfEnabled = true;
    sPan.dsp.hpfHz = 200.0;
    StripConfig sMutedBySolo{};
    sMutedBySolo.channelId = "P2";
    sMutedBySolo.solo = false;
    sPan.solo = true;

    BusConfig bPost{};
    bPost.busId = "POST";
    bPost.limiterEnabled = false;
    BusConfig bPre{};
    bPre.busId = "PRE";
    bPre.limiterEnabled = false;

    panCfg.strips = {sPan, sMutedBySolo};
    panCfg.buses = {bPost, bPre};
    panCfg.routes = {
        {"P1", "POST", true, 0.0, false},
        {"P1", "PRE", true, 0.0, true},
        {"P2", "POST", true, 0.0, false},
    };
    mixer.applyConfig(panCfg);
    inputs.clear();
    inputs["P1"] = sine;
    inputs["P2"] = sine;
    mixer.processStereoBlock(inputs, kFrames, outputs);
    const StereoMeterSnapshot mPost = measureInterleavedStereoFloat(outputs["POST"].data(), kFrames);
    const StereoMeterSnapshot mPre = measureInterleavedStereoFloat(outputs["PRE"].data(), kFrames);
    CHECK(mPost.peakRightDb == kMinDb); // Hard left silences R
    CHECK(mPre.rmsDb > mPost.rmsDb + 18.0); // Pre-fader bypasses -24 dB fader

    // Config update preserving P1 DSP filter state (no crash, HPF attenuates continuous 30 Hz cleanly)
    panCfg.strips[0].gainDb = 0.0;
    panCfg.strips[0].pan = 0.0;
    panCfg.strips[0].solo = false;
    mixer.applyConfig(panCfg);
    std::vector<float> low30(kFrames * 2, 0.0f);
    size_t sampleIdx = 0;
    for (int k = 0; k < 10; ++k) {
        for (size_t i = 0; i < kFrames; ++i, ++sampleIdx) {
            const float v = static_cast<float>(0.5 * std::sin(2.0 * kPi * 30.0 * static_cast<double>(sampleIdx) / 48000.0));
            low30[i * 2] = v;
            low30[i * 2 + 1] = v;
        }
        inputs.clear();
        inputs["P1"] = low30;
        if (k == 5) {
            // Mid-stream update with identical HPF params must preserve filter state cleanly.
            panCfg.strips[0].gainDb = 0.0;
            mixer.applyConfig(panCfg);
        }
        mixer.processStereoBlock(inputs, kFrames, outputs);
    }
    const StereoMeterSnapshot lowIn = measureInterleavedStereoFloat(low30.data(), kFrames);
    const StereoMeterSnapshot lowOut = measureInterleavedStereoFloat(outputs["PRE"].data(), kFrames);
    CHECK((lowIn.rmsDb - lowOut.rmsDb) > 20.0);

    // Panic mute immediately silences outputs and releases active hardware bindings
    mixer.panicMute();
    CHECK(mixer.isMasterMuted());
    CHECK(mixer.snapshotActiveStripBindings().empty());
    CHECK(mixer.snapshotActiveBusBindings().empty());
    mixer.processStereoBlock(inputs, kFrames, outputs);
    const StereoMeterSnapshot mPanic = measureInterleavedStereoFloat(outputs["PRE"].data(), kFrames);
    CHECK(mPanic.peakDb == kMinDb);

    // 4. App process-loopback is blocked on hardware_bus outputs (no local speaker mirroring)
    //    while passing cleanly to virtual_bus outputs, and muted strips/buses release active bindings.
    MixerConfig appCfg;
    StripConfig sApp{};
    sApp.channelId = "VIRT1";
    sApp.role = "virtual_input";
    sApp.sourceDeviceId = "wasapi:app:4242";

    BusConfig bHw{};
    bHw.busId = "A1";
    bHw.role = "hardware_bus";
    bHw.outputDeviceId = "wasapi:render:{ep-main}";
    bHw.limiterEnabled = false;

    BusConfig bHw2{};
    bHw2.busId = "A2";
    bHw2.role = "hardware_bus";
    bHw2.outputDeviceId = "wasapi:render:{ep-secondary}";
    bHw2.muted = true;
    bHw2.limiterEnabled = false;

    BusConfig bVirt{};
    bVirt.busId = "B1";
    bVirt.role = "virtual_bus";
    bVirt.outputDeviceId = "wasapi:render:{vb-cable}";
    bVirt.limiterEnabled = false;

    appCfg.strips = {sApp};
    appCfg.buses = {bHw, bHw2, bVirt};
    appCfg.routes = {
        {"VIRT1", "A1", true, 0.0, false},
        {"VIRT1", "A2", true, 0.0, false},
        {"VIRT1", "B1", true, 0.0, false},
    };
    RealtimeAudioMixer appMixer;
    appMixer.applyConfig(appCfg);

    const auto activeBuses = appMixer.snapshotActiveBusBindings();
    CHECK(activeBuses.count("A1") == 1);
    CHECK(activeBuses.count("A2") == 0); // muted bus omitted from active WASAPI streams
    CHECK(activeBuses.count("B1") == 1);
    CHECK(appMixer.snapshotActiveStripBindings().count("VIRT1") == 1); // active via B1

    inputs.clear();
    inputs["VIRT1"] = sine;
    appMixer.processStereoBlock(inputs, kFrames, outputs);
    CHECK(appMixer.feedbackBlocked() == 2); // A1 and A2 both blocked
    CHECK(measureInterleavedStereoFloat(outputs["A1"].data(), kFrames).peakDb == kMinDb);
    CHECK(measureInterleavedStereoFloat(outputs["B1"].data(), kFrames).peakDb > -20.0);

    // Muting B1 leaves VIRT1 with zero audible non-feedback routes, releasing VIRT1 capture too
    appCfg.buses[2].muted = true;
    appMixer.applyConfig(appCfg);
    CHECK(appMixer.snapshotActiveStripBindings().empty());
}

} // namespace

int main() {
    testImaAdpcmRoundtripAndBounds();
    testRmadHeaderEncodeDecodeAndBounds();
    testBase64Roundtrip();
    testBiquadHighPassAttenuation();
    testNoiseGate();
    testCompressorGainReduction();
    testBrickwallLimiter();
    testMeters();
    testRingBufferClassifierAndHelpers();
    testStereoMetersAndVirtualClassifier();
    testParseMixerConfigJson();
    testRealtimeMixerDspRoutingAndGuards();

    if (g_failures > 0) {
        std::fprintf(stderr, "UNIT_TESTS_FAILED failures=%d\n", g_failures);
        return 1;
    }
    std::printf("UNIT_TESTS_OK\n");
    return 0;
}
