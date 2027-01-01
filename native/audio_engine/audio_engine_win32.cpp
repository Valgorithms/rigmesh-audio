#include "audio_engine_protocol.h"
#include "realtime_mixer.h"

#include <windows.h>
#include <audioclient.h>
#include <audiopolicy.h>
#include <avrt.h>
#include <mmdeviceapi.h>
#include <mmreg.h>
#include <objbase.h>
#include <propsys.h>

#if defined(__has_include)
#if __has_include(<audioclientactivationparams.h>)
#include <audioclientactivationparams.h>
#define RIGMESH_HAS_ACTIVATION_PARAMS 1
#endif
#endif

#if !defined(RIGMESH_HAS_ACTIVATION_PARAMS)
#ifndef AUDIOCLIENT_ACTIVATION_TYPE_PROCESS_LOOPBACK
typedef enum AUDIOCLIENT_ACTIVATION_TYPE {
    AUDIOCLIENT_ACTIVATION_TYPE_DEFAULT = 0,
    AUDIOCLIENT_ACTIVATION_TYPE_PROCESS_LOOPBACK = 1
} AUDIOCLIENT_ACTIVATION_TYPE;

typedef enum PROCESS_LOOPBACK_MODE {
    PROCESS_LOOPBACK_MODE_INCLUDE_TARGET_PROCESS_TREE = 0,
    PROCESS_LOOPBACK_MODE_EXCLUDE_TARGET_PROCESS_TREE = 1
} PROCESS_LOOPBACK_MODE;

typedef struct AUDIOCLIENT_PROCESS_LOOPBACK_PARAMS {
    DWORD TargetProcessId;
    PROCESS_LOOPBACK_MODE ProcessLoopbackMode;
} AUDIOCLIENT_PROCESS_LOOPBACK_PARAMS;

typedef struct AUDIOCLIENT_ACTIVATION_PARAMS {
    AUDIOCLIENT_ACTIVATION_TYPE ActivationType;
    union {
        AUDIOCLIENT_PROCESS_LOOPBACK_PARAMS ProcessLoopbackParams;
    };
} AUDIOCLIENT_ACTIVATION_PARAMS;
#endif
#endif

#ifndef VIRTUAL_AUDIO_DEVICE_PROCESS_LOOPBACK
#define VIRTUAL_AUDIO_DEVICE_PROCESS_LOOPBACK L"VAD\\Process_Loopback"
#endif

#include <algorithm>
#include <atomic>
#include <charconv>
#include <chrono>
#include <cmath>
#include <cstdint>
#include <cstring>
#include <iostream>
#include <map>
#include <memory>
#include <mutex>
#include <set>
#include <string>
#include <string_view>
#include <thread>
#include <vector>

namespace {

using namespace rigmesh::audio_engine;

// Defined directly to stay portable across MSVC and MinGW-w64 without initguid.h ordering traps.
constexpr PROPERTYKEY kPkeyDeviceFriendlyName = {
    {0xa45c254e, 0xdf1c, 0x4efd, {0x80, 0x20, 0x67, 0xd1, 0x46, 0xa8, 0x50, 0xe0}},
    14
};

constexpr GUID kSubTypeIeeeFloat = {
    0x00000003, 0x0000, 0x0010, {0x80, 0x00, 0x00, 0xaa, 0x00, 0x38, 0x9b, 0x71}
};

constexpr GUID kSubTypePcm = {
    0x00000001, 0x0000, 0x0010, {0x80, 0x00, 0x00, 0xaa, 0x00, 0x38, 0x9b, 0x71}
};

constexpr CLSID kClsidMMDeviceEnumerator = {
    0xbcde0395, 0xe52f, 0x467c, {0x8e, 0x3d, 0xc4, 0x57, 0x92, 0x91, 0x69, 0x2e}
};

constexpr IID kIidIUnknown = {
    0x00000000, 0x0000, 0x0000, {0xc0, 0x00, 0x00, 0x00, 0x00, 0x00, 0x00, 0x46}
};

constexpr IID kIidIAgileObject = {
    0x94ea2b94, 0xe9cc, 0x49e0, {0xc0, 0xff, 0xee, 0x64, 0xca, 0x8f, 0x5b, 0x90}
};

constexpr IID kIidIMMDeviceEnumerator = {
    0xa95664d2, 0x9614, 0x4f35, {0xa7, 0x46, 0xde, 0x8d, 0xb6, 0x36, 0x17, 0xe6}
};

constexpr IID kIidIAudioClient = {
    0x1cb9ad4c, 0xdbfa, 0x4c32, {0xb1, 0x78, 0xc2, 0xf5, 0x68, 0xa7, 0x03, 0xb2}
};

constexpr IID kIidIAudioRenderClient = {
    0xf294acfc, 0x3146, 0x4483, {0xa7, 0xbf, 0xad, 0xdc, 0xa7, 0xc2, 0x60, 0xe2}
};

constexpr IID kIidIAudioCaptureClient = {
    0xc8adbd64, 0xe71e, 0x48a0, {0xa4, 0xde, 0x18, 0x5c, 0x39, 0x5c, 0xd3, 0x17}
};

constexpr IID kIidIAudioSessionManager2 = {
    0x77aa99a0, 0x1bd6, 0x484f, {0x8b, 0xc7, 0x2c, 0x65, 0x4c, 0x9a, 0x9b, 0x6f}
};

constexpr IID kIidIAudioSessionControl2 = {
    0xbfb7ff88, 0x7239, 0x4fc9, {0x8f, 0xa2, 0x07, 0xc9, 0x50, 0xbe, 0x9c, 0x6d}
};

constexpr IID kIidIActivateAudioInterfaceCompletionHandler = {
    0x41d949ab, 0x9862, 0x444a, {0x80, 0xf6, 0xc2, 0x61, 0x33, 0x4d, 0xa5, 0xeb}
};

template <typename T>
class ComPtr {
public:
    ComPtr() = default;
    ~ComPtr() { reset(); }

    ComPtr(const ComPtr&) = delete;
    ComPtr& operator=(const ComPtr&) = delete;

    ComPtr(ComPtr&& other) noexcept : ptr_(other.ptr_) { other.ptr_ = nullptr; }
    ComPtr& operator=(ComPtr&& other) noexcept {
        if (this != &other) {
            reset();
            ptr_ = other.ptr_;
            other.ptr_ = nullptr;
        }
        return *this;
    }

    T* get() const { return ptr_; }
    T** getAddressOf() { return &ptr_; }
    T** releaseAndGetAddressOf() {
        reset();
        return &ptr_;
    }

    void reset() {
        if (ptr_) {
            ptr_->Release();
            ptr_ = nullptr;
        }
    }

    T* operator->() const { return ptr_; }
    explicit operator bool() const { return ptr_ != nullptr; }

private:
    T* ptr_ = nullptr;
};

class CoInitGuard {
public:
    CoInitGuard() {
        const HRESULT hr = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
        initialized_ = (hr == S_OK || hr == S_FALSE);
        ok_ = initialized_ || (hr == RPC_E_CHANGED_MODE);
    }

