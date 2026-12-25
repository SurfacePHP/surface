//! SurfacePHP backend rendering its versioned UI snapshot tree onto NSH.
//!
//! Maps SurfacePHP nodes (`type`, `properties`, `children`, stable `id`)
//! to NSH elements. `class`/`classes` props are passed to NSH's native
//! Tailwind resolution; typed props are applied where NSH supports them.

use std::sync::Arc;

use nsh_core::prelude::*;

mod nsh_bridge;
mod host;
mod desktop;
mod downloads;
mod web_resources;
mod services;
mod screen;
mod refs;
mod lists;
mod renderers;
#[cfg(any(feature = "files", feature = "camera", feature = "photos", feature = "location",
          feature = "speech", feature = "share", feature = "push"))]
mod extra;
#[cfg(any(feature = "photos", feature = "push"))]
mod extra_events;
mod classes;
mod canvas;
mod animations;
mod gpu;
#[cfg(target_os = "android")]
mod android;
#[cfg(target_os = "android")]
pub use android::{update_folds, update_window_mode};
pub use gpu::register_gpu_renderer;
mod callbacks;
mod modules;
mod audio;
pub use modules::catalog as module_catalog;
pub use classes::catalog as class_catalog;
use refs::SurfaceRef;
pub use nsh_bridge::{component_catalog, component_names, error_element};
pub use services::SERVICES as SERVICE_NAMES;
pub use nsh_core::desktop::MainWindowOptions;

#[cfg(all(feature="push",any(target_os="linux",target_os="windows",target_os="macos")))]
mod desktop_push;

/// Installs upstream native module hooks on the platform's launch thread.
pub fn install_native_modules() {
    let _ = nsh_extra::registry();
    #[cfg(any(feature = "photos", feature = "push"))]
    extra_events::install();
    #[cfg(all(feature="push",any(target_os="linux",target_os="windows",target_os="macos")))]
    desktop_push::install();
}

/// Close desktop services before tearing down the PHP worker.
#[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
pub fn shutdown_native_modules() {
    #[cfg(feature = "push")]
    desktop_push::shutdown();
    #[cfg(all(target_os = "linux", feature = "speech"))]
    extra::linux_speech::shutdown();
}

#[cfg(all(target_os = "ios", feature = "photos"))]
pub use nsh_extra::__nsh_native_components_ios as register_ios_components;

/// A SurfacePHP snapshot node.
#[derive(Debug, Clone, Default, PartialEq)]
pub struct Node {
    pub id: String,
    pub kind: String,
    pub props: serde_json::Map<String, serde_json::Value>,
    // Keyed rows own their node but share immutable descendants across signals.
    pub children: Arc<[Node]>,
    pub text: Option<String>,
}

impl Node {
    /// Internal poll reply. PHP node IDs cannot contain NUL.
    pub fn idle_tick() -> Self {
        Self { id: "\0".into(), ..Self::default() }
    }

    fn has_renderers(&self) -> bool {
        self.props.contains_key("renderers") || self.children.iter().any(Self::has_renderers)
    }

    pub fn from_snapshot(snapshot: &serde_json::Value) -> Option<Node> {
        let mut root = Self::from_json(snapshot.get("root")?)?;
        // A renderer can start native calls from a private subtree, without
        // returning a full snapshot. Keep the timer alive in that case.
        root.props.remove("_surfaceIdle");
        if snapshot["idle"] == true && !root.has_renderers() {
            root.props.insert("_surfaceIdle".into(), true.into());
        }
        for (key, marker, default) in [
            ("safeArea", "_surfaceSafeArea", true),
            ("avoidKeyboard", "_surfaceAvoidKeyboard", false),
            ("watchScreen", "_surfaceWatchScreen", false),
            ("autoScale", "_surfaceAutoScale", false),
        ] {
            root.props.remove(marker);
            if snapshot[key].as_bool() == Some(!default) {
                root.props.insert(marker.into(), (!default).into());
            }
        }
        Some(root)
    }

    pub fn from_json(v: &serde_json::Value) -> Option<Node> {
        let obj = v.as_object()?;
        let id = obj
            .get("id")
            .and_then(|v| v.as_str())
            .unwrap_or_default()
            .to_string();
        let kind = obj
            .get("type")
            .and_then(|v| v.as_str())
            .unwrap_or("view")
            .to_string();
        let mut props = obj
            .get("properties")
            .or_else(|| obj.get("props"))
            .and_then(|v| v.as_object())
            .cloned()
            .unwrap_or_default();
        // Native `data-*` attributes (PHP `Node::data`, key without `data-`).
        if let Some(data) = obj.get("data").and_then(|v| v.as_object()) {
            props.entry("data".to_string()).or_insert_with(|| serde_json::Value::Object(data.clone()));
        }
        let list = obj.get("children").and_then(|v| v.as_array());
        let children = if let Some(list) = list.filter(|rows| !rows.is_empty()) {
            let mut children = Vec::with_capacity(list.len());
            for child in list {
                if let Some(node) = Node::from_json(child) {
                    children.push(node);
                }
            }
            Arc::from(children)
        } else {
            static EMPTY: std::sync::OnceLock<Arc<[Node]>> = std::sync::OnceLock::new();
            EMPTY.get_or_init(|| Arc::from([])).clone()
        };
        let text = obj
            .get("text")
            .and_then(|v| v.as_str())
            .map(str::to_owned)
            .or_else(|| props.get("text").and_then(|v| v.as_str()).map(str::to_owned))
            .or_else(|| props.get("label").and_then(|v| v.as_str()).map(str::to_owned))
            .or_else(|| props.get("title").and_then(|v| v.as_str()).map(str::to_owned));
        Some(Node { id, kind, props, children, text })
    }
}

