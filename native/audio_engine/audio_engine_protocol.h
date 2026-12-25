#pragma once

#include <algorithm>
#include <array>
#include <cctype>
#include <charconv>
#include <cmath>
#include <cstddef>
#include <cstdint>
#include <cstdio>
#include <cstring>
#include <mutex>
#include <string>
#include <string_view>
#include <vector>

namespace rigmesh::audio_engine {

// RMAD v1 wire header constants (32 bytes, big-endian multi-byte fields,
// matching Valgorithms\Rigmesh\Audio\Codec\AudioPacketCodec).
inline constexpr std::array<uint8_t, 4> kRmadMagic = {'R', 'M', 'A', 'D'};
inline constexpr uint8_t kRmadVersion = 1;
inline constexpr size_t kRmadHeaderSize = 32;
inline constexpr uint16_t kRmadMaxPayloadBytes = 65535u;
inline constexpr uint8_t kRmadMaxChannels = 16u;

inline constexpr uint8_t kRmadCodecPcmS16Le = 0;
inline constexpr uint8_t kRmadCodecFloat32Le = 1;
inline constexpr uint8_t kRmadCodecImaAdpcm = 2;
inline constexpr uint8_t kRmadCodecOpus = 3;

inline constexpr uint8_t kRmadFlagSilence = 0x01;
inline constexpr uint8_t kRmadFlagDiscontinuity = 0x02;
inline constexpr uint8_t kRmadFlagAeadAuth = 0x04;

// Audio defaults matching rigmesh stream_host.
inline constexpr uint32_t kAudioSampleRate = 48000;
inline constexpr size_t kAudioChannels = 2;
inline constexpr size_t kAudioBlockSamples = 480; // 10 ms @ 48 kHz
inline constexpr size_t kAudioBlockHeaderBytes = 8;

inline constexpr uint32_t kMinSampleRate = 8000;
inline constexpr uint32_t kMaxSampleRate = 384000;
inline constexpr uint32_t kMaxIoSampleRate = 384000;
inline constexpr size_t kMinChannels = 1;
inline constexpr size_t kMaxChannels = 16;
inline constexpr size_t kMaxIoFrames = 65536;
inline constexpr size_t kMaxBase64InputBytes = 4u * 1024u * 1024u;
inline constexpr size_t kMaxVirtualNameBytes = 128;

inline constexpr double kPi = 3.14159265358979323846;
inline constexpr double kMinDb = -120.0;
inline constexpr double kClipThresholdLinear = 32767.0 / 32768.0;

// Line protocol constants.
inline constexpr std::string_view kCmdPing = "PING";
inline constexpr std::string_view kCmdDevices = "DEVICES";
inline constexpr std::string_view kCmdCreateVirtual = "CREATE_VIRTUAL";
inline constexpr std::string_view kCmdReadPcm = "READ_PCM";
inline constexpr std::string_view kCmdWritePcm = "WRITE_PCM";
inline constexpr std::string_view kCmdMeters = "METERS";
inline constexpr std::string_view kCmdSyncMixer = "SYNC_MIXER";
inline constexpr std::string_view kCmdMixerStart = "MIXER_START";
inline constexpr std::string_view kCmdMixerStop = "MIXER_STOP";
inline constexpr std::string_view kCmdMixerMeters = "MIXER_METERS";
inline constexpr std::string_view kCmdMixerPanic = "MIXER_PANIC";
inline constexpr std::string_view kCmdReadBus = "READ_BUS";
inline constexpr std::string_view kCmdApps = "APPS";
inline constexpr std::string_view kCmdQuit = "QUIT";

inline constexpr std::string_view kReplyOkPrefix = "OK ";
inline constexpr std::string_view kReplyErrPrefix = "ERR ";
inline constexpr std::string_view kReplyBye = "OK BYE";

// ---------------------------------------------------------------------------
// RMAD v1 header encoding/decoding (32 bytes)
// ---------------------------------------------------------------------------
// [0..3]   magic       'R','M','A','D'
// [4]      version     1
// [5]      codec       0=s16le, 1=f32le, 2=ima_adpcm, 3=opus
// [6]      channels    1..16
// [7]      flags       0x01=SILENCE, 0x02=DISCONTINUITY, 0x04=AEAD_AUTH
// [8..11]  stream_id   uint32 BE
// [12..15] seq         uint32 BE
// [16..19] sample_rate uint32 BE (8000..384000)
// [20..21] frame_count uint16 BE (0..65535)
// [22..29] pts_us      uint64 BE
// [30..31] payload_len uint16 BE (0..65535)
struct RmadHeader {
    uint8_t version = kRmadVersion;
    uint8_t codec = kRmadCodecPcmS16Le;
    uint8_t channels = static_cast<uint8_t>(kAudioChannels);
    uint8_t flags = 0;
    uint32_t streamId = 0;
    uint32_t sequence = 0;
    uint32_t sampleRate = kAudioSampleRate;
    uint16_t frameCount = 0;
    uint64_t ptsUs = 0;
    uint16_t payloadLen = 0;
};

inline void writeBe16(uint8_t* dst, uint16_t v) {
    dst[0] = static_cast<uint8_t>((v >> 8) & 0xFFu);
    dst[1] = static_cast<uint8_t>(v & 0xFFu);
}

inline uint16_t readBe16(const uint8_t* src) {
    return static_cast<uint16_t>((static_cast<uint16_t>(src[0]) << 8) | src[1]);
}

inline void writeBe32(uint8_t* dst, uint32_t v) {
    dst[0] = static_cast<uint8_t>((v >> 24) & 0xFFu);
    dst[1] = static_cast<uint8_t>((v >> 16) & 0xFFu);
    dst[2] = static_cast<uint8_t>((v >> 8) & 0xFFu);
    dst[3] = static_cast<uint8_t>(v & 0xFFu);
}

inline uint32_t readBe32(const uint8_t* src) {
    return (static_cast<uint32_t>(src[0]) << 24) |
           (static_cast<uint32_t>(src[1]) << 16) |
           (static_cast<uint32_t>(src[2]) << 8) |
           static_cast<uint32_t>(src[3]);
}

inline void writeBe64(uint8_t* dst, uint64_t v) {
    writeBe32(dst, static_cast<uint32_t>((v >> 32) & 0xFFFFFFFFu));
    writeBe32(dst + 4, static_cast<uint32_t>(v & 0xFFFFFFFFu));
}

inline uint64_t readBe64(const uint8_t* src) {
    return (static_cast<uint64_t>(readBe32(src)) << 32) |
           static_cast<uint64_t>(readBe32(src + 4));
}

inline std::array<uint8_t, kRmadHeaderSize> encodeRmadHeader(const RmadHeader& h) {
    std::array<uint8_t, kRmadHeaderSize> out{};
    out[0] = kRmadMagic[0];
    out[1] = kRmadMagic[1];
    out[2] = kRmadMagic[2];
    out[3] = kRmadMagic[3];
    out[4] = h.version;
    out[5] = h.codec;
    out[6] = h.channels;
    out[7] = h.flags;
    writeBe32(out.data() + 8, h.streamId);
    writeBe32(out.data() + 12, h.sequence);
    writeBe32(out.data() + 16, h.sampleRate);
    writeBe16(out.data() + 20, h.frameCount);
    writeBe64(out.data() + 22, h.ptsUs);
    writeBe16(out.data() + 30, h.payloadLen);
    return out;
}

inline bool decodeRmadHeader(const uint8_t* data, size_t len, RmadHeader& out) {
    if (!data || len < kRmadHeaderSize) {
        return false;
    }
    if (std::memcmp(data, kRmadMagic.data(), 4) != 0) {
        return false;
    }
    const uint8_t version = data[4];
    if (version != kRmadVersion) {
        return false;
    }
    const uint8_t codec = data[5];
    if (codec > kRmadCodecOpus) {
        return false;
    }
    const uint8_t channels = data[6];
    if (channels < kMinChannels || channels > kRmadMaxChannels) {
        return false;
    }
    const uint32_t sampleRate = readBe32(data + 16);
    if (sampleRate < kMinSampleRate || sampleRate > kMaxSampleRate) {
        return false;
    }
    const uint16_t payloadLen = readBe16(data + 30);
    if (len != kRmadHeaderSize && len < kRmadHeaderSize + static_cast<size_t>(payloadLen)) {
        return false;
    }
    out.version = version;
    out.codec = codec;
    out.channels = channels;
    out.flags = data[7];
    out.streamId = readBe32(data + 8);
    out.sequence = readBe32(data + 12);
    out.sampleRate = sampleRate;
    out.frameCount = readBe16(data + 20);
    out.ptsUs = readBe64(data + 22);
    out.payloadLen = payloadLen;
    return true;
}

// ---------------------------------------------------------------------------
// Base64 encoder / decoder (RFC 4648)
// ---------------------------------------------------------------------------
inline std::string base64Encode(const uint8_t* data, size_t len) {
    static constexpr char kAlphabet[] =
        "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
    if (!data || len == 0) {
        return {};
    }
    std::string out;
    out.reserve(((len + 2) / 3) * 4);
    size_t i = 0;
    while (i + 3 <= len) {
        const uint32_t n = (static_cast<uint32_t>(data[i]) << 16) |
                           (static_cast<uint32_t>(data[i + 1]) << 8) |
                           static_cast<uint32_t>(data[i + 2]);
        out.push_back(kAlphabet[(n >> 18) & 0x3Fu]);
        out.push_back(kAlphabet[(n >> 12) & 0x3Fu]);
        out.push_back(kAlphabet[(n >> 6) & 0x3Fu]);
        out.push_back(kAlphabet[n & 0x3Fu]);
        i += 3;
    }
    if (i < len) {
        const uint32_t a = data[i];
        const uint32_t b = (i + 1 < len) ? data[i + 1] : 0u;
        const uint32_t n = (a << 16) | (b << 8);
        out.push_back(kAlphabet[(n >> 18) & 0x3Fu]);
        out.push_back(kAlphabet[(n >> 12) & 0x3Fu]);
        out.push_back((i + 1 < len) ? kAlphabet[(n >> 6) & 0x3Fu] : '=');
        out.push_back('=');
    }
    return out;
}

inline int base64DecodeChar(char c) {
    if (c >= 'A' && c <= 'Z') return c - 'A';
    if (c >= 'a' && c <= 'z') return c - 'a' + 26;
    if (c >= '0' && c <= '9') return c - '0' + 52;
    if (c == '+') return 62;
    if (c == '/') return 63;
    return -1;
}

inline bool base64Decode(std::string_view input, std::vector<uint8_t>& out) {
    out.clear();
    if (input.size() > kMaxBase64InputBytes) {
        return false;
    }
    if (input.empty()) {
        return true;
    }
    if ((input.size() % 4) != 0) {
        return false;
    }
    const size_t maxOut = (input.size() / 4) * 3;
    out.reserve(maxOut);
    for (size_t i = 0; i < input.size(); i += 4) {
        const bool isLast = (i + 4 == input.size());
        const char c0 = input[i];
        const char c1 = input[i + 1];
        const char c2 = input[i + 2];
        const char c3 = input[i + 3];
        const int v0 = base64DecodeChar(c0);
        const int v1 = base64DecodeChar(c1);
        if (v0 < 0 || v1 < 0) {
            out.clear();
            return false;
        }
        const bool pad2 = (c2 == '=');
        const bool pad3 = (c3 == '=');
        if (pad2 && !pad3) {
            out.clear();
            return false;
        }
        if ((pad2 || pad3) && !isLast) {
            out.clear();
            return false;
        }
        const int v2 = pad2 ? 0 : base64DecodeChar(c2);
        const int v3 = pad3 ? 0 : base64DecodeChar(c3);
        if (v2 < 0 || v3 < 0) {
            out.clear();
            return false;
        }
        const uint32_t triple = (static_cast<uint32_t>(v0) << 18) |
                                (static_cast<uint32_t>(v1) << 12) |
                                (static_cast<uint32_t>(v2) << 6) |
                                static_cast<uint32_t>(v3);
        out.push_back(static_cast<uint8_t>((triple >> 16) & 0xFFu));
        if (!pad2) {
            out.push_back(static_cast<uint8_t>((triple >> 8) & 0xFFu));
        }
        if (!pad3) {
            out.push_back(static_cast<uint8_t>(triple & 0xFFu));
        }
    }
    return true;
}

// ---------------------------------------------------------------------------
// IMA-ADPCM stereo codec (matches stream_host_protocol.h bit-for-bit)
// ---------------------------------------------------------------------------
inline constexpr std::array<int, 89> kImaStepTable = {
    7, 8, 9, 10, 11, 12, 13, 14, 16, 17,
    19, 21, 23, 25, 28, 31, 34, 37, 41, 45,
    50, 55, 60, 66, 73, 80, 88, 97, 107, 118,
    130, 143, 157, 173, 190, 209, 230, 253, 279, 307,
    337, 371, 408, 449, 494, 544, 598, 658, 724, 796,
    876, 963, 1060, 1166, 1282, 1411, 1552, 1707, 1878, 2066,
    2272, 2499, 2749, 3024, 3327, 3660, 4026, 4428, 4871, 5358,
    5894, 6484, 7132, 7845, 8630, 9493, 10442, 11487, 12635, 13899,
    15289, 16818, 18500, 20350, 22385, 24623, 27086, 29794, 32767
};

inline constexpr std::array<int, 16> kImaIndexTable = {
    -1, -1, -1, -1, 2, 4, 6, 8,
    -1, -1, -1, -1, 2, 4, 6, 8
};

struct ImaChannelState {
    int predictor = 0;
    int index = 0;