    ~CoInitGuard() {
        if (initialized_) {
            CoUninitialize();
        }
    }

    bool ok() const { return ok_; }

    CoInitGuard(const CoInitGuard&) = delete;
    CoInitGuard& operator=(const CoInitGuard&) = delete;

private:
    bool initialized_ = false;
    bool ok_ = false;
};

class MmcssGuard {
public:
    explicit MmcssGuard(const wchar_t* taskName) {
        DWORD taskIndex = 0;
        handle_ = AvSetMmThreadCharacteristicsW(taskName, &taskIndex);
    }

    ~MmcssGuard() {
        if (handle_) {
            AvRevertMmThreadCharacteristics(handle_);
        }
    }

    MmcssGuard(const MmcssGuard&) = delete;
    MmcssGuard& operator=(const MmcssGuard&) = delete;

private:
    HANDLE handle_ = nullptr;
};

std::string wideToUtf8(const wchar_t* src) {
    if (!src || *src == L'\0') {
        return {};
    }
    const int needed = WideCharToMultiByte(CP_UTF8, 0, src, -1, nullptr, 0, nullptr, nullptr);
    if (needed <= 1) {
        return {};
    }
    std::string out(static_cast<size_t>(needed - 1), '\0');
    WideCharToMultiByte(CP_UTF8, 0, src, -1, out.data(), needed, nullptr, nullptr);
    return out;
}

std::wstring utf8ToWide(std::string_view src) {
    if (src.empty()) {
        return {};
    }
    const int needed = MultiByteToWideChar(
        CP_UTF8, 0, src.data(), static_cast<int>(src.size()), nullptr, 0);
    if (needed <= 0) {
        return {};
    }
    std::wstring out(static_cast<size_t>(needed), L'\0');
    MultiByteToWideChar(
        CP_UTF8, 0, src.data(), static_cast<int>(src.size()), out.data(), needed);
    return out;
}

enum class SampleFmt {
    Unknown,
    Float32,
    Pcm16,
    Pcm24,
    Pcm32,
};

SampleFmt detectWaveFormat(const WAVEFORMATEX* wfx) {
    if (!wfx) {
        return SampleFmt::Unknown;
    }
    if (wfx->wFormatTag == WAVE_FORMAT_IEEE_FLOAT && wfx->wBitsPerSample == 32) {
        return SampleFmt::Float32;
    }
    if (wfx->wFormatTag == WAVE_FORMAT_PCM) {
        if (wfx->wBitsPerSample == 16) return SampleFmt::Pcm16;
        if (wfx->wBitsPerSample == 24) return SampleFmt::Pcm24;
        if (wfx->wBitsPerSample == 32) return SampleFmt::Pcm32;
    }
    if (wfx->wFormatTag == WAVE_FORMAT_EXTENSIBLE &&
        wfx->cbSize >= (sizeof(WAVEFORMATEXTENSIBLE) - sizeof(WAVEFORMATEX))) {
        const auto* ext = reinterpret_cast<const WAVEFORMATEXTENSIBLE*>(wfx);
        if (IsEqualGUID(ext->SubFormat, kSubTypeIeeeFloat) && wfx->wBitsPerSample == 32) {
            return SampleFmt::Float32;
        }
        if (IsEqualGUID(ext->SubFormat, kSubTypePcm)) {
            if (wfx->wBitsPerSample == 16) return SampleFmt::Pcm16;
            if (wfx->wBitsPerSample == 24) return SampleFmt::Pcm24;
            if (wfx->wBitsPerSample == 32) return SampleFmt::Pcm32;
        }
    }
    return SampleFmt::Unknown;
}

float readSampleAsFloat(const uint8_t* ptr, SampleFmt fmt) {
    switch (fmt) {
        case SampleFmt::Float32: {
            float v = 0.0f;
            std::memcpy(&v, ptr, sizeof(float));
            return std::isfinite(v) ? std::clamp(v, -1.0f, 1.0f) : 0.0f;
        }
        case SampleFmt::Pcm16: {
            int16_t v = 0;
            std::memcpy(&v, ptr, sizeof(int16_t));
            return s16ToFloat(v);
        }
        case SampleFmt::Pcm24: {
            int32_t v = static_cast<int32_t>(ptr[0]) |
                        (static_cast<int32_t>(ptr[1]) << 8) |
                        (static_cast<int32_t>(ptr[2]) << 16);
            if (v & 0x00800000) v |= static_cast<int32_t>(0xFF000000u);
            return static_cast<float>(v) / 8388608.0f;
        }
        case SampleFmt::Pcm32: {
            int32_t v = 0;
            std::memcpy(&v, ptr, sizeof(int32_t));
            return static_cast<float>(static_cast<double>(v) / 2147483648.0);
        }
        default:
            return 0.0f;
    }
}

void writeFloatAsSample(uint8_t* ptr, SampleFmt fmt, float v) {
    const float clamped = std::isfinite(v) ? std::clamp(v, -1.0f, 1.0f) : 0.0f;
    switch (fmt) {
        case SampleFmt::Float32: {
            std::memcpy(ptr, &clamped, sizeof(float));
            break;
        }
        case SampleFmt::Pcm16: {
            const int16_t s = floatToS16(clamped);
            std::memcpy(ptr, &s, sizeof(int16_t));
            break;
        }
        case SampleFmt::Pcm24: {
            const int32_t s = std::clamp<int32_t>(
                static_cast<int32_t>(std::lrintf(clamped * 8388607.0f)), -8388608, 8388607);
            ptr[0] = static_cast<uint8_t>(s & 0xFF);
            ptr[1] = static_cast<uint8_t>((s >> 8) & 0xFF);
            ptr[2] = static_cast<uint8_t>((s >> 16) & 0xFF);
            break;
        }
        case SampleFmt::Pcm32: {
            const int32_t s = static_cast<int32_t>(std::clamp<double>(
                static_cast<double>(clamped) * 2147483647.0, -2147483648.0, 2147483647.0));
            std::memcpy(ptr, &s, sizeof(int32_t));
            break;
        }
        default:
            break;
    }
}

std::string getDeviceFriendlyName(IMMDevice* device) {
    if (!device) {
        return {};
    }
    ComPtr<IPropertyStore> store;
    if (FAILED(device->OpenPropertyStore(STGM_READ, store.getAddressOf())) || !store) {
        return {};
    }
    PROPVARIANT pv;
    PropVariantInit(&pv);
    std::string result;
    if (SUCCEEDED(store->GetValue(kPkeyDeviceFriendlyName, &pv)) && pv.vt == VT_LPWSTR && pv.pwszVal) {
        result = wideToUtf8(pv.pwszVal);
    }
    PropVariantClear(&pv);
    return result;
}

std::string getDeviceIdUtf8(IMMDevice* device) {
    if (!device) {
        return {};
    }
    LPWSTR rawId = nullptr;
    if (FAILED(device->GetId(&rawId)) || !rawId) {
        return {};
    }
    std::string id = wideToUtf8(rawId);
    CoTaskMemFree(rawId);
    return id;
}

void queryDeviceMixParams(IMMDevice* device, int& outChannels, int& outSampleRate) {
    outChannels = static_cast<int>(kAudioChannels);
    outSampleRate = static_cast<int>(kAudioSampleRate);
    if (!device) {
        return;
    }
    ComPtr<IAudioClient> client;
    if (FAILED(device->Activate(kIidIAudioClient, CLSCTX_ALL, nullptr,
                                reinterpret_cast<void**>(client.getAddressOf()))) || !client) {
        return;
    }
    WAVEFORMATEX* wfx = nullptr;
    if (SUCCEEDED(client->GetMixFormat(&wfx)) && wfx) {
        if (wfx->nChannels >= kMinChannels && wfx->nChannels <= kMaxChannels) {
            outChannels = static_cast<int>(wfx->nChannels);
        }
        if (wfx->nSamplesPerSec >= kMinSampleRate && wfx->nSamplesPerSec <= kMaxIoSampleRate) {
            outSampleRate = static_cast<int>(wfx->nSamplesPerSec);
        }
        CoTaskMemFree(wfx);
    }
}

std::vector<AudioDeviceRecord> enumerateWasapiDevices() {
    std::vector<AudioDeviceRecord> out;
    ComPtr<IMMDeviceEnumerator> enumerator;
    HRESULT hr = CoCreateInstance(
        kClsidMMDeviceEnumerator, nullptr, CLSCTX_ALL,
        kIidIMMDeviceEnumerator, reinterpret_cast<void**>(enumerator.getAddressOf()));
    if (FAILED(hr) || !enumerator) {
        return out;
    }

    auto getDefaultId = [&](EDataFlow flow) -> std::string {
        ComPtr<IMMDevice> defDev;
        if (SUCCEEDED(enumerator->GetDefaultAudioEndpoint(flow, eConsole, defDev.getAddressOf())) && defDev) {
            return getDeviceIdUtf8(defDev.get());
        }
        return {};
    };

    const std::string defaultRenderId = getDefaultId(eRender);
    const std::string defaultCaptureId = getDefaultId(eCapture);

    auto collectFlow = [&](EDataFlow flow, bool emitLoopback) {
        ComPtr<IMMDeviceCollection> collection;
        if (FAILED(enumerator->EnumAudioEndpoints(flow, DEVICE_STATE_ACTIVE, collection.getAddressOf())) ||
            !collection) {
            return;
        }
        UINT count = 0;
        if (FAILED(collection->GetCount(&count))) {
            return;
        }
        const std::string& defId = (flow == eRender) ? defaultRenderId : defaultCaptureId;
        for (UINT i = 0; i < count; ++i) {
            ComPtr<IMMDevice> device;
            if (FAILED(collection->Item(i, device.getAddressOf())) || !device) {
                continue;
            }
            const std::string endpointId = getDeviceIdUtf8(device.get());
            if (endpointId.empty()) {
                continue;
            }
            std::string friendlyName = getDeviceFriendlyName(device.get());
            if (friendlyName.empty()) {
                friendlyName = (flow == eRender) ? "Windows Output Endpoint" : "Windows Input Endpoint";
            }
            int ch = static_cast<int>(kAudioChannels);
            int sr = static_cast<int>(kAudioSampleRate);
            queryDeviceMixParams(device.get(), ch, sr);

            AudioDeviceRecord rec{};
            rec.direction = (flow == eRender) ? "render" : "capture";
            rec.id = std::string((flow == eRender) ? "wasapi:render:" : "wasapi:capture:") + endpointId;
            rec.name = friendlyName;
            bool isVirt = false;
            rec.kind = classifyAudioDeviceKind(friendlyName, rec.direction, isVirt);
            rec.channels = ch;
            rec.sampleRate = sr;
            rec.isDefault = (!defId.empty() && endpointId == defId);
            rec.isVirtual = isVirt;
            rec.backend = "win32-wasapi";
            rec.provenance = "measured";
            out.push_back(rec);

            if (emitLoopback) {
                AudioDeviceRecord lb{};
                lb.id = std::string("wasapi:loopback:") + endpointId;
                lb.name = friendlyName + " (Loopback)";
                lb.direction = "loopback";
                lb.kind = "loopback";
                lb.channels = ch;
                lb.sampleRate = sr;
                lb.isDefault = (!defId.empty() && endpointId == defId);
                lb.isVirtual = isVirt;
                lb.backend = "win32-wasapi";
                lb.provenance = "measured";
                out.push_back(lb);
            }
        }
    };

    collectFlow(eRender, true);
    collectFlow(eCapture, false);
    return out;
}

bool parseProcessId(std::string_view sv, uint32_t& out) {
    if (sv.empty()) {
        return false;
    }
    uint32_t parsed = 0;
    auto [ptr, ec] = std::from_chars(sv.data(), sv.data() + sv.size(), parsed);
    if (ec != std::errc{} || ptr != sv.data() + sv.size() || parsed == 0) {
        return false;
    }
    out = parsed;
    return true;
}

std::string cleanProcessDisplayName(DWORD pid) {
    std::string label;
    HANDLE hProc = OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION, FALSE, pid);
    if (hProc) {
        wchar_t pathBuf[1024];
        DWORD pathLen = static_cast<DWORD>(sizeof(pathBuf) / sizeof(pathBuf[0]));
        if (QueryFullProcessImageNameW(hProc, 0, pathBuf, &pathLen) && pathLen > 0) {
            std::wstring full(pathBuf, pathLen);
            const size_t slash = full.find_last_of(L"\\/");
            std::wstring base = (slash != std::wstring::npos) ? full.substr(slash + 1) : full;
            if (base.size() > 4) {
                std::wstring ext = base.substr(base.size() - 4);
                std::string extUtf8 = toLowerAscii(wideToUtf8(ext.c_str()));
                if (extUtf8 == ".exe") {
                    base.resize(base.size() - 4);
                }
            }
            label = wideToUtf8(base.c_str());
        }
        CloseHandle(hProc);
    }
    if (label.empty()) {
        label = "PID " + std::to_string(pid);
    } else if (label[0] >= 'a' && label[0] <= 'z') {
        label[0] = static_cast<char>(label[0] - ('a' - 'A'));
    }
    return label + " (App)";
}

