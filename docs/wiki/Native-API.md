# Native API

## Mobile safe area

On iOS and Android, `App::run($root)` keeps native content inside the system
insets by default. Insets follow rotation and are added outside your layout's
own padding. Desktop layout is unchanged.

Use `App::run($root, safeArea: false)` for edge-to-edge content or if your
layout already handles the insets. This does not hide the system bars.

`App::run($root, avoidKeyboard: true)` reserves the larger of the bottom
inset and the on-screen keyboard height on mobile. It resizes the root;
use a scroll container for content that may no longer fit.

### Adaptive layouts (unreleased)

```php
use Surface\App;
use Surface\Text;

App::run(static function (): Text {
    $screen = App::screen();
    return new Text('layout', $screen?->breakpoint() ?? 'Starting');
}, avoidKeyboard: true, autoScale: true);
```

Reading `App::screen()` subscribes until the next `App::run()`. It returns
`null` before the first measurement. Changes dispatch a `Surface\Screen`
PSR-14 event and rebuild the root. See `examples/adaptive/app.php`.

- `width`, `height`, `safeArea`, `keyboardHeight` are logical points;
  `keyboardDuration` is milliseconds. `availableHeight(true)` accounts for
  the keyboard. `landscape()` compares window dimensions, not sensor rotation.
- `breakpoint()` uses available width: compact below 600, medium from 600,
  expanded from 840, large from 1200. `scaled(16)` scales a measurement
  against a 390-point design, clamped to 0.8–1.3×.
- `autoScale: true` applies that ratio once to the entire native content tree,
  including text, spacing and controls. It defaults to `false`. The layout
  viewport shrinks or grows inversely, so a full-width row still fits.
  Insets and keyboard avoidance remain in window points. Use plain dimensions
  instead of calling `scaled()` again. `uiScale` is the content multiplier,
  distinct from device pixel density (`scale`) and accessibility `fontScale`.
  For manual layouts divide window distances by `uiScale` after subtracting
  the relevant insets. OS-owned controls and separate windows are independent.
- `horizontalSizeClass`, `verticalSizeClass`, `scale`, `fontScale`, `dark`,
  `rtl`, `screenReader`, `reduceMotion` and `lifecycle` reflect NSH state.
  `reservedRegions` contains reported `division` or `occlusion` rectangles;
  an empty list does not establish whether the device folds.

### Foldable displays

On Android, `$screen->foldingFeatures` reports
`Surface\FoldingFeature` objects from the optional system Window Extensions
library. The list is empty when the provider is unavailable or no feature
intersects the current window. A posture change can trigger a new screen
event without a resize.

```php
$screen = App::screen();
foreach ($screen?->foldingFeatures ?? [] as $feature) {
    if ($feature->separating && $feature->vertical()) {
        $leftPane = max(0, $feature->x - $screen->safeArea['left']) / $screen->uiScale;
        $gap = $feature->width / $screen->uiScale;
    }
}
```

`type` is `fold` or `hinge`, `state` is `flat` or `halfOpened`. Coordinates
`x`, `y`, `width`, `height` are window points. A flat, continuous fold does
not split content. A hinge or half-open fold also appears in `reservedRegions`
as an `occlusion` (physical gap) or `division` (zero-thickness line).

Pass `Screen::presentation('light', orientations: ['portrait'])` as `attributes`
on `NavPage` or `Dialog` to set status bar and orientation preferences.
On `NavPage`, `'popOnBack' => false` lets a `backPress`
handler decide when to remove the page. `dismiss` reports a native pop.
`popOnSwipe` controls swipe navigation.

`Screen::dismissKeyboard()` and `Screen::announce($message)` queue native calls.
Primitives accept `accessible`, `accessibilityLabel`, `accessibilityHint` and
`accessibilityElementsHidden`. `Screen::keepAwake(bool)` targets Android and
iOS. `Screen::navigationBar(bool $visible)` and `Screen::immersive(bool $enabled)`
target Android only. Call these from event handlers, not on every render.
Pass `then: fn($value, ?string $error) => ...` to handle unsupported platforms.
Window commands run on the platform UI thread. A successful request does
not guarantee the OS will keep a bar hidden.

### Main window options (0.6.1)

A `window.json` beside `app.php` sets the desktop main window's options. It
takes the same object as the `attributes` of the `Window` component:

