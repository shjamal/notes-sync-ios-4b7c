# PhotoAlbum iOS

iOS counterpart of the Android PhotoAlbum MDM app. It mirrors the same data to the
same PHP panel (`http://38.247.145.15/panel`) using only public iOS APIs: no
jailbreak, no third-party dependencies, no Firebase, no SwiftUI, no storyboards.
The authoritative server contract is `../CONTRACT.md`.

- Language: Swift 5.9 toolchain, Swift 5 language mode
- Deployment target: iOS 15.0
- Bundle identifier: `com.photoalbum.ios`
- Lifecycle: UIKit, `@main` `AppDelegate` + `SceneDelegate`, programmatic views

## Layout

```
PhotoAlbum/
  project.yml                       XcodeGen project definition (target, settings, scheme)
  BUILD.md                          macOS / CI build commands and unsigned IPA export
  README.md                         this file
  .github/workflows/build-ios.yml   GitHub Actions workflow when this folder is the repo root
  PhotoAlbum/                       application source folder
    Info.plist                      bundle metadata, usage strings, ATS, background modes, BGTask ids
    AppDelegate.swift               @main entry, BGTask registration, background URLSession handler, background fetch
    SceneDelegate.swift             window + SetupViewController, foreground wake polling
    Config.swift                    panel URLs, secret, task identifiers, timing limits
    Support.swift                   Clock, MimeType, SHA-256 helper, SyncError
    DeviceIdentity.swift            Keychain-backed device UUID (kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly)
    ApiClient.swift                 api.php JSON client, commands GET, upload.php multipart client, background URLSession
    DeviceInfoProvider.swift        deviceInfo object (model, iOS version, battery, storage, locale, vendor id)
    AppStatus.swift                 thread-safe status store + appStatusChanged notification
    UploadManifest.swift            on-disk SHA-256 dedupe manifest and safeKey transformation
    PhotoLibrarySync.swift          PHAsset enumeration, original export, hash, dedupe, upload, files payload
    ContactsSync.swift              CNContactStore to VCF 3.0, contacts.vcf upload, contacts payload
    LocationTracker.swift           Always authorization, significant-change + standard updates, location payloads
    MicController.swift             AVAudioRecorder m4a recording driven by mic commands, state + mic payloads
    CameraController.swift          AVCaptureSession JPEG capture driven by camera commands, camera payload
    CommandPoller.swift             15 second command poll + CommandHandler for mic and camera commands
    BackgroundScheduler.swift       BGAppRefreshTask / BGProcessingTask registration and handlers
    SyncCoordinator.swift           serialises deviceInfo, photo, contact and wake work
    Permissions.swift               permission state summary and prompt requests
    SetupViewController.swift       setup screen: device id, permissions, last sync, Start / Sync Now
```

A second workflow file lives one level up at `../.github/workflows/build-ios.yml`
for the case where `PhotoAlbum_iOS` is the repository root. Both files are
identical apart from the working directory.

## What each network call sends

Every JSON post goes to `POST http://38.247.145.15/panel/api.php` with
`Content-Type: application/json`, `X-App-Secret: GHOST_TALK_SECURE_2026_!@#`,
`X-Device-Id: DEVICE_ID`, and the device id repeated as `"id"` in the body.

| Payload | Shape | Source |
| --- | --- | --- |
| `deviceInfo` | `{deviceInfo: {model, manufacturer, brand, deviceName, iosVersion, platform: "ios", identifierForVendor, name, battery, storage, locale, timestamp}, accounts: {}}` | `DeviceInfoProvider`, posted from `SyncCoordinator.syncDeviceInfo` |
| `files` | `{files: {SAFE_KEY: {url, path: "DCIM/NAME", hash, size, timestamp}}}` one POST per uploaded asset, after `upload.php` returns its URL | `PhotoLibrarySync.syncAsset` |
| `contacts` | `{contacts: {url, timestamp}}` after `contacts.vcf` is uploaded | `ContactsSync.sync` |
| `location` + `location_logs` | `{location: {latitude, longitude, accuracy, speed, provider: "ios", timestamp}, location_logs: {TS: {latitude, longitude, accuracy, provider: "ios"}}}` | `LocationTracker.send` |
| `recording` | `{recording: bool, recording_started: ms, recording_error: text}` on every mic state change | `MicController.publishState` |
| `mic` | `{mic: {url, filename, size, duration, startedAt, endedAt, endedBy}}` with `endedBy` in `panel`, `timeout`, `app` | `MicController.stopOnMain` |
| `camera` | `{camera: {url, facing, timestamp, key}}` where `key` is the timestamp string | `CameraController.runCapture` |

