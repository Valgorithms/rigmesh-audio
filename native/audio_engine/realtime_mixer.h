#pragma once

#include "audio_engine_protocol.h"

#include <algorithm>
#include <atomic>
#include <cctype>
#include <cmath>
#include <cstddef>
#include <cstdint>
#include <cstdlib>
#include <map>
#include <mutex>
#include <set>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace rigmesh::audio_engine {

inline constexpr size_t kMaxMixerJsonBytes = 256u * 1024u;
inline constexpr int kMaxMixerJsonDepth = 16;
inline constexpr size_t kMaxMixerStrips = 256u;
inline constexpr size_t kMaxMixerBuses = 256u;
inline constexpr size_t kMaxMixerRoutes = 4096u;
inline constexpr double kSqrt2 = 1.41421356237309504880;
inline constexpr double kVuReleaseDbPerSec = 24.0;

struct DspParams {
    bool hpfEnabled = false;
    double hpfHz = 80.0;
    bool gateEnabled = false;
    double gateThresholdDb = -42.0;
    double gateAttackMs = 5.0;
    double gateReleaseMs = 120.0;
    bool eqEnabled = false;
    double lowGainDb = 0.0;
    double midGainDb = 0.0;
    double midFreqHz = 1000.0;
    double midQ = 1.0;
    double highGainDb = 0.0;
    bool compEnabled = false;
    double compThresholdDb = -18.0;
    double compRatio = 3.0;
    double compAttackMs = 10.0;
    double compReleaseMs = 100.0;
    double compMakeupDb = 0.0;
    bool limiterEnabled = false;
    double limiterCeilingDb = -1.0;
};

struct StripConfig {
    std::string channelId;
    std::string role;
    std::string sourceDeviceId;
    double gainDb = 0.0;
    double pan = 0.0;
    bool muted = false;
    bool solo = false;
    bool mono = false;
    DspParams dsp{};
};

struct BusConfig {
    std::string busId;
    std::string role;
    std::string outputDeviceId;
    double gainDb = 0.0;
    double pan = 0.0;
    bool muted = false;
    bool solo = false;
    bool mono = false;
    bool limiterEnabled = true;
    std::string mixMinusExcludeStripId;
    DspParams dsp{};
};

struct RouteConfig {
    std::string stripId;
    std::string busId;
    bool enabled = true;
    double sendGainDb = 0.0;
    bool preFader = false;
};

struct MixerConfig {
    uint32_t sampleRateHz = kAudioSampleRate;
    size_t blockSizeFrames = kAudioBlockSamples;
    bool masterMuted = false;
    std::vector<StripConfig> strips;
    std::vector<BusConfig> buses;
    std::vector<RouteConfig> routes;
};

namespace detail {

inline double clampFinite(double value, double minVal, double maxVal, double fallback) {
    if (!std::isfinite(value)) {
        return fallback;
    }
    return std::clamp(value, minVal, maxVal);
}

inline void appendUtf8Codepoint(std::string& out, uint32_t cp) {
    if (cp <= 0x7Fu) {
        out.push_back(static_cast<char>(cp));
    } else if (cp <= 0x7FFu) {
        out.push_back(static_cast<char>(0xC0u | ((cp >> 6) & 0x1Fu)));
        out.push_back(static_cast<char>(0x80u | (cp & 0x3Fu)));
    } else if (cp <= 0xFFFFu) {
        out.push_back(static_cast<char>(0xE0u | ((cp >> 12) & 0x0Fu)));
        out.push_back(static_cast<char>(0x80u | ((cp >> 6) & 0x3Fu)));
        out.push_back(static_cast<char>(0x80u | (cp & 0x3Fu)));
    } else if (cp <= 0x10FFFFu) {
        out.push_back(static_cast<char>(0xF0u | ((cp >> 18) & 0x07u)));
        out.push_back(static_cast<char>(0x80u | ((cp >> 12) & 0x3Fu)));
        out.push_back(static_cast<char>(0x80u | ((cp >> 6) & 0x3Fu)));
        out.push_back(static_cast<char>(0x80u | (cp & 0x3Fu)));
    }
}

struct JsonValue {
    enum class Type { Null, Bool, Number, String, Array, Object };

    Type type = Type::Null;
    bool boolVal = false;
    double numVal = 0.0;
    std::string strVal;
    std::vector<JsonValue> arrVal;
    std::map<std::string, JsonValue> objVal;

    const JsonValue* find(const std::string& key) const {
        if (type != Type::Object) {
            return nullptr;
        }
        auto it = objVal.find(key);
        return (it != objVal.end()) ? &it->second : nullptr;
    }
};

class BoundedJsonParser {
public:
    explicit BoundedJsonParser(std::string_view input) : input_(input) {}

    bool parseRootObject(JsonValue& out, std::string* errOut) {
        if (input_.empty()) {
            return fail("empty_json", errOut);
        }
        if (input_.size() > kMaxMixerJsonBytes) {
            return fail("json_too_large", errOut);
        }
        skipWhitespace();
        if (pos_ >= input_.size() || input_[pos_] != '{') {
            return fail("expected_root_object", errOut);
        }
        if (!parseValue(out, 1, errOut)) {
            return false;
        }
        skipWhitespace();
        if (pos_ != input_.size()) {
            return fail("trailing_data", errOut);
        }
        return true;
    }

private:
    bool fail(const char* msg, std::string* errOut) const {
        if (errOut) {
            *errOut = msg;
        }
        return false;
    }

    void skipWhitespace() {
        while (pos_ < input_.size()) {
            const char c = input_[pos_];
            if (c == ' ' || c == '\t' || c == '\r' || c == '\n') {
                ++pos_;
            } else {
                break;
            }
        }
    }