    uint8_t encodeSample(int16_t sample) {
        int diff = static_cast<int>(sample) - predictor;
        uint8_t nibble = 0;
        if (diff < 0) {
            nibble = 8;
            diff = -diff;
        }
        const int step = kImaStepTable[static_cast<size_t>(index)];
        int vpdiff = step >> 3;
        if (diff >= step) {
            nibble |= 4;
            diff -= step;
            vpdiff += step;
        }
        if (diff >= (step >> 1)) {
            nibble |= 2;
            diff -= (step >> 1);
            vpdiff += (step >> 1);
        }
        if (diff >= (step >> 2)) {
            nibble |= 1;
            vpdiff += (step >> 2);
        }
        predictor = (nibble & 8) ? (predictor - vpdiff) : (predictor + vpdiff);
        predictor = std::clamp(predictor, -32768, 32767);
        index = std::clamp(index + kImaIndexTable[nibble], 0, 88);
        return nibble;
    }

    int16_t decodeNibble(uint8_t nibble) {
        nibble &= 0x0Fu;
        const int step = kImaStepTable[static_cast<size_t>(index)];
        int vpdiff = step >> 3;
        if (nibble & 4) vpdiff += step;
        if (nibble & 2) vpdiff += (step >> 1);
        if (nibble & 1) vpdiff += (step >> 2);
        predictor = (nibble & 8) ? (predictor - vpdiff) : (predictor + vpdiff);
        predictor = std::clamp(predictor, -32768, 32767);
        index = std::clamp(index + kImaIndexTable[nibble], 0, 88);
        return static_cast<int16_t>(predictor);
    }
};

class ImaAdpcmStereoEncoder {
public:
    void reset() {
        left_ = {};
        right_ = {};
    }