std::vector<AudioDeviceRecord> enumerateAppAudioSessions() {
    std::vector<AudioDeviceRecord> out;
    ComPtr<IMMDeviceEnumerator> enumerator;
    if (FAILED(CoCreateInstance(kClsidMMDeviceEnumerator, nullptr, CLSCTX_ALL,
                                kIidIMMDeviceEnumerator,
                                reinterpret_cast<void**>(enumerator.getAddressOf()))) || !enumerator) {
        return out;
    }
    ComPtr<IMMDevice> defRender;
    if (FAILED(enumerator->GetDefaultAudioEndpoint(eRender, eConsole, defRender.getAddressOf())) || !defRender) {
        return out;
    }
    ComPtr<IAudioSessionManager2> mgr;
    if (FAILED(defRender->Activate(kIidIAudioSessionManager2, CLSCTX_ALL, nullptr,
                                   reinterpret_cast<void**>(mgr.getAddressOf()))) || !mgr) {
        return out;
    }
    ComPtr<IAudioSessionEnumerator> sessionEnum;
    if (FAILED(mgr->GetSessionEnumerator(sessionEnum.getAddressOf())) || !sessionEnum) {
        return out;
    }
    int count = 0;
    if (FAILED(sessionEnum->GetCount(&count)) || count <= 0) {
        return out;
    }

    const DWORD selfPid = GetCurrentProcessId();
    std::set<DWORD> seenPids;
    for (int i = 0; i < count; ++i) {
        ComPtr<IAudioSessionControl> ctrl;
        if (FAILED(sessionEnum->GetSession(i, ctrl.getAddressOf())) || !ctrl) {
            continue;
        }
        ComPtr<IAudioSessionControl2> ctrl2;
        if (FAILED(ctrl->QueryInterface(kIidIAudioSessionControl2,
                                        reinterpret_cast<void**>(ctrl2.getAddressOf()))) || !ctrl2) {
            continue;
        }
        DWORD pid = 0;
        if (FAILED(ctrl2->GetProcessId(&pid)) || pid == 0 || pid == selfPid) {
            continue;
        }
        if (!seenPids.insert(pid).second) {
            continue;
        }

        AudioDeviceRecord rec{};
        rec.id = "wasapi:app:" + std::to_string(pid);
        rec.name = cleanProcessDisplayName(pid);
        rec.direction = "loopback";
        rec.kind = "app_loopback";
        rec.channels = static_cast<int>(kAudioChannels);
        rec.sampleRate = static_cast<int>(kAudioSampleRate);
        rec.bitDepth = 16;
        rec.isDefault = false;
        rec.isExclusiveCapable = false;
        rec.isVirtual = false;
        rec.backend = "win32-wasapi-app";
        rec.provenance = "measured";
        rec.osEnv = "windows";
        out.push_back(std::move(rec));
    }
    return out;
}

