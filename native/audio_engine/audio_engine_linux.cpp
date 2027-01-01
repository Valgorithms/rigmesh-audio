#include "audio_engine_protocol.h"
#include "realtime_mixer.h"

#include <dlfcn.h>
#include <fcntl.h>
#include <poll.h>
#include <signal.h>
#include <sys/types.h>
#include <sys/wait.h>
#include <unistd.h>

#include <algorithm>
#include <atomic>
#include <cctype>
#include <cerrno>
#include <chrono>
#include <cstdint>
#include <cstdlib>
#include <cstring>
#include <fstream>
#include <iostream>
#include <map>
#include <memory>
#include <mutex>
#include <set>
#include <sstream>
#include <string>
#include <string_view>
#include <thread>
#include <vector>

namespace {

using namespace rigmesh::audio_engine;

// Minimal ABI definitions for dynamic dlopen("libpulse-simple.so.0") loading.
constexpr int kPaSampleS16Le = 3;
constexpr int kPaStreamPlayback = 1;
constexpr int kPaStreamRecord = 2;

struct PaSampleSpec {
    int format;
    uint32_t rate;
    uint8_t channels;
};

struct PaBufferAttr {
    uint32_t maxlength;
    uint32_t tlength;
    uint32_t prebuf;
    uint32_t minreq;
    uint32_t fragsize;
};

struct PaSimple;

using FnPaSimpleNew = PaSimple* (*)(
    const char* server,
    const char* name,
    int dir,
    const char* dev,
    const char* streamName,
    const PaSampleSpec* ss,
    const void* map,
    const PaBufferAttr* attr,
    int* error
);
using FnPaSimpleRead = int (*)(PaSimple* s, void* data, size_t bytes, int* error);
using FnPaSimpleWrite = int (*)(PaSimple* s, const void* data, size_t bytes, int* error);
using FnPaSimpleFree = void (*)(PaSimple* s);

class PulseSimpleLoader {
public:
    PulseSimpleLoader() {
        handle_ = ::dlopen("libpulse-simple.so.0", RTLD_LAZY);
        if (!handle_) {
            return;
        }
        fnNew = reinterpret_cast<FnPaSimpleNew>(::dlsym(handle_, "pa_simple_new"));
        fnRead = reinterpret_cast<FnPaSimpleRead>(::dlsym(handle_, "pa_simple_read"));
        fnWrite = reinterpret_cast<FnPaSimpleWrite>(::dlsym(handle_, "pa_simple_write"));
        fnFree = reinterpret_cast<FnPaSimpleFree>(::dlsym(handle_, "pa_simple_free"));
        if (!fnNew || !fnRead || !fnWrite || !fnFree) {
            ::dlclose(handle_);
            handle_ = nullptr;
            fnNew = nullptr;
            fnRead = nullptr;
            fnWrite = nullptr;
            fnFree = nullptr;
        }
    }

    ~PulseSimpleLoader() {
        if (handle_) {
            ::dlclose(handle_);
        }
    }

    bool available() const { return handle_ != nullptr; }

    PulseSimpleLoader(const PulseSimpleLoader&) = delete;
    PulseSimpleLoader& operator=(const PulseSimpleLoader&) = delete;

    FnPaSimpleNew fnNew = nullptr;
    FnPaSimpleRead fnRead = nullptr;
    FnPaSimpleWrite fnWrite = nullptr;
    FnPaSimpleFree fnFree = nullptr;

private:
    void* handle_ = nullptr;
};

class PulseSimpleStream {
public:
    PulseSimpleStream(PulseSimpleLoader& loader, PaSimple* stream, uint32_t rate, uint8_t channels, bool isPlayback)
        : loader_(loader), stream_(stream), rate_(rate), channels_(channels), isPlayback_(isPlayback) {}

    ~PulseSimpleStream() {
        if (stream_ && loader_.fnFree) {
            loader_.fnFree(stream_);
        }
    }

    bool matches(uint32_t rate, uint8_t channels, bool isPlayback) const {
        return rate_ == rate && channels_ == channels && isPlayback_ == isPlayback;
    }

    bool read(void* data, size_t bytes) {
        if (!stream_ || isPlayback_ || !loader_.fnRead) {
            return false;
        }
        int err = 0;
        return loader_.fnRead(stream_, data, bytes, &err) >= 0;
    }

    bool write(const void* data, size_t bytes) {
        if (!stream_ || !isPlayback_ || !loader_.fnWrite) {
            return false;
        }
        int err = 0;
        return loader_.fnWrite(stream_, data, bytes, &err) >= 0;
    }