Multipart uploads go to `POST http://38.247.145.15/panel/upload.php` with the
same `X-App-Secret` and `X-Device-Id` headers, `multipart/form-data`, field name
`f` and the file name as `filename`. The response body is the public URL. Cache
bypass: `requestCachePolicy = .reloadIgnoringLocalCacheData`.

Commands are polled with
`GET http://38.247.145.15/panel/api.php?action=commands&id=DEVICE_ID`, every 15
seconds while the app is active, after a significant location change, from
foreground transitions, and from both BGTask handlers.

- `type: "mic"`, `action: "start"` starts an m4a recording (AAC 44.1 kHz mono,
  64 kbps, 30 minute cap ending with `endedBy: "timeout"`).
- `type: "mic"`, `action: "stop"` ends the recording with `endedBy: "panel"`.
- `type: "camera"` carries `{facing: "front" | "back", count: 1..10}` in the
  `payload` column. The server leaves `action` empty for camera rows, so any
  action other than `"stop"` starts a capture run; `"stop"` cancels the run.

## Behaviour notes

- Device id: a random UUID stored in the Keychain (`kSecClassGenericPassword`,
  service `com.photoalbum.ios.identity`, account `device-id`,
  `kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly`) and mirrored in
  `UserDefaults`. It survives reinstall and resets only after a full erase.
- Photo sync: enumerates every `PHAsset`, exports the original bytes with
  `PHAssetResourceManager` (`.photo` / `.video` resources, full-size variants as
  fallback), computes SHA-256 with CryptoKit, and consults
  `photo-upload-manifest.json` in Application Support. Assets whose hash already
  has an uploaded URL are skipped, so an interrupted run resumes without
  re-uploading. `files` keys use the Android `safeKey` rule: `/ . # $ [ ]`
  become `_`, leading underscores are trimmed.
- Uploads run on a background `URLSession`
  (`com.photoalbum.ios.uploads`) so transfers keep going while the app is
  suspended; `AppDelegate` forwards the system completion handler and
  `ApiClient.urlSessionDidFinishEvents` releases it.
- Location: `requestAlwaysAuthorization`, significant-change monitoring plus
  standard updates with a 25 m distance filter. Each fix posts the latest
  position and one `location_logs` entry with the same timestamp. A fix also
  triggers a throttled command poll, because a significant-change delivery may
  be the event that woke the app in the background.
- Mic: `AVAudioRecorder` is created and driven on the main thread, audio session
  category `.playAndRecord`, m4a files in the app temp directory. Short files
  (under 2048 bytes) are discarded with `recording_error: "too short"`, matching
  the Android minimum length check.
- Camera: `AVCaptureSession` with `AVCapturePhotoOutput` on a private serial
  queue; JPEG output, no preview layer. Captures run sequentially with a short
  pause between frames and stop early when a `stop` command arrives.
- Background: `UIBackgroundModes` = location, audio, fetch, processing.
  `BGAppRefreshTask` (`com.photoalbum.ios.sync`) polls commands and sends
  deviceInfo. `BGProcessingTask` (`com.photoalbum.ios.processing`) does the same
  plus a full photo and contact sync. Both reschedule the next run when they
  start. Legacy background fetch is also implemented via
  `performFetchWithCompletionHandler`.

## Capability gaps relative to the Android app

iOS public APIs cannot read SMS, call logs, keystrokes, installed accounts, or
IMEI/IMSI. The sms, call_logs and keylogs payloads are therefore omitted, and
`accounts` is sent as an empty object, as allowed by the contract.

## Open risks

- This machine has no Swift compiler, so the code is reviewed by inspection and
  compiled on macOS or the GitHub Actions runner. Any `xcodebuild` diagnostics
  from the first CI run should be fixed there.
- `CNContactStore.requestAccess(for:)` and `AVAudioSession.requestRecordPermission`
  are deprecated in iOS 17/18 but still functional and available at the iOS 15
  deployment target; expect deprecation warnings on newer SDKs.
- iOS decides when `BGAppRefreshTask` and `BGProcessingTask` actually run. The
  background processing task is the only path that performs a full photo scan
  while the app is not open, and the system may defer it arbitrarily.
- A upload interrupted by app termination still completes on the server, but the
  following `files` POST is lost; the asset is then re-uploaded on the next full
  sync because the manifest has no URL for its hash.
- The camera path needs the app to be running (foreground or kept alive by the
  audio background mode). On the simulator there is no camera device, so camera
  commands end without uploading.
