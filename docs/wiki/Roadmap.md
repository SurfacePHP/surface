# Roadmap

## Release scope through 1.0

Freeze the Surface Go catalog at **33 packages**: 23 native plugins and 10 NSH
feature packages. Finish existing APIs, platform implementations, packaging,
documentation and tests before adding more plugins. Additional packages are
post-1.0 work. Development builds and published artifacts have different coverage.

## Development branch

The SDK already includes Native Mode, Web Mode, Surface Go and the official plugin ecosystem. These are the foundation for subsequent releases.

| Area | Current status |
| --- | --- |
| Runtime | Embedded Zend Engine, NSH native renderer, reactive PHP UI, signals and native callbacks |
| Native API | NSH 0.12.0: 123 components, 256 native services and 51 native classes exposed; functional coverage is incomplete |
| CLI | Native/Web project scaffolding, build, check, live reload, state restoration and versioned update/rollback |
| Desktop | Linux verified; Windows x64 and macOS ARM64 native smoke tests passed |
| Mobile | Android ARM64 and x86_64 APKs built; emulator UI and lifecycle tested; iOS ARM64 simulator smoke passed |
| Web Mode | System WebView and embedded PHP backend; initial PHP, Laravel and Symfony compatibility |
| Surface Go | Android QR pairing, manual connection, native preview, live reload, settings and built-in plugins |
| Plugins | [84 pinned plugins in RC.6](../plugins.md), 33 in Surface Go. AdMob and new native modules require a custom mobile build. See [platform support](../plugin-platforms.md). |
| Distribution | [Desktop SDK with Studio](https://github.com/SurfacePHP/surface/releases/latest) for Linux x64, Windows x64 and macOS ARM64 |
| Quality | PHPUnit, NSH headless mount checks and platform smoke tests |

The [SDK](https://github.com/SurfacePHP/surface), [Surface Go](https://github.com/SurfacePHP/go) and plugins are public and versioned independently.

## 0.1.1 — Initial installable preview

- [x] Publish private Linux SDK archive, installer manifest and release index.
- [x] Build private Linux, Windows and macOS SDK artifacts with installer manifests in GitHub Actions ([desktop CI](https://github.com/SurfacePHP/surface/actions/runs/48238711730), [Apple CI](https://github.com/SurfacePHP/surface/actions/runs/48234215737)).
- [x] Validate clean Linux installation and rollback against downloaded private 0.1.0 and 0.1.1 artifacts.
- [x] Publish [Surface Go development APK](https://github.com/SurfacePHP/go/releases/tag/v0.1.1).
- [ ] Tag compatible SDK, Go and plugin versions; document private Composer installation.
- [x] Automate desktop SDK artifact generation and checksum verification.

**Gate:** an invited developer can install the SDK, create an app and preview it on Android using published artifacts.

## 0.3.0 — Core, PHP, Web and Hybrid

### Platform verification

- [x] Run macOS and iOS CI, fix build failures and validate Apple native samples ([successful run](https://github.com/SurfacePHP/surface/actions/runs/48234215737)).
- [x] Build Android ARM64/x86_64 APK on GitHub Actions and verify emulator touch and background/resume behavior ([build](https://github.com/SurfacePHP/surface/actions/runs/48243081257), [successful emulator retry](https://github.com/SurfacePHP/surface/actions/runs/48256113778)).
- [ ] Validate native applications on physical iOS devices.
- [ ] Validate Windows installer, packaging, reload and updater on the actual target.
- [ ] Verify Android ARM64 hardware, including large-file streaming and plugin cancellation.
- [ ] Verify Apple plugin implementations and document remaining platform limitations.
- [ ] Verify Android and Windows GPU view rendering with a SurfacePHP pixel probe.

**Gate:** every advertised preview target has reproducible build and runtime evidence.

### Native SDK maturity

- [ ] Add functional regression coverage for the exposed NSH component, service, class and renderer APIs beyond dispatch coverage.
- [ ] Improve focus, keyboard navigation, accessibility and adaptive layouts.
- [ ] Add rendering and lifecycle regression coverage across supported platforms.
- [x] Expose snapshot, preview, plugin ABI and web transport versions; check the public PHP signature baseline in `composer check`.
- [ ] Add a third-party plugin template and end-to-end install/build test.
- [ ] Measure startup, memory and rendering performance across desktop and mobile targets.

**Gate:** documented native APIs have representative functional coverage and independent plugins can be built using the SDK contract.

### Advanced Web and hybrid applications

[Hybrid and server-side plugin guide](Hybrid.md)

- [ ] Extend existing Web Mode compatibility to packaged Blade/Livewire, Twig and JavaScript frontend projects across supported targets.
- [x] Exercise packaged PHP/JavaScript, Blade/Livewire and Twig in Linux WebKit, including POST and session state.
- [x] Verify allowlisted native plugin access from Linux Web Mode with Device.
- [x] Navigate between native screens and a local WebView inside one packaged Linux application.
- [ ] Improve local backend lifecycle, asset handling, navigation and development reload.
- [ ] Test offline packaged applications and document WebView-specific limitations.

**Gate:** existing PHP products can be packaged with native capabilities and hybrid navigation using documented APIs.

## 0.4.0 — Mobile developer experience

- [x] Verify Linux Web Mode session restoration, CSRF, Livewire and Symfony UX Live Components, multipart uploads and CSV/PDF downloads.
- [x] Exercise Laravel Livewire and Symfony UX in Android x86_64 WebView, including persistent login and CSV/PDF exports.
- [x] Verify plain PHP forms and session redirects in test hosts for Windows WebView2, macOS WKWebView and iOS Simulator WKWebView.
- [x] Verify native button labels, roles, bounds and navigation through the Android emulator accessibility tree.
- [x] Add opt-out safe areas, keyboard avoidance and reactive screen measurements.
- [x] Exercise rotation, keyboard visibility and immersive mode on the Android emulator.
- [ ] Verify the updated safe areas, status bar and idle timer on iOS.
- [x] Verify hinge and fold updates through Android 15 Window Extensions on the emulator.
- [x] Scale native content automatically with `autoScale: true`.
- [x] Add adaptive panes, accessibility roles, live regions and state.
- [x] Expose system window controls and Android predictive back progress.
- [ ] Verify iPad multitasking, home indicator requests, brightness and capture shielding.
- [ ] Exercise TalkBack, VoiceOver and predictive back gestures on hardware.
- [x] Pair Surface Go with the local PHP worker on iPhone and iPad simulators and restore Signal state on live reload.
- [x] Recover Surface Go after a temporary network interruption and restore the snapshot.
- [x] Verify Android Go recovery after PHP worker termination, including restored signals, plugin dispatch and new input.
- [x] Add SDK/client protocol negotiation and compatibility messages.
- [x] Expand preview diagnostics and plugin error feedback.
- [ ] Validate signed client distribution and preview sessions on physical devices.

**Gate:** developers can use the same PHP preview workflow on supported Android and iOS devices, without rebuilding the client for ordinary PHP edits.

## 0.5.0 — Published SDK

- [x] Ship desktop SDKs and the Android builder, with versioned updates and rollback.
- [x] Support Composer plugins with native dependencies and mobile preflight checks.

## 0.6.0 — Native API, performance and signed builds

- [x] Pin NSH 0.10.1 across runtime and backend.
- [ ] Compare the live catalog against upstream and test dispatch, events, slots and refs.
- [ ] Exercise signed APK and AAB builds with the new Android runtime.
- [ ] Verify Authenticode, Developer ID and device IPA builds on their target hosts.
- [ ] Measure startup memory, idle CPU and update latency on the same application.

## 0.8.0 — Private beta

[Local acceptance record and open checks for the 33 Surface Go plugins](../private-beta-audit.md)

- [ ] Verify clean projects and on-demand plugin downloads on Linux, Windows and macOS.
- [ ] Check each of the 84 plugins against its documented support matrix: real result, failure, cancellation where applicable, and absence from an unselected app.
- [ ] Invite developers to install versioned SDK, Go and plugin builds without a source checkout.
- [ ] Verify upgrade and rollback between two hosted versions on each supported desktop.
- [ ] Run native, Web Mode and plugin acceptance scenarios against the proposed support matrix, including physical phones.
- [ ] Record known limitations, triage beta feedback and assign release blockers.

**Gate:** invited developers can build, preview, package and update a sample app using the documented workflow.

## 0.9.0 — Public beta

- [ ] Publish repositories, documentation, SDK downloads and versioned Composer packages.
- [ ] Complete security review and cross-platform regression testing.
- [ ] Document supported platform capabilities and remaining experimental features.
- [ ] Freeze candidate public APIs and provide migration guidance for preview users.
- [ ] Publish release candidates (`1.0.0-rc.N`) after beta acceptance.

**Gate:** external developers can install and evaluate the beta through the normal distribution channels, with no unresolved release-blocking defects.

## 1.0.0 — Stable

- [ ] Finalize PHP API, CLI, native protocol and plugin compatibility guarantees.
- [ ] Validate signed production packaging and distribution on supported targets.
- [ ] Resolve release-candidate blockers and verify upgrade paths.
- [ ] Publish API reference, support matrix, release notes and maintenance policy.

**Gate:** all advertised stable features pass their acceptance checks.

## Versioning

The SDK, Surface Go and Composer plugins have independent versions. SDK milestones describe integration goals, not the first existence of those products. Planned versions are flexible and have no committed delivery dates. Compatible fixes can ship as patch releases; additional minor milestones can be introduced as needed. tvOS remains dependent on upstream runner availability.
