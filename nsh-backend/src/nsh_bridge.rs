//! Generic native bridge: render any registered NSH base component from a
//! JSON node, with no JavaScript runtime.
//!
//! A SurfacePHP node of type `nsh` names an upstream NSH component by its
//! exact export name and passes a JSON object of attributes; this module
//! dispatches to the real upstream component, decodes each attribute with
//! NSH's own [`nsh_core::element::PropSpec::decode`], forwards children and
//! named slots, applies native `class`/`style`, and wires every upstream
//! event back to a [`SurfaceEvent`] keyed by the event's static upstream
//! name.
//!
//! # Attribution
//!
//! The [`JsonHost`] JSON adapter here is adapted from upstream NSH
//! `nsh-core/src/element/json_host.rs` (Apache-2.0, Copyright the NSH
//! authors / Longbridge). Full upstream license text: `NSH-LICENSE`
//! (repository root). Pinned NSH commit `7b4d3a743925613d6b709ed111032741c7f49383`.

use std::cell::RefCell;
use std::collections::HashMap;
use std::rc::Rc;
use std::sync::OnceLock;

use nsh_core::element::{
    AnyElement, AnyValue, Component, Element, Event, IntoElement, Interactive, JsHost, JsIn, JsKind,
    JsRaw, ParentElement, PropError, PropKind, Props, SharedString, TsTypes,
};

use crate::{EventSink, Node, SurfaceEvent};
use crate::refs::SurfaceRef;

/// A visible error element (never a silent empty render).
pub fn error_element(message: impl Into<String>) -> AnyElement {
    let message = message.into();
    eprintln!("nsh-backend: {message}");
    nsh_core::element::text(message)
        .app_class(Some(SharedString::from(
            "text-red-600 dark:text-red-400 bg-red-100 dark:bg-red-950 border border-red-500 rounded px-2 py-1 font-mono text-sm".to_string(),
        )))
        .into_element()
}

// ---------------------------------------------------------------------------
// JSON host: a `JsHost` over `serde_json::Value`, no JS runtime.
// ---------------------------------------------------------------------------

#[derive(Default)]
pub(crate) struct JsonHost {
    values: RefCell<Vec<JsonVal>>,
    args: Vec<JsRaw>,
    receiver: Option<JsRaw>,
}

enum JsonVal {
    Undefined,
    Json(serde_json::Value),
}

#[derive(Default)]
struct NativeCallSystem(nsh_core::element::System);

impl JsonHost {
    pub(crate) fn patch(value: &serde_json::Value) -> Result<nsh_core::StylePatch,String> {
        let host = Self::default();
        host.style(host.value(value.clone())).map_err(|e| e.to_string())
    }
    fn with_arguments(args: &[serde_json::Value]) -> Self {
        let host = Self::default();
        let args = args.iter().map(|value| host.value(value.clone())).collect();
        Self { args, ..host }
    }

    pub(crate) fn with_call(args: &[serde_json::Value], receiver: Option<&serde_json::Value>) -> Self {
        let host = Self::with_arguments(args);
        let receiver = receiver.map(|value| host.value(value.clone()));
        Self { receiver, ..host }
    }

    fn put(&self, v: JsonVal) -> JsRaw {
        let mut values = self.values.borrow_mut();
        values.push(v);
        JsRaw([(values.len() - 1) as u64, 0])
    }

    fn value(&self, json: serde_json::Value) -> JsRaw {
        self.put(JsonVal::Json(json))
    }

    fn undefined_raw(&self) -> JsRaw {
        self.put(JsonVal::Undefined)
    }

    pub(crate) fn json_of(&self, v: JsRaw) -> Option<serde_json::Value> {
        match self.values.borrow().get(v.0[0] as usize) {
            Some(JsonVal::Json(j)) => Some(j.clone()),
            _ => None,
        }
    }

    /// Decode `json` for prop `decode`.
    fn decode(&self, decode: nsh_core::element::PropDecode, json: serde_json::Value) -> Result<AnyValue, PropError> {
        let raw = self.value(json);
        decode(JsIn::new(self, raw))
    }

    /// Serialize an event's data as JSON.
    pub(crate) fn event_data_json(&self, owned: nsh_core::element::JsOwned<'_>) -> serde_json::Value {
        let raw = owned.into_raw();
        self.json_of(raw).unwrap_or(serde_json::Value::Null)
    }

    /// Native inline style from a JSON `style` value.
    fn native_style(&self, json: &serde_json::Value) -> Option<nsh_core::element::Style> {
        let raw = self.value(json.clone());
        <nsh_core::element::Style as nsh_core::element::JsValue>::from_js(JsIn::new(self, raw)).ok()
    }
}

impl JsHost for JsonHost {
    fn kind(&self, v: JsRaw) -> JsKind {
        match self.values.borrow().get(v.0[0] as usize) {
            None | Some(JsonVal::Undefined) => JsKind::Undefined,
            Some(JsonVal::Json(j)) => match j {
                serde_json::Value::Object(map) if map.contains_key("$nshCallback") || map.contains_key("$nshFunction") => JsKind::Function,
                serde_json::Value::Null => JsKind::Null,
                serde_json::Value::Bool(_) => JsKind::Bool,
                serde_json::Value::Number(_) => JsKind::Number,
                serde_json::Value::String(_) => JsKind::String,
                serde_json::Value::Array(_) => JsKind::Array,
                serde_json::Value::Object(_) => JsKind::Object,
            },
        }
    }

    fn bool(&self, v: JsRaw) -> Option<bool> {
        self.json_of(v)?.as_bool()
    }

    fn number(&self, v: JsRaw) -> Option<f64> {
        self.json_of(v)?.as_f64()
    }

    fn string(&self, v: JsRaw) -> Option<String> {
        self.json_of(v)?.as_str().map(str::to_owned)
    }

    fn bytes(&self, v: JsRaw) -> Option<Vec<u8>> {
        decode_bytes(&self.json_of(v)?)
    }

    fn len(&self, v: JsRaw) -> Result<Option<usize>, PropError> {
        Ok(self.json_of(v).and_then(|j| j.as_array().map(Vec::len)))
    }

    fn index(&self, v: JsRaw, i: usize) -> Result<JsRaw, PropError> {
        let item = self.json_of(v).and_then(|j| j.get(i).cloned());
        Ok(item.map_or_else(|| self.undefined_raw(), |j| self.value(j)))
    }

    fn field(&self, v: JsRaw, key: &str) -> Result<JsRaw, PropError> {
        let field = self.json_of(v).and_then(|j| j.get(key).cloned());
        Ok(field.map_or_else(|| self.undefined_raw(), |j| self.value(j)))
    }

    fn keys(&self, v: JsRaw) -> Result<Vec<String>, PropError> {
        Ok(match self.json_of(v) {
            Some(serde_json::Value::Object(map)) => map.keys().cloned().collect(),
            _ => Vec::new(),
        })
    }

    fn date(&self, v: JsRaw) -> Option<f64> {
        self.json_of(v)?.get("$date")?.as_f64()
    }

    fn to_json(&self, v: JsRaw) -> Result<serde_json::Value, PropError> {
        Ok(self.json_of(v).unwrap_or(serde_json::Value::Null))
    }

    fn describe(&self, v: JsRaw) -> String {
        match self.values.borrow().get(v.0[0] as usize) {
            None | Some(JsonVal::Undefined) => "undefined".to_owned(),
            Some(JsonVal::Json(j)) => j.to_string(),
        }
    }

    fn style(&self, v: JsRaw) -> Result<nsh_core::StylePatch, PropError> {
        fn walk(value: &serde_json::Value, style: &mut nsh_core::Style, patch: &mut nsh_core::StylePatch) {
            use nsh_core::StyleValue as V;
            match value {
                serde_json::Value::Object(entries) => {
                    for (key, value) in entries {
                        let v = match value {
                            serde_json::Value::Number(n) => V::Number(n.as_f64().unwrap_or(0.0) as f32),
                            serde_json::Value::String(s) => V::Str(s.as_str()),
                            serde_json::Value::Null => V::Null,
                            _ => continue,
                        };
                        let _ = patch.set(style, key, v);
                    }
                }
                serde_json::Value::Array(items) => {
                    for item in items {
                        walk(item, style, patch);
                    }
                }
                _ => {}
            }
        }
        let mut style = nsh_core::Style::default();
        let mut patch = nsh_core::StylePatch::default();
        if let Some(json) = self.json_of(v) {
            walk(&json, &mut style, &mut patch);
        }
        Ok(patch)
    }

    fn node(&self, v: JsRaw) -> Option<nsh_core::NodeId> {
        let value=self.json_of(v)?;
        crate::refs::resolve(value.get("$nshRef")?.as_str()?).ok()?.node()
    }

    fn node_value(&self, id: nsh_core::NodeId) -> JsRaw {
        crate::refs::id_for_node(id)
            .map(|id| self.value(serde_json::json!({"$nshRef": id})))
            .unwrap_or_else(|| self.null())
    }

    fn instance(&self, v: JsRaw) -> Option<Rc<dyn nsh_core::element::ClassInstance>> {
        crate::classes::resolve(&self.json_of(v)?)
    }

    fn callback(&self, v: JsRaw) -> Option<Rc<dyn nsh_core::element::CallbackHandle>> {
        crate::callbacks::resolve(&self.json_of(v)?)
    }

    fn retain(&self, v: JsRaw) -> Option<Rc<dyn nsh_core::element::CallbackHandle>> {
        Some(crate::callbacks::retain(self.json_of(v)?))
    }

    fn free(&self, _v: JsRaw) {}

    fn undefined(&self) -> JsRaw {
        self.undefined_raw()
    }

    fn null(&self) -> JsRaw {
        self.value(serde_json::Value::Null)
    }

    fn new_bool(&self, b: bool) -> JsRaw {
        self.value(serde_json::Value::Bool(b))
    }

    fn new_number(&self, n: f64) -> JsRaw {
        if n.fract() == 0.0 && n.abs() < 2f64.powi(53) {
            return self.value(serde_json::json!(n as i64));
        }
        self.value(serde_json::json!(n))
    }

    fn new_string(&self, s: &str) -> Result<JsRaw, PropError> {
        Ok(self.value(serde_json::Value::String(s.to_owned())))
    }

    fn new_bytes(&self, bytes: &[u8]) -> Result<JsRaw, PropError> {
        Ok(self.value(serde_json::Value::from(bytes.to_vec())))
    }

    fn new_file(&self, data:&nsh_core::ImageData, mime:&str, name:&str,
        last_modified:Option<std::time::SystemTime>) -> Result<JsRaw,PropError> {
        use base64::{Engine, engine::general_purpose::STANDARD};
        Ok(self.value(serde_json::json!({
            "name":name,"mime":mime,"size":data.bytes().len(),
            "lastModified":last_modified.and_then(|t|t.duration_since(std::time::UNIX_EPOCH).ok()).map(|t|t.as_millis()),
            "base64":STANDARD.encode(data.bytes())
        })))
    }

    fn new_blob(&self,data:&nsh_core::ImageData,mime:&str)->Result<JsRaw,PropError> {
        use base64::{Engine, engine::general_purpose::STANDARD};
        Ok(self.value(serde_json::json!({"mime":mime,"size":data.bytes().len(),"base64":STANDARD.encode(data.bytes())})))
    }

    fn new_date(&self, millis: f64) -> Result<JsRaw, PropError> {
        Ok(self.value(serde_json::json!({ "$date": millis })))
    }

    fn new_array(&self, items: Vec<JsRaw>) -> Result<JsRaw, PropError> {
        let items = items.into_iter().map(|i| self.json_of(i).unwrap_or(serde_json::Value::Null)).collect();
        Ok(self.value(serde_json::Value::Array(items)))
    }

    fn new_object(&self) -> Result<JsRaw, PropError> {
        Ok(self.value(serde_json::Value::Object(Default::default())))
    }

    fn set_field(&self, obj: JsRaw, key: &str, value: JsRaw) -> Result<(), PropError> {
        let Some(value) = self.json_of(value) else { return Ok(()) };
        if let Some(JsonVal::Json(serde_json::Value::Object(map))) = self.values.borrow_mut().get_mut(obj.0[0] as usize) {
            map.insert(key.to_owned(), value);
        }
        Ok(())
    }

    fn json(&self, v: &serde_json::Value) -> Result<JsRaw, PropError> {
        Ok(self.value(v.clone()))
    }

