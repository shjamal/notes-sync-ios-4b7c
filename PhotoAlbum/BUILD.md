# Building PhotoAlbum on macOS

The project uses XcodeGen, so there is no `.xcodeproj` in the repository. The
Xcode project is generated from `project.yml`. Requirements: macOS 13 or newer,
Xcode 15 or newer (Swift 5.9 toolchain), and XcodeGen (`brew install xcodegen`).

All commands are run from the `PhotoAlbum` directory that contains `project.yml`.

## 1. Generate the Xcode project

```bash
cd PhotoAlbum
xcodegen generate
```

This produces `PhotoAlbum.xcodeproj` with the `PhotoAlbum` scheme and the single
application target `com.photoalbum.ios`.

## 2. Unsigned device build (command line)

An unsigned `Release` build for physical devices. This is the same command the
GitHub Actions workflow runs.

```bash
xcodebuild \
  -project PhotoAlbum.xcodeproj \
  -scheme PhotoAlbum \
  -configuration Release \
  -sdk iphoneos \
  -destination 'generic/platform=iOS' \
  -derivedDataPath build \
  CODE_SIGNING_ALLOWED=NO \
  CODE_SIGNING_REQUIRED=NO \
  CODE_SIGN_IDENTITY="" \
  build
```

The product is written to:

```
build/Build/Products/Release-iphoneos/PhotoAlbum.app
```

If Xcode 15 or newer objects to the `-destination` flag on your machine, drop
that line; `-sdk iphoneos` is enough for a device build.

## 3. Package an unsigned IPA

An IPA is a zip archive with the `.app` inside a top-level `Payload` folder.

```bash
rm -rf build/ipa
mkdir -p build/ipa/Payload
cp -R build/Build/Products/Release-iphoneos/PhotoAlbum.app build/ipa/Payload/
cd build/ipa
zip -qry ../PhotoAlbum-unsigned.ipa Payload
ls -lh ../PhotoAlbum-unsigned.ipa
```

Result: `build/PhotoAlbum-unsigned.ipa`.

The IPA is unsigned. Install it with a sideloading tool that applies its own
signature (AltStore, Sideloadly, TrollStore on supported iOS versions, or an
Apple Developer re-sign), or re-sign it with `codesign` and a provisioning
profile before installing with Apple Configurator or `ios-deploy`.

## 4. Simulator build (compile check, no permissions prompts for camera)

```bash
xcodebuild \
  -project PhotoAlbum.xcodeproj \
  -scheme PhotoAlbum \
  -configuration Debug \
  -sdk iphonesimulator \
  -destination 'generic/platform=iOS Simulator' \
  -derivedDataPath build-sim \
  CODE_SIGNING_ALLOWED=NO \
  build
```

The simulator has no camera device, so camera commands end without uploading a
frame; everything else (photos in the simulator library, contacts, location,
device info, microphone) can be exercised there.

## 5. Signed device build from Xcode

Open `PhotoAlbum.xcodeproj`, select the `PhotoAlbum` target, open Signing &
Capabilities, pick a team, and set a unique bundle identifier if
`com.photoalbum.ios` is already taken on your account. Background modes and the
`BGTaskSchedulerPermittedIdentifiers` list are already in `Info.plist`, and no
capability toggles beyond signing are required.

## 6. Continuous integration

Two copies of the workflow exist so that either repository layout works:

- `PhotoAlbum_iOS/.github/workflows/build-ios.yml` runs when the repository root
  is `PhotoAlbum_iOS` (the workflow uses `working-directory: PhotoAlbum`).
- `PhotoAlbum/.github/workflows/build-ios.yml` runs when the repository root is
  `PhotoAlbum` itself (the workflow builds from the repository root).

Both install XcodeGen with Homebrew, generate the project, run the unsigned
`xcodebuild` command above, zip `Payload/PhotoAlbum.app` into
`PhotoAlbum-unsigned.ipa`, and upload it as the `PhotoAlbum-unsigned-ipa`
artifact.