    std::vector<uint8_t> encodeBlock(const int16_t* interleavedStereo, size_t numSamples) {
        std::vector<uint8_t> out(kAudioBlockHeaderBytes + numSamples);
        const int16_t predL = static_cast<int16_t>(left_.predictor);
        const int16_t predR = static_cast<int16_t>(right_.predictor);
        out[0] = static_cast<uint8_t>(predL & 0xFF);
        out[1] = static_cast<uint8_t>((static_cast<uint16_t>(predL) >> 8) & 0xFFu);
        out[2] = static_cast<uint8_t>(left_.index);
        out[3] = 0;
        out[4] = static_cast<uint8_t>(predR & 0xFF);
        out[5] = static_cast<uint8_t>((static_cast<uint16_t>(predR) >> 8) & 0xFFu);
        out[6] = static_cast<uint8_t>(right_.index);
        out[7] = 0;
        for (size_t i = 0; i < numSamples; ++i) {
            const uint8_t nL = left_.encodeSample(interleavedStereo[i * 2]);
            const uint8_t nR = right_.encodeSample(interleavedStereo[i * 2 + 1]);
            out[kAudioBlockHeaderBytes + i] = static_cast<uint8_t>((nL & 0x0Fu) | ((nR & 0x0Fu) << 4));
        }
        return out;
    }

private:
    ImaChannelState left_{};
    ImaChannelState right_{};
};

class ImaAdpcmStereoDecoder {
public:
    static bool decodeBlock(const uint8_t* data, size_t len, std::vector<int16_t>& outInterleaved) {
        if (!data || len < kAudioBlockHeaderBytes) {
            return false;
        }
        const uint16_t rawL = static_cast<uint16_t>(data[0]) | (static_cast<uint16_t>(data[1]) << 8);
        const uint16_t rawR = static_cast<uint16_t>(data[4]) | (static_cast<uint16_t>(data[5]) << 8);
        ImaChannelState left{static_cast<int16_t>(rawL), std::clamp(static_cast<int>(data[2]), 0, 88)};
        ImaChannelState right{static_cast<int16_t>(rawR), std::clamp(static_cast<int>(data[6]), 0, 88)};
        const size_t numSamples = len - kAudioBlockHeaderBytes;
        outInterleaved.resize(numSamples * 2);
        for (size_t i = 0; i < numSamples; ++i) {
            const uint8_t packed = data[kAudioBlockHeaderBytes + i];
            outInterleaved[i * 2] = left.decodeNibble(packed & 0x0Fu);
            outInterleaved[i * 2 + 1] = right.decodeNibble((packed >> 4) & 0x0Fu);
        }
        return true;
    }
};

// ---------------------------------------------------------------------------
// Conversion and mixer primitives
// ---------------------------------------------------------------------------
inline double dbToLinear(double db) {
    if (!std::isfinite(db) || db <= kMinDb) {
        return 0.0;
    }
    return std::pow(10.0, db / 20.0);
}

inline double linearToDb(double lin) {
    if (!std::isfinite(lin) || lin <= 1e-6) {
        return kMinDb;
    }
    return std::max(kMinDb, 20.0 * std::log10(lin));
}

inline float s16ToFloat(int16_t s) {
    return static_cast<float>(s) / 32768.0f;
}

inline int16_t floatToS16(float f) {
    if (!std::isfinite(f)) {
        return 0;
    }
    const float clamped = std::clamp(f, -1.0f, 1.0f);
    const long v = std::lrintf(clamped * 32767.0f);
    return static_cast<int16_t>(std::clamp<long>(v, -32768L, 32767L));
}

inline void decodeS16Le(const uint8_t* data, size_t byteCount, std::vector<int16_t>& out) {
    const size_t sampleCount = byteCount / 2;
    out.resize(sampleCount);
    for (size_t i = 0; i < sampleCount; ++i) {
        const uint16_t raw = static_cast<uint16_t>(data[i * 2]) |
                             (static_cast<uint16_t>(data[i * 2 + 1]) << 8);
        out[i] = static_cast<int16_t>(raw);
    }
}

inline void encodeS16Le(const int16_t* samples, size_t sampleCount, std::vector<uint8_t>& out) {
    out.resize(sampleCount * 2);
    for (size_t i = 0; i < sampleCount; ++i) {
        const uint16_t raw = static_cast<uint16_t>(samples[i]);
        out[i * 2] = static_cast<uint8_t>(raw & 0xFFu);
        out[i * 2 + 1] = static_cast<uint8_t>((raw >> 8) & 0xFFu);
    }
}

inline void s16ToFloatBuffer(const int16_t* src, float* dst, size_t count) {
    for (size_t i = 0; i < count; ++i) {
        dst[i] = s16ToFloat(src[i]);
    }
}

inline void floatToS16Buffer(const float* src, int16_t* dst, size_t count) {
    for (size_t i = 0; i < count; ++i) {
        dst[i] = floatToS16(src[i]);
    }
}

inline void mixAdd(float* dst, const float* src, size_t count, float gain = 1.0f) {
    for (size_t i = 0; i < count; ++i) {
        dst[i] += src[i] * gain;
    }
}

inline void applyGain(float* samples, size_t count, float gain) {
    for (size_t i = 0; i < count; ++i) {
        samples[i] *= gain;
    }
}

inline void generateSyntheticSineS16(
    int16_t* dst,
    size_t frames,
    size_t channels,
    uint32_t sampleRate,
    double& phase,
    double freqHz = 440.0,
    double amplitude = 0.25
) {
    if (!dst || frames == 0 || channels == 0 || sampleRate == 0) {
        return;
    }
    const double inc = (2.0 * kPi * freqHz) / static_cast<double>(sampleRate);
    for (size_t i = 0; i < frames; ++i) {
        const float sample = static_cast<float>(std::sin(phase) * amplitude);
        const int16_t s16 = floatToS16(sample);
        for (size_t ch = 0; ch < channels; ++ch) {
            dst[i * channels + ch] = s16;
        }
        phase += inc;
        if (phase >= 2.0 * kPi) {
            phase -= 2.0 * kPi;
        }
    }
}

// ---------------------------------------------------------------------------
// RBJ Biquad Filter (Direct Form II Transposed)
// ---------------------------------------------------------------------------
enum class BiquadType {
    LowPass,
    HighPass,
    BandPass,
    Notch,
    PeakingEQ,
    LowShelf,
    HighShelf,
};

class BiquadFilter {
public:
    void configure(BiquadType type, double sampleRate, double freqHz, double q, double gainDb = 0.0) {
        const double sr = std::max(1000.0, sampleRate);
        const double f0 = std::clamp(freqHz, 10.0, 0.45 * sr);
        const double qVal = std::clamp(q, 0.1, 20.0);

        const double w0 = (2.0 * kPi * f0) / sr;
        const double cosW0 = std::cos(w0);
        const double sinW0 = std::sin(w0);
        const double alpha = sinW0 / (2.0 * qVal);
        const double A = std::pow(10.0, gainDb / 40.0);

        double b0 = 1.0, b1 = 0.0, b2 = 0.0;
        double a0 = 1.0, a1 = 0.0, a2 = 0.0;

        switch (type) {
            case BiquadType::LowPass:
                b0 = (1.0 - cosW0) * 0.5;
                b1 = 1.0 - cosW0;
                b2 = (1.0 - cosW0) * 0.5;
                a0 = 1.0 + alpha;
                a1 = -2.0 * cosW0;
                a2 = 1.0 - alpha;
                break;
            case BiquadType::HighPass:
                b0 = (1.0 + cosW0) * 0.5;
                b1 = -(1.0 + cosW0);
                b2 = (1.0 + cosW0) * 0.5;
                a0 = 1.0 + alpha;
                a1 = -2.0 * cosW0;
                a2 = 1.0 - alpha;
                break;
            case BiquadType::BandPass:
                b0 = alpha;
                b1 = 0.0;
                b2 = -alpha;
                a0 = 1.0 + alpha;
                a1 = -2.0 * cosW0;
                a2 = 1.0 - alpha;
                break;
            case BiquadType::Notch:
                b0 = 1.0;
                b1 = -2.0 * cosW0;
                b2 = 1.0;
                a0 = 1.0 + alpha;
                a1 = -2.0 * cosW0;
                a2 = 1.0 - alpha;
                break;
            case BiquadType::PeakingEQ:
                b0 = 1.0 + alpha * A;
                b1 = -2.0 * cosW0;
                b2 = 1.0 - alpha * A;
                a0 = 1.0 + alpha / A;
                a1 = -2.0 * cosW0;
                a2 = 1.0 - alpha / A;
                break;
            case BiquadType::LowShelf: {
                const double sqrtA = std::sqrt(A);
                const double twoSqrtAAlpha = 2.0 * sqrtA * alpha;
                b0 = A * ((A + 1.0) - (A - 1.0) * cosW0 + twoSqrtAAlpha);
                b1 = 2.0 * A * ((A - 1.0) - (A + 1.0) * cosW0);
                b2 = A * ((A + 1.0) - (A - 1.0) * cosW0 - twoSqrtAAlpha);
                a0 = (A + 1.0) + (A - 1.0) * cosW0 + twoSqrtAAlpha;
                a1 = -2.0 * ((A - 1.0) + (A + 1.0) * cosW0);
                a2 = (A + 1.0) + (A - 1.0) * cosW0 - twoSqrtAAlpha;
                break;
            }
            case BiquadType::HighShelf: {
                const double sqrtA = std::sqrt(A);
                const double twoSqrtAAlpha = 2.0 * sqrtA * alpha;
                b0 = A * ((A + 1.0) + (A - 1.0) * cosW0 + twoSqrtAAlpha);
                b1 = -2.0 * A * ((A - 1.0) + (A + 1.0) * cosW0);
                b2 = A * ((A + 1.0) + (A - 1.0) * cosW0 - twoSqrtAAlpha);
                a0 = (A + 1.0) - (A - 1.0) * cosW0 + twoSqrtAAlpha;
                a1 = 2.0 * ((A - 1.0) - (A + 1.0) * cosW0);
                a2 = (A + 1.0) - (A - 1.0) * cosW0 - twoSqrtAAlpha;
                break;
            }
        }

        b0_ = b0 / a0;
        b1_ = b1 / a0;
        b2_ = b2 / a0;
        a1_ = a1 / a0;
        a2_ = a2 / a0;
    }