    PulseSimpleStream(const PulseSimpleStream&) = delete;
    PulseSimpleStream& operator=(const PulseSimpleStream&) = delete;

private:
    PulseSimpleLoader& loader_;
    PaSimple* stream_ = nullptr;
    uint32_t rate_ = kAudioSampleRate;
    uint8_t channels_ = static_cast<uint8_t>(kAudioChannels);
    bool isPlayback_ = false;
};

// Safely execute an external command with execvp (zero shell involvement),
// bounded stdout capture, and a strict timeout.
bool runExecCapture(const std::vector<std::string>& args, std::string& outStdout, int timeoutMs = 1500) {
    outStdout.clear();
    if (args.empty()) {
        return false;
    }
    int pipeFds[2];
    if (::pipe(pipeFds) != 0) {
        return false;
    }
    const pid_t pid = ::fork();
    if (pid < 0) {
        ::close(pipeFds[0]);
        ::close(pipeFds[1]);
        return false;
    }
    if (pid == 0) {
        ::close(pipeFds[0]);
        const int devNull = ::open("/dev/null", O_WRONLY);
        if (devNull >= 0) {
            ::dup2(devNull, STDERR_FILENO);
            ::close(devNull);
        }
        ::dup2(pipeFds[1], STDOUT_FILENO);
        ::close(pipeFds[1]);

        std::vector<char*> cArgs;
        cArgs.reserve(args.size() + 1);
        for (const auto& a : args) {
            cArgs.push_back(const_cast<char*>(a.c_str()));
        }
        cArgs.push_back(nullptr);
        ::execvp(cArgs[0], cArgs.data());
        ::_exit(127);
    }

    ::close(pipeFds[1]);
    const int flags = ::fcntl(pipeFds[0], F_GETFL, 0);
    if (flags >= 0) {
        ::fcntl(pipeFds[0], F_SETFL, flags | O_NONBLOCK);
    }

    constexpr size_t kMaxOutputBytes = 256u * 1024u;
    char buf[4096];
    int elapsedMs = 0;
    bool eof = false;
    while (!eof && elapsedMs < timeoutMs && outStdout.size() < kMaxOutputBytes) {
        struct pollfd pfd{};
        pfd.fd = pipeFds[0];
        pfd.events = POLLIN;
        const int stepMs = std::min(100, timeoutMs - elapsedMs);
        const int pr = ::poll(&pfd, 1, stepMs);
        if (pr > 0) {
            if (pfd.revents & (POLLIN | POLLHUP)) {
                while (outStdout.size() < kMaxOutputBytes) {
                    const ssize_t n = ::read(pipeFds[0], buf, sizeof(buf));
                    if (n > 0) {
                        const size_t avail = kMaxOutputBytes - outStdout.size();
                        outStdout.append(buf, std::min(static_cast<size_t>(n), avail));
                    } else if (n == 0) {
                        eof = true;
                        break;
                    } else if (errno == EAGAIN || errno == EWOULDBLOCK) {
                        break;
                    } else {
                        eof = true;
                        break;
                    }
                }
            } else {
                eof = true;
            }
        } else if (pr == 0) {
            elapsedMs += stepMs;
        } else if (errno != EINTR) {
            break;
        }
    }
    ::close(pipeFds[0]);

    int status = 0;
    if (!eof) {
        ::kill(pid, SIGTERM);
    }
    ::waitpid(pid, &status, 0);
    return WIFEXITED(status) && WEXITSTATUS(status) == 0;
}

void parsePulseSampleSpec(std::string_view spec, int& outChannels, int& outRate) {
    outChannels = static_cast<int>(kAudioChannels);
    outRate = static_cast<int>(kAudioSampleRate);
    std::string_view rest = spec;
    while (!rest.empty()) {
        const std::string_view tok = nextToken(rest);
        if (tok.size() > 2 && tok.substr(tok.size() - 2) == "ch") {
            int ch = 0;
            if (parseBoundedInt(tok.substr(0, tok.size() - 2),
                                static_cast<int>(kMinChannels), static_cast<int>(kMaxChannels), ch)) {
                outChannels = ch;
            }
        } else if (tok.size() > 2 && tok.substr(tok.size() - 2) == "Hz") {
            int sr = 0;
            if (parseBoundedInt(tok.substr(0, tok.size() - 2),
                                static_cast<int>(kMinSampleRate), static_cast<int>(kMaxSampleRate), sr)) {
                outRate = sr;
            }
        }
    }
}

std::vector<AudioDeviceRecord> enumeratePulseDevices() {
    std::vector<AudioDeviceRecord> out;
    std::string defaultSink;
    std::string defaultSource;
    std::string tmp;
    if (runExecCapture({"pactl", "get-default-sink"}, tmp)) {
        defaultSink = std::string(trimAscii(tmp));
    }
    if (runExecCapture({"pactl", "get-default-source"}, tmp)) {
        defaultSource = std::string(trimAscii(tmp));
    }

    auto parseShortList = [&](bool isSink, const std::string& raw, const std::string& defName) {
        std::istringstream iss(raw);
        std::string line;
        while (std::getline(iss, line)) {
            if (line.empty()) continue;
            // Tab-separated: index \t name \t module \t sample_spec \t state
            std::vector<std::string_view> cols;
            std::string_view sv(line);
            size_t start = 0;
            while (start <= sv.size()) {
                const size_t tab = sv.find('\t', start);
                if (tab == std::string_view::npos) {
                    cols.push_back(sv.substr(start));
                    break;
                }
                cols.push_back(sv.substr(start, tab - start));
                start = tab + 1;
            }
            if (cols.size() < 4 || cols[1].empty()) {
                continue;
            }
            const std::string name(cols[1]);
            int ch = static_cast<int>(kAudioChannels);
            int sr = static_cast<int>(kAudioSampleRate);
            parsePulseSampleSpec(cols[3], ch, sr);

            AudioDeviceRecord rec{};
            if (isSink) {
                rec.id = "pulse:sink:" + name;
                rec.direction = "render";
            } else {
                rec.id = "pulse:source:" + name;
                const bool isMonitor = name.size() > 8 && name.substr(name.size() - 8) == ".monitor";
                rec.direction = isMonitor ? "loopback" : "capture";
            }
            rec.name = name;
            bool isVirt = false;
            rec.kind = classifyAudioDeviceKind(name, rec.direction, isVirt);
            rec.channels = ch;
            rec.sampleRate = sr;
            rec.isDefault = (!defName.empty() && name == defName);
            rec.isVirtual = isVirt;
            rec.backend = "linux-pulse";
            rec.provenance = "measured";
            out.push_back(rec);
        }
    };

    std::string sinksOut;
    if (runExecCapture({"pactl", "list", "short", "sinks"}, sinksOut)) {
        parseShortList(true, sinksOut, defaultSink);
    }
    std::string sourcesOut;
    if (runExecCapture({"pactl", "list", "short", "sources"}, sourcesOut)) {
        parseShortList(false, sourcesOut, defaultSource);
    }
    return out;
}

std::vector<AudioDeviceRecord> enumerateAlsaCards() {
    std::vector<AudioDeviceRecord> out;
    std::ifstream file("/proc/asound/cards");
    if (!file.is_open()) {
        return out;
    }
    std::string line;
    while (std::getline(file, line)) {
        const std::string_view trimmed = trimAscii(line);
        if (trimmed.empty() || !std::isdigit(static_cast<unsigned char>(trimmed.front()))) {
            continue;
        }
        const size_t colon = trimmed.find(':');
        if (colon == std::string_view::npos) {
            continue;
        }
        std::string_view left = trimAscii(trimmed.substr(0, colon));
        const std::string_view cardNumTok = nextToken(left);
        int cardIdx = 0;
        if (!parseBoundedInt(cardNumTok, 0, 255, cardIdx)) {
            continue;
        }
        std::string_view desc = trimAscii(trimmed.substr(colon + 1));
        if (desc.empty()) {
            desc = "ALSA Sound Card";
        }
        const bool isDefault = (cardIdx == 0);

        AudioDeviceRecord playback{};
        playback.id = "alsa:card" + std::to_string(cardIdx) + ":playback";
        playback.name = std::string(desc) + " (Playback)";
        playback.direction = "render";
        bool isVirtOut = false;
        playback.kind = classifyAudioDeviceKind(desc, playback.direction, isVirtOut);
        playback.channels = 2;
        playback.sampleRate = static_cast<int>(kAudioSampleRate);
        playback.isDefault = isDefault;
        playback.isVirtual = isVirtOut;
        playback.backend = "linux-alsa";
        playback.provenance = "measured";
        out.push_back(playback);

        AudioDeviceRecord capture{};
        capture.id = "alsa:card" + std::to_string(cardIdx) + ":capture";
        capture.name = std::string(desc) + " (Capture)";
        capture.direction = "capture";
        bool isVirtIn = false;
        capture.kind = classifyAudioDeviceKind(desc, capture.direction, isVirtIn);
        capture.channels = 2;
        capture.sampleRate = static_cast<int>(kAudioSampleRate);
        capture.isDefault = isDefault;
        capture.isVirtual = isVirtIn;
        capture.backend = "linux-alsa";
        capture.provenance = "measured";
        out.push_back(capture);
    }
    return out;
}

std::vector<AudioDeviceRecord> makeSimulatedDevices() {
    std::vector<AudioDeviceRecord> out;

    AudioDeviceRecord spk{};
    spk.id = "sim:output:main";
    spk.name = "RigMesh Simulated Studio Speakers";
    spk.direction = "render";
    spk.kind = "speaker";
    spk.channels = 2;
    spk.sampleRate = static_cast<int>(kAudioSampleRate);
    spk.isDefault = true;
    spk.isVirtual = true;
    spk.backend = "virtual";
    spk.provenance = "simulated";
    out.push_back(spk);

    AudioDeviceRecord mic{};
    mic.id = "sim:input:mic";
    mic.name = "RigMesh Simulated Studio Microphone";
    mic.direction = "capture";
    mic.kind = "microphone";
    mic.channels = 2;
    mic.sampleRate = static_cast<int>(kAudioSampleRate);
    mic.isDefault = true;
    mic.isVirtual = true;
    mic.backend = "virtual";
    mic.provenance = "simulated";
    out.push_back(mic);

    AudioDeviceRecord lb{};
    lb.id = "sim:loopback:main";
    lb.name = "RigMesh Simulated Studio Loopback";
    lb.direction = "loopback";
    lb.kind = "loopback";
    lb.channels = 2;
    lb.sampleRate = static_cast<int>(kAudioSampleRate);
    lb.isDefault = true;
    lb.isVirtual = true;
    lb.backend = "virtual";
    lb.provenance = "simulated";
    out.push_back(lb);

    return out;
}

struct DeviceEntry {
    AudioDeviceRecord record;
    std::shared_ptr<PcmRingBuffer> ring;
    double synthPhase = 0.0;
};

std::string sanitizePulseSinkName(std::string_view raw, uint64_t seq) {
    std::string cleaned;
    cleaned.reserve(std::min<size_t>(raw.size(), 48u) + 16u);
    for (char ch : raw) {
        if (cleaned.size() >= 48u) {
            break;
        }
        const unsigned char c = static_cast<unsigned char>(ch);
        if ((c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') ||
            (c >= '0' && c <= '9') || c == '_' || c == '-') {
            cleaned.push_back(static_cast<char>(c));
        } else if (cleaned.empty() || cleaned.back() != '_') {
            cleaned.push_back('_');
        }
    }
    while (!cleaned.empty() && cleaned.back() == '_') {
        cleaned.pop_back();
    }
    if (cleaned.empty()) {
        cleaned = "rigmesh_virtual";
    }
    return "rigmesh_" + cleaned + "_" + std::to_string(seq);
}

std::string stripQuotedValue(std::string_view raw) {
    std::string_view sv = trimAscii(raw);
    if (sv.size() >= 2 && sv.front() == '"' && sv.back() == '"') {
        sv = sv.substr(1, sv.size() - 2);
    }
    std::string out;
    out.reserve(sv.size());
    for (char ch : sv) {
        const unsigned char c = static_cast<unsigned char>(ch);
        if (c >= 0x20u && c != 0x7Fu) {
            out.push_back(ch);
        }
    }
    // Strip directory prefixes if an app reports a full binary path.
    const size_t slash = out.find_last_of("/\\");
    if (slash != std::string::npos && slash + 1 < out.size()) {
        out = out.substr(slash + 1);
    }
    return out;
}

std::vector<AudioDeviceRecord> enumeratePulseSinkInputs(std::string_view osEnv) {
    std::vector<AudioDeviceRecord> out;
    std::string raw;
    if (!runExecCapture({"pactl", "list", "sink-inputs"}, raw) || raw.empty()) {
        return out;
    }

    std::istringstream iss(raw);
    std::string line;
    bool inBlock = false;
    std::string sinkInputId;
    std::string appName;
    int channels = static_cast<int>(kAudioChannels);
    int sampleRate = static_cast<int>(kAudioSampleRate);

    auto flush = [&]() {
        if (!inBlock || sinkInputId.empty()) {
            return;
        }
        AudioDeviceRecord rec{};
        rec.id = "pulse:app:" + sinkInputId;
        rec.name = (appName.empty() ? ("Audio App #" + sinkInputId) : appName) + " (App)";
        rec.direction = "loopback";
        rec.kind = "app_loopback";
        rec.channels = channels;
        rec.sampleRate = sampleRate;
        rec.bitDepth = 16;
        rec.isDefault = false;
        rec.isExclusiveCapable = false;
        rec.isVirtual = false;
        rec.backend = "linux-pulse-app";
        rec.provenance = "measured";
        rec.osEnv = std::string(osEnv);
        out.push_back(std::move(rec));

        inBlock = false;
        sinkInputId.clear();
        appName.clear();
        channels = static_cast<int>(kAudioChannels);
        sampleRate = static_cast<int>(kAudioSampleRate);
    };

    while (std::getline(iss, line)) {
        const std::string_view trimmed = trimAscii(line);
        constexpr std::string_view kHeader = "Sink Input #";
        if (trimmed.rfind(kHeader, 0) == 0) {
            flush();
            const std::string_view idPart = trimAscii(trimmed.substr(kHeader.size()));
            int parsedId = 0;
            if (parseBoundedInt(idPart, 0, 2000000000, parsedId)) {
                inBlock = true;
                sinkInputId = std::to_string(parsedId);
            }
            continue;
        }
        if (!inBlock) {
            continue;
        }
        constexpr std::string_view kSpecPrefix = "Sample Specification:";
        constexpr std::string_view kAppNamePrefix = "application.name =";
        if (trimmed.rfind(kSpecPrefix, 0) == 0) {
            parsePulseSampleSpec(trimmed.substr(kSpecPrefix.size()), channels, sampleRate);
        } else if (trimmed.rfind(kAppNamePrefix, 0) == 0) {
            appName = stripQuotedValue(trimmed.substr(kAppNamePrefix.size()));
        }
    }
    flush();
    return out;
}

std::string detectLinuxOsEnv() {
    std::ifstream file("/proc/sys/kernel/osrelease");
    if (file.is_open()) {
        std::string rel;
        if (std::getline(file, rel)) {
            const std::string lower = toLowerAscii(rel);
            if (lower.find("microsoft") != std::string::npos || lower.find("wsl") != std::string::npos) {
                return "wsl2";
            }
        }
    }
    return "linux-native";
}

class AudioEngineLinux {
public:
    explicit AudioEngineLinux(bool dryRun) : dryRun_(dryRun), osEnv_(detectLinuxOsEnv()) {
        refreshDevices();
    }

    ~AudioEngineLinux() {
        stopMixer();
        // Destroy all streams before unloading virtual sinks and dlclose().
        streams_.clear();
        unloadVirtualModules();
    }

    void refreshDevices() {
        std::vector<AudioDeviceRecord> discovered;
        if (!dryRun_) {
            discovered = enumeratePulseDevices();
            auto alsa = enumerateAlsaCards();
            discovered.insert(discovered.end(), alsa.begin(), alsa.end());
        }
        if (discovered.empty()) {
            discovered = makeSimulatedDevices();
        }
        mergeDiscoveredDevices(discovered);
    }

    std::string handleCommand(std::string_view rawLine, bool& shouldQuit) {
        shouldQuit = false;
        std::string_view rest = trimAscii(rawLine);
        if (rest.empty()) {
            return {};
        }
        const std::string_view cmd = nextToken(rest);

        if (cmd == kCmdPing) {
            return "OK PONG backend=linux-audio";
        }
        if (cmd == kCmdQuit) {
            shouldQuit = true;
            stopMixer();
            streams_.clear();
            unloadVirtualModules();
            return std::string(kReplyBye);
        }
        if (cmd == kCmdDevices) {
            refreshDevices();
            std::vector<AudioDeviceRecord> list;
            {
                std::lock_guard<std::mutex> lock(devicesMutex_);
                list.reserve(devices_.size());
                for (const auto& kv : devices_) {
                    list.push_back(kv.second.record);
                }
            }
            return std::string(kReplyOkPrefix) + devicesToJsonArray(list);
        }
        if (cmd == kCmdApps) {
            std::vector<AudioDeviceRecord> apps;
            if (!dryRun_) {
                apps = enumeratePulseSinkInputs(osEnv_);
            }
            return std::string(kReplyOkPrefix) + devicesToJsonArray(apps);
        }
        if (cmd == kCmdCreateVirtual) {
            const std::string_view dir = nextToken(rest);
            const std::string_view chTok = nextToken(rest);
            const std::string_view name = trimAscii(rest);
            int channels = 0;
            if (!isValidDirection(dir) ||
                !parseBoundedInt(chTok, static_cast<int>(kMinChannels), static_cast<int>(kMaxChannels), channels) ||
                name.empty() || name.size() > kMaxVirtualNameBytes) {
                return "ERR invalid_create_virtual_args";
            }
            const uint64_t seq = ++virtualSeq_;
            std::string id = "virtual:" + std::to_string(seq);
            std::string backend = "virtual";
            std::string provenance = "simulated";

            if (!dryRun_) {
                const std::string safeName = sanitizePulseSinkName(name, seq);
                std::string modOut;
                if (runExecCapture(
                        {"pactl", "load-module", "module-null-sink",
                         "sink_name=" + safeName,
                         "sink_properties=device.description=" + safeName},
                        modOut)) {
                    int modId = -1;
                    if (parseBoundedInt(trimAscii(modOut), 0, 2000000000, modId)) {
                        {
                            std::lock_guard<std::mutex> lock(modulesMutex_);
                            loadedPulseModules_.push_back(modId);
                        }
                        id = "pulse:sink:" + safeName;
                        backend = "linux-pulse";
                        provenance = "measured";
                    }
                }
            }

            AudioDeviceRecord rec{};
            rec.id = id;
            rec.name = std::string(name);
            rec.direction = std::string(dir);
            rec.kind = (dir == "capture" || dir == "input") ? "virtual_input" : "virtual_output";
            rec.channels = channels;
            rec.sampleRate = static_cast<int>(kAudioSampleRate);
            rec.isDefault = false;
            rec.isVirtual = true;
            rec.backend = backend;
            rec.provenance = provenance;
            rec.osEnv = osEnv_;

            DeviceEntry entry{};
            entry.record = rec;
            entry.ring = std::make_shared<PcmRingBuffer>();
            {
                std::lock_guard<std::mutex> lock(devicesMutex_);
                devices_.emplace(id, std::move(entry));
            }
            return std::string(kReplyOkPrefix) + deviceToJson(rec);
        }
        if (cmd == kCmdReadPcm) {
            const std::string_view idTok = nextToken(rest);
            const std::string_view framesTok = nextToken(rest);
            const std::string_view rateTok = nextToken(rest);
            const std::string_view chTok = nextToken(rest);
            int frames = 0;
            int rate = 0;
            int channels = 0;
            if (idTok.empty() ||
                !parseBoundedInt(framesTok, 0, static_cast<int>(kMaxIoFrames), frames) ||
                !parseBoundedInt(rateTok, static_cast<int>(kMinSampleRate), static_cast<int>(kMaxIoSampleRate), rate) ||
                !parseBoundedInt(chTok, static_cast<int>(kMinChannels), static_cast<int>(kMaxChannels), channels) ||
                !trimAscii(rest).empty()) {
                return "ERR invalid_read_pcm_args";
            }
            const std::string id(idTok);
            std::shared_ptr<PcmRingBuffer> ring;
            std::string backend;
            double synthPhase = 0.0;
            {
                std::lock_guard<std::mutex> lock(devicesMutex_);
                auto it = devices_.find(id);
                if (it == devices_.end()) {
                    return "ERR unknown_device";
                }
                ring = it->second.ring;
                backend = it->second.record.backend;
                synthPhase = it->second.synthPhase;
            }
            if (frames == 0) {
                return std::string(kReplyOkPrefix);
            }
            const size_t totalSamples = static_cast<size_t>(frames) * static_cast<size_t>(channels);
            std::vector<int16_t> pcm(totalSamples, 0);

            const bool isPulseSource = !dryRun_ && pulse_.available() && id.rfind("pulse:source:", 0) == 0;
            if (isPulseSource) {
                const std::string pulseName = id.substr(13);
                PulseSimpleStream* stream = getOrOpenPulseStream(
                    id, pulseName, static_cast<uint32_t>(rate), static_cast<uint8_t>(channels), false);
                if (!stream || !stream->read(pcm.data(), pcm.size() * sizeof(int16_t))) {
                    return "ERR pulse_read_failed";
                }
                ring->setMeter(measureS16(pcm.data(), pcm.size()));
            } else if (backend == "virtual" && id.rfind("virtual:", 0) == 0) {
                ring->read(pcm.data(), pcm.size());
            } else {
                const size_t got = ring->read(pcm.data(), pcm.size());
                if (got == 0) {
                    generateSyntheticSineS16(
                        pcm.data(), static_cast<size_t>(frames), static_cast<size_t>(channels),
                        static_cast<uint32_t>(rate), synthPhase, 440.0, 0.25);
                    ring->setMeter(measureS16(pcm.data(), pcm.size()));
                    std::lock_guard<std::mutex> lock(devicesMutex_);
                    auto it = devices_.find(id);
                    if (it != devices_.end()) {
                        it->second.synthPhase = synthPhase;
                    }
                }
            }

            std::vector<uint8_t> bytes;
            encodeS16Le(pcm.data(), pcm.size(), bytes);
            return std::string(kReplyOkPrefix) + base64Encode(bytes.data(), bytes.size());
        }
        if (cmd == kCmdWritePcm) {
            const std::string_view idTok = nextToken(rest);
            const std::string_view rateTok = nextToken(rest);
            const std::string_view chTok = nextToken(rest);
            const std::string_view b64Tok = trimAscii(rest);
            int rate = 0;
            int channels = 0;
            if (idTok.empty() ||
                !parseBoundedInt(rateTok, static_cast<int>(kMinSampleRate), static_cast<int>(kMaxIoSampleRate), rate) ||
                !parseBoundedInt(chTok, static_cast<int>(kMinChannels), static_cast<int>(kMaxChannels), channels) ||
                b64Tok.empty()) {
                return "ERR invalid_write_pcm_args";
            }
            const std::string id(idTok);
            std::shared_ptr<PcmRingBuffer> ring;
            {
                std::lock_guard<std::mutex> lock(devicesMutex_);
                auto it = devices_.find(id);
                if (it == devices_.end()) {
                    return "ERR unknown_device";
                }
                ring = it->second.ring;
            }
            std::vector<uint8_t> bytes;
            if (!base64Decode(b64Tok, bytes) || bytes.empty()) {
                return "ERR invalid_base64";
            }
            const size_t frameBytes = static_cast<size_t>(channels) * 2;
            if ((bytes.size() % frameBytes) != 0 || (bytes.size() / frameBytes) > kMaxIoFrames) {
                return "ERR invalid_pcm_length";
            }
            std::vector<int16_t> pcm;
            decodeS16Le(bytes.data(), bytes.size(), pcm);

            const bool isPulseSink = !dryRun_ && pulse_.available() && id.rfind("pulse:sink:", 0) == 0;
            if (isPulseSink) {
                const std::string pulseName = id.substr(11);
                PulseSimpleStream* stream = getOrOpenPulseStream(
                    id, pulseName, static_cast<uint32_t>(rate), static_cast<uint8_t>(channels), true);
                if (!stream || !stream->write(pcm.data(), pcm.size() * sizeof(int16_t))) {
                    return "ERR pulse_write_failed";
                }
                ring->setMeter(measureS16(pcm.data(), pcm.size()));
            } else {
                ring->write(pcm.data(), pcm.size());
            }
            return "OK bytes=" + std::to_string(bytes.size());
        }
        if (cmd == kCmdMeters) {
            const std::string_view idTok = nextToken(rest);
            if (idTok.empty() || !trimAscii(rest).empty()) {
                return "ERR invalid_meters_args";
            }
            std::shared_ptr<PcmRingBuffer> ring;
            {
                std::lock_guard<std::mutex> lock(devicesMutex_);
                auto it = devices_.find(std::string(idTok));
                if (it == devices_.end()) {
                    return "ERR unknown_device";
                }
                ring = it->second.ring;
            }
            return std::string(kReplyOkPrefix) + meterToJson(ring->meter());
        }
        if (cmd == kCmdSyncMixer) {
            const std::string_view json = trimAscii(rest);
            MixerConfig cfg;
            std::string err;
            if (!parseMixerConfigJson(json, cfg, &err)) {
                return "ERR invalid_mixer_config " + err;
            }
            mixer_.applyConfig(cfg);
            {
                std::lock_guard<std::mutex> lock(busRingsMutex_);
                std::set<std::string> active;
                for (const auto& b : cfg.buses) {
                    if (!b.busId.empty()) {
                        active.insert(b.busId);
                        busRings_.try_emplace(b.busId, std::make_shared<PcmRingBuffer>());
                    }
                }
                for (auto it = busRings_.begin(); it != busRings_.end();) {
                    if (active.count(it->first) == 0) {
                        it = busRings_.erase(it);
                    } else {
                        ++it;
                    }
                }
            }
            const bool running = mixerRunning_.load(std::memory_order_acquire);
            return "OK {\"synced\":true,\"strips\":" + std::to_string(cfg.strips.size()) +
                   ",\"buses\":" + std::to_string(cfg.buses.size()) +
                   ",\"running\":" + (running ? "true" : "false") + "}";
        }
        if (cmd == kCmdMixerStart) {
            startMixer();
            return "OK {\"running\":true}";
        }
        if (cmd == kCmdMixerStop) {
            stopMixer();
            return "OK {\"running\":false}";
        }
        if (cmd == kCmdMixerMeters) {
            return std::string(kReplyOkPrefix) +
                   mixer_.allMetersJson(mixerRunning_.load(std::memory_order_acquire));
        }
        if (cmd == kCmdMixerPanic) {
            mixer_.panicMute();
            return "OK {\"master_muted\":true}";
        }
        if (cmd == kCmdReadBus) {
            const std::string_view busTok = nextToken(rest);
            const std::string_view framesTok = nextToken(rest);
            const std::string_view rateTok = nextToken(rest);
            const std::string_view chTok = nextToken(rest);
            int frames = 0;
            int rate = 0;
            int channels = 0;
            if (busTok.empty() ||
                !parseBoundedInt(framesTok, 0, static_cast<int>(kMaxIoFrames), frames) ||
                !parseBoundedInt(rateTok, static_cast<int>(kMinSampleRate), static_cast<int>(kMaxIoSampleRate), rate) ||
                !parseBoundedInt(chTok, static_cast<int>(kMinChannels), static_cast<int>(kMaxChannels), channels) ||
                !trimAscii(rest).empty()) {
                return "ERR invalid_read_bus_args";
            }
            std::shared_ptr<PcmRingBuffer> ring;
            {
                std::lock_guard<std::mutex> lock(busRingsMutex_);
                auto it = busRings_.find(std::string(busTok));
                if (it == busRings_.end()) {
                    return "ERR unknown_bus";
                }
                ring = it->second;
            }
            if (frames == 0) {
                return std::string(kReplyOkPrefix);
            }
            const size_t reqFrames = static_cast<size_t>(frames);
            const size_t reqCh = static_cast<size_t>(channels);
            std::vector<int16_t> outPcm(reqFrames * reqCh, 0);
            if (reqCh == kAudioChannels) {
                ring->read(outPcm.data(), outPcm.size());
            } else {
                std::vector<int16_t> stereo(reqFrames * kAudioChannels, 0);
                ring->read(stereo.data(), stereo.size());
                for (size_t f = 0; f < reqFrames; ++f) {
                    const int16_t l = stereo[f * 2];
                    const int16_t r = stereo[f * 2 + 1];
                    if (reqCh == 1) {
                        outPcm[f] = static_cast<int16_t>((static_cast<int>(l) + static_cast<int>(r)) / 2);
                    } else {
                        outPcm[f * reqCh] = l;
                        outPcm[f * reqCh + 1] = r;
                    }
                }
            }
            std::vector<uint8_t> bytes;
            encodeS16Le(outPcm.data(), outPcm.size(), bytes);
            return std::string(kReplyOkPrefix) + base64Encode(bytes.data(), bytes.size());
        }
        return "ERR unknown_command";
    }

private:
    void mergeDiscoveredDevices(std::vector<AudioDeviceRecord>& discovered) {
        std::lock_guard<std::mutex> lock(devicesMutex_);
        for (auto& rec : discovered) {
            rec.osEnv = osEnv_;
            auto it = devices_.find(rec.id);
            if (it == devices_.end()) {
                DeviceEntry entry{};
                entry.record = rec;
                entry.ring = std::make_shared<PcmRingBuffer>();
                devices_.emplace(rec.id, std::move(entry));
            } else {
                it->second.record = rec;
            }
        }
    }

    std::shared_ptr<PcmRingBuffer> findDeviceRing(const std::string& id) const {
        std::lock_guard<std::mutex> lock(devicesMutex_);
        auto it = devices_.find(id);
        return (it != devices_.end()) ? it->second.ring : nullptr;
    }

    std::shared_ptr<PcmRingBuffer> getOrCreateBusRing(const std::string& busId) {
        std::lock_guard<std::mutex> lock(busRingsMutex_);
        auto [it, _] = busRings_.try_emplace(busId, std::make_shared<PcmRingBuffer>());
        return it->second;
    }

    void unloadVirtualModules() {
        std::vector<int> ids;
        {
            std::lock_guard<std::mutex> lock(modulesMutex_);
            ids.swap(loadedPulseModules_);
        }
        for (auto it = ids.rbegin(); it != ids.rend(); ++it) {
            std::string ignored;
            runExecCapture({"pactl", "unload-module", std::to_string(*it)}, ignored);
        }
    }

    void startMixer() {
        std::lock_guard<std::mutex> lock(lifecycleMutex_);
        if (mixerRunning_.load(std::memory_order_acquire)) {
            return;
        }
        mixerStopRequested_.store(false, std::memory_order_release);
        mixerRunning_.store(true, std::memory_order_release);
        mixerThread_ = std::thread([this]() { mixerLoop(); });
    }

    void stopMixer() {
        std::lock_guard<std::mutex> lock(lifecycleMutex_);
        if (!mixerRunning_.load(std::memory_order_acquire) && !mixerThread_.joinable()) {
            return;
        }
        mixerStopRequested_.store(true, std::memory_order_release);
        if (mixerThread_.joinable()) {
            mixerThread_.join();
        }
        mixerRunning_.store(false, std::memory_order_release);
    }

    std::unique_ptr<PulseSimpleStream> openPulseStream(
        const std::string& pulseName,
        uint32_t rate,
        uint8_t channels,
        bool isPlayback
    ) {
        if (!pulse_.available()) {
            return nullptr;
        }
        PaSampleSpec ss{};
        ss.format = kPaSampleS16Le;
        ss.rate = rate;
        ss.channels = channels;
        const uint32_t blockBytes = (rate / 100) * static_cast<uint32_t>(channels) * 2u;
        PaBufferAttr attr{};
        attr.maxlength = static_cast<uint32_t>(-1);
        attr.tlength = isPlayback ? (blockBytes * 4u) : static_cast<uint32_t>(-1);
        attr.prebuf = static_cast<uint32_t>(-1);
        attr.minreq = static_cast<uint32_t>(-1);
        attr.fragsize = isPlayback ? static_cast<uint32_t>(-1) : (blockBytes * 2u);
        int err = 0;
        PaSimple* raw = pulse_.fnNew(
            nullptr,
            "rigmesh-audio-engine",
            isPlayback ? kPaStreamPlayback : kPaStreamRecord,
            pulseName.c_str(),
            isPlayback ? "playback" : "capture",
            &ss,
            nullptr,
            &attr,
            &err);
        if (!raw) {
            return nullptr;
        }
        return std::make_unique<PulseSimpleStream>(pulse_, raw, rate, channels, isPlayback);
    }

    void mixerLoop() {
        std::map<std::string, std::unique_ptr<PulseSimpleStream>> localStreams;
        std::map<std::string, std::chrono::steady_clock::time_point> retryAfter;

        auto nextTick = std::chrono::steady_clock::now();
        std::vector<int16_t> s16Buf;
        std::map<std::string, std::vector<float>> stripInputs;
        std::map<std::string, std::vector<float>> busOutputs;

        while (!mixerStopRequested_.load(std::memory_order_acquire)) {
            const uint32_t sampleRate = mixer_.sampleRateHz();
            const size_t blockFrames = std::clamp<size_t>(
                mixer_.blockSizeFrames(), 32u, kMaxIoFrames);
            const size_t totalSamples = blockFrames * kAudioChannels;
            const auto blockDuration = std::chrono::microseconds(
                static_cast<int64_t>((static_cast<double>(blockFrames) * 1000000.0) /
                                     static_cast<double>(sampleRate)));
            const auto nowStart = std::chrono::steady_clock::now();
            nextTick += blockDuration;

            const auto stripBindings = mixer_.snapshotActiveStripBindings();
            const auto busBindings = mixer_.snapshotActiveBusBindings();

            std::set<std::string> activeStreamKeys;
            for (const auto& [_, devId] : stripBindings) {
                if (devId.rfind("pulse:source:", 0) == 0) {
                    activeStreamKeys.insert(devId);
                }
            }
            for (const auto& [_, devId] : busBindings) {
                if (devId.rfind("pulse:sink:", 0) == 0) {
                    activeStreamKeys.insert(devId);
                }
            }
            for (auto it = localStreams.begin(); it != localStreams.end();) {
                if (activeStreamKeys.count(it->first) == 0) {
                    it = localStreams.erase(it);
                } else {
                    ++it;
                }
            }

            s16Buf.resize(totalSamples);
            stripInputs.clear();
            busOutputs.clear();

            for (const auto& [stripId, srcDevId] : stripBindings) {
                if (srcDevId.empty()) {
                    continue;
                }
                std::fill(s16Buf.begin(), s16Buf.end(), static_cast<int16_t>(0));
                bool filled = false;

                if (!dryRun_ && pulse_.available() && srcDevId.rfind("pulse:source:", 0) == 0) {
                    const std::string pulseName = srcDevId.substr(13);
                    auto it = localStreams.find(srcDevId);
                    if (it != localStreams.end() &&
                        !it->second->matches(sampleRate, static_cast<uint8_t>(kAudioChannels), false)) {
                        localStreams.erase(it);
                        it = localStreams.end();
                    }
                    if (it == localStreams.end()) {
                        auto rIt = retryAfter.find(srcDevId);
                        if (rIt == retryAfter.end() || nowStart >= rIt->second) {
                            auto s = openPulseStream(pulseName, sampleRate, static_cast<uint8_t>(kAudioChannels), false);
                            if (s) {
                                it = localStreams.emplace(srcDevId, std::move(s)).first;
                                retryAfter.erase(srcDevId);
                            } else {
                                retryAfter[srcDevId] = nowStart + std::chrono::seconds(2);
                            }
                        }
                    }
                    if (it != localStreams.end()) {
                        filled = it->second->read(s16Buf.data(), s16Buf.size() * sizeof(int16_t));
                        if (!filled) {
                            localStreams.erase(it);
                            retryAfter[srcDevId] = nowStart + std::chrono::seconds(2);
                        }
                    }
                } else {
                    auto ring = findDeviceRing(srcDevId);
                    if (ring) {
                        const size_t got = ring->read(s16Buf.data(), totalSamples);
                        if (got > 0) {
                            filled = true;
                            if (got < totalSamples) {
                                mixer_.recordUnderrun();
                            }
                        }
                    }
                }

                if (filled) {
                    auto& fVec = stripInputs[stripId];
                    fVec.resize(totalSamples);
                    s16ToFloatBuffer(s16Buf.data(), fVec.data(), totalSamples);
                }
            }

            mixer_.processStereoBlock(stripInputs, blockFrames, busOutputs);

            for (const auto& [busId, floatBuf] : busOutputs) {
                if (floatBuf.size() < totalSamples) {
                    continue;
                }
                floatToS16Buffer(floatBuf.data(), s16Buf.data(), totalSamples);
                auto busRing = getOrCreateBusRing(busId);
                if (busRing) {
                    busRing->write(s16Buf.data(), totalSamples);
                }

                auto bindIt = busBindings.find(busId);
                if (bindIt == busBindings.end() || bindIt->second.empty()) {
                    continue;
                }
                const std::string& dstDevId = bindIt->second;
                if (!dryRun_ && pulse_.available() && dstDevId.rfind("pulse:sink:", 0) == 0) {
                    const std::string pulseName = dstDevId.substr(11);
                    auto it = localStreams.find(dstDevId);
                    if (it != localStreams.end() &&
                        !it->second->matches(sampleRate, static_cast<uint8_t>(kAudioChannels), true)) {
                        localStreams.erase(it);
                        it = localStreams.end();
                    }
                    if (it == localStreams.end()) {
                        auto rIt = retryAfter.find(dstDevId);
                        if (rIt == retryAfter.end() || nowStart >= rIt->second) {
                            auto s = openPulseStream(pulseName, sampleRate, static_cast<uint8_t>(kAudioChannels), true);
                            if (s) {
                                it = localStreams.emplace(dstDevId, std::move(s)).first;
                                retryAfter.erase(dstDevId);
                            } else {
                                retryAfter[dstDevId] = nowStart + std::chrono::seconds(2);
                            }
                        }
                    }
                    if (it != localStreams.end()) {
                        if (!it->second->write(s16Buf.data(), s16Buf.size() * sizeof(int16_t))) {
                            localStreams.erase(it);
                            retryAfter[dstDevId] = nowStart + std::chrono::seconds(2);
                        }
                    }
                } else {
                    auto ring = findDeviceRing(dstDevId);
                    if (ring) {
                        ring->write(s16Buf.data(), totalSamples);
                    }
                }
            }

            const auto nowEnd = std::chrono::steady_clock::now();
            if (nowEnd < nextTick) {
                std::this_thread::sleep_until(nextTick);
            } else if (nowEnd - nextTick > blockDuration * 2) {
                mixer_.recordUnderrun();
                nextTick = nowEnd;
            }
        }

        localStreams.clear();
    }

    PulseSimpleStream* getOrOpenPulseStream(
        const std::string& key,
        const std::string& pulseName,
        uint32_t rate,
        uint8_t channels,
        bool isPlayback
    ) {
        auto it = streams_.find(key);
        if (it != streams_.end()) {
            if (it->second->matches(rate, channels, isPlayback)) {
                return it->second.get();
            }
            streams_.erase(it);
        }
        auto stream = openPulseStream(pulseName, rate, channels, isPlayback);
        if (!stream) {
            return nullptr;
        }
        PulseSimpleStream* out = stream.get();
        streams_.emplace(key, std::move(stream));
        return out;
    }

    PulseSimpleLoader pulse_;
    bool dryRun_ = false;
    std::string osEnv_;
    uint64_t virtualSeq_ = 0;

    mutable std::mutex devicesMutex_;
    std::map<std::string, DeviceEntry> devices_;
    std::map<std::string, std::unique_ptr<PulseSimpleStream>> streams_;

    std::mutex modulesMutex_;
    std::vector<int> loadedPulseModules_;

    RealtimeAudioMixer mixer_;
    mutable std::mutex busRingsMutex_;
    std::map<std::string, std::shared_ptr<PcmRingBuffer>> busRings_;

    std::mutex lifecycleMutex_;
    std::atomic<bool> mixerRunning_{false};
    std::atomic<bool> mixerStopRequested_{false};
    std::thread mixerThread_;
};

} // namespace

int main(int argc, char** argv) {
    bool dryRun = false;
    bool selfTest = false;
    for (int i = 1; i < argc; ++i) {
        const std::string_view arg(argv[i]);
        if (arg == "--dry-run") {
            dryRun = true;
        } else if (arg == "--self-test") {
            selfTest = true;
        } else {
            std::cerr << "Unknown argument: " << arg << std::endl;
            return 2;
        }
    }

    if (selfTest) {
        return rigmesh::audio_engine::runCommonSelfTest("linux-audio-dry-run") ? 0 : 1;
    }

    AudioEngineLinux engine(dryRun);
    std::string line;
    while (std::getline(std::cin, line)) {
        if (!line.empty() && line.back() == '\r') {
            line.pop_back();
        }
        bool shouldQuit = false;
        const std::string reply = engine.handleCommand(line, shouldQuit);
        if (!reply.empty()) {
            std::cout << reply << '\n' << std::flush;
        }
        if (shouldQuit) {
            break;
        }
    }
    return 0;
}