    bool parseValue(JsonValue& out, int depth, std::string* errOut) {
        if (depth > kMaxMixerJsonDepth) {
            return fail("json_depth_exceeded", errOut);
        }
        skipWhitespace();
        if (pos_ >= input_.size()) {
            return fail("unexpected_eof", errOut);
        }
        const char c = input_[pos_];
        if (c == '{') return parseObject(out, depth, errOut);
        if (c == '[') return parseArray(out, depth, errOut);
        if (c == '"') {
            out = JsonValue{};
            out.type = JsonValue::Type::String;
            return parseString(out.strVal, errOut);
        }
        if (c == 't') return parseLiteral("true", JsonValue::Type::Bool, true, out, errOut);
        if (c == 'f') return parseLiteral("false", JsonValue::Type::Bool, false, out, errOut);
        if (c == 'n') return parseLiteral("null", JsonValue::Type::Null, false, out, errOut);
        if (c == '-' || (c >= '0' && c <= '9')) {
            return parseNumber(out, errOut);
        }
        return fail("invalid_json_token", errOut);
    }

    bool parseLiteral(
        std::string_view lit,
        JsonValue::Type type,
        bool boolVal,
        JsonValue& out,
        std::string* errOut
    ) {
        if (input_.substr(pos_, lit.size()) != lit) {
            return fail("invalid_json_literal", errOut);
        }
        pos_ += lit.size();
        out = JsonValue{};
        out.type = type;
        out.boolVal = boolVal;
        return true;
    }

    bool parseHex4(uint32_t& out) {
        if (pos_ + 4 > input_.size()) {
            return false;
        }
        uint32_t val = 0;
        for (int i = 0; i < 4; ++i) {
            const char c = input_[pos_++];
            val <<= 4;
            if (c >= '0' && c <= '9') {
                val |= static_cast<uint32_t>(c - '0');
            } else if (c >= 'a' && c <= 'f') {
                val |= static_cast<uint32_t>(c - 'a' + 10);
            } else if (c >= 'A' && c <= 'F') {
                val |= static_cast<uint32_t>(c - 'A' + 10);
            } else {
                return false;
            }
        }
        out = val;
        return true;
    }

    bool parseString(std::string& out, std::string* errOut) {
        out.clear();
        if (pos_ >= input_.size() || input_[pos_] != '"') {
            return fail("expected_quote", errOut);
        }
        ++pos_;
        while (pos_ < input_.size()) {
            const unsigned char uc = static_cast<unsigned char>(input_[pos_++]);
            if (uc == '"') {
                return true;
            }
            if (uc < 0x20u) {
                return fail("unescaped_control_char", errOut);
            }
            if (uc != '\\') {
                out.push_back(static_cast<char>(uc));
                continue;
            }
            if (pos_ >= input_.size()) {
                return fail("unterminated_escape", errOut);
            }
            const char esc = input_[pos_++];
            switch (esc) {
                case '"': out.push_back('"'); break;
                case '\\': out.push_back('\\'); break;
                case '/': out.push_back('/'); break;
                case 'b': out.push_back('\b'); break;
                case 'f': out.push_back('\f'); break;
                case 'n': out.push_back('\n'); break;
                case 'r': out.push_back('\r'); break;
                case 't': out.push_back('\t'); break;
                case 'u': {
                    uint32_t cp = 0;
                    if (!parseHex4(cp)) {
                        return fail("invalid_unicode_escape", errOut);
                    }
                    if (cp >= 0xD800u && cp <= 0xDBFFu) {
                        if (pos_ + 2 > input_.size() || input_[pos_] != '\\' || input_[pos_ + 1] != 'u') {
                            return fail("invalid_surrogate_pair", errOut);
                        }
                        pos_ += 2;
                        uint32_t low = 0;
                        if (!parseHex4(low) || low < 0xDC00u || low > 0xDFFFu) {
                            return fail("invalid_surrogate_pair", errOut);
                        }
                        cp = 0x10000u + (((cp - 0xD800u) << 10) | (low - 0xDC00u));
                    } else if (cp >= 0xDC00u && cp <= 0xDFFFu) {
                        return fail("unpaired_low_surrogate", errOut);
                    }
                    appendUtf8Codepoint(out, cp);
                    break;
                }
                default:
                    return fail("invalid_escape_sequence", errOut);
            }
        }
        return fail("unterminated_string", errOut);
    }

    bool parseNumber(JsonValue& out, std::string* errOut) {
        const size_t start = pos_;
        if (pos_ < input_.size() && input_[pos_] == '-') {
            ++pos_;
        }
        if (pos_ >= input_.size()) {
            return fail("invalid_number", errOut);
        }
        if (input_[pos_] == '0') {
            ++pos_;
            if (pos_ < input_.size() && std::isdigit(static_cast<unsigned char>(input_[pos_]))) {
                return fail("invalid_number_leading_zero", errOut);
            }
        } else if (input_[pos_] >= '1' && input_[pos_] <= '9') {
            while (pos_ < input_.size() && std::isdigit(static_cast<unsigned char>(input_[pos_]))) {
                ++pos_;
            }
        } else {
            return fail("invalid_number", errOut);
        }
        if (pos_ < input_.size() && input_[pos_] == '.') {
            ++pos_;
            if (pos_ >= input_.size() || !std::isdigit(static_cast<unsigned char>(input_[pos_]))) {
                return fail("invalid_number_fraction", errOut);
            }
            while (pos_ < input_.size() && std::isdigit(static_cast<unsigned char>(input_[pos_]))) {
                ++pos_;
            }
        }
        if (pos_ < input_.size() && (input_[pos_] == 'e' || input_[pos_] == 'E')) {
            ++pos_;
            if (pos_ < input_.size() && (input_[pos_] == '+' || input_[pos_] == '-')) {
                ++pos_;
            }
            if (pos_ >= input_.size() || !std::isdigit(static_cast<unsigned char>(input_[pos_]))) {
                return fail("invalid_number_exponent", errOut);
            }
            while (pos_ < input_.size() && std::isdigit(static_cast<unsigned char>(input_[pos_]))) {
                ++pos_;
            }
        }

        const std::string token(input_.substr(start, pos_ - start));
        char* endPtr = nullptr;
        const double val = std::strtod(token.c_str(), &endPtr);
        if (!endPtr || static_cast<size_t>(endPtr - token.c_str()) != token.size() || !std::isfinite(val)) {
            return fail("invalid_number_value", errOut);
        }
        out = JsonValue{};
        out.type = JsonValue::Type::Number;
        out.numVal = val;
        return true;
    }