fn prop_str(node: &Node, key: &str) -> Option<SharedString> {
    node.props
        .get(key)
        .and_then(|v| v.as_str())
        .map(|s| SharedString::from(s.to_owned()))
}

/// NSH image source: relative file paths -> `asset:/<path>`; preserve
/// absolute paths, URLs, `asset:`, `data:`, `blob:`.
fn image_src(s: &str) -> String {
    let s = s.trim();
    if s.is_empty() {
        return String::new();
    }
    let lower = s.to_ascii_lowercase();
    let has_scheme = lower.contains("://")
        || lower.starts_with("asset:")
        || lower.starts_with("data:")
        || lower.starts_with("blob:")
        || lower.starts_with("file:")
        || lower.starts_with("mailto:");
    let windows_drive = s.len() >= 3 && s.as_bytes()[1] == b':' && (s.as_bytes()[2] == b'\\' || s.as_bytes()[2] == b'/') && s.as_bytes()[0].is_ascii_alphabetic();
    if has_scheme || s.starts_with('/') || s.starts_with('\\') || s.starts_with('~') || windows_drive {
        s.to_string()
    } else {
        let rel = s.trim_start_matches("./").trim_start_matches(".\\").trim_start_matches('/');
        format!("asset:/{rel}")
    }
}

/// Theme text color when no explicit text color is set on `class`.
fn theme_text(class: Option<SharedString>) -> Option<SharedString> {
    match class {
        Some(c) if !c.trim().is_empty() => {
            // keep class; only add theme foreground if no `text-` color token
            if has_text_color(c.as_str()) { Some(c) } else { Some(SharedString::from(format!("{} text-foreground", c))) }
        }
        _ => Some(SharedString::from("text-foreground".to_string())),
    }
}

fn has_text_color(class: &str) -> bool {
    class.split_whitespace().any(|tok| {
        let t = tok.rsplit(':').next().unwrap_or(tok);
        t.starts_with("text-") && !t.starts_with("text-[")
            && !matches!(t, "text-left"|"text-center"|"text-right"|"text-justify"|"text-start"|"text-end"|"text-wrap"|"text-nowrap"|"text-balance"|"text-pretty"|"text-ellipsis"|"text-clip")
            && !matches!(t, "text-xs" | "text-sm" | "text-base" | "text-lg" | "text-xl" |
                "text-2xl" | "text-3xl" | "text-4xl" | "text-5xl" | "text-6xl" |
                "text-7xl" | "text-8xl" | "text-9xl")
            && !t.starts_with("text-opacity-")
    })
}

fn num_str(n: f64) -> String {
    if n.fract() == 0.0 { format!("{}", n as i64) } else { format!("{n}") }
}

fn xml_escape(s: &str) -> String {
    s.replace('&', "&amp;").replace('<', "&lt;").replace('>', "&gt;").replace('"', "&quot;").replace('\'', "&apos;")
}

fn classes(node: &Node) -> Option<SharedString> {
    prop_str(node, "class")
        .or_else(|| prop_str(node, "classes"))
        .or_else(|| prop_str(node, "className"))
}

/// A SurfacePHP event dispatched from a native control.
#[derive(Debug, Clone)]
pub struct SurfaceEvent {
    /// Stable SurfacePHP node id.
    pub id: String,
    /// Event name, e.g. "click".
    pub name: &'static str,
    /// Event value, if any.
    pub value: Option<serde_json::Value>,
}

/// Sink receiving events; SurfacePHP forwards them to `App::dispatch`.
pub type EventSink = std::sync::Arc<dyn Fn(SurfaceEvent) + Send + Sync>;

/// No-op sink.
pub fn no_events() -> EventSink { std::sync::Arc::new(|_| {}) }

/// Render a SurfacePHP node as an NSH element (events discarded).
pub fn render(node: &Node) -> AnyElement { render_with_events(node, &no_events()) }