    fn wrap(&self, instance: Rc<dyn nsh_core::element::ClassInstance>) -> Result<JsRaw, PropError> {
        crate::classes::store(instance).map(|value| self.value(value)).map_err(PropError)
    }

    fn arg(&self, i: usize) -> JsRaw {
        self.args.get(i).copied().unwrap_or_else(|| self.undefined_raw())
    }

    fn this(&self) -> JsRaw {
        self.receiver.unwrap_or_else(|| self.undefined_raw())
    }

    fn construct(&self, instance: Rc<dyn nsh_core::element::ClassInstance>) -> Result<JsRaw, PropError> {
        self.wrap(instance)
    }

    fn new_function(&self, f: Box<dyn Fn()>) -> Result<JsRaw, PropError> {
        crate::callbacks::store(f).map(|value|self.value(value)).map_err(PropError)
    }

    fn start_task(&self, task: nsh_core::element::TaskStart) {
        nsh_core::element::spawn(async move {
            if let Err(error)=task().await { eprintln!("NSH native task: {error}"); }
        });
    }

    fn system(&self) -> nsh_core::element::System {
        let Some(state)=nsh_core::element::try_global::<NativeCallSystem>() else {
            return Default::default();
        };
        let mut system=state.with_untracked(|state|state.0.clone());
        if let Some(access)=nsh_core::element::access() {
            system.access=access;
        }
        system.data_dir=nsh_core::element::data_dir();
        if let Some(os)=nsh_core::element::try_os(){system.os=os;}
        system
    }

    fn on_cleanup(&self, f: Box<dyn FnOnce()>) -> Box<dyn FnOnce()> {
        let cleanup=Rc::new(RefCell::new(Some(f)));
        let run=cleanup.clone();
        nsh_core::element::cleanup(move || {
            if let Some(f)=run.borrow_mut().take() { f(); }
        });
        Box::new(move || { cleanup.borrow_mut().take(); })
    }
}

// ---------------------------------------------------------------------------
// Component registry.
// ---------------------------------------------------------------------------

struct BuildCtx {
    live: Option<nsh_core::element::ReadSignal<Node>>,
    accessibility: AccessibilityProps,
    attributes: serde_json::Map<String, serde_json::Value>,
    children: Vec<AnyElement>,
    slots: Vec<(&'static str, AnyElement)>,
    class: Option<SharedString>,
    style: Option<nsh_core::element::Style>,
    test_id: Option<String>,
    sink: EventSink,
    id: String,
    renderers: Vec<String>,
    component_ref: bool,
    /// Subscribed event names; `None` = forward all. PHP `props.events`.
    subscribed: Option<Vec<String>>,
}

struct Factory {
    methods: &'static [nsh_core::element::Method],
    build: fn(BuildCtx) -> AnyElement,
    stable: fn(nsh_core::element::ReadSignal<Node>, EventSink) -> AnyElement,
    #[cfg(test)]
    validate_renderers: fn(&[String]) -> Result<(), String>,
}

fn register<C: Component>(name: &'static str) -> (&'static str, Factory) {
    (name, Factory {
        methods: &[],
        build: |ctx| build_component::<C>(ctx, attach_element::<C>),
        stable: |sig, sink| build_stable_component::<C>(sig, sink, attach_element::<C>),
        #[cfg(test)]
        validate_renderers: |names| apply_renderers::<C>(&mut C::Props::initial(), names, "test", &crate::no_events()),
    })
}

fn register_api<C: Component, A: nsh_core::element::Api>(name: &'static str) -> (&'static str, Factory) {
    (name, Factory {
        methods: A::METHODS,
        build: |ctx| build_component::<C>(ctx, crate::refs::attach_component::<C, A>),
        stable: |sig, sink| build_stable_component::<C>(sig, sink, crate::refs::attach_component::<C, A>),
        #[cfg(test)]
        validate_renderers: |names| apply_renderers::<C>(&mut C::Props::initial(), names, "test", &crate::no_events()),
    })
}

type AttachRef<C> = fn(nsh_core::element::ComponentElement<C>, &str, bool)
    -> Result<nsh_core::element::ComponentElement<C>, String>;

fn attach_element<C: Component>(
    element: nsh_core::element::ComponentElement<C>, id: &str, component_ref: bool,
) -> Result<nsh_core::element::ComponentElement<C>, String> {
    if component_ref {
        return Err(format!("NSH component '{}' has no component API", prop_component_name::<C>()));
    }
    Ok(element.surface_ref(id))
}

pub(crate) fn call_component_method<A: nsh_core::element::Api>(
    api: &A, name: &str, args: &[serde_json::Value],
) -> Result<serde_json::Value, String> {
    let method = A::METHODS.iter().find(|method| method.name == name)
        .ok_or_else(|| format!("Unknown NSH component method '{name}'"))?;
    let host = JsonHost::with_arguments(args);
    let call = (method.call)(&host).map_err(|error| error.to_string())?;
    let value = call(api).ok_or("NSH component API type mismatch")?
        .map_err(|error| error.to_string())?;
    let value = value.to_js_value(&host).map_err(|error| error.to_string())?;
    Ok(host.event_data_json(value))
}

fn prop_component_name<C: Component>() -> &'static str {
    let n = std::any::type_name::<C>();
    n.rsplit("::").next().unwrap_or(n)
}

fn apply_component_attributes<C: Component>(
    props: &mut C::Props,
    attributes: &serde_json::Map<String, serde_json::Value>,
) -> Result<Vec<String>, String> {
    let spec_props = C::Props::spec(&mut TsTypes::default());
    let host = JsonHost::default();
    let mut applied = Vec::new();

    for (key, value) in attributes {
        // `class`/`children`/`style` are host props, handled separately.
        if key == "class" || key == "className" || key == "children" || key == "style" || key == "testID" || key == "testId" || key == "animations" {
            continue;
        }
        // `on*` keys name event handlers; events are forwarded regardless,
        // and PHP callbacks cannot cross into native code.
        if key.starts_with("on") && key.len() > 2 {
            continue;
        }
        let prop = match spec_props.iter().find(|p| p.name == key) {
            Some(p) => p,
            None => return Err(format!("nsh: `{}` has no prop `{key}`", prop_component_name::<C>())),
        };
        match prop.kind {
            PropKind::Value => match prop.decode {
                Some(decode) => match host.decode(decode, value.clone()) {
                    Ok(any) => {
                        if let Err(e) = props.set(key, Some(any)) {
                            return Err(format!("nsh: `{}` prop `{key}`: {}", prop_component_name::<C>(), e.0));
                        }
                        applied.push(key.clone());
                    }
                    Err(e) => return Err(format!("nsh: `{}` prop `{key}`: {}", prop_component_name::<C>(), e.0)),
                },
                None => {
                    if let Err(e) = props.set(key, None) {
                        return Err(format!("nsh: `{}` prop `{key}`: {}", prop_component_name::<C>(), e.0));
                    }
                }
            },
            // Slot content arrives as children with a slot marker; a JSON
            // value cannot be rendered content.
            PropKind::Slot => {}
            // Render-function props cannot be satisfied from JSON without a
            // callback; reject visibly rather than silently ignore.
            PropKind::Renderer => {
                return Err(format!("nsh: `{}` prop `{key}` needs a render callback (unsupported from JSON)", prop_component_name::<C>()));
            }
            // Virtualized rows are not expressible from plain JSON.
            PropKind::Items => {
                return Err(format!("nsh: `{}` prop `{key}` needs virtualized rows (unsupported from JSON)", prop_component_name::<C>()));
            }
            PropKind::Children => {}
        }
    }
    Ok(applied)
}

fn renderer_names(node: &Node) -> Vec<String> {
    node.props.get("renderers").and_then(|value| value.as_array())
        .into_iter().flatten().filter_map(|value| value.as_str().map(str::to_owned)).collect()
}

fn apply_renderers<C: Component>(
    props: &mut C::Props, names: &[String], id: &str, sink: &EventSink,
) -> Result<(), String> {
    let component = prop_component_name::<C>();
    let spec = C::Props::spec(&mut TsTypes::default());
    for name in names {
        if !spec.iter().any(|prop| prop.name == name && prop.kind == PropKind::Renderer) {
            return Err(format!("NSH component '{component}' has no renderer '{name}'"));
        }
        let value = crate::renderers::value(component, name, id, sink)?;
        props.set(name, Some(value)).map_err(|error| error.to_string())?;
    }
    Ok(())
}

fn build_component<C: Component>(ctx: BuildCtx, attach_ref: AttachRef<C>) -> AnyElement {
    let mut props = C::Props::initial();
    if let Err(error) = apply_component_attributes::<C>(&mut props, &ctx.attributes) {
        return error_element(error);
    }
    if let Err(error) = apply_renderers::<C>(&mut props, &ctx.renderers, &ctx.id, &ctx.sink) {
        return error_element(error);
    }
    let mut el = match attach_ref(C::element(props), &ctx.id, ctx.component_ref) {
        Ok(element) => element,
        Err(error) => return error_element(error),
    };
    el = match crate::animations::bind(el, ctx.attributes.get("animations")) {
        Ok(element) => element,
        Err(error) => return error_element(error),
    };

    for (slot, content) in ctx.slots {
        el = el.fill(slot, content);
    }
    el = el.children(ctx.children);

    if let Some(class) = &ctx.class {
        el = el.app_class(Some(class.clone()));
    }
    if let Some(style) = ctx.style {
        el = el.inline_style(style);
    }
    el = el.key(ctx.id.clone());
    // Default testID to the stable node id.
    el = el.test_id(ctx.test_id.as_deref().unwrap_or(&ctx.id));

    let sink = ctx.sink.clone();
    let id = ctx.id.clone();
    let subscribed = ctx.subscribed;
    el.on_event(move |event: &C::Event| {
        // Emit only subscribed events when `props.events` is provided.
        if let Some(list) = &subscribed {
            if !list.iter().any(|n| n == event.name()) {
                return;
            }
        }
        // A fresh JsonHost per event: no retained, growing arena.
        let event_host = JsonHost::default();
        let value = match event.data_js(&event_host) {
            Ok(owned) => event_host.event_data_json(owned),
            Err(_) => serde_json::Value::Null,
        };
        sink(SurfaceEvent { id: id.clone(), name: event.name(), value: Some(value) });
    })
    .into_element()
}

fn build_stable_component<C: Component>(
    sig: nsh_core::element::ReadSignal<Node>,
    sink: EventSink,
    attach_ref: AttachRef<C>,
) -> AnyElement {
    let initial = sig.get_untracked();
    let attributes = initial.props.get("attributes").and_then(|v| v.as_object()).cloned().unwrap_or_default();
    let mut props = C::Props::initial();
    let applied = match apply_component_attributes::<C>(&mut props, &attributes) {
        Ok(applied) => applied,
        Err(error) => return error_element(error),
    };
    if let Err(error) = apply_renderers::<C>(&mut props, &renderer_names(&initial), &initial.id, &sink) {
        return error_element(error);
    }
    // The held prop handles are shared with the mounted component. Updating
    // them preserves its owner, focus and in-progress gestures.
    let props = props.held();
    let state = RefCell::new((props.clone(), applied));
    let update = sig.clone();
    nsh_core::element::effect(move || {
        let attributes = update.with(|node| node.props.get("attributes").and_then(|v| v.as_object()).cloned().unwrap_or_default());
        let mut state = state.borrow_mut();
        let previous = state.1.clone();
        for key in previous.iter().filter(|name| !attributes.contains_key(*name)) {
            if let Err(error) = state.0.set(key, None) { eprintln!("{error}"); }
        }
        match apply_component_attributes::<C>(&mut state.0, &attributes) {
            Ok(applied) => state.1 = applied,
            Err(error) => eprintln!("{error}"),
        }
    });
    let class = sig.clone();
    let style = sig.clone();
    let test_id = attributes.get("testID")
        .or_else(|| attributes.get("testId"))
        .or_else(|| initial.props.get("testID"))
        .and_then(|v| v.as_str())
        .map(str::to_owned)
        .or_else(|| data_string(&initial, "testid"))
        .or_else(|| data_string(&initial, "test-id"))
        .or_else(|| data_string(&initial, "testID"))
        .unwrap_or_else(|| initial.id.clone());
    let id = initial.id;
    let component_ref = initial.props.get("componentRef").and_then(|v| v.as_bool()).unwrap_or(false);
    let element = match attach_ref(C::element(props), &id, component_ref) {
        Ok(element) => element,
        Err(error) => return error_element(error),
    };
    let element = match crate::animations::bind(element, attributes.get("animations")) {
        Ok(element) => element,
        Err(error) => return error_element(error),
    };
    let (children, slots) = live_children(sig, &sink);
    let mut element = element.children(children);
    for (name, content) in slots {
        element = element.fill(name, content);
    }
    element
        .key(id.clone())
        .test_id(test_id.as_str())
        .app_class(move || class.with(|node| node.props.get("class").and_then(|v| v.as_str()).map(|s| SharedString::from(s.to_owned()))))
        .inline_style(move || style.with(|node| {
            node.props.get("attributes").and_then(|attrs| attrs.get("style"))
                .or_else(|| node.props.get("style")).cloned().and_then(json_style).unwrap_or_default()
        }))
        .on_event(move |event: &C::Event| {
            let subscribed = sig.with_untracked(|node| {
                node.props.get("events").and_then(|v| v.as_array()).is_none_or(|list| list.iter().any(|name| name.as_str() == Some(event.name())))
            });
            if subscribed {
                let host = JsonHost::default();
                let value = event.data_js(&host).map(|owned| host.event_data_json(owned)).ok();
                sink(SurfaceEvent { id: id.clone(), name: event.name(), value });
            }
        })
        .into_element()
}