    bool parseArray(JsonValue& out, int depth, std::string* errOut) {
        out = JsonValue{};
        out.type = JsonValue::Type::Array;
        ++pos_; // consume '['
        skipWhitespace();
        if (pos_ < input_.size() && input_[pos_] == ']') {
            ++pos_;
            return true;
        }
        while (pos_ < input_.size()) {
            JsonValue elem;
            if (!parseValue(elem, depth + 1, errOut)) {
                return false;
            }
            out.arrVal.push_back(std::move(elem));
            skipWhitespace();
            if (pos_ >= input_.size()) {
                return fail("unterminated_array", errOut);
            }
            if (input_[pos_] == ']') {
                ++pos_;
                return true;
            }
            if (input_[pos_] != ',') {
                return fail("expected_comma_in_array", errOut);
            }
            ++pos_;
        }
        return fail("unterminated_array", errOut);
    }

    bool parseObject(JsonValue& out, int depth, std::string* errOut) {
        out = JsonValue{};
        out.type = JsonValue::Type::Object;
        ++pos_; // consume '{'
        skipWhitespace();
        if (pos_ < input_.size() && input_[pos_] == '}') {
            ++pos_;
            return true;
        }
        while (pos_ < input_.size()) {
            skipWhitespace();
            if (pos_ >= input_.size() || input_[pos_] != '"') {
                return fail("expected_object_key", errOut);
            }
            std::string key;
            if (!parseString(key, errOut)) {
                return false;
            }
            skipWhitespace();
            if (pos_ >= input_.size() || input_[pos_] != ':') {
                return fail("expected_colon", errOut);
            }
            ++pos_;
            JsonValue val;
            if (!parseValue(val, depth + 1, errOut)) {
                return false;
            }
            out.objVal[std::move(key)] = std::move(val);
            skipWhitespace();
            if (pos_ >= input_.size()) {
                return fail("unterminated_object", errOut);
            }
            if (input_[pos_] == '}') {
                ++pos_;
                return true;
            }
            if (input_[pos_] != ',') {
                return fail("expected_comma_in_object", errOut);
            }
            ++pos_;
        }
        return fail("unterminated_object", errOut);
    }

