# nsh-backend

SurfacePHP → native [NSH 0.12.0](https://github.com/longbridge/nsh/releases/tag/v0.12.0) rendering, pinned
to upstream commit `7b4d3a743925613d6b709ed111032741c7f49383` (`rev`; no JS).

The root `Cargo.toml` follows NSH's Rust app profiles: selected hot dependencies
use level 3 in development; native releases use fat LTO, one codegen unit and
size optimization for selected dependencies. Allow extra time and memory for
release linking. SurfacePHP embeds PHP and builds its own Rust host. NSH's
prebuilt TSX runner, JS link gates and `nsh` CLI cache apply to other workflows.

## Public interface (unchanged)

`Node`, `render`, `render_with_events`, `EventSink`, `no_events`, `SurfaceEvent`,
`Dispatcher`, `SurfaceRoot`, `SurfaceRootProps`, `root_from_snapshot`,
`root_from_node`, `root_with_dispatcher`, **`root_with_runtime`**,
**`root_with_runtime` `poll`** (`SurfaceRootProps::poll`), plus added
`component_names`, `component_catalog`, `error_element`. Existing counter /
control behavior and tests preserved.

## Generic `nsh` node

```json
{
  "type": "nsh",
  "props": {
    "component": "Button",
    "attributes": { "disabled": true },
    "class": "bg-blue-600 text-white",
    "events": ["press"],
    "style": { "opacity": 0.9 }
  },
  "children": [ /* regular nodes; a child may set props.slot for a named slot */ ]
}
```

- `component`: exact upstream NSH export name (case-sensitive). **Unknown
  components render a visible error element** + stderr; never silent empty.
  **Unsupported / unknown attributes are rejected visibly.**
- `attributes`: JSON; each key decoded with NSH's own `PropSpec::decode` →
  `Props::set`. Unknown props error. `class`/`children`/`style`/`testID` are
  host-level; `on*` ignored; `class` at `props.class`, not in `attributes`.
  `PropKind::Renderer` is supplied by PHP `renderers:` closures (serialized
  as `props.renderers` names); `PropKind::Items` requires a native list.
  `PropKind::Slot` is filled via child `props.slot`.
- `events`: optional subscribed upstream event names; when present only those
  emit; absent/null = all. Events → `SurfaceEvent{id,name,value}`; `name` is
  upstream static event name; `value` is JSON. A **fresh `JsonHost` per
  event** (no retained growing arena). Surface PHP `Surface\Nsh` has named
  `slots:` and serializes `props.slot`; `props.events` subscribes events.
- **Stable `.key(node.id)`. Default `testID` = stable node id** (override
  `testID`/`data.testid`).
- Native `style` + Tailwind `class`. Theme text default (`text-foreground`)
  when no text color; `nsh` `Image` native NSH URI (no `asset:` rewrite).
- Children rendered once (no double render); zero spacing/padding skipped when
  class present; theme text when no text-color.

## Coverage

From the repository root, with Composer dependencies installed:

```sh
php tests/nsh.php
php tests/nsh.php /path/to/surface
```

The first command reads the linked NSH registries, host properties and
events, and the public operations in `ElementRef`. It checks registration,
PHP request serialization, renderer types and headless mounting. It also
exercises input limits, long presses and representative service calls.
The second command additionally compares a full SDK's `--nsh-api` with
the source inventory. A missing entry or failed test exits nonzero.
The JSON inventory is written to `nsh-backend/target/nsh-api.json` (or
Cargo's configured target directory).

Counts describe exported bindings for the selected build. Host properties
and events are counted per element. `ElementRef::node` is the engine's
internal node ID lookup; PHP uses `Nsh::ref($id)->handle()` for references.
The check does not execute every method, test every argument combination,
or attest to OS support, hardware access or permissions. Rust internals
and JS-only helpers outside the registries are outside this inventory.

- **All `nsh/base` `Component`s** by exact export name + **all `nsh/base/plot`
  components** (`Plot`,`Line`,`Area`,`Bar`,`Rule`,`Dot`,`Cell`,`Grid`,`Pie`,
  `Arc`,`RadialLine`,`RadialGrid`,`PlotAxis`,`PlotLabel`,`Sankey`,`Treemap`,
  `PlotAppearScope`) + `EmojiPicker` (`emoji-picker` feature).
- **nsh-core host primitives**: `View`, `Text`, `Input`, `Scroll`, `Svg`,
  `WebView`, `Video`, `Image`, `NavPage`, `NavStack`,
  `Dialog`, `Overlay`, `Window`, `GpuView`, `ShaderView`, `Canvas`,
  `ShaderEffect`, `ShaderTransition`, `ScreenEffect`, `ScreenTransition`,
  `Native`, `InputAccessoryView`, `List`. `List` uses NSH's virtualized
  Rust cells with keyed PHP child nodes and optional header/footer/empty slots.
- Native `TabBar` and `nsh-extra` `PhotosPicker` are registered as well.
- All six official extra modules are linked through Rust and expose
  service calls, subject to their platform availability.
- `component_names()`; **`component_catalog()`** JSON `{name,kind,props,slots,
  events}` (no TS text). `component_names()` includes primitives + plot.

### Host bindings

Use NSH property names in `attributes`, including platform-specific options
at the top level. Pass `class` and `children` as constructor arguments.
Subscribe explicitly in `handlers` using `longPress`, `keyDown`, `layout`,
`selectionChange`, etc. `NavPage` takes `header`, `headerLeft`, `headerRight`
and `headerTitle` slots. `View` supports `keyBindings` and `hostEvents` lists
with `key` and `host` handlers. A `backPress` handler consumes the back action.

```php
use Surface\Nsh;

$field = new Nsh('search', 'Input', [
    'defaultValue' => 'Find',
    'maxLength' => 64,
    'caretColor' => '#1769ff',
], handlers: ['keyPress' => static function ($key) { var_dump($key); }]);

// After mounting:
Nsh::ref('search')->call('commitComposition');
Nsh::call('Window.state', ['main'], static function ($state, $error) {
    var_dump($state, $error);
});
```

`Element.evaluate` takes a WebView ID, JavaScript and optional timeout
in milliseconds. `Element.load` accepts a URL and optional header map after
the ID. `Element.sendInput` accepts `['click', x, y]`, `['text', text]` or
`['key', key]` after the ID. `Window.*` takes `main` or a mounted window's
ID first. `Desktop.setApplicationMenu` takes a list of items with `label`,
`items` (submenus), `role`, `shortcut` or `onSelect` (`Nsh::callback`).
`Desktop.setTray` takes `icon`, `tooltip`, `title`, `menu` and `onClick`
in an options object. Pass `[null]` to remove a menu or tray; release
callback handles once no longer used.

## SurfacePHP kinds added

`nsh`; `icon` (SVG `path`,`size`,`viewBox`); `spacer` `size`; `text`
`fontSize`; `image` `props.path`→`asset:/`, abs/URL/`asset:`/`data:`/`blob:`
preserved; `_surfaceColorScheme` root (`light`/`dark`/`system` →
`set_color_scheme`, on change only); `data`. `nsh` `Image`. `nsh` `Scroll`.

## Slots

Child `props.slot` (and `props.componentSlot`) matching upstream
`PropKind::Slot` → NSH `fill`. **PHP `Surface\Nsh` named `slots:` serialized
as child `props.slot`**; existing slot format preserved. Slots can't be passed
inside `attributes`. Parent implements PHP slots.

## Native classes, modules and drawing

`NshClass::create('ToastManager', then: ...)` constructs a native class
and returns its handle to the completion callback. Use `call`, `get`, `set`,
`staticCall` and `dispose`; pass the object's `handle` into other NSH APIs.
`Nsh::module()` and `Nsh::constant()` access registered module exports.
`Nsh::callback()` registers a PHP closure for native callback arguments.
Release it with `Nsh::releaseCallback()` when no longer needed.

`Canvas` accepts a `commands` attribute containing drawing operations.
`Canvas.render`, `Canvas.hitTest` and `Canvas.measureText` expose native
offscreen rendering and geometry queries.
The `animations` attribute binds named native animated values to opacity,
translation, scale and rotation; `Animation.*` controls these values.
`Animation.derive` exposes arithmetic and interpolation;
`Animation.compose` creates native sequence, parallel, stagger and loop
animations. Bind `animations: {"motion":"card"}` and call
`Animation.motionPlay` with `["card","fadeInUp"]` to play a motion preset.
Canvas coordinates and ShaderView uniforms accept `{"animation":"name"}`
where the native API supports animated numbers. GpuView's `props` accepts
the same bindings and forwards its `native` events to PHP. Rust hosts can
register a native renderer with
`surface_nsh_backend::register_gpu_renderer(name, nsh_gpu::renderer_source(factory))`.
See `examples/nsh-native.php` for an executable example.

On Linux, `bash tests/run-gpu.sh` runs the Rust renderer probe with the
real SurfacePHP PHP application and checks rendered pixels, JSON and
animated renderer props, events and animated shader uniforms. NSH 0.12.0
uses the visible application window's frame clock directly.

`platform/linux/nsh-initial-appearance.patch` seeds the initial color scheme
from a running desktop portal (20 ms request timeout). GTK remains the fallback,
and NSH still watches subsequent preference changes. On Intel or AMD systems
with an inactive NVIDIA Vulkan driver installed, the desktop executable prefers
GSK's GL renderer to avoid probing the unused driver. Set `GSK_RENDERER` to
override this choice.

## Honest limitations

- The 39 registered Base renderer props use typed Rust renderer callbacks
  and isolated PHP subtrees, without a JS runtime.
- Component-specific `PropKind::Items` and some runtime operations still
  require adapters. Mounted element refs and their registered `Element.*` methods
  are exposed through `Nsh::ref()`. Components with registered
  `ComponentRef` APIs opt in with `componentRef: true` and use
  `Nsh::componentRef()`. `Nsh::call()` provides asynchronous native
  services, including theme changes.
- Common host attributes accept boolean `data-*` flags for Tailwind state
  variants. PHP node metadata remains separate (`data.testid` sets `testID`).
- Canvas exposes declarative drawing commands. `ShaderView` accepts shader
  source and uniforms; `GpuView` requires a registered renderer. NSH 0.12.0
  handles `MountItem::GpuView` on Android and Windows. The SurfacePHP pixel
  probe currently covers Linux only.
- Components keep keyed children and named slots across content updates.
  Changing the slot set, component type, construction-only host attributes
  or reference mode can remount a subtree. Window content uses keyed rows;
  title and open state are reactive.
  See [examples](../docs/wiki/Native-API.md#touch-responder) for the gesture,
  WebView and Canvas bindings.

## Attribution

`JsonHost` JSON adapter adapted from upstream NSH
`nsh-core/src/element/json_host.rs` (Apache-2.0, NSH authors / Longbridge).
Full upstream license: `NSH-LICENSE` (repository root). See module docs in
`nsh_bridge.rs`.