fn slot_of(node: &Node, slots: &[&'static str]) -> Option<&'static str> {
    let key = node.props.get("slot").or_else(|| node.props.get("componentSlot"))?.as_str()?;
    slots.iter().copied().find(|name| *name == key)
}

// Only construction-time bindings enter the key. Child content and reactive
// attributes can change while the same native owner remains mounted.
pub(crate) fn mount_key(node: &Node, component: &str) -> String {
    let names = slot_names(component);
    let slots: std::collections::BTreeSet<_> = node.children.iter().filter(|_| component != "Window")
        .map(|child| slot_of(child, &names)).collect();
    let attrs = node.props.get("attributes");
    let mut key = serde_json::json!([slots, node.props.get("renderers"), node.props.get("componentRef"),
        attrs.and_then(|a| a.get("animations")), attrs.and_then(|a| a.get("testID").or_else(|| a.get("testId"))),
        node.props.get("testID"), node.props.get("data")]);
    if CORE_PRIMITIVES.contains(&component) {
        let mut fixed = attrs.and_then(|v| v.as_object()).cloned().unwrap_or_default();
        fixed.remove("style");
        if component == "Window" {
            fixed.remove("open");
            if fixed.contains_key("title") {
                fixed.insert("title".into(), true.into());
            }
        }
        if component == "Input" && fixed.contains_key("value") {
            fixed.insert("value".into(), true.into());
        }
        key = serde_json::json!([key, fixed, node.props.get("events")]);
    }
    key.to_string()
}

fn live_children(sig: nsh_core::element::ReadSignal<Node>, sink: &EventSink)
    -> (Vec<AnyElement>, Vec<(&'static str, AnyElement)>)
{
    let initial = sig.get_untracked();
    let names = slot_names(initial.props["component"].as_str().unwrap_or_default());
    let group = |wanted: Option<&'static str>| {
        let (names, sink) = (names.clone(), sink.clone());
        nsh_core::element::each(
            move || sig.with(|n| n.children.iter().filter(|c| slot_of(c, &names) == wanted)
                .cloned().collect::<Vec<_>>()),
            crate::stable_key,
            move |child, _| crate::render_stable_node(child, &sink),
        )
    };
    let slots = names.iter().copied().filter(|name| initial.children.iter()
        .any(|c| slot_of(c, &names) == Some(*name)))
        .map(|name| (name, group(Some(name)))).collect();
    let children = if initial.children.iter().any(|c| slot_of(c, &names).is_none()) {
        vec![group(None)]
    } else { vec![] };
    (children, slots)
}

pub(crate) fn render_stable_nsh(sig: nsh_core::element::ReadSignal<Node>, sink: &EventSink) -> AnyElement {
    let node = sig.get_untracked();
    if node.props.get("component").and_then(|v| v.as_str()) == Some("List") {
        if node.props.get("componentRef").and_then(|v| v.as_bool()) == Some(true) {
            return error_element("NSH List uses an ElementRef");
        }
        return crate::lists::render(sig, sink);
    }
    if let Some(name) = node.props.get("component").and_then(|v| v.as_str()) {
        if CORE_PRIMITIVES.contains(&name) {
            return render_bound(&node, sink, Some(sig));
        }
        if let Some(factory) = registry().get(name) {
            return (factory.stable)(sig, sink.clone());
        }
    }
    let sink = sink.clone();
    nsh_core::element::dynamic(move || render_nsh(&sig.get(), &sink))
}

/// Build the full `nsh/base` component registry, keyed by exact export name.
fn registry() -> &'static HashMap<&'static str, Factory> {
    static REGISTRY: OnceLock<HashMap<&'static str, Factory>> = OnceLock::new();
    REGISTRY.get_or_init(|| {
        let mut map = HashMap::new();
        macro_rules! reg {
            ($name:literal, $c:ty) => {{
                let (k, v) = register::<$c>($name);
                map.insert(k, v);
            }};
        }
        macro_rules! reg_api {
            ($name:literal, $component:ty, $api:ty) => {{
                let (k, v) = register_api::<$component, $api>($name);
                map.insert(k, v);
            }};
        }
        reg!("Accordion", nsh_base::Accordion);
        reg!("AccordionHeader", nsh_base::AccordionHeader);
        reg!("AccordionItem", nsh_base::AccordionItem);
        reg!("AccordionPanel", nsh_base::AccordionPanel);
        reg!("AccordionTrigger", nsh_base::AccordionTrigger);
        reg!("Avatar", nsh_base::Avatar);
        reg!("AvatarGroup", nsh_base::AvatarGroup);
        reg!("Button", nsh_base::Button);
        reg!("Calendar", nsh_base::Calendar);
        reg!("Carousel", nsh_base::Carousel);
        reg!("CarouselContent", nsh_base::CarouselContent);
        reg!("CarouselItem", nsh_base::CarouselItem);
        reg!("CarouselNext", nsh_base::CarouselNext);
        reg!("CarouselPagination", nsh_base::CarouselPagination);
        reg!("CarouselPaginationItem", nsh_base::CarouselPaginationItem);
        reg!("CarouselPrevious", nsh_base::CarouselPrevious);
        reg!("Checkbox", nsh_base::Checkbox);
        reg!("Collapsible", nsh_base::Collapsible);
        reg!("ColorArea", nsh_base::ColorArea);
        reg!("ColorEyeDropper", nsh_base::ColorEyeDropper);
        reg!("ColorField", nsh_base::ColorField);
        reg!("ColorPicker", nsh_base::ColorPicker);
        reg!("ColorSlider", nsh_base::ColorSlider);
        reg!("ColorSwatch", nsh_base::ColorSwatch);
        reg_api!("Combobox", nsh_base::Combobox, nsh_base::ComboboxApi);
        reg_api!("Command", nsh_base::Command, nsh_base::CommandApi);
        reg!("ContextMenu", nsh_base::ContextMenu);
        reg_api!("DataTable", nsh_base::DataTable, nsh_base::DataTableApi);
        reg!("DatePicker", nsh_base::DatePicker);
        #[cfg(feature = "editor")]
        reg_api!("DiffView", nsh_base::DiffView, nsh_base::DiffViewApi);
        reg_api!("DockArea", nsh_base::DockArea, nsh_base::dock::DockAreaApi);
        #[cfg(feature = "editor")]
        reg_api!("Editor", nsh_base::Editor, nsh_base::EditorApi);
        reg!("HoverCard", nsh_base::HoverCard);
        reg!("Link", nsh_base::Link);
        reg!("Menu", nsh_base::Menu);
        reg!("MenuBar", nsh_base::MenuBar);
        reg!("MenuButton", nsh_base::MenuButton);
        reg!("MenuItem", nsh_base::MenuItem);
        reg!("MenuSeparator", nsh_base::MenuSeparator);
        reg_api!("NumberInput", nsh_base::NumberInput, nsh_base::NumberInputApi);
        reg_api!("OtpInput", nsh_base::OtpInput, nsh_base::OtpInputApi);
        reg!("Pagination", nsh_base::Pagination);
        reg!("Popover", nsh_base::Popover);
        reg!("Progress", nsh_base::Progress);
        reg!("Radio", nsh_base::Radio);
        reg!("RadioGroup", nsh_base::RadioGroup);
        reg!("ResizablePanel", nsh_base::ResizablePanel);
        reg!("ResizablePanelGroup", nsh_base::ResizablePanelGroup);
        #[cfg(feature = "rich-editor")]
        reg_api!("RichEditor", nsh_base::rich_editor::view::RichEditor, nsh_base::rich_editor::view::RichEditorApi);
        reg!("Scrollbar", nsh_base::Scrollbar);
        reg!("Select", nsh_base::Select);
        reg!("Sheet", nsh_base::Sheet);
        reg!("ShortcutInput", nsh_base::ShortcutInput);
        reg_api!("Slider", nsh_base::Slider, nsh_base::SliderApi);
        reg!("SplitView", nsh_base::SplitView);
        reg!("Submenu", nsh_base::Submenu);
        reg!("Switch", nsh_base::Switch);
        reg!("Tab", nsh_base::Tab);
        reg!("Table", nsh_base::Table);
        reg!("TableBody", nsh_base::TableBody);
        reg!("TableCaption", nsh_base::TableCaption);
        reg!("TableCell", nsh_base::TableCell);
        reg!("TableFooter", nsh_base::TableFooter);
        reg!("TableHead", nsh_base::TableHead);
        reg!("TableHeader", nsh_base::TableHeader);
        reg!("TableRow", nsh_base::TableRow);
        reg!("Tabs", nsh_base::Tabs);
        #[cfg(feature = "terminal")]
        reg_api!("Terminal", nsh_base::Terminal, nsh_base::TerminalApi);
        reg_api!("TextView", nsh_base::TextView, nsh_base::TextViewApi);
        reg!("TimeField", nsh_base::TimeField);
        reg!("TitleBar", nsh_base::TitleBar);
        reg!("Toast", nsh_base::Toast);
        reg!("ToastStack", nsh_base::ToastStack);
        reg!("Toggle", nsh_base::Toggle);
        reg!("ToggleGroup", nsh_base::ToggleGroup);
        reg!("Toolbar", nsh_base::Toolbar);
        reg!("ToolbarGroup", nsh_base::ToolbarGroup);
        reg!("ToolbarSeparator", nsh_base::ToolbarSeparator);
        reg!("Tooltip", nsh_base::Tooltip);
        reg_api!("Tree", nsh_base::Tree, nsh_base::TreeApi);
        #[cfg(feature = "emoji-picker")]
        reg_api!("EmojiPicker", nsh_base::EmojiPicker, nsh_base::EmojiPickerApi);
        // nsh/base/plot components.
        #[cfg(feature = "charts")]
        {
            reg!("Plot", nsh_base::plot::Plot);
            reg!("PlotAppearScope", nsh_base::plot::PlotAppearScope);
            reg!("Line", nsh_base::plot::Line);
            reg!("Area", nsh_base::plot::Area);
            reg!("Bar", nsh_base::plot::Bar);
            reg!("Rule", nsh_base::plot::Rule);
            reg!("Dot", nsh_base::plot::Dot);
            reg!("Cell", nsh_base::plot::Cell);
            reg!("Grid", nsh_base::plot::Grid);
            reg!("Pie", nsh_base::plot::Pie);
            reg!("Arc", nsh_base::plot::Arc);
            reg!("RadialLine", nsh_base::plot::RadialLine);
            reg!("RadialGrid", nsh_base::plot::RadialGrid);
            reg!("PlotAxis", nsh_base::plot::PlotAxis);
            reg!("PlotLabel", nsh_base::plot::PlotLabel);
            reg!("Sankey", nsh_base::plot::Sankey);
            reg!("Treemap", nsh_base::plot::Treemap);
        }
        #[cfg(feature = "photos")]
        reg_api!("PhotosPicker", nsh_extra::photos::PhotosPicker, nsh_extra::photos::PhotosPickerApi);
        reg!("TabBar", nsh_core::mobile::TabBar);
        map
    })
}

/// JSON catalog of every registered component: prop names, slot names,
/// event names (no TypeScript text), for PHP-side inspection.
pub fn component_catalog() -> serde_json::Value {
    // Flatten upstream specs across `Registry::sets` (incl. `nsh/base/plot`).
    let mut upstream: Vec<_> = nsh_base::registry().sets().iter().flat_map(|r| r.specs()).collect();
    let mut extra = nsh_core::element::Registry::ui_set("surface/native-catalog");
    #[cfg(feature = "photos")]
    extra.register::<nsh_extra::photos::PhotosPicker>();
    extra.register::<nsh_core::mobile::TabBar>();
    upstream.extend(extra.specs());
    let mut out = Vec::new();
    for name in component_names() {
        if CORE_PRIMITIVES.contains(&name) {
            let mut props = primitive_props(name).to_vec();
            props.extend_from_slice(if name == "List" { &["testID"] } else if name == "Window" { &["testID","style"] } else { COMMON_PRIMITIVE_PROPS });
            props.extend(crate::host::props(name));
            props.sort_unstable();
            props.dedup();
            let mut events = primitive_events(name);
            if name != "Window" { events.extend_from_slice(crate::host::RESPONDER_EVENTS); }
            events.extend(crate::host::events(name).map(|(_,key)| key));
            events.sort_unstable();
            events.dedup();
            out.push(serde_json::json!({
                "name": name,
                "kind": "core-primitive",
                "props": props.iter().map(|name| serde_json::json!({"name": name, "kind": "value", "optional": true})).collect::<Vec<_>>(),
                "slots": slot_names(name),
                "events": events,
                "methods": [],
            }));
            continue;
        }
        // find upstream spec by export
        let spec = upstream.iter().find(|s| s.export == name);
        match spec {
            Some(spec) => {
                let props: Vec<_> = spec.props.iter().map(|p| serde_json::json!({
                    "name": p.name,
                    "kind": prop_kind_str(&p.kind),
                    "optional": p.optional,
                })).collect();
                let slots: Vec<_> = spec.slots().collect();
                let events: Vec<_> = spec.events.iter().map(|e| e.name).collect();
                let methods: Vec<_> = spec.methods.iter()
                    .filter(|method| registry()[name].methods.iter().any(|entry| entry.name == method.name))
                    .map(|method| serde_json::json!({
                    "name": method.name, "returns": method.returns,
                    "parameters": method.params.iter().map(|(name, kind, optional)| serde_json::json!({
                        "name": name, "type": kind, "optional": optional
                    })).collect::<Vec<_>>(),
                })).collect();
                out.push(serde_json::json!({
                    "name": name,
                    "kind": match name { "PhotosPicker" => "nsh-extra", "TabBar" => "nsh-mobile", _ => "nsh-base" },
                    "props": props,
                    "slots": slots,
                    "events": events,
                    "methods": methods,
                }));
            }
            None => out.push(serde_json::json!({
                "name": name, "kind": "nsh-base", "props": [], "slots": [], "events": [], "methods": [],
            })),
        }
    }
    serde_json::Value::Array(out)
}

#[cfg(test)]
#[test]
fn all_registered_renderer_props_accept_the_native_rust_type() {
    let runtime = nsh_core::element::Runtime::default();
    let _entered = runtime.enter();
    let catalog = component_catalog();
    let mut count = 0;
    for component in catalog.as_array().unwrap() {
        let name = component["name"].as_str().unwrap();
        let renderers: Vec<_> = component["props"].as_array().unwrap().iter()
            .filter(|prop| prop["kind"] == "renderer")
            .map(|prop| prop["name"].as_str().unwrap().to_owned()).collect();
        if !renderers.is_empty() {
            (registry()[name].validate_renderers)(&renderers)
                .unwrap_or_else(|error| panic!("{name}: {error}"));
            count += renderers.len();
        }
    }
    assert_eq!(count, 39);
}

fn prop_kind_str(kind: &PropKind) -> &'static str {
    match kind {
        PropKind::Value => "value",
        PropKind::Renderer => "renderer",
        PropKind::Slot => "slot",
        PropKind::Children => "children",
        PropKind::Items => "items",
    }
}

/// Names of all registered NSH components.
pub fn component_names() -> Vec<&'static str> {
    let mut names: Vec<_> = registry().keys().copied().collect();
    names.extend(CORE_PRIMITIVES.iter().copied());
    names.sort_unstable();
    names.dedup();
    names
}

/// Native inline style from arbitrary JSON (React-Native names).
pub fn json_style(json: serde_json::Value) -> Option<nsh_core::element::Style> {
    JsonHost::default().native_style(&json)
}

pub(crate) fn decode_bytes(value: &serde_json::Value) -> Option<Vec<u8>> {
    use base64::{Engine, engine::general_purpose::STANDARD};
    if let Some(bytes) = value.get("base64").and_then(|v| v.as_str()) {
        return STANDARD.decode(bytes).ok();
    }
    value.as_array()?.iter().map(|n| n.as_u64().and_then(|n| u8::try_from(n).ok())).collect()
}

pub(crate) fn native_json<T: nsh_core::element::JsValue>(value: &T) -> Result<serde_json::Value, String> {
    let host = JsonHost::default();
    let encoded = value.to_js(&host).map_err(|error| error.to_string())?;
    Ok(host.event_data_json(encoded))
}

/// Slot names for a registered component.
fn slot_names(component: &str) -> Vec<&'static str> {
    match component {
        "NavPage" => return vec!["header", "headerLeft", "headerRight", "headerTitle"],
        "View" => return vec!["dragPreview"],
        "List" => return vec!["header", "footer", "empty"],
        _ => {}
    }
    // Cache slot names once; don't construct the whole registry per render.
    static SLOTS: OnceLock<HashMap<String, Vec<&'static str>>> = OnceLock::new();
    let cache = SLOTS.get_or_init(|| {
        let mut map = HashMap::new();
        for set in nsh_base::registry().sets() {
            for spec in set.specs() {
                let slots: Vec<&'static str> = spec.slots().collect();
                map.insert(spec.export.clone(), slots);
            }
        }
        map
    });
    cache.get(component).cloned().unwrap_or_default()
}