    std::string_view input_;
    size_t pos_ = 0;
};

inline bool readOptionalBool(const JsonValue& obj, const std::string& key, bool& out, std::string* errOut) {
    const JsonValue* v = obj.find(key);
    if (!v) return true;
    if (v->type != JsonValue::Type::Bool) {
        if (errOut) *errOut = "expected_bool_" + key;
        return false;
    }
    out = v->boolVal;
    return true;
}

inline bool readOptionalDouble(
    const JsonValue& obj,
    const std::string& key,
    double& out,
    double minVal,
    double maxVal,
    double fallback,
    std::string* errOut
) {
    const JsonValue* v = obj.find(key);
    if (!v) return true;
    if (v->type != JsonValue::Type::Number) {
        if (errOut) *errOut = "expected_number_" + key;
        return false;
    }
    out = clampFinite(v->numVal, minVal, maxVal, fallback);
    return true;
}

inline bool readOptionalNullableString(
    const JsonValue& obj,
    const std::string& key,
    std::string& out,
    std::string* errOut
) {
    const JsonValue* v = obj.find(key);
    if (!v) return true;
    if (v->type == JsonValue::Type::Null) {
        out.clear();
        return true;
    }
    if (v->type != JsonValue::Type::String) {
        if (errOut) *errOut = "expected_string_" + key;
        return false;
    }
    out = v->strVal;
    return true;
}

inline bool parseDspParams(const JsonValue& obj, DspParams& dsp, std::string* errOut) {
    if (obj.type != JsonValue::Type::Object) {
        if (errOut) *errOut = "expected_dsp_object";
        return false;
    }
    return readOptionalBool(obj, "hpf_enabled", dsp.hpfEnabled, errOut) &&
           readOptionalDouble(obj, "hpf_hz", dsp.hpfHz, 20.0, 500.0, 80.0, errOut) &&
           readOptionalBool(obj, "gate_enabled", dsp.gateEnabled, errOut) &&
           readOptionalDouble(obj, "gate_threshold_db", dsp.gateThresholdDb, -96.0, 0.0, -42.0, errOut) &&
           readOptionalDouble(obj, "gate_attack_ms", dsp.gateAttackMs, 0.1, 200.0, 5.0, errOut) &&
           readOptionalDouble(obj, "gate_release_ms", dsp.gateReleaseMs, 5.0, 2000.0, 120.0, errOut) &&
           readOptionalBool(obj, "eq_enabled", dsp.eqEnabled, errOut) &&
           readOptionalDouble(obj, "low_gain_db", dsp.lowGainDb, -24.0, 24.0, 0.0, errOut) &&
           readOptionalDouble(obj, "mid_gain_db", dsp.midGainDb, -24.0, 24.0, 0.0, errOut) &&
           readOptionalDouble(obj, "mid_freq_hz", dsp.midFreqHz, 100.0, 8000.0, 1000.0, errOut) &&
           readOptionalDouble(obj, "mid_q", dsp.midQ, 0.1, 12.0, 1.0, errOut) &&
           readOptionalDouble(obj, "high_gain_db", dsp.highGainDb, -24.0, 24.0, 0.0, errOut) &&
           readOptionalBool(obj, "comp_enabled", dsp.compEnabled, errOut) &&
           readOptionalDouble(obj, "comp_threshold_db", dsp.compThresholdDb, -60.0, 0.0, -18.0, errOut) &&
           readOptionalDouble(obj, "comp_ratio", dsp.compRatio, 1.0, 20.0, 3.0, errOut) &&
           readOptionalDouble(obj, "comp_attack_ms", dsp.compAttackMs, 0.1, 200.0, 10.0, errOut) &&
           readOptionalDouble(obj, "comp_release_ms", dsp.compReleaseMs, 5.0, 2000.0, 100.0, errOut) &&
           readOptionalDouble(obj, "comp_makeup_db", dsp.compMakeupDb, -12.0, 24.0, 0.0, errOut) &&
           readOptionalBool(obj, "limiter_enabled", dsp.limiterEnabled, errOut) &&
           readOptionalDouble(obj, "limiter_ceiling_db", dsp.limiterCeilingDb, -24.0, 0.0, -1.0, errOut);
}

inline void updateMeterBallistics(
    StereoMeterSnapshot& state,
    const StereoMeterSnapshot& instant,
    double blockDurationSec
) {
    const double decayDb = kVuReleaseDbPerSec * std::max(0.0, blockDurationSec);
    auto smooth = [decayDb](double prev, double cur) -> double {
        if (!std::isfinite(cur) || cur <= kMinDb) {
            return std::max(kMinDb, prev - decayDb);
        }
        if (!std::isfinite(prev) || cur >= prev) {
            return cur;
        }
        return std::max(cur, prev - decayDb);
    };
    state.peakLeftDb = smooth(state.peakLeftDb, instant.peakLeftDb);
    state.peakRightDb = smooth(state.peakRightDb, instant.peakRightDb);
    state.peakDb = smooth(state.peakDb, instant.peakDb);
    state.rmsDb = smooth(state.rmsDb, instant.rmsDb);
    state.clipping = instant.clipping;
}

inline bool isFeedbackLoopPair(
    std::string_view stripSourceId,
    std::string_view busOutputId,
    std::string_view busRole = {}
) {
    constexpr std::string_view kLoopbackPrefix = "wasapi:loopback:";
    constexpr std::string_view kAppLoopbackPrefix = "wasapi:app:";
    constexpr std::string_view kRenderPrefix = "wasapi:render:";
    if (busOutputId.size() <= kRenderPrefix.size() ||
        busOutputId.substr(0, kRenderPrefix.size()) != kRenderPrefix) {
        return false;
    }
    // Process-loopback captures an app that is already audible on Windows' physical render endpoint;
    // routing it to a local hardware monitor/speaker bus always duplicates/mirrors local audio.
    if (busRole == "hardware_bus" &&
        stripSourceId.size() > kAppLoopbackPrefix.size() &&
        stripSourceId.substr(0, kAppLoopbackPrefix.size()) == kAppLoopbackPrefix) {
        return true;
    }
    if (stripSourceId.size() <= kLoopbackPrefix.size() ||
        stripSourceId.substr(0, kLoopbackPrefix.size()) != kLoopbackPrefix) {
        return false;
    }
    return stripSourceId.substr(kLoopbackPrefix.size()) == busOutputId.substr(kRenderPrefix.size());
}

class StereoDspChain {
public:
    void processStereo(float* data, size_t frames, double sampleRate, const DspParams& p, bool forceLimiter) {
        if (!data || frames == 0) {
            return;
        }
        syncParams(sampleRate, p);

        if (p.hpfEnabled) {
            for (size_t i = 0; i < frames; ++i) {
                data[i * 2] = hpfL_.processSample(data[i * 2]);
                data[i * 2 + 1] = hpfR_.processSample(data[i * 2 + 1]);
            }
        }
        if (p.gateEnabled) {
            gate_.processInterleaved(data, frames, 2);
        }
        if (p.eqEnabled) {
            for (size_t i = 0; i < frames; ++i) {
                float l = lowL_.processSample(data[i * 2]);
                float r = lowR_.processSample(data[i * 2 + 1]);
                l = midL_.processSample(l);
                r = midR_.processSample(r);
                data[i * 2] = highL_.processSample(l);
                data[i * 2 + 1] = highR_.processSample(r);
            }
        }
        if (p.compEnabled) {
            comp_.processInterleaved(data, frames, 2);
        }
        if (p.limiterEnabled || forceLimiter) {
            limiter_.processInterleaved(data, frames, 2);
        }
    }

private:
    void syncParams(double sampleRate, const DspParams& p) {
        const double sr = std::clamp(sampleRate, static_cast<double>(kMinSampleRate), static_cast<double>(kMaxSampleRate));
        const bool srChanged = (!initialized_ || sr != configuredRate_);

        if (srChanged || p.hpfHz != lastHpfHz_) {
            hpfL_.configure(BiquadType::HighPass, sr, p.hpfHz, 0.7071);
            hpfR_.configure(BiquadType::HighPass, sr, p.hpfHz, 0.7071);
            lastHpfHz_ = p.hpfHz;
        }
        if (srChanged || p.lowGainDb != lastLowGainDb_) {
            lowL_.configure(BiquadType::LowShelf, sr, 120.0, 0.7071, p.lowGainDb);
            lowR_.configure(BiquadType::LowShelf, sr, 120.0, 0.7071, p.lowGainDb);
            lastLowGainDb_ = p.lowGainDb;
        }
        if (srChanged || p.midGainDb != lastMidGainDb_ || p.midFreqHz != lastMidFreqHz_ || p.midQ != lastMidQ_) {
            midL_.configure(BiquadType::PeakingEQ, sr, p.midFreqHz, p.midQ, p.midGainDb);
            midR_.configure(BiquadType::PeakingEQ, sr, p.midFreqHz, p.midQ, p.midGainDb);
            lastMidGainDb_ = p.midGainDb;
            lastMidFreqHz_ = p.midFreqHz;
            lastMidQ_ = p.midQ;
        }
        if (srChanged || p.highGainDb != lastHighGainDb_) {
            highL_.configure(BiquadType::HighShelf, sr, 8000.0, 0.7071, p.highGainDb);
            highR_.configure(BiquadType::HighShelf, sr, 8000.0, 0.7071, p.highGainDb);
            lastHighGainDb_ = p.highGainDb;
        }
        if (srChanged || p.gateThresholdDb != lastGateThreshDb_ ||
            p.gateAttackMs != lastGateAttackMs_ || p.gateReleaseMs != lastGateReleaseMs_) {
            gate_.configure(sr, p.gateThresholdDb, p.gateAttackMs, 20.0, p.gateReleaseMs);
            lastGateThreshDb_ = p.gateThresholdDb;
            lastGateAttackMs_ = p.gateAttackMs;
            lastGateReleaseMs_ = p.gateReleaseMs;
        }
        if (srChanged || p.compThresholdDb != lastCompThreshDb_ || p.compRatio != lastCompRatio_ ||
            p.compAttackMs != lastCompAttackMs_ || p.compReleaseMs != lastCompReleaseMs_ ||
            p.compMakeupDb != lastCompMakeupDb_) {
            comp_.configure(sr, p.compThresholdDb, p.compRatio, p.compAttackMs, p.compReleaseMs, p.compMakeupDb);
            lastCompThreshDb_ = p.compThresholdDb;
            lastCompRatio_ = p.compRatio;
            lastCompAttackMs_ = p.compAttackMs;
            lastCompReleaseMs_ = p.compReleaseMs;
            lastCompMakeupDb_ = p.compMakeupDb;
        }
        if (srChanged || p.limiterCeilingDb != lastLimiterCeilingDb_) {
            limiter_.configure(sr, p.limiterCeilingDb, 50.0);
            lastLimiterCeilingDb_ = p.limiterCeilingDb;
        }

        configuredRate_ = sr;
        initialized_ = true;
    }