using FnActivateAudioInterfaceAsync = HRESULT(WINAPI*)(
    LPCWSTR deviceInterfacePath,
    REFIID riid,
    PROPVARIANT* activationParams,
    IActivateAudioInterfaceCompletionHandler* completionHandler,
    IActivateAudioInterfaceAsyncOperation** activationOperation
);

class MmdevapiLoader {
public:
    MmdevapiLoader() {
        module_ = LoadLibraryW(L"mmdevapi.dll");
        if (!module_) {
            return;
        }
        FARPROC raw = GetProcAddress(module_, "ActivateAudioInterfaceAsync");
        if (raw) {
            std::memcpy(&fnActivate_, &raw, sizeof(fnActivate_));
        }
    }

    ~MmdevapiLoader() {
        if (module_) {
            FreeLibrary(module_);
        }
    }

    bool available() const { return fnActivate_ != nullptr; }
    FnActivateAudioInterfaceAsync fnActivate() const { return fnActivate_; }

    MmdevapiLoader(const MmdevapiLoader&) = delete;
    MmdevapiLoader& operator=(const MmdevapiLoader&) = delete;

private:
    HMODULE module_ = nullptr;
    FnActivateAudioInterfaceAsync fnActivate_ = nullptr;
};

class ProcessLoopbackActivationHandler final
    : public IActivateAudioInterfaceCompletionHandler,
      public IAgileObject {
public:
    ProcessLoopbackActivationHandler() {
        event_ = CreateEventW(nullptr, TRUE, FALSE, nullptr);
    }

    ~ProcessLoopbackActivationHandler() {
        if (event_) {
            CloseHandle(event_);
        }
    }

    ProcessLoopbackActivationHandler(const ProcessLoopbackActivationHandler&) = delete;
    ProcessLoopbackActivationHandler& operator=(const ProcessLoopbackActivationHandler&) = delete;

    HRESULT STDMETHODCALLTYPE QueryInterface(REFIID riid, void** ppv) override {
        if (!ppv) {
            return E_POINTER;
        }
        *ppv = nullptr;
        if (IsEqualGUID(riid, kIidIUnknown) ||
            IsEqualGUID(riid, kIidIActivateAudioInterfaceCompletionHandler)) {
            *ppv = static_cast<IActivateAudioInterfaceCompletionHandler*>(this);
            AddRef();
            return S_OK;
        }
        if (IsEqualGUID(riid, kIidIAgileObject)) {
            *ppv = static_cast<IAgileObject*>(this);
            AddRef();
            return S_OK;
        }
        return E_NOINTERFACE;
    }

    ULONG STDMETHODCALLTYPE AddRef() override {
        return static_cast<ULONG>(refCount_.fetch_add(1, std::memory_order_relaxed) + 1);
    }

    ULONG STDMETHODCALLTYPE Release() override {
        const LONG prev = refCount_.fetch_sub(1, std::memory_order_acq_rel);
        if (prev == 1) {
            delete this;
            return 0;
        }
        return static_cast<ULONG>(prev - 1);
    }

    HRESULT STDMETHODCALLTYPE ActivateCompleted(IActivateAudioInterfaceAsyncOperation* op) override {
        HRESULT hrActivate = E_FAIL;
        IUnknown* punk = nullptr;
        if (op) {
            const HRESULT hr = op->GetActivateResult(&hrActivate, &punk);
            if (FAILED(hr)) {
                hrActivate = hr;
            } else if (SUCCEEDED(hrActivate) && punk) {
                ComPtr<IAudioClient> client;
                if (SUCCEEDED(punk->QueryInterface(kIidIAudioClient,
                                                   reinterpret_cast<void**>(client.releaseAndGetAddressOf())))) {
                    std::lock_guard<std::mutex> lock(mutex_);
                    client_ = std::move(client);
                }
            }
            if (punk) {
                punk->Release();
            }
        }
        {
            std::lock_guard<std::mutex> lock(mutex_);
            activateResult_ = hrActivate;
        }
        if (event_) {
            SetEvent(event_);
        }
        return S_OK;
    }

    bool waitForClient(DWORD timeoutMs, ComPtr<IAudioClient>& outClient) {
        if (!event_) {
            return false;
        }
        if (WaitForSingleObject(event_, timeoutMs) != WAIT_OBJECT_0) {
            return false;
        }
        std::lock_guard<std::mutex> lock(mutex_);
        if (FAILED(activateResult_) || !client_) {
            return false;
        }
        outClient = std::move(client_);
        return true;
    }

private:
    std::atomic<LONG> refCount_{1};
    HANDLE event_ = nullptr;
    std::mutex mutex_;
    HRESULT activateResult_ = E_FAIL;
    ComPtr<IAudioClient> client_;
};

class WasapiProcessLoopbackStream {
public:
    ~WasapiProcessLoopbackStream() { close(); }