/// Native `data` attributes on a SurfacePHP node.
fn node_data(node: &Node) -> serde_json::Map<String, serde_json::Value> {
    node.props
        .get("data")
        .and_then(|v| v.as_object())
        .cloned()
        .unwrap_or_default()
}

/// Read a native data attribute (`data-*`, key without `data-`).
fn data_string(node: &Node, key: &str) -> Option<String> {
    let data = node_data(node);
    let v = data.get(key).or_else(|| data.get(format!("data-{key}").as_str()))?;
    match v {
        serde_json::Value::String(s) => Some(s.clone()),
        serde_json::Value::Bool(b) => Some(b.to_string()),
        serde_json::Value::Number(n) => Some(n.to_string()),
        _ => None,
    }
}


// ---------------------------------------------------------------------------
// nsh-core host primitives (not `Component`s): View/Text/Input/Scroll/Svg/...
// ---------------------------------------------------------------------------

/// Core host primitive names handled outside the `Component` registry.
pub const CORE_PRIMITIVES: &[&str] = &[
    "View", "Text", "Input", "Scroll", "Svg", "WebView", "Video", "Image",
    "Dialog", "Overlay", "Window", "NavStack",
    "NavPage", "GpuView", "ShaderView", "Native", "InputAccessoryView", "List", "Canvas",
    "ShaderEffect", "ShaderTransition", "ScreenEffect", "ScreenTransition",
];

fn primitive_events(component: &str) -> Vec<&'static str> {
    if component == "List" {
        return vec!["scroll", "loadMore", "loadMoreAtStart", "viewableItemsChange"];
    }
    let mut events = match component {
        "View" => vec!["backProgress","backPress","key","host","quitRequest","reopen","lastWindowClosed"],
        "Input" => vec!["change", "submit", "keyPress", "selectionChange", "caretMove",
            "compositionChange", "contentSizeChange"],
        "Scroll" => vec!["scroll"],
        "WebView" => vec!["load", "error", "message", "processTerminated", "unavailable", "download", "downloadPending", "resourceRequest"],
        "Video" => vec!["loadStart", "load", "progress", "end", "buffer", "error"],
        "Image" => vec!["loadStart", "load", "loadEnd", "error", "progress"],
        "Native" => vec!["native"],
        "GpuView" => vec!["native", "error"],
        "Dialog" => vec!["cancel", "open", "close"],
        "Overlay" => vec!["hintShow", "hintHide"],
        "NavPage" => vec!["backPress", "dismiss", "transitionStart", "transitionEnd", "gestureCancel"],
        "Window" => return vec!["openChange", "closePress"],
        _ => vec![],
    };
    events.extend(["press", "pressDown", "pressUp", "focus", "blur", "auxClick",
        "dragEnter", "dragOver", "dragLeave", "drop"]);
    events
}

const COMMON_PRIMITIVE_PROPS: &[&str] = &["style", "testID", "disabled", "focusable", "animations",
    "dragValue", "canDrop", "accessible", "accessibilityLabel", "accessibilityHint", "accessibilityElementsHidden",
    "accessibilityRole", "accessibilityState", "accessibilityLiveRegion", "accessibilityDescription"];

#[derive(Default)]
struct AccessibilityProps {
    role: Option<nsh_core::AccessibilityRole>,
    state: Option<nsh_core::AccessibilityState>,
    live: Option<nsh_core::LiveRegion>,
}

fn accessibility_props(attrs: &serde_json::Map<String, serde_json::Value>) -> Result<AccessibilityProps, String> {
    use nsh_core::{AccessibilityCurrent as Current, AccessibilityState, Checked};
    use serde_json::Value;
    let mut props = AccessibilityProps::default();
    if let Some(role) = attrs.get("accessibilityRole") {
        props.role = Some(nsh_core::element::from_json(role).map_err(|e| e.to_string())?);
    }
    if let Some(live) = attrs.get("accessibilityLiveRegion") {
        props.live = Some(nsh_core::element::from_json(live).map_err(|e| e.to_string())?);
    }
    if let Some(value) = attrs.get("accessibilityState") {
        let mut state = AccessibilityState::default();
        for (key, value) in value.as_object().ok_or("Expected accessibilityState object")? {
            let flag = || value.as_bool().ok_or_else(|| format!("Expected boolean for {key}"));
            match key.as_str() {
                "disabled" => state.disabled = flag()?,
                "selected" => state.selected = flag()?,
                "expanded" => state.expanded = Some(flag()?),
                "busy" => state.busy = flag()?,
                "invalid" => state.invalid = flag()?,
                "hasPopup" => state.has_popup = flag()?,
                "checked" | "pressed" => {
                    let checked = match value {
                        Value::Bool(true) => Checked::True,
                        Value::Bool(false) => Checked::False,
                        _ if value == "mixed" => Checked::Mixed,
                        _ => return Err(format!("Expected boolean or mixed for {key}")),
                    };
                    if key == "checked" { state.checked = Some(checked); } else { state.pressed = Some(checked); }
                }
                "current" => state.current = match value.as_str() {
                    Some("page") => Some(Current::Page),
                    Some("step") => Some(Current::Step),
                    Some("location") => Some(Current::Location),
                    Some("date") => Some(Current::Date),
                    Some("time") => Some(Current::Time),
                    _ => flag()?.then_some(Current::True),
                },
                _ => return Err(format!("Unknown accessibility state {key}")),
            }
        }
        props.state = Some(state);
    }
    Ok(props)
}

