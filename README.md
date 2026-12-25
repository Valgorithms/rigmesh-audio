# rigmesh-audio

Cross-OS virtual audio routing, multi-bus software mixer, per-channel DSP chain, binary `RMAD` v1 packet transport, multi-track WAV recording, scene presets, and policy-guarded LAN/WAN audio sharing for `rigmesh`.

## Feature Comparison

| Capability | VoiceMeeter Banana | RODE Unify | `rigmesh-audio` |
| --- | --- | --- | --- |
| Physical / virtual input strips | 3 HW + 2 Virtual | 4 Virtual + HW | Dynamic (default studio: `IN1..3`, `VIRT1..4`, `NET1..2`, `SFX1`) |
| Output buses & mix-minus | `A1..A3`, `B1..B2` | Stream / Chat / Monitor / Recording | `A1..A3`, `B1..B3`, `N1` with explicit mix-minus (e.g. `B2` excludes `VIRT3`) |
| Per-channel DSP chain | EQ / Gate / Comp (basic) | APHEX-style processing | HPF (RBJ), Noise Gate, 3-band EQ (Low Shelf, Peak, High Shelf), Compressor, Brickwall Limiter |
| Multi-track / bus recording | Integrated tape deck | Local multitrack | `WavRecorder` (16-bit PCM & 32-bit float RIFF/WAVE, jailed root, symlink refusal) |
| Encrypted LAN/WAN peer routing | VBAN (unencrypted UDP) | Local only | Encrypted TCP LAN, UDP direct (`RMAD` v1), and blind relay via `rigmesh-transport` |
| Owner-controlled security policy | None | None | Default-closed `SharePolicy`, `TrustStore`, split `audio_*` scopes, remote mic capture off by default |
| Scene presets & automation | Manual XML save | Show profiles | Atomic JSON scenes (`streaming`, `gaming`, `podcast`, `discord-call`, `privacy-mute`) |
| Cross-OS native audio engine | Windows only | Windows / macOS | Native C++17 `rigmesh_audio_engine` bridge + offline `VirtualAudioDriver` |

## `RMAD` v1 Wire Format (32-Byte Header)

Big-endian fixed 32-byte header followed by codec payload:

| Offset | Size | Type | Field | Notes |
| --- | --- | --- | --- | --- |
| 0 | 4 | ASCII | `magic` | `'RMAD'` |
| 4 | 1 | `uint8` | `version` | `1` |
| 5 | 1 | `uint8` | `codec` | `0=s16le`, `1=f32le`, `2=ima_adpcm`, `3=opus` |
| 6 | 1 | `uint8` | `channels` | `1..16` |
| 7 | 1 | `uint8` | `flags` | `0x01=SILENCE`, `0x02=DISCONTINUITY`, `0x04=AEAD_AUTH` |
| 8 | 4 | `uint32 BE` | `stream_id` | Stream identifier |
| 12 | 4 | `uint32 BE` | `seq` | Sequence number for jitter buffering |
| 16 | 4 | `uint32 BE` | `sample_rate` | Sample rate in Hz (e.g. `48000`) |
| 20 | 2 | `uint16 BE` | `frame_count` | Frames per channel in payload |
| 22 | 8 | `uint64 BE` | `pts_us` | Presentation timestamp in microseconds |
| 30 | 2 | `uint16 BE` | `payload_len` | Byte length of following payload |

`ImaAdpcmCodec` is bit-exact compatible with `ImaAdpcmStereoEncoder` and `ImaAdpcmStereoDecoder` from `rigmesh-stream`'s `stream_host_protocol.h` (8-byte stereo block header + 1 byte per stereo sample frame).

## CLI Usage

```bash
php bin/rigmesh-audio devices
php bin/rigmesh-audio state
php bin/rigmesh-audio selftest
php bin/rigmesh-audio mix-demo
```

## Security Defaults

- **Default-closed:** `SharePolicy::localOnly()` disables all network and WAN audio sharing until explicitly enabled.
- **Split capability scopes:** `audio_observe` (list devices, read mixer state/meters), `audio_read` (capture/read audio), `audio_write` (inject/write audio), and `audio_control` (strip/bus/route/mix-minus/scene/recording/panic control).
- **Remote mic capture denied by default:** `SharePolicy::$allowRemoteMicCapture` defaults to `false`; reading a `microphone` device requires explicit opt-in.
- **Device allowlisting & bitrate caps:** Enforces `SharePolicy::$allowedAudioDevices` and `SharePolicy::$maxAudioStreamBitrateKbps`.
- **Guest protection:** `CapabilityScope::AudioControl` is blocked for time-boxed guest sessions via `GuestSessionManager::FORBIDDEN_GUEST_SCOPES`.
- **Panic mute & revocation:** `audio_panic_mute` triggers instant master mute and emergency stop; untrusted/expired/revoked peers are rejected immediately.
- **Filesystem safety:** `WavRecorder` and `AudioSceneManager` refuse symlinks (`is_link`) and validate canonical paths (`realpath`) inside a jailed root directory.

## Honest Provenance

- **Offline PHPUnit tests, DSP math, `ImaAdpcmCodec` bit-exact parity, `RMAD` codec, jitter buffer, `WavRecorder`, `AudioSceneManager`, `VirtualAudioDriver`, and loopback TCP/UDP/relay tests:** `measured` (software simulation / loopback on local host).
- **Native hardware audio I/O (WASAPI, PipeWire/PulseAudio/ALSA, virtual loopback cables, real headsets/microphones) and real public-Internet WAN traversal:** `untested` until run on physical hardware with live audio drivers.
- **WSL2 runs:** always labeled `wsl2`, never native Linux.
