# Virtual Audio Drivers & Routing Model

Rigmesh Audio separates internal mixer buses from OS-visible sound devices. This guide explains what appears in Windows Sound Settings and Linux PipeWire/PulseAudio, how app audio is captured without kernel drivers, and how to expose mixed buses to OBS, Discord, or other apps.

## Bus & Strip Roles

| Channel | Role | OS Sound Settings Visibility | Typical Binding |
| --- | --- | --- | --- |
| `IN1..IN3` | Hardware capture strips | Existing OS recording devices | Physical microphone, headset mic, line-in |
| `VIRT1..VIRT4` | Virtual / app capture strips | Per-app loopback (no extra endpoint created) or virtual input | `wasapi:app:<pid>` on Windows 11, virtual inputs/loopbacks |
| `A1..A3` | Physical monitor / output buses | **Never** listed as new Windows playback devices | Existing headphones, speakers, secondary audio interface |
| `B1..B3` | Virtual / broadcast / mix-minus / recording buses | Only visible to other apps if bound to a virtual cable/sink | Internal ring buffers (`bus:B1..B3`), or VB-Cable / PipeWire null sink |
| `N1` | Mesh network bus | Internal (`bus:N1`) | Rigmesh encrypted LAN/WAN audio peers |

## Why `A1` / `A2` Never Appear in Windows Sound Settings

`A1`, `A2`, and `A3` are **hardware output buses** inside the Rigmesh mixer—the same model used by **RØDE Unify** and **VoiceMeeter Banana**:

- They mix strips (`IN*`, `VIRT*`, `NET*`, `SFX1`) in software and write the resulting PCM stream to **existing** physical endpoints (for example, your USB headset or desktop speakers).
- Creating fake Windows playback devices for `A1`/`A2` would require installing a kernel audio driver and would duplicate devices you already have in Windows Sound Settings.
- `autoBindHardwareDefaults()` skips virtual render cables when selecting `A1..A3` so physical monitoring always prefers real hardware outputs, and never overwrites an existing valid user binding.

## Windows 11 Native Per-App WASAPI Loopback (`wasapi:app:<pid>`)

Rigmesh captures individual Windows applications using Windows 11's native Process Loopback API (`AUDIOCLIENT_PROCESS_LOOPBACK_PARAMS` with `PROCESS_LOOPBACK_MODE_INCLUDE_TARGET_PROCESS_TREE`), exposed as `wasapi:app:<pid>` with `kind = "app_loopback"`:

- **Zero driver install:** Works out of the box on Windows 10 2004+ / Windows 11 (21H2+ for process loopback).
- **Secure Boot & anti-cheat safe:** Uses only documented user-mode WASAPI APIs—no unsigned kernel drivers, no test-signing mode, and no DLL injection into games.
- **Auto-binding:** Discovered `app_loopback` and `virtual_input` devices are auto-bound sequentially to unset `VIRT1..VIRT4` strips.

> **Provenance note:** On Linux CI or virtual-driver runs, Windows WASAPI app loopback is `untested`; real hardware capture validation requires a Windows desktop session and should be labeled `measured`.

## Exposing `B1` / `B2` to OBS or Discord on Windows (Optional VB-Cable)

Because `B1..B3` mix internally to `bus:B1..B3` ring buffers (`audio_read` with `device_id: "bus:B1"`), external Windows apps that only accept a standard Microphone device need a virtual cable:

1. Install a **WHQL-signed** virtual audio cable such as **VB-Cable** (or VB-Cable A+B).
2. Restart or refresh device discovery in Rigmesh Audio.
3. Virtual render cables reported with `metadata.is_virtual === true` and `direction` in `render`/`output` are auto-bound sequentially to unset `B1..B3` buses (while `A1..A3` keep using physical outputs).
4. Select the paired **CABLE Output** recording device as your Microphone in Discord, OBS, or browser apps:
   - `B1` typically carries the stream/broadcast mix.
   - `B2` defaults to **Mix-Minus** excluding `VIRT3` (chat/Discord) so callers do not hear themselves echo back.
   - `B3` carries the recording mix.

If no virtual cable is installed, `B1..B3` remain unbound (`null`) and continue mixing internally so `bus:B1..B3` reads and `WavRecorder` still work without error.

## Linux PipeWire / PulseAudio Native Virtual Sinks

On Linux hosts running PipeWire (with PulseAudio compatibility) or PulseAudio, the native audio engine can create virtual sinks directly in user space via `CREATE_VIRTUAL` (`pactl load-module module-null-sink`) without kernel modules:

- Created null sinks expose both a playback sink and a `.monitor` capture source that OBS, Discord, or Rigmesh strips/buses can select immediately.
- Virtual sinks are tagged so hardware auto-binding routes them to `B1..B3` rather than physical speaker buses `A1..A3`.
- When running inside WSL2 without a real audio server or with the in-memory `VirtualAudioDriver`, results must be labeled `wsl2` / `simulated`, never native Linux hardware `measured`.

## Future Roadmap: WDK SYSVAD WHQL-Signed Virtual Driver

Long term, a first-party Windows virtual audio driver built on the **Windows Driver Kit (WDK) SYSVAD** sample architecture can expose native Rigmesh virtual endpoints (`B1..B3`, optional `VIRT1..VIRT4`) without third-party cables:

- **Status:** `untested` / planned roadmap item (not shipped in this repository).
- **Signing requirement:** Production Windows installations with Secure Boot and kernel-mode anti-cheat require EV code signing and **Microsoft WHQL attestation signing** through the Windows Hardware Dev Center.
- **Until then:** Use native Windows 11 per-app WASAPI loopback (`wasapi:app:<pid>`) for capture, internal `bus:B1..B3` ring buffers for Rigmesh clients/recording, and optional WHQL-signed VB-Cable when another Windows app needs a Microphone input.