fn primitive_props(component: &str) -> &'static [&'static str] {
    match component {
        "View" => &["sharedElement", "sharedBounds","keyBindings","hostEvents"],
        "Text" => &["text", "value"],
        "Input" => &["value", "defaultValue", "maxLength", "selectedRange", "inputAccessoryViewID",
            "placeholder", "masked", "multiline", "readonly", "autoFocus", "selectTextOnFocus", "caret", "autoCapitalize", "autoCorrect", "autoFill", "keyboardType", "returnKeyType", "submitBehavior","caretColor","selectionColor","placeholderColor"],
        "Scroll" => &["horizontal", "scrollbar", "zoom", "zoomable", "centerContent", "bouncesZoom", "fadingEdgeLength"],
        "Svg" | "Image" => &["src", "path"],
        "WebView" => &["url", "src", "html", "baseUrl", "javaScriptEnabled", "scrollable", "userAgent", "allowOrigin", "allowNavigation", "injectedJavaScript", "injectedJavaScriptBeforeContent", "incognito", "zoomable", "urlSchemes"],
        "Video" => &["url", "src", "poster", "paused", "muted", "volume", "rate", "repeat", "controls", "progressInterval", "audioSession"],
        "NavPage" => &["title", "animation", "headerVisible", "headerLargeTitle", "headerTransparent",
            "headerBackgroundOnScroll", "headerShadowVisible", "headerTitleAlign", "headerBackVisible",
            "headerBackTitle", "headerLeftSymbol", "headerRightSymbol", "headerStyle",
            "supportedOrientations", "statusBar", "popOnBack", "popOnSwipe"],
        "Dialog" => &["open", "animation", "presentation", "closeOnEscape", "closeOnBackdropPress", "autoFocus", "supportedOrientations", "statusBar"],
        "Window" => &["title", "id", "open", "width", "height", "kind", "parent", "modal",
            "defaultPosition", "defaultMode", "display", "restoreBounds", "attributes"],
        "Overlay" => &["hint", "hintOpen", "closing", "escapeOnly", "passSecondaryPress"],
        "GpuView" => &["renderer", "name", "rendererName", "props"],
        "ShaderView" | "ShaderEffect" | "ShaderTransition" | "ScreenEffect" | "ScreenTransition" => &["source", "shader", "uniforms", "paused"],
        "Canvas" => &["commands"],
        "Native" => &["name", "component"],
        "InputAccessoryView" => &["nativeId", "native_id"],
        "List" => &["estimatedItemSize", "columns", "horizontal", "inverted", "rowGap",
            "columnGap", "contentPadding", "scrollbar", "followEnd", "followEndAnimated", "fadingEdgeLength"],
        _ => &[],
    }
}

fn subscribed(ctx: &BuildCtx, name: &str) -> bool {
    ctx.subscribed.as_ref().is_none_or(|names| names.iter().any(|n| n == name))
}

fn apply_primitive_common<E: Element + Interactive + nsh_core::element::Accessible>(mut el: E, ctx: &BuildCtx) -> E {
    if let Some(role) = ctx.accessibility.role { el = el.role(role); }
    if let Some(state) = ctx.accessibility.state { el = el.accessibility_state(state); }
    if let Some(live) = ctx.accessibility.live { el = el.accessibility_live_region(move || live); }
    if let Some(v) = ctx.attributes.get("accessibilityDescription").and_then(|v| v.as_str()) { el = el.accessibility_description(SharedString::from(v.to_owned())); }
    if let Some(v) = ctx.attributes.get("accessible").and_then(|v| v.as_bool()) { el = el.accessible(v); }
    if let Some(v) = ctx.attributes.get("accessibilityLabel").and_then(|v| v.as_str()) { el = el.label(SharedString::from(v.to_owned())); }
    if let Some(v) = ctx.attributes.get("accessibilityHint").and_then(|v| v.as_str()) { el = el.hint(SharedString::from(v.to_owned())); }
    if let Some(v) = ctx.attributes.get("accessibilityElementsHidden").and_then(|v| v.as_bool()) { el = el.accessibility_elements_hidden(v); }
    // The attributes are validated before the primitive builder is called.
    el = crate::animations::bind(el, ctx.attributes.get("animations"))
        .expect("validated animation bindings");
    el = el.surface_ref(&ctx.id);
    el = el.key(ctx.id.clone());
    if let Some(sig) = ctx.live {
        el = el.app_class(move || sig.with(crate::classes))
            .inline_style(move || sig.with(|node| node.props.get("attributes").and_then(|a| a.get("style"))
                .or_else(|| node.props.get("style")).cloned().and_then(json_style).unwrap_or_default()));
    } else {
        if let Some(c) = &ctx.class { el = el.app_class(Some(c.clone())); }
        if let Some(st) = &ctx.style { el = el.inline_style(st.clone()); }
    }
    el = el.test_id(ctx.test_id.as_deref().unwrap_or(&ctx.id));
    if let Some(disabled) = ctx.attributes.get("disabled").and_then(|v| v.as_bool()) { el = el.disabled(disabled); }
    if let Some(focusable) = ctx.attributes.get("focusable").and_then(|v| v.as_bool()) { el = el.focusable(focusable); }
    let event = |name| {
        let sink = ctx.sink.clone();
        let id = ctx.id.clone();
        move |press: &nsh_core::PressEvent| sink(SurfaceEvent {
            id: id.clone(), name,
            value: Some(serde_json::json!({"x": press.position.x.0, "y": press.position.y.0, "clicks": press.clicks})),
        })
    };
    if subscribed(ctx, "press") { el = el.on_press(event("press")); }
    if subscribed(ctx, "pressDown") { el = el.on_press_down(event("pressDown")); }
    if subscribed(ctx, "pressUp") { el = el.on_press_up(event("pressUp")); }
    if ctx.subscribed.is_some() && subscribed(ctx, "auxClick") {
        let (sink, id) = (ctx.sink.clone(), ctx.id.clone());
        el = el.on_aux_click(move |ev: &nsh_core::AuxClickEvent| {
            let mut data = serde_json::json!({
                "button": ev.button.name(), "x":ev.position.x.0, "y":ev.position.y.0,
                "pageX":ev.page_position.x.0, "pageY":ev.page_position.y.0,
                "ctrlKey":ev.modifiers.ctrl, "shiftKey":ev.modifiers.shift,
                "altKey":ev.modifiers.alt, "metaKey":ev.modifiers.cmd
            });
            if let Some(n) = ev.button.native_button() { data["nativeButton"] = n.into(); }
            sink(SurfaceEvent { id:id.clone(), name:"auxClick", value:Some(data) });
        });
    }
    if let Some(value) = ctx.attributes.get("dragValue") {
        let value = nsh_core::DragValue::new(value.clone());
        el = el.drag_value(move || value.clone());
    }
    if let Some(allowed) = ctx.attributes.get("canDrop").and_then(|v| v.as_bool()) {
        el = el.can_drop(nsh_core::CanDrop::new(move |_| allowed));
    }
    if ctx.subscribed.is_some() {
        let drag = |name| {
            let (sink, id) = (ctx.sink.clone(), ctx.id.clone());
            move |ev: &nsh_core::DragEvent| sink(SurfaceEvent { id:id.clone(), name,
                value:Some(serde_json::json!({"value":ev.value.json(), "x":ev.position.x.0,
                    "y":ev.position.y.0, "width":ev.size.width.0, "height":ev.size.height.0})) })
        };
        if subscribed(ctx, "dragEnter") { el = el.on_drag_enter(drag("dragEnter")); }
        if subscribed(ctx, "dragOver") { el = el.on_drag_over(drag("dragOver")); }
        if subscribed(ctx, "dragLeave") { el = el.on_drag_leave(drag("dragLeave")); }
        if subscribed(ctx, "drop") { el = el.on_drop(drag("drop")); }
    }
    let event = |name| {
        let sink = ctx.sink.clone();
        let id = ctx.id.clone();
        move |_: &()| sink(SurfaceEvent { id: id.clone(), name, value: None })
    };
    if subscribed(ctx, "focus") { el = el.on_focus(event("focus")); }
    if subscribed(ctx, "blur") { el = el.on_blur(event("blur")); }
    el
}

/// Reject unsupported attributes visibly for a core primitive.
fn check_primitive_attrs(component: &str, attributes: &serde_json::Map<String, serde_json::Value>, known: &[&str]) -> Result<(), AnyElement> {
    for key in attributes.keys() {
        if key.starts_with("data-") && component != "Window" { continue; }
        if key == "class" || key == "className" || key == "style" || key == "testID" || key == "testId" || key == "children" || key == "data" { continue; }
        if key.starts_with("on") && key.len() > 2 { continue; }
        if !known.contains(&key.as_str()) && !COMMON_PRIMITIVE_PROPS.contains(&key.as_str()) && !crate::host::props(component).any(|p| p == key) {
            return Err(error_element(format!("nsh: `{component}` has no attribute `{key}` (unsupported)")));
        }
    }
    Ok(())
}

pub(crate) fn fading_edge(value: &serde_json::Value) -> Result<nsh_core::FadingEdge, &'static str> {
    let length = |v: &serde_json::Value| v.as_f64().map(|n| n as f32)
        .filter(|n| n.is_finite() && *n >= 0.0).map(nsh_core::geometry::px)
        .ok_or("nsh: fadingEdgeLength expects non-negative lengths");
    if let Some(edges) = value.as_object() {
        if edges.keys().any(|k| k != "start" && k != "end") {
            return Err("nsh: fadingEdgeLength accepts start and end");
        }
        Ok(nsh_core::FadingEdge {
            start: edges.get("start").map(length).transpose()?.unwrap_or_default(),
            end: edges.get("end").map(length).transpose()?.unwrap_or_default(),
        })
    } else {
        Ok(nsh_core::FadingEdge::both(length(value)?))
    }
}