/// Render a SurfacePHP node, wiring native controls to `sink`.
pub fn render_with_events(node: &Node, sink: &EventSink) -> AnyElement {
    // Generic native NSH components render (and render children) themselves;
    // do not double-render generic children here.
    if matches!(node.kind.as_str(), "nsh" | "Nsh" | "NSH") {
        return nsh_bridge::render_nsh(node, sink);
    }

    let class = classes(node);
    let key = node.id.clone();
    let disabled = node.props.get("disabled").and_then(|v| v.as_bool()).unwrap_or(false);
    let class_present = class.as_deref().map(|c| !c.trim().is_empty()).unwrap_or(false);
    let layout_class = || {
        let mut result = String::new();
        for (prop, prefix) in [("spacing", "gap"), ("padding", "p")] {
            if let Some(value) = node.props.get(prop).and_then(|v| v.as_f64()) {
                // Skip zero spacing/padding when a class is present.
                if value == 0.0 && class_present {
                    continue;
                }
                result.push_str(&format!("{prefix}-[{value}px] "));
            }
        }
        result.push_str(class.as_deref().unwrap_or_default());
        Some(SharedString::from(result))
    };
    let base: Vec<AnyElement> = node.children.iter().map(|c| render_with_events(c, sink)).collect();
    match node.kind.as_str() {
        "text" | "Text" | "label" | "Label" => {
            let content = node.text.clone().map(SharedString::from).unwrap_or_default();
            let mut t = text(content).key(key).app_class(theme_text(class.clone()));
            // SurfacePHP `fontSize`: native font size in px.
            if let Some(size) = node.props.get("fontSize").and_then(|v| v.as_f64()) {
                if let Some(style) = nsh_bridge::json_style(serde_json::json!({ "fontSize": size })) {
                    t = t.inline_style(style);
                }
            }
            t.surface_ref(&node.id).into_element()
        }
        // SurfacePHP native vector icon (SVG path in a square view box).
        "icon" | "Icon" => {
            let path = prop_str(node, "path").map(|s| s.to_string()).unwrap_or_default();
            let size = node.props.get("size").and_then(|v| v.as_f64()).unwrap_or(24.0);
            let view_box = node.props.get("viewBox").and_then(|v| v.as_f64()).unwrap_or(24.0);
            let markup = format!(
                "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 {vb} {vb}\" width=\"{w}\" height=\"{w}\"><path d=\"{d}\" fill=\"currentColor\"/></svg>",
                vb = num_str(view_box),
                w = num_str(size),
                d = xml_escape(&path),
            );
            svg(nsh_core::element::ImageSrc::svg_markup(&markup))
                .key(key)
                .app_class(class.or_else(|| Some(format!("size-[{size}px]").into())))
                .surface_ref(&node.id).into_element()
        }
        "button" | "Button" => {
            let mut kids = base;
            // SurfacePHP buttons carry their caption as a prop, not a child.
            if kids.is_empty() {
                if let Some(label) = node.text.clone() {
                    kids.push(text(label).into_element());
                }
            }
            let id = node.id.clone();
            let sink = sink.clone();
            nsh_base::button()
                .key(key)
                .accessibility_label(node.text.clone().map(SharedString::from))
                .disabled(disabled)
                .app_class(class.or_else(|| Some("bg-blue-600 text-white rounded-md px-4 py-2 hover:bg-blue-700 disabled:opacity-50".into())))
                .children(kids)
                .on_press(move |_: &()| {
                    sink(SurfaceEvent { id: id.clone(), name: "click", value: None });
                })
                .surface_ref(&node.id).into_element()
        }
        "checkbox" | "Checkbox" => {
            let sink = sink.clone();
            let id = key.clone();
            nsh_base::checkbox()
                .key(key)
                .checked(node.props.get("value").and_then(|v| v.as_bool()).unwrap_or(false))
                .disabled(disabled)
                .app_class(class.or_else(|| Some("flex-row items-center gap-2 text-black dark:text-white".into())))
                .indicator_class(Some(SharedString::from("size-5 rounded border border-gray-500 checked:bg-blue-600")))
                .child(node.text.clone().unwrap_or_default())
                .on_change(move |value: &bool| sink(SurfaceEvent { id: id.clone(), name: "change", value: Some((*value).into()) }))
                .surface_ref(&node.id).into_element()
        }
        "switch" | "Switch" | "toggle" | "Toggle" => {
            let sink = sink.clone();
            let id = key.clone();
            nsh_base::switch()
                .key(key)
                .checked(node.props.get("value").and_then(|v| v.as_bool()).unwrap_or(false))
                .disabled(disabled)
                .app_class(class)
                .track_class(Some(SharedString::from("w-10 h-6 rounded-full bg-gray-500 checked:bg-blue-600 p-1")))
                .thumb_class(Some(SharedString::from("size-4 rounded-full bg-white checked:translate-x-4")))
                .on_change(move |value: &bool| sink(SurfaceEvent { id: id.clone(), name: "change", value: Some((*value).into()) }))
                .surface_ref(&node.id).into_element()
        }
        "input" | "Input" => {
            let sink = sink.clone();
            let id = key.clone();
            nsh_core::element::input()
                .key(key)
                .value(node.props.get("value").and_then(|v| v.as_str()).unwrap_or_default().to_owned())
                .placeholder(node.props.get("placeholder").and_then(|v| v.as_str()).unwrap_or_default().to_owned())
                .masked(node.props.get("masked").and_then(|v| v.as_bool()).unwrap_or(false))
                .disabled(disabled)
                .app_class(class.or_else(|| Some("border border-gray-500 rounded-md px-3 py-2 text-black dark:text-white".into())))
                .on_change(move |value: &str| sink(SurfaceEvent { id: id.clone(), name: "change", value: Some(value.into()) }))
                .surface_ref(&node.id).into_element()
        }
        "slider" | "Slider" => {
            let sink = sink.clone();
            let id = key.clone();
            let num = |prop, default| node.props.get(prop).and_then(|v| v.as_f64()).unwrap_or(default);
            nsh_base::slider()
                .key(key)
                .value(Some(nsh_base::SliderValue::Single(num("value", 0.0))))
                .min(num("min", 0.0))
                .max(num("max", 100.0))
                .step(num("step", 1.0))
                .disabled(disabled)
                .app_class(class)
                .track_class(Some(SharedString::from("h-6 justify-center")))
                .indicator_class(Some(SharedString::from("h-1.5 rounded-full bg-gray-500")))
                .range_class(Some(SharedString::from("rounded-full bg-blue-600")))
                .thumb_class(Some(SharedString::from("size-4 rounded-full bg-blue-600")))
                .on_change(move |value: &nsh_base::SliderValue| {
                    if let nsh_base::SliderValue::Single(value) = value {
                        sink(SurfaceEvent { id: id.clone(), name: "change", value: Some((*value).into()) });
                    }
                })
                .surface_ref(&node.id).into_element()
        }
        "progress" | "Progress" => {
            let num = |prop, default| node.props.get(prop).and_then(|v| v.as_f64()).unwrap_or(default);
            let min = num("min", 0.0);
            let max = num("max", 100.0);
            let percent = if max > min { (num("value", min) - min) / (max - min) * 100.0 } else { 0.0 };
            nsh_base::progress()
                .key(key)
                .value(percent as f32)
                .app_class(class)
                .track_class(Some(SharedString::from("h-2 rounded-full bg-gray-500")))
                .indicator_class(Some(SharedString::from("h-full rounded-full bg-blue-600")))
                .surface_ref(&node.id).into_element()
        }
        "image" | "Image" => {
            // SurfacePHP Image `props.path`; relative paths -> `asset:/<path>`,
            // absolute paths / URLs / asset:/ data: preserved.
            let raw = prop_str(node, "src").or_else(|| prop_str(node, "path")).unwrap_or_default();
            image(image_src(raw.as_str())).key(key).app_class(class).surface_ref(&node.id).into_element()
        }
        "scroll" | "Scroll" | "scrollview" | "ScrollView" => {
            scroll().key(key).app_class(class).children(base).surface_ref(&node.id).into_element()
        }
        // SurfacePHP layout nodes.
        "row" | "Row" => view().key(key).flex_row().app_class(layout_class()).children(base).surface_ref(&node.id).into_element(),
        "column" | "Column" => view().key(key).flex_col().app_class(layout_class()).children(base).surface_ref(&node.id).into_element(),
        "spacer" | "Spacer" => {
            let size = node.props.get("size").and_then(|v| v.as_f64()).unwrap_or(0.0);
            let v = view().key(key).app_class(class);
            if size > 0.0 {
                // Fixed gap spacer: explicit size in px.
                let style = nsh_bridge::json_style(serde_json::json!({ "width": size, "height": size, "flexShrink": 0.0 }));
                if let Some(style) = style {
                    return v.inline_style(style).surface_ref(&node.id).into_element();
                }
            }
            v.flex_1().surface_ref(&node.id).into_element()
        }
        _ => view().key(key).app_class(layout_class()).children(base).surface_ref(&node.id).into_element(),
    }
}