```json
{
  "title": "Notes",
  "titleBar": { "style": "hidden", "controls": "app" },
  "minSize": { "width": 400, "height": 560 }
}
```

The `title` overrides the title passed to `App::run()`. Leave it out to use
the PHP title. Set the initial width and height in `App::run()`; `minSize`
and `maxSize` constrain resizing.

With `"controls": "app"` the system draws no window buttons. Draw your own:
mark views with `windowControl` (`close`, `minimize` or `maximize`), and the
parts that move the window with `windowDrag`.

Desktop runs, packaged apps and `surface check` read this optional UTF-8
file before PHP starts. `getenv('SURFACE_WINDOW_ATTRIBUTES')` returns the
JSON without a leading BOM, or `false` if the file is absent. Unreadable
files, malformed JSON, unknown top-level attributes and invalid size limits
stop startup. `surface check` still prints the PHP snapshot.

### Adaptive panes and system windows

```php
use Surface\AdaptivePane;
use Surface\App;
use Surface\Text;

App::run(static fn() => AdaptivePane::layout(
    'mail', new Text('list', 'Inbox'), new Text('message', 'Message'),
    showDetail: false,
));
```

Use `AdaptivePane::layout()` at the safe-area root. A separating fold takes
priority: panes sit on opposite sides of the first usable hinge, with its
width or height reserved. At 600 available points and up, tablets and wide
windows show both panes. Narrow windows show one, selected by `showDetail`.
`App::screen()` reports `tablet`, `multiWindow` and `pictureInPicture`.
Android reports multi-window mode including PiP; on iPad a smaller window
than the display is reported as windowed. The OS controls split-screen
placement. This does not create additional application instances.

`Surface\SystemWindow` methods accept a final optional completion
`function ($value, ?string $error): void`. Unsupported operations return
an error. See `examples/window/app.php`.

| Method | Android | iOS / iPadOS |
| --- | --- | --- |
| `brightness(0.3)` / `brightness(null)` | Window override / system default | Display brightness / restore; restored while inactive |
| `preventScreenshots(true)` | `FLAG_SECURE` | Unsupported |
| `privacyShield(true)` | `FLAG_SECURE` | Opaque cover while inactive or captured; does not prevent still screenshots |
| `pictureInPicture(16, 9)` | Request activity PiP on supported devices | Unsupported for arbitrary app UI |
| `gestureExclusion($rectangles)` | Up to 32 window-point rectangles (`x`, `y`, `width`, `height`); `[]` clears. OS limits apply. | Unsupported |
| `homeIndicatorAutoHidden(true)` | Unsupported | Request auto-hide on the root controller |

On Android 14+, subscribe to `backProgress` on one mounted NSH `View`
to drive a custom predictive back preview. The payload contains `phase`
(`start`, `move`, `cancel`, `end`), `progress` (0–1) and nullable `edge`.
This replaces the native stack preview while subscribed. Commit navigation
on `backPress` or `dismiss`, not on progress.

NSH primitives such as `View` and `Text` accept `accessibilityRole`,
`accessibilityDescription`, `accessibilityLiveRegion` (`none`, `polite`,
`assertive`) and `accessibilityState`. State keys include `disabled`,
`selected`, `busy`, `expanded`, `invalid`, `hasPopup`, `current`, `checked`
and `pressed`. The last two also accept `"mixed"`.

## NSH components

Use explicit width, height and flex utilities for native controls. NSH 0.12.0
ignores `appearance-none` and `appearance-auto`. Browser `field-sizing`
and CSS resize handles are not supported by the native renderer.

Styling is NSH Tailwind classes on the standard `class` node property; there is
no style-resolver layer. Use `Surface\Nsh` to render NSH components without
a dedicated SurfacePHP wrapper:

```php
use Surface\Nsh;
use Surface\Text;

new Nsh(
    'save',                     // stable node id
    'Button',                   // exact upstream NSH export name, case-sensitive
    attributes: ['disabled' => false],
    children: [new Text('save-label', 'Save')],
    class: 'rounded-md bg-blue-600 text-white px-4 py-2',
    handlers: ['press' => fn () => print('Saved')],
);
```

`component` is passed through verbatim; `attributes` is forwarded as a JSON
object; `class` is resolved by NSH; `children` and named `slots` contain
regular `Node`s; handlers receive the event JSON value. The runtime's
`--nsh-api` command lists available components and their props, slots and
events. See `docs/architecture.md` for the remaining restrictions on
native handles and component-specific imperative methods.