    void reset() {
        z1_ = 0.0;
        z2_ = 0.0;
    }

    float processSample(float x) {
        const double in = std::isfinite(x) ? static_cast<double>(x) : 0.0;
        const double out = b0_ * in + z1_;
        z1_ = b1_ * in - a1_ * out + z2_;
        z2_ = b2_ * in - a2_ * out;
        if (std::abs(z1_) < 1e-24) z1_ = 0.0;
        if (std::abs(z2_) < 1e-24) z2_ = 0.0;
        return static_cast<float>(out);
    }

    void processBlock(float* samples, size_t count) {
        for (size_t i = 0; i < count; ++i) {
            samples[i] = processSample(samples[i]);
        }
    }

private:
    double b0_ = 1.0;
    double b1_ = 0.0;
    double b2_ = 0.0;
    double a1_ = 0.0;
    double a2_ = 0.0;
    double z1_ = 0.0;
    double z2_ = 0.0;
};

// ---------------------------------------------------------------------------
// Noise Gate
// ---------------------------------------------------------------------------
class NoiseGate {
public:
    void configure(
        double sampleRate,
        double thresholdDb = -45.0,
        double attackMs = 2.0,
        double holdMs = 20.0,
        double releaseMs = 60.0
    ) {
        sampleRate_ = std::max(1000.0, sampleRate);
        thresholdLin_ = dbToLinear(thresholdDb);
        attackCoeff_ = coeffFromMs(attackMs);
        releaseCoeff_ = coeffFromMs(releaseMs);
        holdSamples_ = static_cast<size_t>(std::max(0.0, holdMs) * 0.001 * sampleRate_);
    }

    void reset() {
        env_ = 0.0;
        gain_ = 0.0;
        holdCounter_ = 0;
    }

    double currentGain() const { return gain_; }

    float processSample(float x) {
        const double absX = std::isfinite(x) ? std::abs(static_cast<double>(x)) : 0.0;
        const double envCoeff = (absX > env_) ? attackCoeff_ : releaseCoeff_;
        env_ = envCoeff * env_ + (1.0 - envCoeff) * absX;

        double target = 0.0;
        if (env_ >= thresholdLin_) {
            target = 1.0;
            holdCounter_ = holdSamples_;
        } else if (holdCounter_ > 0) {
            target = 1.0;
            --holdCounter_;
        }

        const double gCoeff = (target > gain_) ? attackCoeff_ : releaseCoeff_;
        gain_ = gCoeff * gain_ + (1.0 - gCoeff) * target;
        if (gain_ < 1e-12) gain_ = 0.0;
        return static_cast<float>(static_cast<double>(x) * gain_);
    }

