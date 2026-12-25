#include "audio_engine_protocol.h"

#include <dlfcn.h>
#include <fcntl.h>
#include <poll.h>
#include <signal.h>
#include <sys/types.h>
#include <sys/wait.h>
#include <unistd.h>

#include <algorithm>
#include <cctype>
#include <cerrno>
#include <cstdint>
#include <cstdlib>
#include <cstring>
#include <fstream>
#include <iostream>
#include <map>
#include <memory>
#include <sstream>
#include <string>
#include <string_view>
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
    std::unique_ptr<PcmRingBuffer> ring;
    double synthPhase = 0.0;
};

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
        // Destroy all streams before PulseSimpleLoader calls dlclose().
        streams_.clear();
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
        for (auto& rec : discovered) {
            rec.osEnv = osEnv_;
            auto it = devices_.find(rec.id);
            if (it == devices_.end()) {
                DeviceEntry entry{};
                entry.record = rec;
                entry.ring = std::make_unique<PcmRingBuffer>();
                devices_.emplace(rec.id, std::move(entry));
            } else {
                it->second.record = rec;
            }
        }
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
            streams_.clear();
            return std::string(kReplyBye);
        }
        if (cmd == kCmdDevices) {
            refreshDevices();
            std::vector<AudioDeviceRecord> list;
            list.reserve(devices_.size());
            for (const auto& kv : devices_) {
                list.push_back(kv.second.record);
            }
            return std::string(kReplyOkPrefix) + devicesToJsonArray(list);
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
            const std::string id = "virtual:" + std::to_string(++virtualSeq_);
            AudioDeviceRecord rec{};
            rec.id = id;
            rec.name = std::string(name);
            rec.direction = std::string(dir);
            rec.kind = (dir == "capture" || dir == "input") ? "virtual_input" : "virtual_output";
            rec.channels = channels;
            rec.sampleRate = static_cast<int>(kAudioSampleRate);
            rec.isDefault = false;
            rec.isVirtual = true;
            rec.backend = "virtual";
            rec.provenance = "simulated";
            rec.osEnv = osEnv_;

            DeviceEntry entry{};
            entry.record = rec;
            entry.ring = std::make_unique<PcmRingBuffer>();
            devices_.emplace(id, std::move(entry));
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
            auto it = devices_.find(id);
            if (it == devices_.end()) {
                return "ERR unknown_device";
            }
            if (frames == 0) {
                return std::string(kReplyOkPrefix);
            }
            DeviceEntry& dev = it->second;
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
                dev.ring->setMeter(measureS16(pcm.data(), pcm.size()));
            } else if (dev.record.backend == "virtual" && id.rfind("virtual:", 0) == 0) {
                dev.ring->read(pcm.data(), pcm.size());
            } else {
                const size_t got = dev.ring->read(pcm.data(), pcm.size());
                if (got == 0) {
                    generateSyntheticSineS16(
                        pcm.data(), static_cast<size_t>(frames), static_cast<size_t>(channels),
                        static_cast<uint32_t>(rate), dev.synthPhase, 440.0, 0.25);
                    dev.ring->setMeter(measureS16(pcm.data(), pcm.size()));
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
            auto it = devices_.find(id);
            if (it == devices_.end()) {
                return "ERR unknown_device";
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

            DeviceEntry& dev = it->second;
            const bool isPulseSink = !dryRun_ && pulse_.available() && id.rfind("pulse:sink:", 0) == 0;
            if (isPulseSink) {
                const std::string pulseName = id.substr(11);
                PulseSimpleStream* stream = getOrOpenPulseStream(
                    id, pulseName, static_cast<uint32_t>(rate), static_cast<uint8_t>(channels), true);
                if (!stream || !stream->write(pcm.data(), pcm.size() * sizeof(int16_t))) {
                    return "ERR pulse_write_failed";
                }
                dev.ring->setMeter(measureS16(pcm.data(), pcm.size()));
            } else {
                dev.ring->write(pcm.data(), pcm.size());
            }
            return "OK bytes=" + std::to_string(bytes.size());
        }
        if (cmd == kCmdMeters) {
            const std::string_view idTok = nextToken(rest);
            if (idTok.empty() || !trimAscii(rest).empty()) {
                return "ERR invalid_meters_args";
            }
            auto it = devices_.find(std::string(idTok));
            if (it == devices_.end()) {
                return "ERR unknown_device";
            }
            return std::string(kReplyOkPrefix) + meterToJson(it->second.ring->meter());
        }
        return "ERR unknown_command";
    }

private:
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
        auto stream = std::make_unique<PulseSimpleStream>(pulse_, raw, rate, channels, isPlayback);
        PulseSimpleStream* out = stream.get();
        streams_.emplace(key, std::move(stream));
        return out;
    }

    PulseSimpleLoader pulse_;
    bool dryRun_ = false;
    std::string osEnv_;
    uint64_t virtualSeq_ = 0;
    std::map<std::string, DeviceEntry> devices_;
    std::map<std::string, std::unique_ptr<PulseSimpleStream>> streams_;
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