#[derive(Clone)]
pub struct Dispatcher(pub Arc<dyn Fn(SurfaceEvent) -> Result<Node, String> + Send + Sync>);

impl std::fmt::Debug for Dispatcher {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("Dispatcher")
    }
}

impl PartialEq for Dispatcher {
    fn eq(&self, other: &Self) -> bool {
        Arc::ptr_eq(&self.0, &other.0)
    }
}

#[derive(Debug, Clone, PartialEq, Default)]
pub struct SurfaceRootProps {
    pub initial: Node,
    pub dispatcher: Option<Dispatcher>,
    pub poll: bool,
}

impl nsh_core::element::Props for SurfaceRootProps {
    fn spec(_: &mut nsh_core::element::TsTypes) -> Vec<nsh_core::element::PropSpec> {
        Vec::new()
    }
    fn initial() -> Self { Self::default() }
    fn set(&mut self, name: &str, _: Option<nsh_core::element::AnyValue>) -> Result<bool, nsh_core::element::PropError> {
        Err(nsh_core::element::PropError(format!("unknown prop `{name}`")))
    }
    fn set_slot(&mut self, _: &str, _: Option<Slot>) -> bool { false }
    fn set_children(&mut self, _: Children) -> bool { false }
}

/// Read `_surfaceColorScheme` marker from a root node.
fn scheme_of(node: &Node) -> Option<nsh_core::platform::Appearance> {
    match node.props.get("_surfaceColorScheme").and_then(|v| v.as_str()) {
        Some("light") => Some(nsh_core::platform::Appearance::Light),
        Some("dark") => Some(nsh_core::platform::Appearance::Dark),
        Some("system") => Some(nsh_core::platform::Appearance::System),
        _ => None,
    }
}

fn apply_color_scheme(scheme: Option<nsh_core::platform::Appearance>) {
    if let Some(scheme) = scheme {
        nsh_core::element::set_color_scheme(scheme);
    }
}

/// NSH component rendering the current SurfacePHP snapshot.
pub struct SurfaceRoot;

static LINK_HANDLER: std::sync::OnceLock<(String, fn(String))> = std::sync::OnceLock::new();

pub fn install_link_handler(scheme: String, handler: fn(String)) {
    let _ = LINK_HANDLER.set((scheme, handler));
}

impl nsh_core::element::Component for SurfaceRoot {
    type Props = SurfaceRootProps;
    type Event = nsh_core::element::NoEvent;