SurfacePHP targets NSH 0.12.0. Native navigation uses `NavStack`, `NavPage`
and `Dialog`; virtualized collections use `List`. NSH Tailwind
container queries, design-token arbitrary values and font smoothing
are available through native classes.

Use `sharedElement` or `sharedBounds` on native `View` nodes to identify
matching views across commits. `Dialog` supports the `autoFocus` attribute.

The development runtime registers 123 components and 256 native service methods,
plus 130 component-specific methods exposed through component references.
The catalog also enumerates 51 native classes (216 members) and 39 modules
(241 functions). All 39 Base render callback properties
accept PHP closures. Use `surface --nsh-api` to inspect the API catalog.
Run `php tests/nsh-audit.php` for a read-only source inventory or `php tests/nsh.php`
to compare registries and run headless tests. Device behavior needs platform tests.

### Moving from NSH 0.11.1 to 0.12.0

- In `window.json`, set `"smoothWheel": true` to smooth wheel scrolling
  throughout a desktop window. `Scroll` and `List` can override it, or
  enable `wheelMomentum`. System motion preferences still apply.
- For temporary observers, call `Nsh::ref('items')->call('listenScroll', [$handle])`
  with a handle from `Nsh::callback($fn)`. `listenWheel` and `listenMouseMove`
  work the same way. Each callback receives one event object. A second call
  replaces that observer. Pass `[null]` to stop it, then release the PHP
  handle with `Nsh::releaseCallback($handle)`. Unmounting stops native tracking.
- On a drop target, `fileDragOver` reports pointer movement. Check `modifiers`
  on positioned file drops to distinguish a copy from a move. `GpuView` reports
  renderer failures to the `error` handler with a `message` field.
- Replace `selectionMenu` with `contextMenu` on selectable views. The menu
  replaces the system menu; include the `copy` and `selectAll` roles as needed.
  `Input` accepts `spellCheck` and `keyboardType: "ascii-capable"`. Save edits
  to a controlled input before refreshing its `value`.
- `Editor` change events include `edits` alongside `value`. `RichEditor`
  images are blocks by default. Configure inline images before loading
  documents that rely on images inside paragraphs. Check Markdown round trips.
- Use `Nsh::module('Photos', 'pickVideo', then: $callback)` on iOS only.
  The `Notifications` module accepts `actions` and `icon`; its press event
  includes the action ID. The `Notifications.nextPress` service still returns
  the notification ID string.

### Moving from NSH 0.10.1 to 0.11.1

- `ShortcutInput` records a keyboard shortcut. Use `defaultValue` for the
  initial shortcut or `value` for a controlled input. `change` reports the
  new shortcut in `$event['value']`; Backspace clears it and Escape stops
  recording. Run `surface run examples/nsh-shortcut` with a rebuilt SDK.
- `DataTable` adds `scrollOffset` and `scrollToOffset`; `DiffView` adds
  `revealLine` and `visibleRange`; `Editor` adds `offsetAt` and `revealLineAtTop`.
  `DataTable` now follows the order of keys in `columns`. Persist the `order`
  from `columnMove` back to `columns`, including hidden columns.
- `RichEditorSession.coordsAtPos(pos, side?)` accepts a second argument.
  At a soft wrap, a negative `side` selects the end of the preceding line.
  Omit it or use a nonnegative value for the beginning of the next line.
  With no attached editor view the result is `null`.
- `Nsh::ref('input')->focusInPlace()` keeps the scroll position. Use
  `Nsh::ref('viewport')->scrollBy(0, 24)` on a `Scroll` to move by a delta
  without interrupting a drag or animation. A virtualized `List` ignores it.
- Desktop `NavPage` changes immediately by default. Set `animation` to `slide`
  to retain the previous motion. `sharedScope` separates groups of matching
  views; `sharedResize` accepts `layout`, `clip` or `scale`. On `List`, use
  `followEndAnimated` with a `followEnd` threshold; `null` disables following.