    BiquadFilter hpfL_{};
    BiquadFilter hpfR_{};
    BiquadFilter lowL_{};
    BiquadFilter lowR_{};
    BiquadFilter midL_{};
    BiquadFilter midR_{};
    BiquadFilter highL_{};
    BiquadFilter highR_{};
    NoiseGate gate_{};
    Compressor comp_{};
    BrickwallLimiter limiter_{};

    bool initialized_ = false;
    double configuredRate_ = 0.0;
    double lastHpfHz_ = -1.0;
    double lastLowGainDb_ = 999.0;
    double lastMidGainDb_ = 999.0;
    double lastMidFreqHz_ = -1.0;
    double lastMidQ_ = -1.0;
    double lastHighGainDb_ = 999.0;
    double lastGateThreshDb_ = 999.0;
    double lastGateAttackMs_ = -1.0;
    double lastGateReleaseMs_ = -1.0;
    double lastCompThreshDb_ = 999.0;
    double lastCompRatio_ = -1.0;
    double lastCompAttackMs_ = -1.0;
    double lastCompReleaseMs_ = -1.0;
    double lastCompMakeupDb_ = 999.0;
    double lastLimiterCeilingDb_ = 999.0;
};

} // namespace detail

inline bool parseMixerConfigJson(std::string_view json, MixerConfig& out, std::string* errOut = nullptr) {
    detail::BoundedJsonParser parser(json);
    detail::JsonValue root;
    if (!parser.parseRootObject(root, errOut)) {
        return false;
    }

    MixerConfig cfg{};
    if (const auto* sr = root.find("sample_rate_hz")) {
        if (sr->type != detail::JsonValue::Type::Number) {
            if (errOut) *errOut = "expected_number_sample_rate_hz";
            return false;
        }
        const double clamped = detail::clampFinite(
            sr->numVal, static_cast<double>(kMinSampleRate), static_cast<double>(kMaxSampleRate),
            static_cast<double>(kAudioSampleRate));
        cfg.sampleRateHz = static_cast<uint32_t>(std::llround(clamped));
    }
    if (const auto* bs = root.find("block_size_frames")) {
        if (bs->type != detail::JsonValue::Type::Number) {
            if (errOut) *errOut = "expected_number_block_size_frames";
            return false;
        }
        const double clamped = detail::clampFinite(
            bs->numVal, 32.0, 8192.0, static_cast<double>(kAudioBlockSamples));
        cfg.blockSizeFrames = static_cast<size_t>(std::llround(clamped));
    }
    if (!detail::readOptionalBool(root, "master_muted", cfg.masterMuted, errOut)) {
        return false;
    }

    const detail::JsonValue* stripsArr = root.find("strips");
    if (!stripsArr) {
        stripsArr = root.find("inputs");
    }
    if (stripsArr) {
        if (stripsArr->type != detail::JsonValue::Type::Array) {
            if (errOut) *errOut = "expected_array_strips";
            return false;
        }
        if (stripsArr->arrVal.size() > kMaxMixerStrips) {
            if (errOut) *errOut = "too_many_strips";
            return false;
        }
        for (const auto& item : stripsArr->arrVal) {
            if (item.type != detail::JsonValue::Type::Object) {
                if (errOut) *errOut = "expected_strip_object";
                return false;
            }
            StripConfig s{};
            if (!detail::readOptionalNullableString(item, "channel_id", s.channelId, errOut)) {
                return false;
            }
            if (s.channelId.empty()) {
                if (!detail::readOptionalNullableString(item, "strip_id", s.channelId, errOut)) {
                    return false;
                }
            }
            if (!detail::readOptionalNullableString(item, "role", s.role, errOut) ||
                !detail::readOptionalNullableString(item, "source_device_id", s.sourceDeviceId, errOut) ||
                !detail::readOptionalDouble(item, "gain_db", s.gainDb, -96.0, 24.0, 0.0, errOut) ||
                !detail::readOptionalDouble(item, "pan", s.pan, -1.0, 1.0, 0.0, errOut) ||
                !detail::readOptionalBool(item, "muted", s.muted, errOut) ||
                !detail::readOptionalBool(item, "solo", s.solo, errOut) ||
                !detail::readOptionalBool(item, "mono", s.mono, errOut)) {
                return false;
            }
            if (const auto* dspObj = item.find("dsp")) {
                if (dspObj->type != detail::JsonValue::Type::Null &&
                    !detail::parseDspParams(*dspObj, s.dsp, errOut)) {
                    return false;
                }
            }
            if (!s.channelId.empty()) {
                cfg.strips.push_back(std::move(s));
            }
        }
    }

    if (const auto* busesArr = root.find("buses")) {
        if (busesArr->type != detail::JsonValue::Type::Array) {
            if (errOut) *errOut = "expected_array_buses";
            return false;
        }
        if (busesArr->arrVal.size() > kMaxMixerBuses) {
            if (errOut) *errOut = "too_many_buses";
            return false;
        }
        for (const auto& item : busesArr->arrVal) {
            if (item.type != detail::JsonValue::Type::Object) {
                if (errOut) *errOut = "expected_bus_object";
                return false;
            }
            BusConfig b{};
            if (!detail::readOptionalNullableString(item, "bus_id", b.busId, errOut) ||
                !detail::readOptionalNullableString(item, "role", b.role, errOut) ||
                !detail::readOptionalNullableString(item, "output_device_id", b.outputDeviceId, errOut) ||
                !detail::readOptionalDouble(item, "gain_db", b.gainDb, -96.0, 24.0, 0.0, errOut) ||
                !detail::readOptionalDouble(item, "pan", b.pan, -1.0, 1.0, 0.0, errOut) ||
                !detail::readOptionalBool(item, "muted", b.muted, errOut) ||
                !detail::readOptionalBool(item, "solo", b.solo, errOut) ||
                !detail::readOptionalBool(item, "mono", b.mono, errOut) ||
                !detail::readOptionalBool(item, "limiter_enabled", b.limiterEnabled, errOut) ||
                !detail::readOptionalNullableString(
                    item, "mix_minus_exclude_strip_id", b.mixMinusExcludeStripId, errOut)) {
                return false;
            }
            if (const auto* dspObj = item.find("dsp")) {
                if (dspObj->type != detail::JsonValue::Type::Null &&
                    !detail::parseDspParams(*dspObj, b.dsp, errOut)) {
                    return false;
                }
            }
            if (!b.busId.empty()) {
                cfg.buses.push_back(std::move(b));
            }
        }
    }

    const detail::JsonValue* routesArr = root.find("matrix");
    if (!routesArr) {
        routesArr = root.find("routes");
    }
    if (routesArr) {
        if (routesArr->type != detail::JsonValue::Type::Array) {
            if (errOut) *errOut = "expected_array_routes";
            return false;
        }
        if (routesArr->arrVal.size() > kMaxMixerRoutes) {
            if (errOut) *errOut = "too_many_routes";
            return false;
        }
        for (const auto& item : routesArr->arrVal) {
            if (item.type != detail::JsonValue::Type::Object) {
                if (errOut) *errOut = "expected_route_object";
                return false;
            }
            RouteConfig r{};
            if (!detail::readOptionalNullableString(item, "strip_id", r.stripId, errOut) ||
                !detail::readOptionalNullableString(item, "bus_id", r.busId, errOut) ||
                !detail::readOptionalBool(item, "enabled", r.enabled, errOut) ||
                !detail::readOptionalDouble(item, "send_gain_db", r.sendGainDb, -96.0, 24.0, 0.0, errOut) ||
                !detail::readOptionalBool(item, "pre_fader", r.preFader, errOut)) {
                return false;
            }
            if (!r.stripId.empty() && !r.busId.empty()) {
                cfg.routes.push_back(std::move(r));
            }
        }
    }

    out = std::move(cfg);
    return true;
}