    fn view(props: SurfaceRootProps, _: Scope<Self::Event>) -> impl IntoElement {
    if props.poll {
        if let Some((scheme, handler)) = LINK_HANDLER.get() {
            nsh_core::element::spawn(async move {
                loop {
                    handler(nsh_core::element::next_url_scheme_open_for(scheme.clone()).await);
                }
            });
        }
    }
    let dispatcher = props.dispatcher;
    renderers::install(dispatcher.clone());
    // Dynamic color scheme (`_surfaceColorScheme` root marker).
    let last_scheme = std::sync::Arc::new(std::sync::Mutex::new(scheme_of(&props.initial)));
    apply_color_scheme(last_scheme.lock().ok().and_then(|g| *g));
    // Reactive rendering can coalesce a preview frame and its first measurement.
    // Commands belong to every incoming frame, not just the last rendered one.
    let initial_calls = props.initial.props.get("_surfaceCalls")
        .and_then(|v| v.as_array()).cloned().unwrap_or_default();
    let polling = signal(!props.initial.props.contains_key("_surfaceIdle"));
    let snap = signal(props.initial);
    let pending = Arc::new(std::sync::Mutex::new(initial_calls));
    let queue = pending.clone();
    let sink: EventSink = Arc::new(move |event| {
        if let Some(dispatcher) = &dispatcher {
            let tick = event.name == "__tick";
            match (dispatcher.0)(event) {
                Ok(node) if tick && node.id == "\0" => return,
                Ok(node) => {
                    let scheme = scheme_of(&node);
                    let changed = snap.with_untracked(|previous| previous != &node);
                    if changed {
                        if let Some(calls) = node.props.get("_surfaceCalls").and_then(|v| v.as_array()) {
                            queue.lock().unwrap().extend(calls.iter().cloned());
                        }
                    }
                    nsh_core::element::batch(|| {
                        let needed = !node.props.contains_key("_surfaceIdle");
                        if polling.get_untracked() != needed { polling.set(needed); }
                        if changed { snap.set(node); }
                        if changed || !tick {
                            renderers::refresh();
                        }
                    });
                    // Only act when the marker changed; don't reset system
                    // appearance every tick.
                    let mut last = last_scheme.lock().ok();
                    let changed = last.as_ref().map_or(true, |g| **g != scheme);
                    if changed {
                        if let Some(g) = last.as_mut() { **g = scheme; }
                        apply_color_scheme(scheme);
                    }
                }
                Err(error) => {
                    // A failing handler might already have enqueued a request.
                    if !polling.get_untracked() { polling.set(true); }
                    eprintln!("{error}");
                }
            }
        }
    });
    // A snapshot may be returned by several ticks before an asynchronous
    // service completes. Execute each request ID once while it is present.
    {
        let sink = sink.clone();
        let owner = nsh_core::element::Owner::current();
        let seen = std::cell::RefCell::new(std::collections::HashSet::new());
        nsh_core::element::effect(move || {
            snap.with(|_| ());
            let calls = std::mem::take(&mut *pending.lock().unwrap());
            let mut seen = seen.borrow_mut();
            for call in calls {
                if let Some(id) = call["id"].as_str() {
                    if seen.insert(id.to_owned()) {
                        // A service can remain pending across many snapshot
                        // updates; its task belongs to the application, not
                        // this repeatedly evaluated effect.
                        owner.run(|| services::dispatch_call(call, sink.clone()));
                    }
                }
            }
            snap.with_untracked(|node| {
                let current = node.props.get("_surfaceCalls").and_then(|v| v.as_array());
                seen.retain(|id: &String| current.is_some_and(|calls| {
                    calls.iter().any(|call| call["id"].as_str() == Some(id.as_str()))
                }));
            });
        });
    }
    // The initial measurement can replace the snapshot. Queue its calls first.
    let scale = screen::observe(snap.read_only(), sink.clone());
    if props.poll {
        let sink = sink.clone();
        // The interval belongs to the effect's owner. Sleeping disposes it;
        // ordinary frames while work is pending do not reset its deadline.
        nsh_core::element::effect(move || {
            if polling.get() {
                let sink = sink.clone();
                nsh_core::element::set_interval(std::time::Duration::from_millis(100), move || {
                    sink(SurfaceEvent { id: String::new(), name: "__tick", value: None });
                });
            }
        });
    }
    nsh_core::element::desktop::window()
        .id("main")
        .content(move || {
            let sink = sink.clone();
            let frame = view().flex_1().bg(move || nsh_base::theme().background);
            let frame = if screen::mobile() {
                frame.app_class(move || screen::padding(snap.read_only()))
            } else {
                frame
            };
            // Apply the transform inside system padding. Inverse layout dimensions
            // keep flex, wrapping and scrolling constrained to the visible area.
            frame.child(view().inline_style(move || screen::content_style(scale.get()))
                .child(render_stable(snap.read_only(), &sink)))
        })
    }
}

/// Parse the same attributes as `<Window>`, rejecting settings NSH would silently drop.
pub fn window_attributes(json: &str) -> Result<nsh_core::desktop::WindowAttributes, String> {
    use nsh_core::desktop::WindowAttributes;

    let value = serde_json::from_str::<serde_json::Value>(json).map_err(|error| error.to_string())?;
    let object = value
        .as_object()
        .ok_or("expected an object of window attributes")?;
    for key in object.keys() {
        if !WindowAttributes::NAMES.contains(&key.as_str()) {
            return Err(format!("unknown window attribute `{key}`"));
        }
    }
    let mut attributes = nsh_core::element::from_json::<WindowAttributes>(&value)
        .map_err(|error| error.to_string())?;
    if attributes.title.as_ref().is_some_and(|s| s.trim().is_empty() || s.contains('\0')) {
        return Err("`title` must be nonempty and contain no NUL bytes".into());
    }
    if !attributes.sanitize() {
        // NSH drops invalid sizes and aspect ratios, but only clears the value of progress.
        let kept = attributes.names();
        if let Some(key) = object.keys().find(|key| !kept.contains(&key.as_str())) {
            return Err(format!("invalid value for `{key}`"));
        }
        return Err("invalid value for `progress`".into());
    }
    if let (Some(Some(min)), Some(Some(max))) = (&attributes.min_size, &attributes.max_size) {
        if min.width.0 > max.width.0 || min.height.0 > max.height.0 {
            return Err("`minSize` cannot exceed `maxSize`".into());
        }
    }
    Ok(attributes)
}

#[test]
fn only_explicitly_idle_apps_without_renderers_may_suspend() {
    let mut snapshot = serde_json::json!({
        "root": {"id":"root", "type":"column", "props":{"_surfaceIdle":true}, "children":[]}
    });
    let suspended = |data: &serde_json::Value| {
        Node::from_snapshot(data).unwrap().props.contains_key("_surfaceIdle")
    };
    assert!(!suspended(&snapshot));
    snapshot["idle"] = true.into();
    assert!(suspended(&snapshot));
    snapshot["root"]["children"] = serde_json::json!([
        {"id":"list", "type":"nsh", "props":{"renderers":["renderItem"]}}
    ]);
    assert!(!suspended(&snapshot));
}

/// Build a NSH [`Root`] rendering the SurfacePHP snapshot JSON.
pub fn root_from_snapshot(snapshot: &serde_json::Value) -> nsh_core::element::Root {
    let node = Node::from_snapshot(snapshot).or_else(|| Node::from_json(snapshot)).unwrap_or_default();
    root_from_node(node)
}