    bool open(const MmdevapiLoader& loader, uint32_t targetPid) {
        close();
        if (!loader.available() || targetPid == 0) {
            return false;
        }

        AUDIOCLIENT_ACTIVATION_PARAMS params{};
        params.ActivationType = AUDIOCLIENT_ACTIVATION_TYPE_PROCESS_LOOPBACK;
        params.ProcessLoopbackParams.TargetProcessId = static_cast<DWORD>(targetPid);
        params.ProcessLoopbackParams.ProcessLoopbackMode =
            PROCESS_LOOPBACK_MODE_INCLUDE_TARGET_PROCESS_TREE;

        PROPVARIANT activateParams{};
        PropVariantInit(&activateParams);
        activateParams.vt = VT_BLOB;
        activateParams.blob.cbSize = sizeof(params);
        activateParams.blob.pBlobData = reinterpret_cast<BYTE*>(&params);

        auto* rawHandler = new ProcessLoopbackActivationHandler();
        ComPtr<ProcessLoopbackActivationHandler> handler;
        *handler.getAddressOf() = rawHandler;

        ComPtr<IActivateAudioInterfaceAsyncOperation> asyncOp;
        const HRESULT hr = loader.fnActivate()(
            VIRTUAL_AUDIO_DEVICE_PROCESS_LOOPBACK,
            kIidIAudioClient,
            &activateParams,
            handler.get(),
            asyncOp.getAddressOf());
        if (FAILED(hr)) {
            return false;
        }
        if (!handler->waitForClient(2000, client_) || !client_) {
            close();
            return false;
        }

        WAVEFORMATEX wfx{};
        wfx.wFormatTag = WAVE_FORMAT_PCM;
        wfx.nChannels = static_cast<WORD>(kAudioChannels);
        wfx.nSamplesPerSec = kAudioSampleRate;
        wfx.wBitsPerSample = 16;
        wfx.nBlockAlign = static_cast<WORD>((wfx.nChannels * wfx.wBitsPerSample) / 8);
        wfx.nAvgBytesPerSec = wfx.nSamplesPerSec * wfx.nBlockAlign;
        wfx.cbSize = 0;

        const DWORD flags = AUDCLNT_STREAMFLAGS_LOOPBACK |
                            AUDCLNT_STREAMFLAGS_AUTOCONVERTPCM |
                            AUDCLNT_STREAMFLAGS_SRC_DEFAULT_QUALITY;
        const REFERENCE_TIME hnsBufferDuration = 1000000; // 100 ms
        if (FAILED(client_->Initialize(AUDCLNT_SHAREMODE_SHARED, flags, hnsBufferDuration, 0, &wfx, nullptr))) {
            close();
            return false;
        }
        if (FAILED(client_->GetService(kIidIAudioCaptureClient,
                                       reinterpret_cast<void**>(captureClient_.getAddressOf()))) || !captureClient_) {
            close();
            return false;
        }
        if (FAILED(client_->Start())) {
            close();
            return false;
        }
        started_ = true;
        return true;
    }

    bool readFramesNonBlocking(int16_t* dst, size_t reqFrames, size_t outChannels) {
        if (!dst || reqFrames == 0 || outChannels == 0) {
            return false;
        }
        if (!started_ || !captureClient_) {
            std::memset(dst, 0, reqFrames * outChannels * sizeof(int16_t));
            return false;
        }
        size_t writtenFrames = 0;
        while (writtenFrames < reqFrames) {
            UINT32 packetLength = 0;
            if (FAILED(captureClient_->GetNextPacketSize(&packetLength))) {
                break;
            }
            if (packetLength == 0) {
                break;
            }
            BYTE* data = nullptr;
            UINT32 numFramesAvailable = 0;
            DWORD flags = 0;
            if (FAILED(captureClient_->GetBuffer(&data, &numFramesAvailable, &flags, nullptr, nullptr))) {
                break;
            }
            const size_t copyFrames = std::min(reqFrames - writtenFrames, static_cast<size_t>(numFramesAvailable));
            const bool silent = (flags & AUDCLNT_BUFFERFLAGS_SILENT) != 0 || !data;
            for (size_t f = 0; f < copyFrames; ++f) {
                for (size_t ch = 0; ch < outChannels; ++ch) {
                    if (silent) {
                        dst[(writtenFrames + f) * outChannels + ch] = 0;
                    } else {
                        const size_t srcCh = std::min<size_t>(ch, kAudioChannels - 1);
                        const uint8_t* ptr = data + f * 4u + srcCh * 2u;
                        int16_t sample = 0;
                        std::memcpy(&sample, ptr, sizeof(int16_t));
                        dst[(writtenFrames + f) * outChannels + ch] = sample;
                    }
                }
            }
            captureClient_->ReleaseBuffer(numFramesAvailable);
            writtenFrames += copyFrames;
        }
        if (writtenFrames < reqFrames) {
            std::memset(dst + writtenFrames * outChannels, 0,
                        (reqFrames - writtenFrames) * outChannels * sizeof(int16_t));
        }
        return true;
    }

    void close() {
        if (started_ && client_) {
            client_->Stop();
        }
        started_ = false;
        captureClient_.reset();
        client_.reset();
    }

private:
    ComPtr<IAudioClient> client_;
    ComPtr<IAudioCaptureClient> captureClient_;
    bool started_ = false;
};

std::vector<AudioDeviceRecord> makeSimulatedDevices() {
    std::vector<AudioDeviceRecord> out;

    AudioDeviceRecord spk{};
    spk.id = "wasapi:sim:speakers";
    spk.name = "RigMesh Simulated Studio Speakers";
    spk.direction = "render";
    spk.kind = "speaker";
    spk.channels = 2;
    spk.sampleRate = static_cast<int>(kAudioSampleRate);
    spk.isDefault = true;
    spk.isVirtual = true;
    spk.backend = "win32-wasapi";
    spk.provenance = "simulated";
    out.push_back(spk);

    AudioDeviceRecord mic{};
    mic.id = "wasapi:sim:mic";
    mic.name = "RigMesh Simulated Studio Microphone";
    mic.direction = "capture";
    mic.kind = "microphone";
    mic.channels = 2;
    mic.sampleRate = static_cast<int>(kAudioSampleRate);
    mic.isDefault = true;
    mic.isVirtual = true;
    mic.backend = "win32-wasapi";
    mic.provenance = "simulated";
    out.push_back(mic);

    AudioDeviceRecord lb{};
    lb.id = "wasapi:sim:loopback";
    lb.name = "RigMesh Simulated Studio Loopback";
    lb.direction = "loopback";
    lb.kind = "loopback";
    lb.channels = 2;
    lb.sampleRate = static_cast<int>(kAudioSampleRate);
    lb.isDefault = true;
    lb.isVirtual = true;
    lb.backend = "win32-wasapi";
    lb.provenance = "simulated";
    out.push_back(lb);

    return out;
}

class WasapiStream {
public:
    ~WasapiStream() { close(); }