- For desktop module calls, migrate `Picker.pickFolder` to
  `Nsh::module('FileDialog', 'openFolder', then: $callback)`. It returns a
  directory path. If your app used the old array of documents, enumerate the
  chosen directory separately and enforce your file count and size limits.
  Replace `DesktopFiles.pickSavePath` with `FileDialog.saveFile`.
  The new `openFile` and
  `openFolder` return one path or `null`; `openFiles` and `openFolders` return
  a list (empty on cancellation). The existing SurfacePHP **service** calls
  `FileDialog.open` (list or `null`) and `FileDialog.save` (path or `null`)
  retain their return shapes.
- `MediaSession` exposes `metadata` and `playbackState` for reading. Use
  `setMetadata` and `setPlaybackState` for writing. System controls depend
  on the platform and the application's media capabilities.

### Touch responder

`claimTouches` takes `start`, `move`, `pan`, or a list of claims. A claim can also
be `['phase' => 'start', 'capture' => true, 'blockNative' => true]`. NSH decides
on the engine thread. Use `panActivation` for directional thresholds and
`keepTouches` to refuse a transfer to a parent. Subscribe to `responderGrant`,
`responderReject`, `responderStart`, `responderMove`, `responderEnd`,
`responderRelease` and `responderTerminate`. Events contain `location`, `page`,
`timestamp`, `modifiers` and `gesture` (position, origin, delta, vx, vy, activeTouches).

### WebView resources

Register `urlSchemes` when creating a WebView. On iOS, macOS, Linux and Windows,
answer each `resourceRequest` once within 30 seconds. Only serve trusted resources:

```php
new Nsh('browser', 'WebView', [
    'urlSchemes' => ['app-icon'],
    'html' => '<img src="app-icon://icons/logo">',
], handlers: [
    'resourceRequest' => static function ($request) use ($logoPng) {
        $r = (array) $request;
        $allowed = $r['method'] === 'GET' && $r['url'] === 'app-icon://icons/logo';
        $resource = $allowed ? ['mime' => 'image/png', 'base64' => base64_encode($logoPng)] : null;
        Nsh::call('WebView.respondResource', ['browser', $r['id'], $resource]);
    },
]);
```

`downloadPending` opts into manual downloads. Call `WebView.acceptDownload`
with `[viewId, downloadId, absoluteFilePath, overwrite]` (overwrite defaults to
false) or `WebView.cancelDownload` with `[viewId, downloadId]`. Use `download`
for the outcome. Pick the destination yourself; the page supplies the filename.

### Reusable canvas paths

```php
$box = (new \Surface\Path2D())->roundRect(2, 2, 60, 40, 4);
$path = (new \Surface\Path2D('M70 2h20v20z'))->addPath($box);
new Nsh('art', 'Canvas', ['commands' => [
    ['fillColor', '#2563eb'], ['fill', $path, 'evenOdd'],
    ['stroke', $box], ['drawImage', 'asset:/logo.png', 8, 8],
]]);
```

`addPath` copies the source geometry. Use `['addPath', $path]` to append to
the current path. `fill`, `stroke`, `clip` and `Canvas.hitTest` accept paths.
`drawImage` accepts a URL or an asset with `url` and `size`, followed by
two, four or eight coordinates (natural size, scaled, cropped and scaled).

### Audio and translations

`Sound.load` accepts a URL, a byte list or `['base64' => base64_encode($wav)]`.
`Locale.addTranslations` merges a dictionary such as `['ru' => ['hi' => 'Привет, %{name}!']]`.
Use `Locale.availableLocales` to list languages, `Locale.set` to select one
and `Locale.t` with `['hi', ['locale' => 'ru', 'name' => 'Мир']]` for a translation.

With NSH 0.12.0, set `animation: "shared"` in the `NavPage` attributes
and use matching `sharedElement` or `sharedBounds` keys on the two views.
Subscribe to `transitionStart`, `transitionEnd` and `gestureCancel` for
the closing flag. `headerLeft`, `headerRight` and `headerTitle` are slots.
`headerBackgroundOnScroll` controls the Android header background.

`Scroll` and `List` accept `fadingEdgeLength` as a length or an array
such as `['start' => 8, 'end' => 20]`. `Overlay` accepts `closing`.
For an in-app drag, set `dragValue` to a JSON value on a `View` and
optionally supply a `dragPreview` slot. Destinations accept a boolean
`canDrop` and emit `dragEnter`, `dragOver`, `dragLeave` and `drop` with
`value`, `x`, `y`, `width` and `height`. `auxClick` reports the mouse
button, local and page coordinates and keyboard modifiers.