    void processInterleaved(float* data, size_t frames, size_t channels) {
        for (size_t i = 0; i < frames; ++i) {
            double peak = 0.0;
            for (size_t ch = 0; ch < channels; ++ch) {
                const float s = data[i * channels + ch];
                if (std::isfinite(s)) {
                    peak = std::max(peak, std::abs(static_cast<double>(s)));
                }
            }
            const double envCoeff = (peak > env_) ? attackCoeff_ : releaseCoeff_;
            env_ = envCoeff * env_ + (1.0 - envCoeff) * peak;

            double target = 0.0;
            if (env_ >= thresholdLin_) {
                target = 1.0;
                holdCounter_ = holdSamples_;
            } else if (holdCounter_ > 0) {
                target = 1.0;
                --holdCounter_;
            }
            const double gCoeff = (target > gain_) ? attackCoeff_ : releaseCoeff_;
            gain_ = gCoeff * gain_ + (1.0 - gCoeff) * target;
            if (gain_ < 1e-12) gain_ = 0.0;
            for (size_t ch = 0; ch < channels; ++ch) {
                data[i * channels + ch] = static_cast<float>(static_cast<double>(data[i * channels + ch]) * gain_);
            }
        }
    }

private:
    double coeffFromMs(double ms) const {
        if (ms <= 0.0) return 0.0;
        return std::exp(-1.0 / (ms * 0.001 * sampleRate_));
    }

    double sampleRate_ = static_cast<double>(kAudioSampleRate);
    double thresholdLin_ = 0.00562341325; // -45 dBFS
    double attackCoeff_ = 0.99;
    double releaseCoeff_ = 0.999;
    size_t holdSamples_ = 960;
    double env_ = 0.0;
    double gain_ = 0.0;
    size_t holdCounter_ = 0;
};

// ---------------------------------------------------------------------------
// Feed-forward Compressor
// ---------------------------------------------------------------------------
class Compressor {
public:
    void configure(
        double sampleRate,
        double thresholdDb = -18.0,
        double ratio = 4.0,
        double attackMs = 5.0,
        double releaseMs = 80.0,
        double makeupGainDb = 0.0
    ) {
        sampleRate_ = std::max(1000.0, sampleRate);
        thresholdDb_ = thresholdDb;
        ratio_ = std::max(1.0, ratio);
        attackCoeff_ = coeffFromMs(attackMs);
        releaseCoeff_ = coeffFromMs(releaseMs);
        makeupGainLin_ = dbToLinear(makeupGainDb);
    }

    void reset() {
        gainReductionDb_ = 0.0;
    }

    double currentGainReductionDb() const { return gainReductionDb_; }

    float processSample(float x) {
        const double absX = std::isfinite(x) ? std::abs(static_cast<double>(x)) : 0.0;
        updateGainReduction(absX);
        const double totalGain = dbToLinear(-gainReductionDb_) * makeupGainLin_;
        return static_cast<float>(static_cast<double>(x) * totalGain);
    }

    void processInterleaved(float* data, size_t frames, size_t channels) {
        for (size_t i = 0; i < frames; ++i) {
            double peak = 0.0;
            for (size_t ch = 0; ch < channels; ++ch) {
                const float s = data[i * channels + ch];
                if (std::isfinite(s)) {
                    peak = std::max(peak, std::abs(static_cast<double>(s)));
                }
            }
            updateGainReduction(peak);
            const double totalGain = dbToLinear(-gainReductionDb_) * makeupGainLin_;
            for (size_t ch = 0; ch < channels; ++ch) {
                data[i * channels + ch] = static_cast<float>(static_cast<double>(data[i * channels + ch]) * totalGain);
            }
        }
    }

private:
    double coeffFromMs(double ms) const {
        if (ms <= 0.0) return 0.0;
        return std::exp(-1.0 / (ms * 0.001 * sampleRate_));
    }

    void updateGainReduction(double absSample) {
        const double levelDb = linearToDb(absSample);
        double targetGrDb = 0.0;
        if (levelDb > thresholdDb_) {
            const double overDb = levelDb - thresholdDb_;
            targetGrDb = overDb * (1.0 - (1.0 / ratio_));
        }
        const double coeff = (targetGrDb > gainReductionDb_) ? attackCoeff_ : releaseCoeff_;
        gainReductionDb_ = coeff * gainReductionDb_ + (1.0 - coeff) * targetGrDb;
        if (gainReductionDb_ < 1e-6) gainReductionDb_ = 0.0;
    }

    double sampleRate_ = static_cast<double>(kAudioSampleRate);
    double thresholdDb_ = -18.0;
    double ratio_ = 4.0;
    double attackCoeff_ = 0.995;
    double releaseCoeff_ = 0.9997;
    double makeupGainLin_ = 1.0;
    double gainReductionDb_ = 0.0;
};

// ---------------------------------------------------------------------------
// Brickwall Limiter (zero-overshoot instantaneous attack)
// ---------------------------------------------------------------------------
class BrickwallLimiter {
public:
    void configure(double sampleRate, double ceilingDb = -1.0, double releaseMs = 50.0) {
        sampleRate_ = std::max(1000.0, sampleRate);
        ceilingLin_ = std::clamp(dbToLinear(ceilingDb), 1e-4, 1.0);
        releaseCoeff_ = (releaseMs <= 0.0) ? 0.0 : std::exp(-1.0 / (releaseMs * 0.001 * sampleRate_));
    }

    void reset() {
        gain_ = 1.0;
    }

    double ceilingLinear() const { return ceilingLin_; }
    double currentGain() const { return gain_; }

    float processSample(float x) {
        const double in = std::isfinite(x) ? static_cast<double>(x) : 0.0;
        const double absIn = std::abs(in);
        const double requiredGain = (absIn > ceilingLin_) ? (ceilingLin_ / absIn) : 1.0;
        if (requiredGain < gain_) {
            gain_ = requiredGain;
        } else {
            gain_ = releaseCoeff_ * gain_ + (1.0 - releaseCoeff_) * 1.0;
            if (gain_ > 1.0) gain_ = 1.0;
        }
        const double out = std::clamp(in * gain_, -ceilingLin_, ceilingLin_);
        return static_cast<float>(out);
    }

