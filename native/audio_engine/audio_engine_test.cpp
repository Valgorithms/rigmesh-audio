#include "audio_engine_protocol.h"

#include <cmath>
#include <cstdint>
#include <cstdio>
#include <cstring>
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

    if (g_failures > 0) {
        std::fprintf(stderr, "UNIT_TESTS_FAILED failures=%d\n", g_failures);
        return 1;
    }
    std::printf("UNIT_TESTS_OK\n");
    return 0;
}