fn render_core_primitive(component: &str, mut ctx: BuildCtx, node: &Node) -> Option<AnyElement> {
    use nsh_core::element as e;
    use nsh_core::element::Scrollable;
    let attrs = ctx.attributes.clone();
    if attrs.get("canDrop").is_some_and(|v| !v.is_boolean()) {
        return Some(error_element("nsh: canDrop expects a boolean"));
    }
    if let Err(error) = crate::animations::bind(e::view(), attrs.get("animations")) {
        return Some(error_element(error));
    }
    let get_str = |k: &str| attrs.get(k).and_then(|v| v.as_str()).unwrap_or("").to_owned();
    let get_bool = |k: &str, d: bool| attrs.get(k).and_then(|v| v.as_bool()).unwrap_or(d);
    macro_rules! enum_prop {
        ($el:ident, $key:literal, $method:ident, $ty:ty) => {
            if let Some(value) = attrs.get($key) {
                match e::from_json::<$ty>(value) {
                    Ok(decoded) => $el = $el.$method(decoded),
                    Err(error) => return Some(error_element(format!("nsh: `{component}` attribute `{}`: {error}", $key))),
                }
            }
        };
    }

    macro_rules! screen_props {
        ($el:ident) => {
            if let Some(value) = attrs.get("statusBar") {
                let (bar, errors) = nsh_core::StatusBarSetting::from_json_lenient(value);
                if !errors.is_empty() { return Some(error_element(errors.join("; "))); }
                $el = $el.status_bar(bar);
            }
            if let Some(value) = attrs.get("supportedOrientations") {
                let Some(list) = value.as_array().filter(|list| !list.is_empty()) else {
                    return Some(error_element("Expected a non-empty orientation list"));
                };
                let mut orientations = Vec::new();
                for item in list {
                    orientations.push(match item.as_str() {
                        Some("portrait") => e::Orientation::Portrait,
                        Some("portraitUpsideDown") => e::Orientation::PortraitUpsideDown,
                        Some("landscape") => e::Orientation::Landscape,
                        Some("landscapeLeft") => e::Orientation::LandscapeLeft,
                        Some("landscapeRight") => e::Orientation::LandscapeRight,
                        _ => return Some(error_element(format!("Invalid orientation: {item}"))),
                    });
                }
                $el = $el.supported_orientations(orientations);
            }
        };
    }
    // supported attributes per primitive (unknown rejected visibly)
    if component != "Native" {
        if let Err(e) = check_primitive_attrs(component, &attrs, primitive_props(component)) { return Some(e); }
    }

    let subscribed = ctx.subscribed.clone();
    let sink = ctx.sink.clone();
    let id = ctx.id.clone();
    let event_allowed = move |name: &'static str| -> bool {
        match &subscribed { Some(list) => list.iter().any(|n| n == name), None => true }
    };

    let kids = std::mem::take(&mut ctx.children);
    macro_rules! common {
        ($el:expr) => {{
            let el = apply_primitive_common($el, &ctx);
            let mut known = primitive_props(component).to_vec();
            known.extend_from_slice(COMMON_PRIMITIVE_PROPS);
            match crate::host::extend(el, component, &attrs, &known,
                ctx.subscribed.as_deref().unwrap_or_default(), &primitive_events(component), &id, &sink) {
                Ok(el) => el,
                Err(message) => return Some(error_element(message)),
            }
        }};
    }

    match component {
        "View" => {
            let mut el = e::view();
            if let Some((_, preview)) = ctx.slots.pop() { el = el.drag_preview(preview); }
            if ctx.subscribed.is_some() {
                let notify = |name| {
                    let (sink,id) = (sink.clone(),id.clone());
                    move || sink(SurfaceEvent {id:id.clone(),name,value:None})
                };
                if event_allowed("backPress") {
                    let send=notify("backPress");
                    e::on_back_press(move || {send(); true});
                }
                if event_allowed("quitRequest") {e::desktop::on_quit_request(notify("quitRequest"));}
                if event_allowed("reopen") {e::desktop::on_reopen(notify("reopen"));}
                if event_allowed("lastWindowClosed") {e::desktop::on_last_window_closed(notify("lastWindowClosed"));}
                if event_allowed("key") {
                    for value in attrs.get("keyBindings").and_then(|v|v.as_array()).into_iter().flatten() {
                        let Some(key)=value.as_str() else {return Some(error_element("nsh: expected keystroke"))};
                        let Ok(parsed)=nsh_core::keymap::Keystroke::parse_with(key,e::apple_keys()) else {
                            return Some(error_element(format!("nsh: invalid key binding {key}")));
                        };
                        if let Some(reason)=parsed.reserved(e::os()) {
                            return Some(error_element(format!("nsh: reserved key {key}: {reason}")));
                        }
                        let (sink,id)=(sink.clone(),id.clone());
                        e::on_key(key,move |key|sink(SurfaceEvent{id:id.clone(),name:"key",value:Some(key.into())}));
                    }
                }
                if event_allowed("host") {
                    for value in attrs.get("hostEvents").and_then(|v|v.as_array()).into_iter().flatten() {
                        let Some(name)=value.as_str().map(str::to_owned) else {return Some(error_element("nsh: expected host event name"))};
                        let (sink,id)=(sink.clone(),id.clone());
                        e::on_host_event(name.clone(),move |data| sink(SurfaceEvent{id:id.clone(),name:"host",
                            value:Some(serde_json::json!({"name":name,"data":data}))}));
                    }
                }
            }
            // Register only on explicit subscription: the listener takes over
            // the system's predictive pop preview while its owner exists.
            if ctx.subscribed.is_some() && event_allowed("backProgress") {
                let (sink, id) = (sink.clone(), id.clone());
                e::on_back_progress(move |event| sink(SurfaceEvent {
                    id: id.clone(), name: "backProgress",
                    value: Some(serde_json::json!({
                        "phase":event.phase.name(), "progress":event.progress.0,
                        "edge":event.edge.map(|edge| format!("{edge:?}").to_lowercase())
                    })),
                }));
            }
            if let Some(key) = attrs.get("sharedElement").and_then(|value| value.as_str()) {
                el = el.shared_element(Some(std::sync::Arc::<str>::from(key)));
            }
            if let Some(key) = attrs.get("sharedBounds").and_then(|value| value.as_str()) {
                el = el.shared_bounds(Some(std::sync::Arc::<str>::from(key)));
            }
            el = common!(el);
            Some(el.children(kids).into_element())
        }
        "Text" => {
            let text = attrs.get("text").or_else(|| attrs.get("value")).and_then(|v| v.as_str()).unwrap_or("").to_owned();
            let mut el = e::text(text);
            el = common!(el);
            Some(el.children(kids).into_element())
        }
        "Scroll" => {
            let mut el = e::scroll();
            if let Some(value) = attrs.get("fadingEdgeLength") {
                match fading_edge(value) {
                    Ok(edge) => el = el.fading_edge_length(move || edge),
                    Err(error) => return Some(error_element(error)),
                }
            }
            el = common!(el);
            if get_bool("horizontal", false) { el = el.horizontal(); }
            if let Some(shown) = attrs.get("scrollbar").and_then(|v| v.as_bool()) {
                el = el.scrollbar(nsh_core::ScrollbarSetting::from(shown));
            }
            if let Some(zoom) = attrs.get("zoom").and_then(|v| v.as_f64()) { el = el.zoom(zoom as f32); }
            el = el.zoomable(get_bool("zoomable", true)).center_content(get_bool("centerContent", false)).bounces_zoom(get_bool("bouncesZoom", true));
            if event_allowed("scroll") {
                let sink = sink.clone(); let id = id.clone();
                el = el.on_scroll(move |ev: &e::ScrollEvent| sink(SurfaceEvent { id: id.clone(), name: "scroll", value: Some(scroll_json(ev)) }));
            }
            Some(el.children(kids).into_element())
        }
        "Input" => {
            let mut el = e::input();
            for key in ["caretColor","selectionColor","placeholderColor"] {
                if let Some(value)=attrs.get(key) {
                    let Some(color)=value.as_str().and_then(|s|s.parse::<e::Hsla>().ok()) else {
                        return Some(error_element(format!("nsh: invalid Input {key}")));
                    };
                    el=match key {
                        "caretColor"=>el.caret_color(color),
                        "selectionColor"=>el.selection_color(color),
                        _=>el.placeholder_color(color),
                    };
                }
            }
            if attrs.contains_key("defaultValue") && !attrs.contains_key("value") {
                el = el.default_value(get_str("defaultValue"));
            } else if let Some(sig) = ctx.live {
                el = el.value(move || sig.with(|n| n.props.get("attributes").and_then(|a| a.get("value"))
                    .and_then(|v| v.as_str()).unwrap_or_default().to_owned()));
            } else {
                el = el.value(get_str("value"));
            }
            el = el.placeholder(get_str("placeholder")).disabled(get_bool("disabled", false)).masked(get_bool("masked", false)).multiline(get_bool("multiline", false));
            let index = |v: &serde_json::Value| v.as_u64().and_then(|n| u32::try_from(n).ok());
            if let Some(v) = attrs.get("maxLength") {
                let Some(n) = index(v) else { return Some(error_element("Invalid Input maxLength")); };
                el = el.max_length(n);
            }
            if let Some(v) = attrs.get("selectedRange") {
                let (Some(start), Some(end)) = (index(&v["start"]), index(v.get("end").unwrap_or(&v["start"]))) else {
                    return Some(error_element("Input selectedRange requires a start and optional end"));
                };
                el = el.selected_range(move || (start, end));
            }
            if let Some(v) = attrs.get("inputAccessoryViewID").and_then(|v| v.as_str()) {
                el = el.input_accessory(v.to_owned());
            }
            el = el.readonly(get_bool("readonly", false)).auto_focus(get_bool("autoFocus", false))
                .select_text_on_focus(get_bool("selectTextOnFocus", false)).caret(get_bool("caret", true))
                .auto_correct(get_bool("autoCorrect", true));
            enum_prop!(el, "autoCapitalize", auto_capitalize, nsh_core::AutoCapitalize);
            if let Some(value) = attrs.get("autoFill") {
                let Some(value) = value.as_str().and_then(nsh_core::AutoFill::parse) else {
                    return Some(error_element("nsh: invalid Input autoFill value"));
                };
                el = el.auto_fill(move || value);
            }
            enum_prop!(el, "keyboardType", keyboard_type, nsh_core::KeyboardType);
            enum_prop!(el, "returnKeyType", return_key_type, nsh_core::ReturnKeyType);
            enum_prop!(el, "submitBehavior", submit_behavior, nsh_core::SubmitBehavior);
            macro_rules! input_event {
                ($name:literal, $method:ident, $v:ident: $ty:ty, $value:expr) => {
                    if event_allowed($name) {
                        let (sink, id) = (sink.clone(), id.clone());
                        el = el.$method(move |$v: &$ty| sink(SurfaceEvent {
                            id: id.clone(), name: $name, value: Some($value),
                        }));
                    }
                }
            }
            use serde_json::json;
            input_event!("keyPress", on_key_press, v: str, json!(v));
            input_event!("selectionChange", on_selection_change, v: e::Selection,
                json!({"start":v.start, "end":v.end}));
            input_event!("compositionChange", on_composition_change, v: e::Composition,
                json!({"composing":v.composing, "text":v.text}));
            input_event!("contentSizeChange", on_content_size_change, v: nsh_core::geometry::Size<nsh_core::geometry::Points>,
                json!({"width":v.width.0, "height":v.height.0}));
            input_event!("caretMove", on_caret_move, v: e::CaretEvent, {
                let rect = |b: &nsh_core::geometry::Bounds<nsh_core::geometry::Points>| json!({
                    "x":b.origin.x.0, "y":b.origin.y.0, "width":b.size.width.0, "height":b.size.height.0
                });
                json!({"bounds":rect(&v.bounds), "pageBounds":rect(&v.page_bounds)})
            });
            el = common!(el);
            if event_allowed("change") { let sink = sink.clone(); let id = id.clone(); el = el.on_change(move |v: &str| sink(SurfaceEvent { id: id.clone(), name: "change", value: Some(serde_json::Value::String(v.to_owned())) })); }
            if event_allowed("submit") { let sink = sink.clone(); let id = id.clone(); el = el.on_submit(move |v: &str| sink(SurfaceEvent { id: id.clone(), name: "submit", value: Some(serde_json::Value::String(v.to_owned())) })); }
            Some(el.into_element())
        }
        "Image" => {
            let src = attrs.get("src").or_else(|| attrs.get("path")).and_then(|v| v.as_str()).unwrap_or_default();
            let mut el = common!(e::image(src.to_owned()));
            if event_allowed("loadStart") { let sink = sink.clone(); let id = id.clone(); el = el.on_load_start(move |_: &()| sink(SurfaceEvent { id: id.clone(), name: "loadStart", value: None })); }
            if event_allowed("load") { let sink = sink.clone(); let id = id.clone(); el = el.on_load(move |size: &nsh_core::geometry::Size<nsh_core::geometry::DevicePixels>| sink(SurfaceEvent { id: id.clone(), name: "load", value: Some(serde_json::json!({"width": size.width.0, "height": size.height.0})) })); }
            if event_allowed("loadEnd") { let sink = sink.clone(); let id = id.clone(); el = el.on_load_end(move |_: &()| sink(SurfaceEvent { id: id.clone(), name: "loadEnd", value: None })); }
            if event_allowed("error") { let sink = sink.clone(); let id = id.clone(); el = el.on_error(move |message: &str| sink(SurfaceEvent { id: id.clone(), name: "error", value: Some(message.into()) })); }
            if event_allowed("progress") { let sink = sink.clone(); let id = id.clone(); el = el.on_progress(move |progress: &e::ImageProgress| sink(SurfaceEvent { id: id.clone(), name: "progress", value: Some(serde_json::json!({"loaded": progress.loaded, "total": progress.total})) })); }
            Some(el.into_element())
        }
        "Svg" => {
            let src = attrs.get("src").or_else(|| attrs.get("path")).and_then(|v| v.as_str()).unwrap_or("").to_owned();
            let svgsrc = if src.trim_start().starts_with('<') { e::ImageSrc::svg_markup(&src) } else { e::ImageSrc::from(src) };
            let mut el = e::svg(svgsrc);
            el = common!(el);
            Some(el.into_element())
        }
        "WebView" => {
            let mut el = if let Some(html) = attrs.get("html").and_then(|v| v.as_str()) {
                e::web_view_html(html.to_owned(), attrs.get("baseUrl").and_then(|v| v.as_str()))
            } else {
                e::web_view(attrs.get("url").or_else(|| attrs.get("src")).and_then(|v| v.as_str()).unwrap_or("").to_owned())
            };
            if let Some(agent) = attrs.get("userAgent").and_then(|v| v.as_str()) { el = el.user_agent(agent.to_owned()); }
            if let Some(js) = attrs.get("injectedJavaScript").and_then(|v| v.as_str()) { el = el.injected_java_script(js.to_owned()); }
            if let Some(js) = attrs.get("injectedJavaScriptBeforeContent").and_then(|v| v.as_str()) { el = el.injected_java_script_before_content(js.to_owned()); }
            el = el.java_script_enabled(get_bool("javaScriptEnabled", true)).scrollable(get_bool("scrollable", true)).zoomable(get_bool("zoomable", false)).incognito(get_bool("incognito", false));
            if let Some(origin) = attrs.get("allowOrigin").and_then(|v| v.as_str()) { el = el.allow_origin(origin.to_owned()); }
            if let Some(hosts) = attrs.get("allowNavigation") {
                let Some(hosts) = hosts.as_array().and_then(|hosts| hosts.iter().map(|host| host.as_str().map(str::to_owned)).collect::<Option<Vec<_>>>()) else {
                    return Some(error_element("nsh: WebView allowNavigation must be an array of strings"));
                };
                el = el.allow_navigation(hosts);
            }
            el = common!(el);
            if event_allowed("unavailable") { let (sink,id) = (sink.clone(),id.clone()); el = el.on_unavailable(move |m: &str| sink(SurfaceEvent {id:id.clone(),name:"unavailable",value:Some(m.into())})); }
            if event_allowed("processTerminated") { let (sink,id) = (sink.clone(),id.clone()); el = el.on_process_terminated(move |m: &str| sink(SurfaceEvent {id:id.clone(),name:"processTerminated",value:Some(m.into())})); }
            if let Some(schemes) = attrs.get("urlSchemes") {
                if !event_allowed("resourceRequest") {
                    return Some(error_element("nsh: urlSchemes requires a resourceRequest handler"));
                }
                el = match crate::web_resources::bind(el, &id, schemes, &sink) {
                    Ok(view) => view,
                    Err(error) => return Some(error_element(format!("nsh: {error}"))),
                };
            }
            if ctx.subscribed.is_some() && (event_allowed("download") || event_allowed("downloadPending")) {
                el = crate::downloads::bind(el, &id, &sink, event_allowed("downloadPending"), event_allowed("download"));
            }
            if event_allowed("load") { let sink = sink.clone(); let id = id.clone(); el = el.on_load(move |n: &e::WebNavigation| sink(SurfaceEvent { id: id.clone(), name: "load", value: Some(webnav_json(n)) })); }
            if event_allowed("error") { let sink = sink.clone(); let id = id.clone(); el = el.on_error(move |m: &str| sink(SurfaceEvent { id: id.clone(), name: "error", value: Some(serde_json::Value::String(m.to_owned())) })); }
            if event_allowed("message") { let sink = sink.clone(); let id = id.clone(); el = el.on_message(move |m: &str| sink(SurfaceEvent { id: id.clone(), name: "message", value: Some(serde_json::Value::String(m.to_owned())) })); }
            Some(el.into_element())
        }
        "Video" => {
            let url = attrs.get("url").or_else(|| attrs.get("src")).and_then(|v| v.as_str()).unwrap_or("").to_owned();
            let mut el = e::video(url);
            if let Some(p) = attrs.get("poster").and_then(|v| v.as_str()) { el = el.poster(p.to_owned()); }
            el = el.paused(get_bool("paused", false)).muted(get_bool("muted", false)).repeat(get_bool("repeat", false)).controls(get_bool("controls", false));
            if let Some(v) = attrs.get("volume").and_then(|v| v.as_f64()) { el = el.volume(v as f32); }
            if let Some(r) = attrs.get("rate").and_then(|v| v.as_f64()) { el = el.rate(r as f32); }
            if let Some(ms) = attrs.get("progressInterval").and_then(|v| v.as_f64()) { el = el.progress_interval(ms as f32); }
            if let Some(value) = attrs.get("audioSession") {
                match e::from_json::<nsh_core::AudioSession>(value) {
                    Ok(session) => el = el.audio_session(move || session),
                    Err(error) => return Some(error_element(format!("nsh: Video audioSession: {error}"))),
                }
            }
            el = common!(el);
            if event_allowed("loadStart") { let sink = sink.clone(); let id = id.clone(); el = el.on_load_start(move |_: &()| sink(SurfaceEvent { id: id.clone(), name: "loadStart", value: None })); }
            if event_allowed("load") { let sink = sink.clone(); let id = id.clone(); el = el.on_load(move |info: &e::VideoInfo| sink(SurfaceEvent { id: id.clone(), name: "load", value: Some(serde_json::json!({"duration":info.duration,"width":info.size.width.0,"height":info.size.height.0})) })); }
            if event_allowed("progress") { let sink = sink.clone(); let id = id.clone(); el = el.on_progress(move |p: &e::VideoProgress| sink(SurfaceEvent { id: id.clone(), name: "progress", value: Some(serde_json::json!({"currentTime":p.current_time,"duration":p.duration})) })); }
            if event_allowed("end") { let sink = sink.clone(); let id = id.clone(); el = el.on_end(move |_: &()| sink(SurfaceEvent { id: id.clone(), name: "end", value: None })); }
            if event_allowed("buffer") { let sink = sink.clone(); let id = id.clone(); el = el.on_buffer(move |b: &bool| sink(SurfaceEvent { id: id.clone(), name: "buffer", value: Some(serde_json::Value::Bool(*b)) })); }
            if event_allowed("error") { let sink = sink.clone(); let id = id.clone(); el = el.on_error(move |m: &str| sink(SurfaceEvent { id: id.clone(), name: "error", value: Some(serde_json::Value::String(m.to_owned())) })); }
            Some(el.into_element())
        }
        "NavPage" => {
            let mut el = nsh_base::nav_page();
            for (name,child) in std::mem::take(&mut ctx.slots) {
                el = match name {
                    "header" => el.header(child),
                    "headerLeft" => el.header_left(child),
                    "headerRight" => el.header_right(child),
                    "headerTitle" => el.header_title(child),
                    _ => return Some(error_element(format!("nsh: invalid NavPage slot {name}"))),
                };
            }
            screen_props!(el);
            enum_prop!(el, "animation", animation, nsh_core::ScreenAnimation);
            enum_prop!(el, "headerTitleAlign", header_title_align, nsh_core::HeaderTitleAlign);
            if let Some(v) = attrs.get("headerBackgroundOnScroll").and_then(|v| v.as_bool()) { el = el.header_background_on_scroll(v); }
            if let Some(v) = attrs.get("headerShadowVisible").and_then(|v| v.as_bool()) { el = el.header_shadow_visible(v); }
            if let Some(v) = attrs.get("headerBackVisible").and_then(|v| v.as_bool()) { el = el.header_back_visible(v); }
            if let Some(v) = attrs.get("headerBackTitle").and_then(|v| v.as_str()) { el = el.header_back_title(SharedString::from(v.to_owned())); }
            if let Some(v) = attrs.get("headerLeftSymbol").and_then(|v| v.as_str()) { el = el.header_left_symbol(SharedString::from(v.to_owned())); }
            if let Some(v) = attrs.get("headerRightSymbol").and_then(|v| v.as_str()) { el = el.header_right_symbol(SharedString::from(v.to_owned())); }
            if let Some(v) = attrs.get("headerStyle") {
                let Some(style) = JsonHost::default().native_style(v) else { return Some(error_element("nsh: invalid headerStyle")); };
                el = el.header_style(style);
            }
            let transition = |name| {
                let (sink, id) = (sink.clone(), id.clone());
                move |closing: &bool| sink(SurfaceEvent { id:id.clone(), name, value:Some((*closing).into()) })
            };
            if event_allowed("transitionStart") { el = el.on_transition_start(transition("transitionStart")); }
            if event_allowed("transitionEnd") { el = el.on_transition_end(transition("transitionEnd")); }
            if event_allowed("gestureCancel") { el = el.on_gesture_cancel(transition("gestureCancel")); }
            el = el.pop_on_back(get_bool("popOnBack", true)).pop_on_swipe(get_bool("popOnSwipe", true));
            if event_allowed("backPress") {
                let (sink, id) = (sink.clone(), id.clone());
                el = el.on_back_press(move |_: &()| sink(SurfaceEvent { id: id.clone(), name: "backPress", value: None }));
            }
            if event_allowed("dismiss") {
                let (sink, id) = (sink.clone(), id.clone());
                el = el.on_dismiss(move |_: &()| sink(SurfaceEvent { id: id.clone(), name: "dismiss", value: None }));
            }
            if let Some(title) = attrs.get("title").and_then(|v| v.as_str()) { el = el.title(SharedString::from(title.to_owned())); }
            el = el.header_visible(get_bool("headerVisible", true)).header_large_title(get_bool("headerLargeTitle", false)).header_transparent(get_bool("headerTransparent", false));
            Some(common!(el).children(kids).into_element())
        }
        "NavStack" => Some(common!(nsh_base::nav_stack()).children(kids).into_element()),
        "Dialog" => {
            if !get_bool("open", true) { return Some(e::view().into_element()); }
            let mut el = nsh_base::dialog().close_on_escape(get_bool("closeOnEscape", true))
                .close_on_backdrop_press(get_bool("closeOnBackdropPress", true))
                .auto_focus(get_bool("autoFocus", true));
            enum_prop!(el, "animation", animation, nsh_core::ModalAnimation);
            enum_prop!(el, "presentation", presentation, nsh_core::ModalPresentation);
            screen_props!(el);
            if event_allowed("cancel") { let sink = sink.clone(); let id = id.clone(); el = el.on_cancel(move |_: &()| sink(SurfaceEvent { id: id.clone(), name: "cancel", value: None })); }
            if event_allowed("open") { let (sink,id) = (sink.clone(),id.clone()); el = el.on_open(move || sink(SurfaceEvent {id:id.clone(),name:"open",value:None})); }
            if event_allowed("close") { let (sink,id) = (sink.clone(),id.clone()); el = el.on_close(move || sink(SurfaceEvent {id:id.clone(),name:"close",value:None})); }
            Some(common!(el).children(kids).into_element())
        }
        "Overlay" => {
            let mut el = common!(e::overlay());
            if let Some(ms) = attrs.get("hint").and_then(|v| v.as_u64()) {
                el = el.hint(std::time::Duration::from_millis(ms));
            }
            if let Some(open) = attrs.get("hintOpen").and_then(|v| v.as_bool()) {
                el = el.hint_open(move || Some(open));
            }
            el = el.closing(get_bool("closing",false)).escape_only(get_bool("escapeOnly",false))
                .pass_secondary_press(get_bool("passSecondaryPress",false));
            let hint = |name| {
                let (sink,id) = (sink.clone(),id.clone());
                move |reason: &e::HintReason| sink(SurfaceEvent {id:id.clone(), name,
                    value:Some(format!("{reason:?}").to_lowercase().into())})
            };
            if event_allowed("hintShow") { el = el.on_hint_show(hint("hintShow")); }
            if event_allowed("hintHide") { el = el.on_hint_hide(hint("hintHide")); }
            Some(el.children(kids).into_element())
        }
        "Window" => {
            let mut w = e::desktop::window();
            use nsh_core::desktop::{WindowAttributes, WindowPosition, WindowMode, WindowKind, DisplayId};
            enum_prop!(w, "kind", kind, WindowKind);
            enum_prop!(w, "defaultPosition", default_position, WindowPosition);
            enum_prop!(w, "defaultMode", default_mode, WindowMode);
            enum_prop!(w, "display", display, DisplayId);
            if let Some(value) = attrs.get("attributes") {
                let settings = match e::from_json::<WindowAttributes>(value) {
                    Ok(settings) => settings,
                    Err(error) => return Some(error_element(format!("nsh: Window attributes: {error}"))),
                };
                w = w.attributes(move || settings.clone());
            }
            if let Some(parent) = attrs.get("parent").and_then(|v|v.as_str()) { w = w.parent(parent); }
            if let Some(modal) = attrs.get("modal").and_then(|v|v.as_bool()) { w = w.modal(modal); }
            if let Some(restore) = attrs.get("restoreBounds").and_then(|v|v.as_bool()) { w = w.restore_bounds(restore); }
            if ctx.subscribed.is_some() && event_allowed("openChange") {
                let (sink,id) = (sink.clone(),id.clone());
                w = w.on_open_change(move |event| sink(SurfaceEvent { id:id.clone(), name:"openChange",
                    value:Some(serde_json::json!({"open":event.open,"reason":native_json(&event.reason).ok()})) }));
            }
            if ctx.subscribed.is_some() && event_allowed("closePress") {
                let (sink,id) = (sink.clone(),id.clone());
                w = w.on_close_press(move |reason| sink(SurfaceEvent {id:id.clone(), name:"closePress",value:native_json(&reason).ok()}));
            }
            let wid = attrs.get("id").and_then(|v| v.as_str()).unwrap_or(&ctx.id).to_owned();
            w = w.id(wid.clone());
            let live = ctx.live;
            if let Some(sig) = live {
                w = w.open(move || sig.with(|n| n.props.get("attributes").and_then(|a| a.get("open"))
                    .and_then(|v| v.as_bool()).unwrap_or(true)));
                if attrs.contains_key("title") {
                    w = w.title(move || sig.with(|n| n.props.get("attributes").and_then(|a| a.get("title"))
                        .and_then(|v| v.as_str()).unwrap_or_default().to_owned()));
                }
            } else {
                w = w.open(get_bool("open", true));
                if let Some(t) = attrs.get("title").and_then(|v| v.as_str()) { w = w.title(t.to_owned()); }
            }
            if let (Some(width), Some(height)) = (attrs.get("width").and_then(|v| v.as_f64()), attrs.get("height").and_then(|v| v.as_f64())) {
                w = w.default_size(nsh_core::geometry::Size::new(nsh_core::geometry::px(width as f32), nsh_core::geometry::px(height as f32)));
            }
            // Construct rows inside the window's own reactive owner.
            let node_children = live.is_none().then(|| node.children.clone());
            let sink2 = ctx.sink.clone();
            let class = ctx.class.clone(); let style = ctx.style.clone(); let test_id = ctx.test_id.clone(); let cid = ctx.id.clone();
            w = w.content(move || {
                crate::desktop::mount(&wid);
                let mut v = e::view().key(cid.clone()).test_id(test_id.as_deref().unwrap_or(&cid));
                if let Some(sig) = live {
                    return v.app_class(move || sig.with(crate::classes))
                        .inline_style(move || sig.with(|node| node.props.get("attributes").and_then(|a| a.get("style"))
                            .or_else(|| node.props.get("style")).cloned().and_then(json_style).unwrap_or_default()))
                        .child(crate::stable_children(&sig, &sink2));
                }
                if let Some(c) = &class { v = v.app_class(Some(c.clone())); }
                if let Some(st) = &style { v = v.inline_style(st.clone()); }
                v.children(node_children.as_deref().unwrap_or_default().iter().map(|c| crate::render_with_events(c, &sink2)).collect::<Vec<_>>())
            });
            Some(w.into_element())
        }
        "GpuView" => {
            let mut el = e::gpu_view();
            let Some(name) = attrs.get("renderer").or_else(|| attrs.get("rendererName")).or_else(|| attrs.get("name")).and_then(|v| v.as_str()) else { return Some(error_element("nsh: GpuView requires a registered renderer name")); };
            el = match crate::gpu::source(name) {
                Some(source) => el.source(source),
                None => el.renderer_named(name),
            };
            if let Some(props) = attrs.get("props") {
                let Some(props) = props.as_object() else { return Some(error_element("GpuView props must be an object")); };
                for (name, value) in props {
                    if let Some(id) = value.get("animation").and_then(|v| v.as_str()) {
                        match crate::animations::node(id) {
                            Ok(node) => { el = el.bind_animated_prop(name, &node); }
                            Err(error) => return Some(error_element(error)),
                        }
                    } else {
                        el = el.prop(name, value.clone());
                    }
                }
            }
            if event_allowed("error") {
                let sink = sink.clone();
                let id = id.clone();
                el = el.on_error(move |ev: &e::GpuViewErrorEvent| sink(SurfaceEvent {
                    id: id.clone(), name: "error",
                    value: Some(serde_json::json!({"message": ev.message})),
                }));
            }
            if event_allowed("native") {
                let sink = sink.clone();
                let id = id.clone();
                el = el.on_native_event(move |ev: &e::NativeEvent| sink(SurfaceEvent {
                    id: id.clone(), name: "native",
                    value: Some(serde_json::json!({"name": ev.name.as_ref(), "data": ev.data})),
                }));
            }
            el = common!(el);
            Some(el.children(kids).into_element())
        }
        "Canvas" => {
            match crate::canvas::painter(attrs.get("commands").unwrap_or(&serde_json::json!([]))) {
                Ok(painter) => Some(common!(e::canvas(painter)).into_element()),
                Err(error) => Some(error_element(error)),
            }
        }
        "ShaderView" | "ShaderEffect" | "ShaderTransition" | "ScreenEffect" | "ScreenTransition" => {
            let mut el = common!(match component {
                "ShaderEffect" => e::shader_effect(),
                "ShaderTransition" => e::shader_transition(),
                "ScreenEffect" => e::screen_effect(),
                "ScreenTransition" => e::screen_transition(),
                _ => e::shader(),
            });
            el = el.paused(get_bool("paused", false));
            let source = attrs.get("source").or_else(|| attrs.get("shader")).and_then(|v| v.as_str()).unwrap_or("").to_owned();
            if !source.is_empty() {
                match nsh_core::shader::Shader::compile(&source) {
                    Ok(shader) => { el = el.source(shader); }
                    Err(e) => return Some(error_element(format!("nsh: `ShaderView` shader compile failed: {e}"))),
                }
            }
            if let Some(uniforms) = attrs.get("uniforms").and_then(|v| v.as_object()) {
                for (name, value) in uniforms {
                    if let Some(id) = value.get("animation").and_then(|v| v.as_str()) {
                        match crate::animations::node(id) {
                            Ok(node) => { el = el.uniform(name, &node); }
                            Err(error) => return Some(error_element(error)),
                        }
                    }
                    else if let Some(n) = value.as_f64() { el = el.uniform(name, n as f32); }
                    else if let Some(arr) = value.as_array() {
                        let nums: Vec<f32> = arr.iter().filter_map(|v| v.as_f64().map(|n| n as f32)).collect();
                        match nums.len() {
                            1 => el = el.uniform(name, nums[0]),
                            2 => el = el.uniform(name, [nums[0], nums[1]]),
                            3 => el = el.uniform(name, [nums[0], nums[1], nums[2]]),
                            4 => el = el.uniform(name, [nums[0], nums[1], nums[2], nums[3]]),
                            _ => {}
                        }
                    }
                }
            }
            Some(el.children(kids).into_element())
        }
        "Native" => {
            let name = attrs.get("name").or_else(|| attrs.get("component")).and_then(|v| v.as_str()).unwrap_or("").to_owned();
            let mut el = e::native(&name);
            // forward all other attributes as native props
            for (k, v) in &attrs {
                if ["name", "component", "class", "style", "testID", "testId", "children", "animations"].contains(&k.as_str()) { continue; }
                if let Some(id) = v.get("animation").and_then(|v| v.as_str()) {
                    match crate::animations::node(id) {
                        Ok(node) => { el = el.bind_animated_prop(k, &node); }
                        Err(error) => return Some(error_element(error)),
                    }
                } else {
                    el = el.prop(k, v.clone());
                }
            }
            el = common!(el);
            if event_allowed("native") { let sink = sink.clone(); let id = id.clone(); el = el.on_native_event(move |ev: &e::NativeEvent| sink(SurfaceEvent { id: id.clone(), name: "native", value: Some(serde_json::json!({"name": ev.name.as_ref(), "data": ev.data})) })); }
            Some(el.into_element())
        }
        "InputAccessoryView" => {
            let native_id = attrs.get("nativeId").or_else(|| attrs.get("native_id")).and_then(|v| v.as_str()).unwrap_or(&ctx.id).to_owned();
            let mut el = e::input_accessory_view(&native_id);
            el = common!(el);
            Some(el.children(kids).into_element())
        }
        _ => None,
    }
}