    void processInterleaved(float* data, size_t frames, size_t channels) {
        for (size_t i = 0; i < frames; ++i) {
            double peak = 0.0;
            for (size_t ch = 0; ch < channels; ++ch) {
                const float s = data[i * channels + ch];
                if (std::isfinite(s)) {
                    peak = std::max(peak, std::abs(static_cast<double>(s)));
                }
            }
            const double requiredGain = (peak > ceilingLin_) ? (ceilingLin_ / peak) : 1.0;
            if (requiredGain < gain_) {
                gain_ = requiredGain;
            } else {
                gain_ = releaseCoeff_ * gain_ + (1.0 - releaseCoeff_) * 1.0;
                if (gain_ > 1.0) gain_ = 1.0;
            }
            for (size_t ch = 0; ch < channels; ++ch) {
                const double in = std::isfinite(data[i * channels + ch])
                                      ? static_cast<double>(data[i * channels + ch])
                                      : 0.0;
                data[i * channels + ch] = static_cast<float>(std::clamp(in * gain_, -ceilingLin_, ceilingLin_));
            }
        }
    }

private:
    double sampleRate_ = static_cast<double>(kAudioSampleRate);
    double ceilingLin_ = 0.89125093813; // -1 dBFS
    double releaseCoeff_ = 0.9995;
    double gain_ = 1.0;
};

// ---------------------------------------------------------------------------
// JSON escaping and formatting helpers
// ---------------------------------------------------------------------------
inline std::string jsonEscape(std::string_view input) {
    std::string out;
    out.reserve(input.size() + 8);
    for (unsigned char c : input) {
        switch (c) {
            case '"': out += "\\\""; break;
            case '\\': out += "\\\\"; break;
            case '\b': out += "\\b"; break;
            case '\f': out += "\\f"; break;
            case '\n': out += "\\n"; break;
            case '\r': out += "\\r"; break;
            case '\t': out += "\\t"; break;
            default:
                if (c < 0x20u) {
                    char buf[7];
                    std::snprintf(buf, sizeof(buf), "\\u%04x", static_cast<unsigned int>(c));
                    out += buf;
                } else {
                    out.push_back(static_cast<char>(c));
                }
                break;
        }
    }
    return out;
}

inline std::string formatDouble(double value, int precision = 2) {
    if (!std::isfinite(value)) {
        return "0.00";
    }
    char buf[64];
    const int p = std::clamp(precision, 0, 6);
    std::snprintf(buf, sizeof(buf), "%.*f", p, value);
    return std::string(buf);
}

// ---------------------------------------------------------------------------
// Peak / RMS metering
// ---------------------------------------------------------------------------
struct MeterSnapshot {
    double peakLinear = 0.0;
    double rmsLinear = 0.0;
    double peakDb = kMinDb;
    double rmsDb = kMinDb;
    bool clipping = false;
};

inline MeterSnapshot measureFloat(const float* samples, size_t count) {
    MeterSnapshot m{};
    if (!samples || count == 0) {
        return m;
    }
    double peak = 0.0;
    double sumSq = 0.0;
    for (size_t i = 0; i < count; ++i) {
        const double v = std::isfinite(samples[i]) ? static_cast<double>(samples[i]) : 0.0;
        const double av = std::abs(v);
        if (av > peak) peak = av;
        sumSq += v * v;
    }
    m.peakLinear = peak;
    m.rmsLinear = std::sqrt(sumSq / static_cast<double>(count));
    m.peakDb = linearToDb(m.peakLinear);
    m.rmsDb = linearToDb(m.rmsLinear);
    m.clipping = (m.peakLinear >= kClipThresholdLinear);
    return m;
}

inline MeterSnapshot measureS16(const int16_t* samples, size_t count) {
    MeterSnapshot m{};
    if (!samples || count == 0) {
        return m;
    }
    double peak = 0.0;
    double sumSq = 0.0;
    for (size_t i = 0; i < count; ++i) {
        const double v = static_cast<double>(samples[i]) / 32768.0;
        const double av = std::abs(v);
        if (av > peak) peak = av;
        sumSq += v * v;
    }
    m.peakLinear = peak;
    m.rmsLinear = std::sqrt(sumSq / static_cast<double>(count));
    m.peakDb = linearToDb(m.peakLinear);
    m.rmsDb = linearToDb(m.rmsLinear);
    m.clipping = (m.peakLinear >= kClipThresholdLinear);
    return m;
}

inline std::string meterToJson(const MeterSnapshot& m) {
    std::string out;
    out.reserve(96);
    out += "{\"peak_db\":";
    out += formatDouble(m.peakDb, 2);
    out += ",\"rms_db\":";
    out += formatDouble(m.rmsDb, 2);
    out += ",\"clipping\":";
    out += (m.clipping ? "true" : "false");
    out += "}";
    return out;
}

struct StereoMeterSnapshot {
    double peakLeftDb = kMinDb;
    double peakRightDb = kMinDb;
    double peakDb = kMinDb;
    double rmsDb = kMinDb;
    bool clipping = false;
};

inline StereoMeterSnapshot measureInterleavedStereoFloat(const float* data, size_t frames) {
    StereoMeterSnapshot m{};
    if (!data || frames == 0) {
        return m;
    }
    double peakL = 0.0;
    double peakR = 0.0;
    double sumSq = 0.0;
    for (size_t i = 0; i < frames; ++i) {
        const double l = std::isfinite(data[i * 2]) ? static_cast<double>(data[i * 2]) : 0.0;
        const double r = std::isfinite(data[i * 2 + 1]) ? static_cast<double>(data[i * 2 + 1]) : 0.0;
        const double al = std::abs(l);
        const double ar = std::abs(r);
        if (al > peakL) peakL = al;
        if (ar > peakR) peakR = ar;
        sumSq += l * l + r * r;
    }
    const double peak = std::max(peakL, peakR);
    const double rms = std::sqrt(sumSq / static_cast<double>(frames * 2));
    m.peakLeftDb = linearToDb(peakL);
    m.peakRightDb = linearToDb(peakR);
    m.peakDb = linearToDb(peak);
    m.rmsDb = linearToDb(rms);
    m.clipping = (peak >= kClipThresholdLinear);
    return m;
}

inline std::string stereoMeterToJson(const StereoMeterSnapshot& m) {
    std::string out;
    out.reserve(144);
    out += "{\"peak_db\":";
    out += formatDouble(m.peakDb, 2);
    out += ",\"peak_left_db\":";
    out += formatDouble(m.peakLeftDb, 2);
    out += ",\"peak_right_db\":";
    out += formatDouble(m.peakRightDb, 2);
    out += ",\"rms_db\":";
    out += formatDouble(m.rmsDb, 2);
    out += ",\"clipping\":";
    out += (m.clipping ? "true" : "false");
    out += "}";
    return out;
}

// ---------------------------------------------------------------------------
// Thread-safe PCM S16LE ring buffer for virtual / dry-run audio devices
// ---------------------------------------------------------------------------
class PcmRingBuffer {
public:
    explicit PcmRingBuffer(size_t capacitySamples = kAudioSampleRate * kAudioChannels * 2)
        : buffer_(std::clamp<size_t>(capacitySamples, 1024, 192000u * 8u), 0) {}

    void write(const int16_t* samples, size_t count) {
        if (!samples || count == 0) {
            return;
        }
        std::lock_guard<std::mutex> lock(mutex_);
        const size_t cap = buffer_.size();
        if (count >= cap) {
            std::memcpy(buffer_.data(), samples + (count - cap), cap * sizeof(int16_t));
            readPos_ = 0;
            writePos_ = 0;
            size_ = cap;
        } else {
            for (size_t i = 0; i < count; ++i) {
                buffer_[writePos_] = samples[i];
                writePos_ = (writePos_ + 1) % cap;
                if (size_ == cap) {
                    readPos_ = (readPos_ + 1) % cap;
                } else {
                    ++size_;
                }
            }
        }
        lastMeter_ = measureS16(samples, count);
    }