/// Build a NSH [`Root`] rendering a SurfacePHP node tree.
pub fn root_from_node(node: Node) -> nsh_core::element::Root {
    root_with_dispatcher(node, None)
}

pub fn root_with_dispatcher(node: Node, dispatcher: Option<Dispatcher>) -> nsh_core::element::Root {
    nsh_core::element::Root::new::<SurfaceRoot>(move || SurfaceRootProps {
        initial: node.clone(),
        dispatcher: dispatcher.clone(),
        poll: false,
    })
}

pub fn root_with_runtime(node: Node, dispatcher: Dispatcher, scheme: Option<&str>) -> nsh_core::element::Root {
    let root = nsh_core::element::Root::new::<SurfaceRoot>(move || SurfaceRootProps {
        initial: node.clone(),
        dispatcher: Some(dispatcher.clone()),
        poll: true,
    });
    let root = match LINK_HANDLER.get() {
        Some((name, _)) => root.url_schemes([name.clone()]),
        None => root,
    };
    match scheme {
        Some("light") => root.appearance(nsh_core::platform::Appearance::Light),
        Some("dark") => root.appearance(nsh_core::platform::Appearance::Dark),
        _ => root,
    }
}

// ---------------------------------------------------------------------------
// Stable per-node reactive rendering.
//
// Upstream NSH (`nsh-core` `match_child`, pinned rev b799cb0) reconciles
// `dynamic` regions by rebuilding them and never reuses a `Component`
// instance across region re-runs ("a component made again is a new one, as
// in TSX"). Re-rendering the whole SurfacePHP snapshot inside one `dynamic`
// region therefore destroys and recreates every control on each props
// update. A controlled `Slider` rebuilt mid-drag loses its `drag`/`pending`
// gesture state (and `owner`), so a continuous drag dies after the first
// movement; focused `Input`s lose focus; any component-internal state resets.
//
// `render_stable` instead renders **one keyed `each` row per node** keyed by
// (stable node id, kind). A node that keeps its key is *kept* by NSH
// (`RegionElement::Kept` / `NewChild::Kept`): its component instance,
// gesture state, focus and bindings survive; only props that actually
// changed are re-applied through reactive `Prop::bind` / `IntoReactive`
// closures reading the per-node `ReadSignal<Node>`. Structure changes
// (children added/removed/reordered) reconcile per child; a kind change
// recreates only that node. The public PHP snapshot API, stable keys and
// event wiring are unchanged.
// ---------------------------------------------------------------------------

/// Reactive read of `node.props[key]` as `f64`, or `default`.
fn prop_f64_sig(sig: &nsh_core::element::ReadSignal<Node>, key: &str, default: f64) -> f64 {
    sig.with(|n| n.props.get(key).and_then(|v| v.as_f64()).unwrap_or(default))
}

/// Reactive read of `disabled`.
fn disabled_sig(sig: &nsh_core::element::ReadSignal<Node>) -> bool {
    sig.with(|n| n.props.get("disabled").and_then(|v| v.as_bool()).unwrap_or(false))
}

/// Reactive layout class (spacing/padding + class), as `render_with_events`.
fn layout_class_sig(sig: &nsh_core::element::ReadSignal<Node>) -> SharedString {
    sig.with(|n| {
        let class = classes(n);
        let class_present = class.as_deref().map(|c| !c.trim().is_empty()).unwrap_or(false);
        let mut result = String::new();
        for (prop, prefix) in [("spacing", "gap"), ("padding", "p")] {
            if let Some(value) = n.props.get(prop).and_then(|v| v.as_f64()) {
                if value == 0.0 && class_present { continue; }
                result.push_str(&format!("{prefix}-[{value}px] "));
            }
        }
        result.push_str(class.as_deref().unwrap_or_default());
        SharedString::from(result)
    })
}

/// One stable child row per child node, keyed by (id, kind).
fn stable_children(sig: &nsh_core::element::ReadSignal<Node>, sink: &EventSink) -> AnyElement {
    let sig = sig.clone();
    let sink = sink.clone();
    nsh_core::element::each(
        move || sig.with(|n| n.children.to_vec()),
        stable_key,
        move |item, _index| render_stable_node(item, &sink),
    )
}

/// Render `node` as a stable keyed reactive node (see module note above).
/// `sig` is this node's own signal; kept across snapshot updates.
pub fn render_stable(sig: nsh_core::element::ReadSignal<Node>, sink: &EventSink) -> AnyElement {
    // Reactive per-node keyed list of one: stable identity, kind-change reset.
    let sink = sink.clone();
    nsh_core::element::each(
        move || vec![sig.get()],
        stable_key,
        move |item, _index| render_stable_node(item, &sink),
    )
}

fn stable_key(node: &Node) -> (String, String, Option<String>, bool, Option<String>) {
    let generic = matches!(node.kind.as_str(), "nsh" | "Nsh" | "NSH");
    let component = node.props.get("component").and_then(|v| v.as_str());
    let list = generic && component == Some("List");
    let layout = if list {
        let slots: Vec<_> = node.children.iter().filter_map(|child|
            child.props.get("slot").or_else(|| child.props.get("componentSlot"))).collect();
        Some(serde_json::json!([node.props.get("attributes"), node.props.get("events"), slots]).to_string())
    } else if generic {
        Some(nsh_bridge::mount_key(node, component.unwrap_or_default()))
    } else {
        None
    };
    (node.id.clone(), node.kind.clone(),
        component.map(str::to_owned), list, layout)
}