class RealtimeAudioMixer {
public:
    void applyConfig(const MixerConfig& cfg) {
        std::lock_guard<std::mutex> lock(mutex_);
        const uint32_t clampedRate = std::clamp<uint32_t>(cfg.sampleRateHz, kMinSampleRate, kMaxSampleRate);
        const size_t clampedBlock = std::clamp<size_t>(cfg.blockSizeFrames, 32u, 8192u);
        sampleRateHz_.store(clampedRate, std::memory_order_release);
        blockSizeFrames_.store(clampedBlock, std::memory_order_release);
        masterMuted_.store(cfg.masterMuted, std::memory_order_release);

        strips_.clear();
        std::set<std::string> activeStrips;
        for (const auto& s : cfg.strips) {
            if (s.channelId.empty()) {
                continue;
            }
            strips_[s.channelId] = s;
            activeStrips.insert(s.channelId);
            stripDsp_.try_emplace(s.channelId);
            stripMeters_.try_emplace(s.channelId);
        }
        for (auto it = stripDsp_.begin(); it != stripDsp_.end();) {
            if (activeStrips.count(it->first) == 0) {
                it = stripDsp_.erase(it);
            } else {
                ++it;
            }
        }
        for (auto it = stripMeters_.begin(); it != stripMeters_.end();) {
            if (activeStrips.count(it->first) == 0) {
                it = stripMeters_.erase(it);
            } else {
                ++it;
            }
        }

        buses_.clear();
        std::set<std::string> activeBuses;
        for (const auto& b : cfg.buses) {
            if (b.busId.empty()) {
                continue;
            }
            buses_[b.busId] = b;
            activeBuses.insert(b.busId);
            busDsp_.try_emplace(b.busId);
            busMeters_.try_emplace(b.busId);
        }
        for (auto it = busDsp_.begin(); it != busDsp_.end();) {
            if (activeBuses.count(it->first) == 0) {
                it = busDsp_.erase(it);
            } else {
                ++it;
            }
        }
        for (auto it = busMeters_.begin(); it != busMeters_.end();) {
            if (activeBuses.count(it->first) == 0) {
                it = busMeters_.erase(it);
            } else {
                ++it;
            }
        }

        routes_.clear();
        for (const auto& r : cfg.routes) {
            if (r.stripId.empty() || r.busId.empty()) {
                continue;
            }
            routes_[r.stripId][r.busId] = r;
        }
    }

    // Lock-free emergency mute.
    void panicMute() {
        masterMuted_.store(true, std::memory_order_release);
    }

    void recordUnderrun() {
        underruns_.fetch_add(1, std::memory_order_relaxed);
    }