    size_t read(int16_t* dst, size_t count) {
        if (!dst || count == 0) {
            return 0;
        }
        std::lock_guard<std::mutex> lock(mutex_);
        const size_t cap = buffer_.size();
        const size_t toRead = std::min(count, size_);
        for (size_t i = 0; i < toRead; ++i) {
            dst[i] = buffer_[readPos_];
            readPos_ = (readPos_ + 1) % cap;
        }
        size_ -= toRead;
        if (toRead < count) {
            std::memset(dst + toRead, 0, (count - toRead) * sizeof(int16_t));
        }
        return toRead;
    }

    void setMeter(const MeterSnapshot& m) {
        std::lock_guard<std::mutex> lock(mutex_);
        lastMeter_ = m;
    }

    MeterSnapshot meter() const {
        std::lock_guard<std::mutex> lock(mutex_);
        return lastMeter_;
    }

private:
    mutable std::mutex mutex_;
    std::vector<int16_t> buffer_;
    size_t readPos_ = 0;
    size_t writePos_ = 0;
    size_t size_ = 0;
    MeterSnapshot lastMeter_{};
};

// ---------------------------------------------------------------------------
// Device descriptor & classification matching AudioDeviceDescriptor JSON keys
// ---------------------------------------------------------------------------
struct AudioDeviceRecord {
    std::string id;
    std::string name;
    std::string direction;  // "capture", "render", "loopback", "duplex", "virtual", "network"
    std::string kind;       // AudioDeviceKind enum string
    int channels = static_cast<int>(kAudioChannels);
    int sampleRate = static_cast<int>(kAudioSampleRate);
    int bitDepth = 16;
    bool isDefault = false;
    bool isExclusiveCapable = false;
    bool isVirtual = false;
    std::string peerId = "local";
    std::string backend;    // "win32-wasapi", "linux-pulse", "linux-alsa", "virtual"
    std::string provenance; // "measured" or "simulated"
    std::string osEnv = "unknown"; // "windows", "linux-native", "wsl2", "unknown"
};

inline std::string toLowerAscii(std::string_view input) {
    std::string out;
    out.reserve(input.size());
    for (char ch : input) {
        out.push_back(static_cast<char>(std::tolower(static_cast<unsigned char>(ch))));
    }
    return out;
}

inline bool isAsciiAlnum(char ch) {
    const unsigned char c = static_cast<unsigned char>(ch);
    return (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9');
}

inline bool containsBoundedToken(std::string_view lower, std::string_view token) {
    size_t pos = 0;
    while ((pos = lower.find(token, pos)) != std::string_view::npos) {
        const bool leftOk = (pos == 0) || !isAsciiAlnum(lower[pos - 1]);
        const size_t end = pos + token.size();
        const bool rightOk = (end == lower.size()) || !isAsciiAlnum(lower[end]);
        if (leftOk && rightOk) {
            return true;
        }
        ++pos;
    }
    return false;
}

inline std::string classifyAudioDeviceKind(
    std::string_view name,
    std::string_view direction,
    bool& outIsVirtual
) {
    const std::string lower = toLowerAscii(name);
    const bool matchesVirtual =
        lower.find("vb-cable") != std::string::npos ||
        lower.find("voicemeeter") != std::string::npos ||
        lower.find("virtual") != std::string::npos ||
        lower.find("blackhole") != std::string::npos ||
        lower.find("cable") != std::string::npos ||
        containsBoundedToken(lower, "vac") ||
        lower.find("null_sink") != std::string::npos ||
        lower.find("null-sink") != std::string::npos ||
        lower.find("dummy") != std::string::npos ||
        lower.find("rode unify") != std::string::npos ||
        lower.find("r\xc3\xb8" "de unify") != std::string::npos ||
        lower.find("r\xc3\x98" "de unify") != std::string::npos ||
        lower.find("steam streaming") != std::string::npos ||
        lower.find("oculus virtual") != std::string::npos ||
        lower.find("wave link") != std::string::npos ||
        lower.find("steelseries sonar") != std::string::npos ||
        lower.find("elgato") != std::string::npos;

    outIsVirtual = matchesVirtual || direction == "duplex" || direction == "virtual";

    if (direction == "loopback" || lower.find(".monitor") != std::string::npos ||
        lower.find("monitor of ") != std::string::npos || lower.find("stereo mix") != std::string::npos) {
        return "loopback";
    }
    if (matchesVirtual) {
        if (direction == "capture" || direction == "input") {
            return "virtual_input";
        }
        return "virtual_output";
    }
    if (lower.find("headset") != std::string::npos || lower.find("headphone") != std::string::npos ||
        lower.find("earbud") != std::string::npos || lower.find("airpod") != std::string::npos ||
        lower.find("hands-free") != std::string::npos) {
        return "headset";
    }
    if (lower.find("microphone") != std::string::npos || containsBoundedToken(lower, "mic") ||
        lower.find("webcam") != std::string::npos) {
        return "microphone";
    }
    if (lower.find("line in") != std::string::npos || lower.find("line-in") != std::string::npos ||
        containsBoundedToken(lower, "aux")) {
        return "line_in";
    }
    if (lower.find("line out") != std::string::npos || lower.find("line-out") != std::string::npos) {
        return "line_out";
    }
    if (lower.find("speaker") != std::string::npos || lower.find("hdmi") != std::string::npos ||
        lower.find("displayport") != std::string::npos || lower.find("output") != std::string::npos ||
        direction == "render" || direction == "output") {
        return "speaker";
    }
    return "misc";
}

inline std::string deviceToJson(const AudioDeviceRecord& d) {
    std::string out;
    out.reserve(320);
    out += "{\"device_id\":\"";
    out += jsonEscape(d.id);
    out += "\",\"name\":\"";
    out += jsonEscape(d.name);
    out += "\",\"direction\":\"";
    out += jsonEscape(d.direction);
    out += "\",\"kind\":\"";
    out += jsonEscape(d.kind);
    out += "\",\"backend\":\"";
    out += jsonEscape(d.backend);
    out += "\",\"sample_rate_hz\":";
    out += std::to_string(d.sampleRate);
    out += ",\"channels\":";
    out += std::to_string(d.channels);
    out += ",\"bit_depth\":";
    out += std::to_string(d.bitDepth);
    out += ",\"is_default\":";
    out += (d.isDefault ? "true" : "false");
    out += ",\"is_exclusive_capable\":";
    out += (d.isExclusiveCapable ? "true" : "false");
    out += ",\"peer_id\":\"";
    out += jsonEscape(d.peerId);
    out += "\",\"provenance\":\"";
    out += jsonEscape(d.provenance);
    out += "\",\"os_env\":\"";
    out += jsonEscape(d.osEnv);
    out += "\",\"metadata\":{\"is_virtual\":";
    out += (d.isVirtual ? "true" : "false");
    out += "}}";
    return out;
}

inline std::string devicesToJsonArray(const std::vector<AudioDeviceRecord>& devices) {
    std::string out = "[";
    for (size_t i = 0; i < devices.size(); ++i) {
        if (i > 0) out.push_back(',');
        out += deviceToJson(devices[i]);
    }
    out.push_back(']');
    return out;
}

// ---------------------------------------------------------------------------
// Line protocol parsing helpers
// ---------------------------------------------------------------------------
inline std::string_view trimAscii(std::string_view sv) {
    while (!sv.empty() && std::isspace(static_cast<unsigned char>(sv.front()))) {
        sv.remove_prefix(1);
    }
    while (!sv.empty() && std::isspace(static_cast<unsigned char>(sv.back()))) {
        sv.remove_suffix(1);
    }
    return sv;
}

inline std::string_view nextToken(std::string_view& rest) {
    while (!rest.empty() && (rest.front() == ' ' || rest.front() == '\t')) {
        rest.remove_prefix(1);
    }
    const size_t pos = rest.find_first_of(" \t");
    if (pos == std::string_view::npos) {
        std::string_view tok = rest;
        rest = {};
        return tok;
    }
    std::string_view tok = rest.substr(0, pos);
    rest.remove_prefix(pos);
    while (!rest.empty() && (rest.front() == ' ' || rest.front() == '\t')) {
        rest.remove_prefix(1);
    }
    return tok;
}

inline bool parseBoundedInt(std::string_view sv, int minVal, int maxVal, int& out) {
    if (sv.empty()) {
        return false;
    }
    int parsed = 0;
    auto [ptr, ec] = std::from_chars(sv.data(), sv.data() + sv.size(), parsed);
    if (ec != std::errc{} || ptr != sv.data() + sv.size()) {
        return false;
    }
    if (parsed < minVal || parsed > maxVal) {
        return false;
    }
    out = parsed;
    return true;
}

inline bool isValidDirection(std::string_view dir) {
    return dir == "capture" || dir == "render" || dir == "loopback" ||
           dir == "duplex" || dir == "virtual" || dir == "network" ||
           dir == "input" || dir == "output";
}

// ---------------------------------------------------------------------------
// Shared offline DSP + framing self-test
// ---------------------------------------------------------------------------
inline bool runCommonSelfTest(std::string_view backendLabel) {
    // 1. RMAD v1 header roundtrip + invalid rejection
    RmadHeader hdr{};
    hdr.version = kRmadVersion;
    hdr.codec = kRmadCodecImaAdpcm;
    hdr.channels = 2;
    hdr.flags = kRmadFlagSilence;
    hdr.streamId = 7;
    hdr.sequence = 42;
    hdr.sampleRate = 48000;
    hdr.frameCount = 480;
    hdr.ptsUs = 123456789012ULL;
    hdr.payloadLen = 488;
    const auto rawHdr = encodeRmadHeader(hdr);
    RmadHeader decodedHdr{};
    if (!decodeRmadHeader(rawHdr.data(), rawHdr.size(), decodedHdr) ||
        decodedHdr.streamId != hdr.streamId ||
        decodedHdr.sequence != hdr.sequence || decodedHdr.ptsUs != hdr.ptsUs ||
        decodedHdr.frameCount != hdr.frameCount ||
        decodedHdr.payloadLen != hdr.payloadLen || decodedHdr.codec != hdr.codec) {
        return false;
    }
    auto badHdr = rawHdr;
    badHdr[4] = 99;
    if (decodeRmadHeader(badHdr.data(), badHdr.size(), decodedHdr)) {
        return false;
    }

    // 2. Base64 roundtrip
    const std::string probe = "RigMesh-Audio-Engine!";
    const std::string b64 = base64Encode(reinterpret_cast<const uint8_t*>(probe.data()), probe.size());
    std::vector<uint8_t> b64Out;
    if (!base64Decode(b64, b64Out) || b64Out.size() != probe.size() ||
        std::memcmp(b64Out.data(), probe.data(), probe.size()) != 0) {
        return false;
    }

    // 3. IMA-ADPCM stereo roundtrip
    std::vector<int16_t> stereo(kAudioBlockSamples * 2, 0);
    double phase = 0.0;
    generateSyntheticSineS16(stereo.data(), kAudioBlockSamples, 2, kAudioSampleRate, phase, 440.0, 0.4);
    ImaAdpcmStereoEncoder enc;
    const auto adpcm = enc.encodeBlock(stereo.data(), kAudioBlockSamples);
    std::vector<int16_t> adpcmDecoded;
    if (!ImaAdpcmStereoDecoder::decodeBlock(adpcm.data(), adpcm.size(), adpcmDecoded) ||
        adpcmDecoded.size() != stereo.size()) {
        return false;
    }
    double mse = 0.0;
    for (size_t i = 0; i < stereo.size(); ++i) {
        const double err = static_cast<double>(stereo[i]) - static_cast<double>(adpcmDecoded[i]);
        mse += err * err;
    }
    const double rmse = std::sqrt(mse / static_cast<double>(stereo.size()));
    if (rmse > 1500.0) {
        return false;
    }

    // 4. High-pass biquad attenuation check (30 Hz vs 4 kHz)
    BiquadFilter hpf;
    hpf.configure(BiquadType::HighPass, 48000.0, 200.0, 0.7071);
    std::vector<float> low(2400, 0.0f);
    for (size_t i = 0; i < low.size(); ++i) {
        low[i] = static_cast<float>(0.5 * std::sin(2.0 * kPi * 30.0 * static_cast<double>(i) / 48000.0));
    }
    hpf.processBlock(low.data(), low.size());
    const MeterSnapshot lowMeter = measureFloat(low.data() + 1200, 1200);
    if (lowMeter.rmsDb > -25.0) {
        return false;
    }

    // 5. Brickwall limiter ceiling enforcement
    BrickwallLimiter lim;
    lim.configure(48000.0, -1.0, 50.0);
    for (size_t i = 0; i < 480; ++i) {
        const float out = lim.processSample(2.0f);
        if (std::abs(out) > static_cast<float>(lim.ceilingLinear()) + 1e-5f) {
            return false;
        }
    }

    // 6. Noise gate & Compressor sanity
    NoiseGate gate;
    gate.configure(48000.0, -30.0, 1.0, 5.0, 20.0);
    for (size_t i = 0; i < 4800; ++i) {
        (void)gate.processSample(0.001f);
    }
    if (gate.currentGain() > 0.05) {
        return false;
    }

    Compressor comp;
    comp.configure(48000.0, -18.0, 4.0, 2.0, 50.0, 0.0);
    for (size_t i = 0; i < 2400; ++i) {
        (void)comp.processSample(0.7f);
    }
    if (comp.currentGainReductionDb() < 6.0) {
        return false;
    }

    // 7. JSON serialization sanity
    AudioDeviceRecord dev{};
    dev.id = "self-test:1";
    dev.name = "Self-Test \"Studio\"";
    dev.direction = "duplex";
    dev.kind = "virtual_output";
    dev.isVirtual = true;
    dev.backend = std::string(backendLabel);
    dev.provenance = "simulated";
    const std::string json = deviceToJson(dev);
    if (json.find("\\\"Studio\\\"") == std::string::npos) {
        return false;
    }

    std::printf("SELF_TEST_OK backend=%.*s\n", static_cast<int>(backendLabel.size()), backendLabel.data());
    std::fflush(stdout);
    return true;
}

} // namespace rigmesh::audio_engine