    bool open(const std::string& endpointId, bool isRender, bool isLoopback) {
        close();
        isRender_ = isRender;
        ComPtr<IMMDeviceEnumerator> enumerator;
        if (FAILED(CoCreateInstance(kClsidMMDeviceEnumerator, nullptr, CLSCTX_ALL,
                                    kIidIMMDeviceEnumerator,
                                    reinterpret_cast<void**>(enumerator.getAddressOf()))) || !enumerator) {
            return false;
        }
        const std::wstring wideId = utf8ToWide(endpointId);
        ComPtr<IMMDevice> device;
        if (FAILED(enumerator->GetDevice(wideId.c_str(), device.getAddressOf())) || !device) {
            return false;
        }
        if (FAILED(device->Activate(kIidIAudioClient, CLSCTX_ALL, nullptr,
                                    reinterpret_cast<void**>(client_.getAddressOf()))) || !client_) {
            return false;
        }
        if (FAILED(client_->GetMixFormat(&wfx_)) || !wfx_) {
            close();
            return false;
        }
        fmt_ = detectWaveFormat(wfx_);
        if (fmt_ == SampleFmt::Unknown || wfx_->nChannels == 0 || wfx_->nBlockAlign == 0) {
            close();
            return false;
        }
        const DWORD flags = isLoopback ? AUDCLNT_STREAMFLAGS_LOOPBACK : 0;
        const REFERENCE_TIME hnsBufferDuration = 1000000; // 100 ms
        if (FAILED(client_->Initialize(AUDCLNT_SHAREMODE_SHARED, flags, hnsBufferDuration, 0, wfx_, nullptr))) {
            close();
            return false;
        }
        if (FAILED(client_->GetBufferSize(&bufferFrameCount_)) || bufferFrameCount_ == 0) {
            close();
            return false;
        }
        if (isRender) {
            if (FAILED(client_->GetService(kIidIAudioRenderClient,
                                           reinterpret_cast<void**>(renderClient_.getAddressOf()))) || !renderClient_) {
                close();
                return false;
            }
        } else {
            if (FAILED(client_->GetService(kIidIAudioCaptureClient,
                                           reinterpret_cast<void**>(captureClient_.getAddressOf()))) || !captureClient_) {
                close();
                return false;
            }
        }
        if (FAILED(client_->Start())) {
            close();
            return false;
        }
        started_ = true;
        return true;
    }

    bool readFrames(int16_t* dst, size_t reqFrames, size_t outChannels) {
        if (!started_ || isRender_ || !captureClient_ || !wfx_) {
            return false;
        }
        MmcssGuard mmcss(L"Pro Audio");
        const size_t srcChannels = wfx_->nChannels;
        const size_t bytesPerSample = static_cast<size_t>(wfx_->wBitsPerSample) / 8;
        size_t writtenFrames = 0;
        int idleSpins = 0;
        while (writtenFrames < reqFrames && idleSpins < 20) {
            UINT32 packetLength = 0;
            if (FAILED(captureClient_->GetNextPacketSize(&packetLength))) {
                break;
            }
            if (packetLength == 0) {
                Sleep(1);
                ++idleSpins;
                continue;
            }
            idleSpins = 0;
            BYTE* data = nullptr;
            UINT32 numFramesAvailable = 0;
            DWORD flags = 0;
            if (FAILED(captureClient_->GetBuffer(&data, &numFramesAvailable, &flags, nullptr, nullptr))) {
                break;
            }
            const size_t copyFrames = std::min(reqFrames - writtenFrames, static_cast<size_t>(numFramesAvailable));
            const bool silent = (flags & AUDCLNT_BUFFERFLAGS_SILENT) != 0 || !data;
            for (size_t f = 0; f < copyFrames; ++f) {
                for (size_t ch = 0; ch < outChannels; ++ch) {
                    if (silent) {
                        dst[(writtenFrames + f) * outChannels + ch] = 0;
                    } else {
                        const size_t srcCh = std::min(ch, srcChannels - 1);
                        const uint8_t* ptr = data + f * wfx_->nBlockAlign + srcCh * bytesPerSample;
                        dst[(writtenFrames + f) * outChannels + ch] = floatToS16(readSampleAsFloat(ptr, fmt_));
                    }
                }
            }
            captureClient_->ReleaseBuffer(numFramesAvailable);
            writtenFrames += copyFrames;
        }
        if (writtenFrames < reqFrames) {
            std::memset(dst + writtenFrames * outChannels, 0,
                        (reqFrames - writtenFrames) * outChannels * sizeof(int16_t));
        }
        return true;
    }

    bool readFramesNonBlocking(int16_t* dst, size_t reqFrames, size_t outChannels) {
        if (!started_ || isRender_ || !captureClient_ || !wfx_) {
            return false;
        }
        const size_t srcChannels = wfx_->nChannels;
        const size_t bytesPerSample = static_cast<size_t>(wfx_->wBitsPerSample) / 8;
        size_t writtenFrames = 0;
        while (writtenFrames < reqFrames) {
            UINT32 packetLength = 0;
            if (FAILED(captureClient_->GetNextPacketSize(&packetLength)) || packetLength == 0) {
                break;
            }
            BYTE* data = nullptr;
            UINT32 numFramesAvailable = 0;
            DWORD flags = 0;
            if (FAILED(captureClient_->GetBuffer(&data, &numFramesAvailable, &flags, nullptr, nullptr))) {
                break;
            }
            const size_t copyFrames = std::min(reqFrames - writtenFrames, static_cast<size_t>(numFramesAvailable));
            const bool silent = (flags & AUDCLNT_BUFFERFLAGS_SILENT) != 0 || !data;
            for (size_t f = 0; f < copyFrames; ++f) {
                for (size_t ch = 0; ch < outChannels; ++ch) {
                    if (silent) {
                        dst[(writtenFrames + f) * outChannels + ch] = 0;
                    } else {
                        const size_t srcCh = std::min(ch, srcChannels - 1);
                        const uint8_t* ptr = data + f * wfx_->nBlockAlign + srcCh * bytesPerSample;
                        dst[(writtenFrames + f) * outChannels + ch] = floatToS16(readSampleAsFloat(ptr, fmt_));
                    }
                }
            }
            captureClient_->ReleaseBuffer(numFramesAvailable);
            writtenFrames += copyFrames;
        }
        if (writtenFrames < reqFrames) {
            std::memset(dst + writtenFrames * outChannels, 0,
                        (reqFrames - writtenFrames) * outChannels * sizeof(int16_t));
        }
        return true;
    }