    void processStereoBlock(
        const std::map<std::string, std::vector<float>>& stripInputs,
        size_t frames,
        std::map<std::string, std::vector<float>>& busOutputs
    ) {
        busOutputs.clear();
        if (frames == 0) {
            return;
        }
        const size_t sampleCount = frames * 2;
        std::lock_guard<std::mutex> lock(mutex_);
        const uint32_t sampleRate = sampleRateHz_.load(std::memory_order_acquire);
        const double srDouble = static_cast<double>(sampleRate);
        const double blockDurationSec = static_cast<double>(frames) / srDouble;
        const bool masterMuted = masterMuted_.load(std::memory_order_acquire);

        std::map<std::string, std::vector<float>> busMix;
        for (const auto& [busId, _] : buses_) {
            busMix.emplace(busId, std::vector<float>(sampleCount, 0.0f));
        }

        bool anyStripSolo = false;
        for (const auto& [_, strip] : strips_) {
            if (strip.solo) {
                anyStripSolo = true;
                break;
            }
        }
        bool anyBusSolo = false;
        for (const auto& [_, bus] : buses_) {
            if (bus.solo) {
                anyBusSolo = true;
                break;
            }
        }

        std::vector<float> preFader(sampleCount, 0.0f);
        std::vector<float> postFader(sampleCount, 0.0f);

        for (const auto& [stripId, strip] : strips_) {
            std::fill(preFader.begin(), preFader.end(), 0.0f);
            auto inIt = stripInputs.find(stripId);
            if (inIt != stripInputs.end()) {
                const size_t copyLen = std::min(sampleCount, inIt->second.size());
                for (size_t i = 0; i < copyLen; ++i) {
                    const float v = inIt->second[i];
                    preFader[i] = std::isfinite(v) ? v : 0.0f;
                }
            }

            if (strip.mono) {
                for (size_t i = 0; i < frames; ++i) {
                    const float mid = 0.5f * (preFader[i * 2] + preFader[i * 2 + 1]);
                    preFader[i * 2] = mid;
                    preFader[i * 2 + 1] = mid;
                }
            }

            stripDsp_[stripId].processStereo(preFader.data(), frames, srDouble, strip.dsp, false);

            const bool stripAudible = !masterMuted && !strip.muted && (!anyStripSolo || strip.solo);
            std::fill(postFader.begin(), postFader.end(), 0.0f);
            if (stripAudible) {
                const double gainLin = dbToLinear(strip.gainDb);
                const double p = std::isfinite(strip.pan) ? std::clamp(strip.pan, -1.0, 1.0) : 0.0;
                const double angle = (p + 1.0) * (kPi * 0.25);
                const double gainL = gainLin * std::cos(angle) * kSqrt2;
                const double gainR = gainLin * std::sin(angle) * kSqrt2;
                for (size_t i = 0; i < frames; ++i) {
                    postFader[i * 2] = static_cast<float>(static_cast<double>(preFader[i * 2]) * gainL);
                    postFader[i * 2 + 1] = static_cast<float>(static_cast<double>(preFader[i * 2 + 1]) * gainR);
                }
            }

            const StereoMeterSnapshot instantStrip = measureInterleavedStereoFloat(postFader.data(), frames);
            detail::updateMeterBallistics(stripMeters_[stripId], instantStrip, blockDurationSec);

            if (!stripAudible) {
                continue;
            }

            auto routeStripIt = routes_.find(stripId);
            if (routeStripIt == routes_.end()) {
                continue;
            }
            for (const auto& [busId, route] : routeStripIt->second) {
                auto busIt = buses_.find(busId);
                if (busIt == buses_.end() || !route.enabled) {
                    continue;
                }
                const BusConfig& bus = busIt->second;
                if (!bus.mixMinusExcludeStripId.empty() && bus.mixMinusExcludeStripId == stripId) {
                    continue;
                }
                if (detail::isFeedbackLoopPair(strip.sourceDeviceId, bus.outputDeviceId, bus.role)) {
                    feedbackBlocked_.fetch_add(1, std::memory_order_relaxed);
                    continue;
                }
                const double sendLin = dbToLinear(route.sendGainDb);
                if (sendLin <= 0.0) {
                    continue;
                }
                const float* src = route.preFader ? preFader.data() : postFader.data();
                float* dst = busMix[busId].data();
                const float sendF = static_cast<float>(sendLin);
                for (size_t i = 0; i < sampleCount; ++i) {
                    dst[i] += src[i] * sendF;
                }
            }
        }

        for (const auto& [busId, bus] : buses_) {
            const bool busAudible = !masterMuted && !bus.muted && (!anyBusSolo || bus.solo);
            std::vector<float>& outBuf = busOutputs[busId];
            if (!busAudible) {
                outBuf.assign(sampleCount, 0.0f);
                const StereoMeterSnapshot silent{};
                detail::updateMeterBallistics(busMeters_[busId], silent, blockDurationSec);
                continue;
            }

            outBuf = std::move(busMix[busId]);
            const double gainLin = dbToLinear(bus.gainDb);
            const double p = std::isfinite(bus.pan) ? std::clamp(bus.pan, -1.0, 1.0) : 0.0;
            const double angle = (p + 1.0) * (kPi * 0.25);
            const double gainL = gainLin * std::cos(angle) * kSqrt2;
            const double gainR = gainLin * std::sin(angle) * kSqrt2;
            for (size_t i = 0; i < frames; ++i) {
                double l = static_cast<double>(outBuf[i * 2]) * gainL;
                double r = static_cast<double>(outBuf[i * 2 + 1]) * gainR;
                if (bus.mono) {
                    const double mid = 0.5 * (l + r);
                    l = mid;
                    r = mid;
                }
                outBuf[i * 2] = static_cast<float>(l);
                outBuf[i * 2 + 1] = static_cast<float>(r);
            }

            const bool forceLimiter = bus.limiterEnabled;
            busDsp_[busId].processStereo(outBuf.data(), frames, srDouble, bus.dsp, forceLimiter);
            const StereoMeterSnapshot instantBus = measureInterleavedStereoFloat(outBuf.data(), frames);
            detail::updateMeterBallistics(busMeters_[busId], instantBus, blockDurationSec);
        }

        blocksProcessed_.fetch_add(1, std::memory_order_relaxed);
    }

    std::string allMetersJson(bool running) const {
        std::lock_guard<std::mutex> lock(mutex_);
        std::string out;
        out.reserve(512);
        out += "{\"strips\":{";
        bool first = true;
        for (const auto& [id, _] : strips_) {
            if (!first) out.push_back(',');
            first = false;
            out.push_back('"');
            out += jsonEscape(id);
            out += "\":";
            auto it = stripMeters_.find(id);
            out += stereoMeterToJson(it != stripMeters_.end() ? it->second : StereoMeterSnapshot{});
        }
        out += "},\"buses\":{";
        first = true;
        for (const auto& [id, _] : buses_) {
            if (!first) out.push_back(',');
            first = false;
            out.push_back('"');
            out += jsonEscape(id);
            out += "\":";
            auto it = busMeters_.find(id);
            out += stereoMeterToJson(it != busMeters_.end() ? it->second : StereoMeterSnapshot{});
        }
        out += "},\"master_muted\":";
        out += (masterMuted_.load(std::memory_order_acquire) ? "true" : "false");
        out += ",\"running\":";
        out += (running ? "true" : "false");
        out += ",\"blocks_processed\":";
        out += std::to_string(blocksProcessed_.load(std::memory_order_relaxed));
        out += ",\"underruns\":";
        out += std::to_string(underruns_.load(std::memory_order_relaxed));
        out += ",\"feedback_blocked\":";
        out += std::to_string(feedbackBlocked_.load(std::memory_order_relaxed));
        out.push_back('}');
        return out;
    }