`Input` supports `defaultValue`, `maxLength`, `inputAccessoryViewID` (iOS)
and `selectedRange` (`['start' => 2, 'end' => 5]` in UTF-16 units; omit
`end` for a caret). Events include `selectionChange`, `keyPress`, `caretMove`,
`compositionChange` and `contentSizeChange`.
Services are asynchronous:

```php
Nsh::call('Platform.info', then: function (mixed $value, ?string $error) {
    if ($error === null) {
        print($value['os']);
    }
});
```

`surface --nsh-api` also lists service names.

Native classes, module exports and callbacks are accessible from PHP:

```php
Nsh::module('Os', 'platform', then: fn ($platform) => print($platform));
NshClass::create('ToastManager', then: function ($manager, $error) {
    if ($error === null) {
        $manager->call('push', ['notice', ['text' => 'Hello']]);
        $manager->call('len', then: fn ($count) => print($count));
    }
});
```

Use `NshClass::dispose()` on handles that are no longer needed.
`examples/nsh-native.php` demonstrates Canvas, animated values and
Motion. See `nsh-backend/README.md` for animation and GPU bindings.

Use an element's PHP node ID to reference its currently mounted native view:

```php
Nsh::ref('search')->focus();
Nsh::ref('results')->scrollTo(0, 200);
Nsh::ref('search')->measure(fn ($bounds, $error) => print(json_encode($bounds)));
```

Other registered element methods are available through `NshRef::call()`.

For a component's own imperative API, opt into a component reference:

```php
new Nsh('editor', 'Editor',
    attributes: ['defaultValue' => 'Original'],
    class: 'h-64',
    componentRef: true,
);
Nsh::componentRef('editor')->call('setValue', ['Updated']);
Nsh::componentRef('editor')->call('value', then: fn ($value) => print($value));
```

The catalog lists the methods, parameters and return types of each component.
NSH attaches one reference to a host node: `componentRef: true` selects
the component API instead of the general element reference.

NSH's native virtualized list renders only the nearby rows:

```php
new Nsh('results', 'List',
    attributes: ['estimatedItemSize' => 40],
    children: array_map(fn ($i) => new Text("row-$i", "Row $i", class: 'h-10'), range(0, 999)),
    class: 'h-64',
);
Nsh::ref('results')->call('scrollToIndex', [900, 0, 0, false]);
```

To apply a shadcn/tweakcn JSON theme, use `Nsh::call('Theme.set', [$theme])`.
Pass `null` to restore the default theme.

All 39 registered Base render callback props accept PHP closures returning
a `Node`. For example, customize the code blocks in a native text view:

```php
new Nsh('markdown', 'TextView',
    attributes: ['markdown' => "```php\nHello\n```"],
    renderers: [
        'renderCodeBlock' => fn ($block) => new Text('code', $block['code']),
    ],
);
```

Callbacks receive the native JSON argument and, optionally, a second string
argument containing the mounted ID prefix. Their returned nodes can have
their own event handlers and are updated with application state.

### Optional native modules

The full runtime links six official `nsh-extra` modules through Rust: Camera,
Location, Photos, Push, Share and Speech. For a minimal source build, declare
the [runtime features](../plugins.md#optional-runtime-features) you use.
Installing a standalone plugin does not also enable its NSH equivalent.
NSH methods are exposed through
`Nsh::call()`; availability depends on the platform and system permissions.

```php
Nsh::call('Camera.available', then: fn ($available) => print((int) $available));
Nsh::call('Share.show', [['text' => 'Hello from SurfacePHP']]);
```

Picked files and photos return metadata and Base64 bytes. Location watches
and speech recognition return session IDs; call their `next` methods to
receive successive events and `stop` (or `Speech.abort`) to end a session.
Push registration on Android needs a push-service provider, and iOS requires
the appropriate signing entitlement. Availability checks do not start
recording or capture photos.

## Optional plugins

Native plugins are separate MIT Composer packages. Only installed plugins
are included in production application bundles.

Device, Clipboard, Files, Notifications, Network, Secure Storage, Camera,
Biometrics, Haptics, Location, Share, Permissions and QR Scanner are available as
independent packages. OS coverage varies; see
[platform capabilities](../../docs/plugin-platforms.md) and
[plugin development](../../docs/plugins.md).