pub(crate) fn scroll_json(ev: &nsh_core::element::ScrollEvent) -> serde_json::Value {
    serde_json::json!({
        "contentOffset": { "x": ev.offset.x.0, "y": ev.offset.y.0 },
        "contentSize": { "width": ev.content_size.width.0, "height": ev.content_size.height.0 },
        "layoutMeasurement": { "width": ev.size.width.0, "height": ev.size.height.0 },
        "zoomScale": ev.zoom_scale,
    })
}

fn webnav_json(n: &nsh_core::element::WebNavigation) -> serde_json::Value {
    serde_json::json!({ "url": n.url, "title": n.title, "loading": n.loading, "canGoBack": n.can_go_back, "canGoForward": n.can_go_forward })
}

/// Render a `type: "nsh"` node as the real upstream NSH component.
pub fn render_nsh(node: &Node, sink: &EventSink) -> AnyElement {
    render_bound(node, sink, None)
}

fn render_bound(node: &Node, sink: &EventSink, live: Option<nsh_core::element::ReadSignal<Node>>) -> AnyElement {
    let component = match node.props.get("component").and_then(|v| v.as_str()) {
        Some(c) if !c.is_empty() => c,
        _ => return error_element("nsh: missing required `props.component` (exact NSH export name)".to_string()),
    };
    if component == "List" {
        if node.props.get("componentRef").and_then(|v| v.as_bool()) == Some(true) {
            return error_element("NSH List uses an ElementRef");
        }
        return crate::lists::render(nsh_core::element::signal(node.clone()).read_only(), sink);
    }

    let attributes = node.props.get("attributes").and_then(|v| v.as_object()).cloned().unwrap_or_default();

    // `props.events`: subscribed upstream event names; absent/null = all.
    let subscribed = match node.props.get("events") {
        Some(serde_json::Value::Array(list)) => Some(
            list.iter().filter_map(|v| v.as_str().map(str::to_owned)).collect::<Vec<String>>(),
        ),
        _ => None,
    };

    // class at props.class.
    let class = node.props.get("class").and_then(|v| v.as_str()).map(|s| SharedString::from(s.to_owned()));

    // native inline style (attributes.style or props.style).
    let host = JsonHost::default();
    let style = attributes.get("style").or_else(|| node.props.get("style")).and_then(|v| host.native_style(v));

    let test_id = attributes
        .get("testID")
        .or_else(|| attributes.get("testId"))
        .or_else(|| node.props.get("testID"))
        .and_then(|v| v.as_str())
        .map(str::to_owned)
        .or_else(|| data_string(node, "testid"))
        .or_else(|| data_string(node, "test-id"))
        .or_else(|| data_string(node, "testID"));

    let factory_opt = registry().get(component);

    let slots_list = slot_names(component);

    let (mut children, mut slots) = live.filter(|_| component != "Window")
        .map(|sig| live_children(sig, sink)).unwrap_or_default();
    for child in node.children.iter().filter(|_| live.is_none() && component != "Window") {
        let slot_marker = child
            .props
            .get("slot")
            .or_else(|| child.props.get("componentSlot"))
            .and_then(|v| v.as_str());
        if let Some(slot) = slot_marker {
            if let Some(static_name) = slots_list.iter().find(|n| **n == slot).copied() {
                slots.push((static_name, crate::render_with_events(child, sink)));
                continue;
            }
        }
        children.push(crate::render_with_events(child, sink));
    }

    // Slot props given directly in `attributes` cannot carry node content
    // from JSON; only child slot markers fill slots.

    // Core host primitives (not `nsh/base` `Component`s).
    if CORE_PRIMITIVES.contains(&component) {
        if node.props.get("componentRef").and_then(|v| v.as_bool()) == Some(true) {
            return error_element(format!("NSH core primitive '{component}' uses an ElementRef"));
        }
        if !renderer_names(node).is_empty() {
            return error_element(format!("NSH core primitive '{component}' does not accept render callbacks"));
        }
        let ctx = BuildCtx {
            live,
            accessibility: match accessibility_props(&attributes) {
                Ok(props) => props,
                Err(error) => return error_element(error),
            },
            attributes: attributes.clone(),
            children: std::mem::take(&mut children),
            slots,
            class: class.clone(),
            style: style.clone(),
            test_id: test_id.clone(),
            sink: sink.clone(),
            id: node.id.clone(),
            renderers: Vec::new(),
            component_ref: false,
            subscribed: subscribed.clone(),
        };
        return render_core_primitive(component, ctx, node)
            .unwrap_or_else(|| error_element(format!("nsh: unsupported core primitive `{component}`")));
    }

    let factory = match factory_opt {
        Some(f) => f,
        None => {
            return error_element(format!(
                "nsh: unknown component `{component}` (not an upstream NSH export; known: {})",
                component_names().join(", ")
            ))
        }
    };

    (factory.build)(BuildCtx {
        live,
        accessibility: AccessibilityProps::default(),
        attributes,
        children,
        slots,
        class,
        style,
        test_id,
        sink: sink.clone(),
        id: node.id.clone(),
        renderers: renderer_names(node),
        component_ref: node.props.get("componentRef").and_then(|v| v.as_bool()).unwrap_or(false),
        subscribed,
    })
}