    bool writeFrames(const int16_t* src, size_t frameCount, size_t inChannels) {
        if (!started_ || !isRender_ || !renderClient_ || !wfx_) {
            return false;
        }
        MmcssGuard mmcss(L"Pro Audio");
        const size_t dstChannels = wfx_->nChannels;
        const size_t bytesPerSample = static_cast<size_t>(wfx_->wBitsPerSample) / 8;
        size_t sentFrames = 0;
        int idleSpins = 0;
        while (sentFrames < frameCount && idleSpins < 30) {
            UINT32 padding = 0;
            if (FAILED(client_->GetCurrentPadding(&padding))) {
                return false;
            }
            const UINT32 avail = (bufferFrameCount_ > padding) ? (bufferFrameCount_ - padding) : 0;
            if (avail == 0) {
                Sleep(1);
                ++idleSpins;
                continue;
            }
            idleSpins = 0;
            const UINT32 batch = static_cast<UINT32>(std::min<size_t>(avail, frameCount - sentFrames));
            BYTE* data = nullptr;
            if (FAILED(renderClient_->GetBuffer(batch, &data)) || !data) {
                return false;
            }
            for (UINT32 f = 0; f < batch; ++f) {
                for (size_t ch = 0; ch < dstChannels; ++ch) {
                    const size_t srcCh = std::min(ch, inChannels - 1);
                    const float val = s16ToFloat(src[(sentFrames + f) * inChannels + srcCh]);
                    uint8_t* ptr = data + f * wfx_->nBlockAlign + ch * bytesPerSample;
                    writeFloatAsSample(ptr, fmt_, val);
                }
            }
            if (FAILED(renderClient_->ReleaseBuffer(batch, 0))) {
                return false;
            }
            sentFrames += batch;
        }
        return true;
    }

    bool writeFramesNonBlocking(const int16_t* src, size_t frameCount, size_t inChannels) {
        if (!started_ || !isRender_ || !renderClient_ || !wfx_) {
            return false;
        }
        UINT32 padding = 0;
        if (FAILED(client_->GetCurrentPadding(&padding))) {
            return false;
        }
        const UINT32 avail = (bufferFrameCount_ > padding) ? (bufferFrameCount_ - padding) : 0;
        if (avail == 0) {
            return false;
        }
        const UINT32 batch = static_cast<UINT32>(std::min<size_t>(avail, frameCount));
        BYTE* data = nullptr;
        if (FAILED(renderClient_->GetBuffer(batch, &data)) || !data) {
            return false;
        }
        const size_t dstChannels = wfx_->nChannels;
        const size_t bytesPerSample = static_cast<size_t>(wfx_->wBitsPerSample) / 8;
        for (UINT32 f = 0; f < batch; ++f) {
            for (size_t ch = 0; ch < dstChannels; ++ch) {
                const size_t srcCh = std::min(ch, inChannels - 1);
                const float val = s16ToFloat(src[f * inChannels + srcCh]);
                uint8_t* ptr = data + f * wfx_->nBlockAlign + ch * bytesPerSample;
                writeFloatAsSample(ptr, fmt_, val);
            }
        }
        return SUCCEEDED(renderClient_->ReleaseBuffer(batch, 0));
    }

    void close() {
        if (started_ && client_) {
            client_->Stop();
        }
        started_ = false;
        renderClient_.reset();
        captureClient_.reset();
        client_.reset();
        if (wfx_) {
            CoTaskMemFree(wfx_);
            wfx_ = nullptr;
        }
        bufferFrameCount_ = 0;
        fmt_ = SampleFmt::Unknown;
    }

private:
    ComPtr<IAudioClient> client_;
    ComPtr<IAudioCaptureClient> captureClient_;
    ComPtr<IAudioRenderClient> renderClient_;
    WAVEFORMATEX* wfx_ = nullptr;
    SampleFmt fmt_ = SampleFmt::Unknown;
    UINT32 bufferFrameCount_ = 0;
    bool isRender_ = false;
    bool started_ = false;
};

struct DeviceEntry {
    AudioDeviceRecord record;
    std::shared_ptr<PcmRingBuffer> ring;
    double synthPhase = 0.0;
};

class AudioEngineWin32 {
public:
    explicit AudioEngineWin32(bool dryRun) : dryRun_(dryRun) {
        refreshDevices();
    }

    ~AudioEngineWin32() {
        stopMixer();
        streams_.clear();
        appStreams_.clear();
    }