/// Render the body of one stable node row (already inside `each` keying).
fn render_stable_node(sig: nsh_core::element::ReadSignal<Node>, sink: &EventSink) -> AnyElement {
    let kind = sig.with_untracked(|n| n.kind.clone());

    // The bridge binds native props and keyed children to this row's signal.
    if matches!(kind.as_str(), "nsh" | "Nsh" | "NSH") {
        return nsh_bridge::render_stable_nsh(sig, sink);
    }

    let ref_id = sig.with_untracked(|n| n.id.clone());
    match kind.as_str() {
        "text" | "Text" | "label" | "Label" => {
            let class = sig.clone();
            let mut t = nsh_core::element::text({
                let sig = sig.clone();
                move || sig.with(|n| SharedString::from(n.text.clone().unwrap_or_default()))
            })
            .app_class(move || {
                let class = class.with(|n| classes(n));
                theme_text(class)
            });
            // SurfacePHP `fontSize`: native font size in px.
            let sig = sig.clone();
            t = t.inline_style(move || {
                sig.with(|n| n.props.get("fontSize").and_then(|v| v.as_f64()))
                    .and_then(|size| nsh_bridge::json_style(serde_json::json!({ "fontSize": size })))
                    .unwrap_or_default()
            });
            t.surface_ref(&ref_id).into_element()
        }
        // SurfacePHP native vector icon (SVG path in a square view box).
        "icon" | "Icon" => {
            let class = sig.clone();
            let size_sig = sig.clone();
            let src_sig = sig.clone();
            svg(move || {
                src_sig.with(|n| {
                    let path = n.props.get("path").and_then(|v| v.as_str()).unwrap_or_default().to_string();
                    let size = n.props.get("size").and_then(|v| v.as_f64()).unwrap_or(24.0);
                    let view_box = n.props.get("viewBox").and_then(|v| v.as_f64()).unwrap_or(24.0);
                    let markup = format!(
                        "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 {vb} {vb}\" width=\"{w}\" height=\"{w}\"><path d=\"{d}\" fill=\"currentColor\"/></svg>",
                        vb = num_str(view_box),
                        w = num_str(size),
                        d = xml_escape(&path),
                    );
                    nsh_core::element::ImageSrc::svg_markup(&markup)
                })
            })
            .app_class(move || {
                class.with(|n| classes(n)).or_else(|| {
                    let size = size_sig.with(|n| n.props.get("size").and_then(|v| v.as_f64()).unwrap_or(24.0));
                    Some(format!("size-[{size}px]").into())
                })
            })
            .surface_ref(&ref_id).into_element()
        }
        "button" | "Button" => {
            let id = sig.with_untracked(|n| n.id.clone());
            let sink = sink.clone();
            let class = sig.clone();
            let disabled = sig.clone();
            let label = sig.clone();
            let kids_empty = sig.clone();
            let caption = sig.clone();
            let default_class = "bg-blue-600 text-white rounded-md px-4 py-2 hover:bg-blue-700 disabled:opacity-50";
            nsh_base::button()
                .accessibility_label(Prop::bind(move || caption.with(|n| n.text.clone().map(SharedString::from))))
                .disabled(move || disabled_sig(&disabled))
                .app_class(move || class.with(|n| classes(n)).or_else(|| Some(default_class.into())))
                .children([stable_children(&sig, &sink)])
                .child(nsh_core::element::when(
                    move || kids_empty.with(|n| n.children.is_empty()),
                    move || {
                        let label = label.clone();
                        nsh_core::element::text(move || label.with(|n| SharedString::from(n.text.clone().unwrap_or_default())))
                    },
                ))
                .on_press({
                    let sink = sink.clone();
                    move |_: &()| {
                        sink(SurfaceEvent { id: id.clone(), name: "click", value: None });
                    }
                })
                .surface_ref(&ref_id).into_element()
        }
        "checkbox" | "Checkbox" => {
            let id = sig.with_untracked(|n| n.id.clone());
            let sink = sink.clone();
            let class = sig.clone();
            let checked = sig.clone();
            let disabled = sig.clone();
            let child_text = sig.clone();
            let default_class = "flex-row items-center gap-2 text-black dark:text-white";
            nsh_base::checkbox()
                .checked(Prop::bind(move || checked.with(|n| n.props.get("value").and_then(|v| v.as_bool()).unwrap_or(false))))
                .disabled(move || disabled_sig(&disabled))
                .app_class(move || class.with(|n| classes(n)).or_else(|| Some(default_class.into())))
                .indicator_class(Some(SharedString::from("size-5 rounded border border-gray-500 checked:bg-blue-600")))
                .child(nsh_core::element::text(move || child_text.with(|n| SharedString::from(n.text.clone().unwrap_or_default()))))
                .on_change(move |value: &bool| sink(SurfaceEvent { id: id.clone(), name: "change", value: Some((*value).into()) }))
                .surface_ref(&ref_id).into_element()
        }
        "switch" | "Switch" | "toggle" | "Toggle" => {
            let id = sig.with_untracked(|n| n.id.clone());
            let sink = sink.clone();
            let class = sig.clone();
            let checked = sig.clone();
            let disabled = sig.clone();
            nsh_base::switch()
                .checked(Prop::bind(move || checked.with(|n| n.props.get("value").and_then(|v| v.as_bool()).unwrap_or(false))))
                .disabled(move || disabled_sig(&disabled))
                .app_class(move || class.with(|n| classes(n)))
                .track_class(Some(SharedString::from("w-10 h-6 rounded-full bg-gray-500 checked:bg-blue-600 p-1")))
                .thumb_class(Some(SharedString::from("size-4 rounded-full bg-white checked:translate-x-4")))
                .on_change(move |value: &bool| sink(SurfaceEvent { id: id.clone(), name: "change", value: Some((*value).into()) }))
                .surface_ref(&ref_id).into_element()
        }
        "input" | "Input" => {
            let id = sig.with_untracked(|n| n.id.clone());
            let sink = sink.clone();
            let value = sig.clone();
            let placeholder = sig.clone();
            let disabled = sig.clone();
            let class = sig.clone();
            let masked = sig.clone();
            let default_class = "border border-gray-500 rounded-md px-3 py-2 text-black dark:text-white";
            nsh_core::element::input()
                .value(move || value.with(|n| n.props.get("value").and_then(|v| v.as_str()).unwrap_or_default().to_owned()))
                .placeholder(move || placeholder.with(|n| n.props.get("placeholder").and_then(|v| v.as_str()).unwrap_or_default().to_owned()))
                .masked(move || masked.with(|n| n.props.get("masked").and_then(|v| v.as_bool()).unwrap_or(false)))
                .disabled(move || disabled_sig(&disabled))
                .app_class(move || class.with(|n| classes(n)).or_else(|| Some(default_class.into())))
                .on_change(move |value: &str| sink(SurfaceEvent { id: id.clone(), name: "change", value: Some(value.into()) }))
                .surface_ref(&ref_id).into_element()
        }
        "slider" | "Slider" => {
            let id = sig.with_untracked(|n| n.id.clone());
            let sink = sink.clone();
            let class = sig.clone();
            let disabled = sig.clone();
            // Controlled value/min/max/step stay reactive on the *same*
            // slider instance; updates never rebuild the component, so an
            // in-progress drag (`drag`/`pending`/`owner`, keyboard focus)
            // is preserved.
            let value = sig.clone();
            let min = sig.clone();
            let max = sig.clone();
            let step = sig.clone();
            nsh_base::slider()
                .value(Prop::bind(move || Some(nsh_base::SliderValue::Single(prop_f64_sig(&value, "value", 0.0)))))
                .min(Prop::bind(move || prop_f64_sig(&min, "min", 0.0)))
                .max(Prop::bind(move || prop_f64_sig(&max, "max", 100.0)))
                .step(Prop::bind(move || prop_f64_sig(&step, "step", 1.0)))
                .disabled(move || disabled_sig(&disabled))
                .app_class(move || class.with(|n| classes(n)))
                .track_class(Some(SharedString::from("h-6 justify-center")))
                .indicator_class(Some(SharedString::from("h-1.5 rounded-full bg-gray-500")))
                .range_class(Some(SharedString::from("rounded-full bg-blue-600")))
                .thumb_class(Some(SharedString::from("size-4 rounded-full bg-blue-600")))
                .on_change(move |value: &nsh_base::SliderValue| {
                    if let nsh_base::SliderValue::Single(value) = value {
                        sink(SurfaceEvent { id: id.clone(), name: "change", value: Some((*value).into()) });
                    }
                })
                .surface_ref(&ref_id).into_element()
        }
        "progress" | "Progress" => {
            let class = sig.clone();
            let p = sig.clone();
            nsh_base::progress()
                .value(Prop::bind(move || {
                    p.with(|n| {
                        let num = |prop, default| n.props.get(prop).and_then(|v| v.as_f64()).unwrap_or(default);
                        let min = num("min", 0.0);
                        let max = num("max", 100.0);
                        let percent = if max > min { (num("value", min) - min) / (max - min) * 100.0 } else { 0.0 };
                        percent as f32
                    })
                }))
                .app_class(move || class.with(|n| classes(n)))
                .track_class(Some(SharedString::from("h-2 rounded-full bg-gray-500")))
                .indicator_class(Some(SharedString::from("h-full rounded-full bg-blue-600")))
                .surface_ref(&ref_id).into_element()
        }
        "image" | "Image" => {
            // SurfacePHP Image `props.path`; relative paths -> `asset:/<path>`,
            // absolute paths / URLs / asset:/ data: preserved.
            let class = sig.clone();
            let src = sig.clone();
            image(move || {
                let raw = src.with(|n| {
                    n.props.get("src").and_then(|v| v.as_str()).map(str::to_owned)
                        .or_else(|| n.props.get("path").and_then(|v| v.as_str()).map(str::to_owned))
                        .unwrap_or_default()
                });
                nsh_core::element::ImageSrc::from(image_src(&raw))
            })
            .app_class(move || class.with(|n| classes(n)))
            .surface_ref(&ref_id).into_element()
        }
        "scroll" | "Scroll" | "scrollview" | "ScrollView" => {
            let class = sig.clone();
            scroll().app_class(move || class.with(|n| classes(n))).children([stable_children(&sig, &sink)]).surface_ref(&ref_id).into_element()
        }
        // SurfacePHP layout nodes.
        "row" | "Row" => {
            let class = sig.clone();
            view().flex_row().app_class(move || layout_class_sig(&class)).children([stable_children(&sig, &sink)]).surface_ref(&ref_id).into_element()
        }
        "column" | "Column" => {
            let class = sig.clone();
            view().flex_col().app_class(move || layout_class_sig(&class)).children([stable_children(&sig, &sink)]).surface_ref(&ref_id).into_element()
        }
        "spacer" | "Spacer" => {
            // No persistent state; keep construction-time branch in a private
            // region so `size` changes re-apply.
            let sig = sig.clone();
            nsh_core::element::dynamic(move || {
                sig.with(|n| {
                    let class = classes(n);
                    let size = n.props.get("size").and_then(|v| v.as_f64()).unwrap_or(0.0);
                    let v = view().app_class(class);
                    if size > 0.0 {
                        let style = nsh_bridge::json_style(serde_json::json!({ "width": size, "height": size, "flexShrink": 0.0 }));
                        if let Some(style) = style {
                            return v.inline_style(style).surface_ref(&ref_id).into_element();
                        }
                    }
                    v.flex_1().surface_ref(&ref_id).into_element()
                })
            })
        }
        _ => {
            let class = sig.clone();
            view().app_class(move || layout_class_sig(&class)).children([stable_children(&sig, &sink)]).surface_ref(&ref_id).into_element()
        }
    }
}
