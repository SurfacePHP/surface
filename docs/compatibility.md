# SurfacePHP 1.0 compatibility

Version 1.0.0 uses the stable channel. A local `-rc.N` build remains a release candidate.
Read the kit's `versions.json` for the exact SDK, Studio, Go, Dev Client,
skeleton and plugin versions. Keep its archives and SHA-256 manifest together.

Builds from `ci/v1-integration` are disposable tests identified by commit
SHA. They keep the previous SDK and Studio version fields for compatibility
testing. Never distribute them or use them as an update source. The release
verifier requires the matching release branch and rejects integration runs.

## Version boundaries

- First-party components have independent versions. The SDK and its embedded
  runtime are built together. Ship a Studio build checked with that SDK.
  The SDK records Studio's version in `studio/component-version` and its
  source revision in `studio/studio-revision`. Older installers and updaters
  read `studio/studio-version` as the required SDK version. Kits without
  `component-version` used the same version for both components.
- Tags determine Composer versions for VCS packages. The local packager
  supplies the version in each artifact ZIP. Pin the selected packages
  and commit the application lock file. Rebuild against the selected SDK
  after changing native code. A package version alone does not identify
  an unpublished local build; retain the matching catalog digest.
- The supported PHP range starts at 8.4.1 within PHP 8. The tested endpoints
  are PHP 8.4.1 and the embedded PHP 8.5.12. Composer 2.11.3 is used for
  the local catalog. Check extensions separately for each Web app.
- Native plugin ABI **1** keeps the version, ID, call and free entry points.
  Desktop plugins can expose the optional `surface_plugin_shutdown(void)`
  hook for cleanup on the PHP dispatch thread. Existing plugins without it
  still load. A request handle belongs to one plugin and one running host.
  Collect each result once. A timeout or process exit invalidates pending work.
- Android plugins can release resources in `onHostDestroyed()`. Rebuild
  against the matching `SurfacePlugin` interface. Keep app version and
  application ID independent from SDK version. Go reserves Android build
  codes in order: beta 1–99, RC 101–199, final 200 per release. For example,
  `1.0.0-rc.1` uses 2000101, `1.0.0-rc.2` uses 2000102 and `1.0.0` uses 2000200.
- Preview protocol **1** supports manual and QR pairing. An incompatible
  protocol returns HTTP 426. `pollId` and `recoverPoll` are optional.
  Recovery requires support on both ends. The server retains pending
  startup calls for the same poll and worker for up to 30 seconds.
  A new edit or another client's request invalidates the saved reply.
  Recovery does not resend user actions.
  Surface Go has 23 native and 10 NSH packages. Build a separate client
  for AdMob or additional native capabilities. Preview runs PHP on the
  worker. Test device paths, services and storage again in standalone mode.
- NSH 0.12.0 is pinned to `7b4d3a743925613d6b709ed111032741c7f49383`.
  Rebuild the native runtime and Android Java sources together.
  Review the [0.12 changes](wiki/Native-API.md#moving-from-nsh-0111-to-0120)
  for input, scrolling and editor behavior. See the
  [native API migration notes](wiki/Native-API.md#moving-from-nsh-0101-to-0111)
  for file dialogs and the desktop navigation default.
  Check `surface --nsh-api` and `surface --nsh-components` against that
  revision when changing the bindings. The SDK version does not renumber NSH,
  provider SDKs, the native ABI or the preview protocol.

## Deployment and verification

| Target | Requirements and acceptance boundary |
| --- | --- |
| Linux x64 | Desktop session and compatible system libraries. The SDK ZIP needs `unzip`. Check a relocated standalone after stopping Studio. Package extraction does not test system installation or the Flatpak sandbox. |
| Android | API 33+ app target, SDK platform 36, build tools 36.0.0, JDK 17 or 21. Gradle 8.14.5 and a populated dependency cache for plugins with Maven dependencies. Test APKs include ARM64 and x86_64. An x86_64 emulator run gives no ARM64 runtime coverage. |
| Windows x64 | Windows and Microsoft Visual C++ x64 runtime. Validate native GUI, DPAPI and optional device services on Windows. Wine results cover compatibility only. |
| macOS | Xcode tools and a matching Apple SDK. Build and verify each architecture independently. Check the signed app on a Mac, including usage strings and the active AppKit window. |
| iOS | Xcode and an iOS 17+ simulator or authorized device. Use a signed development build on hardware for protected services. Simulator support depends on the feature. |

Linux prerelease package metadata uses `1.0.0~rc.1` on Debian/RPM and
`1.0.0rc1-1` on Arch for the first candidate. Both sort below their final
release. Use the original semantic version in the SDK and manifests.

## Change policy

Retain existing PHP parameter names, order, defaults and documented
result types when adding operations. Keep `false`, `null`, rejected
requests and unavailable hardware distinct as specified by each plugin.
Add a contract test for a new operation and an integration test for its
observable effect. A breaking API or wire change needs a version boundary,
an upgrade path and a migration test. Treat real service delivery, physical
hardware, system installation and production signing as separate checks.

See [migration](migration-1.0.md) for a disposable upgrade and rollback.