    void refreshDevices() {
        std::vector<AudioDeviceRecord> discovered =
            dryRun_ ? makeSimulatedDevices() : enumerateWasapiDevices();
        if (discovered.empty() && !dryRun_) {
            discovered = makeSimulatedDevices();
        }
        if (!dryRun_) {
            auto apps = enumerateAppAudioSessions();
            discovered.insert(discovered.end(), apps.begin(), apps.end());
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
            return "OK PONG backend=win32-wasapi";
        }
        if (cmd == kCmdQuit) {
            shouldQuit = true;
            stopMixer();
            streams_.clear();
            appStreams_.clear();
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
                apps = enumerateAppAudioSessions();
                mergeDiscoveredDevices(apps);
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
            rec.osEnv = "windows";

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
            std::string provenance;
            double synthPhase = 0.0;
            {
                std::lock_guard<std::mutex> lock(devicesMutex_);
                auto it = devices_.find(id);
                if (it == devices_.end()) {
                    return "ERR unknown_device";
                }
                ring = it->second.ring;
                backend = it->second.record.backend;
                provenance = it->second.record.provenance;
                synthPhase = it->second.synthPhase;
            }
            if (frames == 0) {
                return std::string(kReplyOkPrefix);
            }
            const size_t totalSamples = static_cast<size_t>(frames) * static_cast<size_t>(channels);
            std::vector<int16_t> pcm(totalSamples, 0);

            const bool isAppLoopback = !dryRun_ && provenance == "measured" &&
                                       id.rfind("wasapi:app:", 0) == 0;
            const bool isRealWasapi = !dryRun_ && provenance == "measured" &&
                                      (id.rfind("wasapi:capture:", 0) == 0 || id.rfind("wasapi:loopback:", 0) == 0);
            if (isAppLoopback) {
                uint32_t pid = 0;
                if (!parseProcessId(id.substr(11), pid)) {
                    return "ERR invalid_app_pid";
                }
                WasapiProcessLoopbackStream* stream = getOrOpenAppStream(id, pid);
                if (!stream || !stream->readFramesNonBlocking(
                                   pcm.data(), static_cast<size_t>(frames), static_cast<size_t>(channels))) {
                    return "ERR wasapi_app_read_failed";
                }
                ring->setMeter(measureS16(pcm.data(), pcm.size()));
            } else if (isRealWasapi) {
                const bool isLoopback = (id.rfind("wasapi:loopback:", 0) == 0);
                const std::string endpointId = id.substr(isLoopback ? 16 : 15);
                WasapiStream* stream = getOrOpenStream(id, endpointId, false, isLoopback);
                if (!stream || !stream->readFrames(pcm.data(), static_cast<size_t>(frames), static_cast<size_t>(channels))) {
                    return "ERR wasapi_read_failed";
                }
                ring->setMeter(measureS16(pcm.data(), pcm.size()));
            } else if (backend == "virtual") {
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
            std::string provenance;
            {
                std::lock_guard<std::mutex> lock(devicesMutex_);
                auto it = devices_.find(id);
                if (it == devices_.end()) {
                    return "ERR unknown_device";
                }
                ring = it->second.ring;
                provenance = it->second.record.provenance;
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
            const size_t frames = pcm.size() / static_cast<size_t>(channels);

            const bool isRealWasapi = !dryRun_ && provenance == "measured" &&
                                      id.rfind("wasapi:render:", 0) == 0;
            if (isRealWasapi) {
                const std::string endpointId = id.substr(14);
                WasapiStream* stream = getOrOpenStream(id, endpointId, true, false);
                if (!stream || !stream->writeFrames(pcm.data(), frames, static_cast<size_t>(channels))) {
                    return "ERR wasapi_write_failed";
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
            rec.osEnv = "windows";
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

    void mixerLoop() {
        std::unique_ptr<CoInitGuard> coInit;
        std::unique_ptr<MmcssGuard> mmcss;
        if (!dryRun_) {
            coInit = std::make_unique<CoInitGuard>();
            mmcss = std::make_unique<MmcssGuard>(L"Pro Audio");
        }
        MmdevapiLoader mmdevapi;
        std::map<std::string, std::unique_ptr<WasapiStream>> localStreams;
        std::map<std::string, std::unique_ptr<WasapiProcessLoopbackStream>> localAppStreams;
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
            std::set<std::string> activeAppKeys;
            for (const auto& [_, devId] : stripBindings) {
                if (devId.rfind("wasapi:app:", 0) == 0) {
                    activeAppKeys.insert(devId);
                } else if (devId.rfind("wasapi:capture:", 0) == 0 ||
                           devId.rfind("wasapi:loopback:", 0) == 0) {
                    activeStreamKeys.insert(devId);
                }
            }
            for (const auto& [_, devId] : busBindings) {
                if (devId.rfind("wasapi:render:", 0) == 0) {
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
            for (auto it = localAppStreams.begin(); it != localAppStreams.end();) {
                if (activeAppKeys.count(it->first) == 0) {
                    it = localAppStreams.erase(it);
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

                if (!dryRun_ && srcDevId.rfind("wasapi:app:", 0) == 0) {
                    uint32_t pid = 0;
                    if (parseProcessId(srcDevId.substr(11), pid)) {
                        auto it = localAppStreams.find(srcDevId);
                        if (it == localAppStreams.end()) {
                            auto rIt = retryAfter.find(srcDevId);
                            if (rIt == retryAfter.end() || nowStart >= rIt->second) {
                                auto s = std::make_unique<WasapiProcessLoopbackStream>();
                                if (s->open(mmdevapi, pid)) {
                                    it = localAppStreams.emplace(srcDevId, std::move(s)).first;
                                    retryAfter.erase(srcDevId);
                                } else {
                                    retryAfter[srcDevId] = nowStart + std::chrono::seconds(2);
                                }
                            }
                        }
                        if (it != localAppStreams.end()) {
                            filled = it->second->readFramesNonBlocking(
                                s16Buf.data(), blockFrames, kAudioChannels);
                            if (!filled) {
                                localAppStreams.erase(it);
                                retryAfter[srcDevId] = nowStart + std::chrono::seconds(2);
                            }
                        }
                    }
                } else if (!dryRun_ &&
                           (srcDevId.rfind("wasapi:capture:", 0) == 0 ||
                            srcDevId.rfind("wasapi:loopback:", 0) == 0)) {
                    const bool isLoopback = (srcDevId.rfind("wasapi:loopback:", 0) == 0);
                    const std::string endpointId = srcDevId.substr(isLoopback ? 16 : 15);
                    auto it = localStreams.find(srcDevId);
                    if (it == localStreams.end()) {
                        auto rIt = retryAfter.find(srcDevId);
                        if (rIt == retryAfter.end() || nowStart >= rIt->second) {
                            auto s = std::make_unique<WasapiStream>();
                            if (s->open(endpointId, false, isLoopback)) {
                                it = localStreams.emplace(srcDevId, std::move(s)).first;
                                retryAfter.erase(srcDevId);
                            } else {
                                retryAfter[srcDevId] = nowStart + std::chrono::seconds(2);
                            }
                        }
                    }
                    if (it != localStreams.end()) {
                        filled = it->second->readFramesNonBlocking(
                            s16Buf.data(), blockFrames, kAudioChannels);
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
                if (!dryRun_ && dstDevId.rfind("wasapi:render:", 0) == 0) {
                    const std::string endpointId = dstDevId.substr(14);
                    auto it = localStreams.find(dstDevId);
                    if (it == localStreams.end()) {
                        auto rIt = retryAfter.find(dstDevId);
                        if (rIt == retryAfter.end() || nowStart >= rIt->second) {
                            auto s = std::make_unique<WasapiStream>();
                            if (s->open(endpointId, true, false)) {
                                it = localStreams.emplace(dstDevId, std::move(s)).first;
                                retryAfter.erase(dstDevId);
                            } else {
                                retryAfter[dstDevId] = nowStart + std::chrono::seconds(2);
                            }
                        }
                    }
                    if (it != localStreams.end()) {
                        if (!it->second->writeFramesNonBlocking(s16Buf.data(), blockFrames, kAudioChannels)) {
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
        localAppStreams.clear();
    }

    WasapiStream* getOrOpenStream(const std::string& key, const std::string& endpointId, bool isRender, bool isLoopback) {
        auto it = streams_.find(key);
        if (it != streams_.end()) {
            return it->second.get();
        }
        auto s = std::make_unique<WasapiStream>();
        if (!s->open(endpointId, isRender, isLoopback)) {
            return nullptr;
        }
        WasapiStream* raw = s.get();
        streams_.emplace(key, std::move(s));
        return raw;
    }

    WasapiProcessLoopbackStream* getOrOpenAppStream(const std::string& key, uint32_t pid) {
        auto it = appStreams_.find(key);
        if (it != appStreams_.end()) {
            return it->second.get();
        }
        auto s = std::make_unique<WasapiProcessLoopbackStream>();
        if (!s->open(mainMmdevapi_, pid)) {
            return nullptr;
        }
        WasapiProcessLoopbackStream* raw = s.get();
        appStreams_.emplace(key, std::move(s));
        return raw;
    }

    bool dryRun_ = false;
    uint64_t virtualSeq_ = 0;
    MmdevapiLoader mainMmdevapi_;

    mutable std::mutex devicesMutex_;
    std::map<std::string, DeviceEntry> devices_;

    std::map<std::string, std::unique_ptr<WasapiStream>> streams_;
    std::map<std::string, std::unique_ptr<WasapiProcessLoopbackStream>> appStreams_;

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
        return rigmesh::audio_engine::runCommonSelfTest("win32-wasapi-dry-run") ? 0 : 1;
    }

    CoInitGuard coInit;
    if (!dryRun && !coInit.ok()) {
        std::cerr << "COM initialization failed; falling back to dry-run mode." << std::endl;
        dryRun = true;
    }

    AudioEngineWin32 engine(dryRun);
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