    std::map<std::string, std::string> snapshotStripBindings() const {
        std::lock_guard<std::mutex> lock(mutex_);
        std::map<std::string, std::string> out;
        for (const auto& [id, s] : strips_) {
            out.emplace(id, s.sourceDeviceId);
        }
        return out;
    }

    std::map<std::string, std::string> snapshotBusBindings() const {
        std::lock_guard<std::mutex> lock(mutex_);
        std::map<std::string, std::string> out;
        for (const auto& [id, b] : buses_) {
            out.emplace(id, b.outputDeviceId);
        }
        return out;
    }

    std::map<std::string, std::string> snapshotActiveStripBindings() const {
        std::lock_guard<std::mutex> lock(mutex_);
        std::map<std::string, std::string> out;
        if (masterMuted_.load(std::memory_order_acquire)) {
            return out;
        }
        bool anyStripSolo = false;
        for (const auto& [_, strip] : strips_) {
            if (strip.solo) {
                anyStripSolo = true;
                break;
            }
        }
        bool anyBusSolo = false;
        for (const auto& [_, bus] : buses_) {
            if (bus.solo) {
                anyBusSolo = true;
                break;
            }
        }
        std::set<std::string> audibleBuses;
        for (const auto& [busId, bus] : buses_) {
            if (!bus.muted && (!anyBusSolo || bus.solo)) {
                audibleBuses.insert(busId);
            }
        }
        if (audibleBuses.empty()) {
            return out;
        }
        for (const auto& [stripId, strip] : strips_) {
            if (strip.sourceDeviceId.empty() || strip.muted || (anyStripSolo && !strip.solo)) {
                continue;
            }
            auto routeStripIt = routes_.find(stripId);
            if (routeStripIt == routes_.end()) {
                continue;
            }
            bool hasAudibleRoute = false;
            for (const auto& [busId, route] : routeStripIt->second) {
                if (!route.enabled || audibleBuses.count(busId) == 0) {
                    continue;
                }
                auto busIt = buses_.find(busId);
                if (busIt == buses_.end()) {
                    continue;
                }
                const BusConfig& bus = busIt->second;
                if (!bus.mixMinusExcludeStripId.empty() && bus.mixMinusExcludeStripId == stripId) {
                    continue;
                }
                if (detail::isFeedbackLoopPair(strip.sourceDeviceId, bus.outputDeviceId, bus.role)) {
                    continue;
                }
                if (dbToLinear(route.sendGainDb) <= 0.0) {
                    continue;
                }
                hasAudibleRoute = true;
                break;
            }
            if (hasAudibleRoute) {
                out.emplace(stripId, strip.sourceDeviceId);
            }
        }
        return out;
    }

    std::map<std::string, std::string> snapshotActiveBusBindings() const {
        std::lock_guard<std::mutex> lock(mutex_);
        std::map<std::string, std::string> out;
        if (masterMuted_.load(std::memory_order_acquire)) {
            return out;
        }
        bool anyBusSolo = false;
        for (const auto& [_, bus] : buses_) {
            if (bus.solo) {
                anyBusSolo = true;
                break;
            }
        }
        for (const auto& [id, bus] : buses_) {
            if (bus.outputDeviceId.empty() || bus.muted || (anyBusSolo && !bus.solo)) {
                continue;
            }
            out.emplace(id, bus.outputDeviceId);
        }
        return out;
    }

    uint32_t sampleRateHz() const {
        return sampleRateHz_.load(std::memory_order_acquire);
    }

    size_t blockSizeFrames() const {
        return blockSizeFrames_.load(std::memory_order_acquire);
    }

    bool isMasterMuted() const {
        return masterMuted_.load(std::memory_order_acquire);
    }

    std::vector<std::string> busIds() const {
        std::lock_guard<std::mutex> lock(mutex_);
        std::vector<std::string> out;
        out.reserve(buses_.size());
        for (const auto& [id, _] : buses_) {
            out.push_back(id);
        }
        return out;
    }

    std::vector<std::string> stripIds() const {
        std::lock_guard<std::mutex> lock(mutex_);
        std::vector<std::string> out;
        out.reserve(strips_.size());
        for (const auto& [id, _] : strips_) {
            out.push_back(id);
        }
        return out;
    }

    uint64_t feedbackBlocked() const {
        return feedbackBlocked_.load(std::memory_order_relaxed);
    }

    uint64_t blocksProcessed() const {
        return blocksProcessed_.load(std::memory_order_relaxed);
    }

    uint64_t underruns() const {
        return underruns_.load(std::memory_order_relaxed);
    }

private:
    mutable std::mutex mutex_;
    std::atomic<uint32_t> sampleRateHz_{kAudioSampleRate};
    std::atomic<size_t> blockSizeFrames_{kAudioBlockSamples};
    std::atomic<bool> masterMuted_{false};
    std::atomic<uint64_t> blocksProcessed_{0};
    std::atomic<uint64_t> underruns_{0};
    std::atomic<uint64_t> feedbackBlocked_{0};

    std::map<std::string, StripConfig> strips_;
    std::map<std::string, BusConfig> buses_;
    std::map<std::string, std::map<std::string, RouteConfig>> routes_;
    std::map<std::string, detail::StereoDspChain> stripDsp_;
    std::map<std::string, detail::StereoDspChain> busDsp_;
    std::map<std::string, StereoMeterSnapshot> stripMeters_;
    std::map<std::string, StereoMeterSnapshot> busMeters_;
};

} // namespace rigmesh::audio_engine
