//! Use the same host property decoder and event registry as NSH.
use crate::{EventSink, SurfaceEvent};
use nsh_core::{
    element::{self as e, Element, Interactive, IntoElement, IntoListener, Scrollable},
    js::host::{self, HostCx, HostInput, HostList, HostPropSpec, HostProps},
    EventKind, EventPayload, PayloadValue, Prop, Tag,
};
use serde_json::{json, Value};
use std::{borrow::Cow, sync::OnceLock};

struct Input<'a>(&'a Value);
struct List<'a>(&'a [Value]);

impl<'a> HostList for List<'a> {
    type Item = Input<'a>;
    fn len(&self) -> usize {
        self.0.len()
    }
    fn item(&self, index: usize) -> Option<Self::Item> {
        self.0.get(index).map(Input)
    }
}

impl<'a> HostInput for Input<'a> {
    type List = List<'a>;
    fn is_nullish(&self) -> bool {
        self.0.is_null()
    }
    fn json(&self) -> Option<nsh_core::JsonValue> {
        Some(self.0.clone())
    }
    fn is_object(&self) -> bool {
        self.0.is_object() || self.0.is_array()
    }
    fn as_bool(&self) -> Option<bool> {
        self.0.as_bool()
    }
    fn as_number(&self) -> Option<f64> {
        self.0.as_f64()
    }
    fn as_string(&self) -> Option<String> {
        self.0.as_str().map(str::to_owned)
    }
    fn field(&self, key: &str) -> Option<Self> {
        self.0.get(key).map(Input)
    }
    fn as_list(&self) -> Option<Self::List> {
        self.0.as_array().map(|a| List(a))
    }
    fn entries(&self) -> Vec<(String, Self)> {
        self.0
            .as_object()
            .into_iter()
            .flatten()
            .map(|(k, v)| (k.clone(), Input(v)))
            .collect()
    }
    fn truthy(&self) -> bool {
        match self.0 {
            Value::Null => false,
            Value::Bool(b) => *b,
            Value::Number(n) => n.as_f64() != Some(0.0),
            Value::String(s) => !s.is_empty(),
            _ => true,
        }
    }
    fn node(&self) -> Option<nsh_core::NodeId> {
        crate::refs::resolve(self.0.get("$nshRef")?.as_str()?)
            .ok()?
            .node()
    }
    fn animated_node(&self) -> Option<nsh_core::animation::NodeId> {
        let value = crate::animations::get(self.0.get("animation")?.as_str()?).ok()?;
        Some(e::AnimatedRef::from(value).id())
    }
}

fn bits(name: &str) -> u32 {
    host::element_bits(match name {
        "View" => Tag::View,
        "Text" => Tag::Text,
        "Image" => Tag::Image,
        "Input" => Tag::Input,
        "InputAccessoryView" => Tag::InputAccessory,
        "Scroll" => Tag::Scroll,
        "List" => Tag::List,
        "Video" => Tag::Video,
        "WebView" => Tag::WebView,
        "NavPage" => Tag::Screen,
        "NavStack" => Tag::Stack,
        "Dialog" => Tag::Modal,
        "Canvas" => Tag::Canvas,
        "GpuView" => Tag::GpuView,
        "ShaderView" => Tag::Shader,
        "ShaderEffect" => Tag::ShaderEffect,
        "ShaderTransition" => Tag::ShaderTransition,
        "ScreenEffect" => Tag::ScreenEffect,
        "ScreenTransition" => Tag::ScreenTransition,
        "Native" => Tag::Native,
        "Overlay" => return host::element_bits(Tag::Overlay) | host::on::OVERLAY,
        "Svg" => Tag::Image,
        _ => return 0,
    })
}

pub(crate) fn props(name: &str) -> impl Iterator<Item = &'static str> {
    static SPECS: OnceLock<Vec<HostPropSpec>> = OnceLock::new();
    let mask = bits(name);
    SPECS
        .get_or_init(|| {
            let mut out = vec![];
            Prop::specs(&mut e::TsTypes::default(), &mut out);
            out
        })
        .iter()
        .filter(move |s| mask & s.on != 0)
        .map(|s| s.name)
        .chain(
            [
                "activeStyle",
                "hoverStyle",
                "focusStyle",
                "disabledStyle",
                "selectedStyle",
                "checkedStyle",
                "indeterminateStyle",
                "expandedStyle",
                "pressedStyle",
                "focusWithinStyle",
                "focusVisibleStyle",
            ]
            .into_iter()
            .filter(move |_| mask != 0),
        )
        .chain(
            ["headerClass", "headerStyle"]
                .into_iter()
                .filter(move |_| mask & host::on::SCREEN != 0),
        )
        .chain((mask & host::on::LIST != 0).then_some("contentClass"))
        .chain(
            ["claimTouches", "keepTouches"]
                .into_iter()
                .filter(move |_| mask != 0),
        )
}

pub(crate) const RESPONDER_EVENTS: &[&str] = &[
    "responderGrant",
    "responderReject",
    "responderStart",
    "responderMove",
    "responderEnd",
    "responderRelease",
    "responderTerminate",
];

#[test]
fn invalid_touch_claims_are_rejected() {
    let attrs = serde_json::Map::new();
    for bad in [
        json!("end"),
        json!({"phase":"move","capture":0}),
        json!({"phase":"start","blockNative":"yes"}),
    ] {
        assert!(claim(&bad, &attrs).is_err());
    }
    assert!(claim(&json!("pan"), &attrs).is_ok());
}

fn claim(value: &Value, attrs: &serde_json::Map<String, Value>) -> Result<e::TouchClaim, String> {
    let phase = value.as_str().or_else(|| value.get("phase")?.as_str());
    let mut claim = match phase {
        Some("start") => e::TouchClaim::on_start(),
        Some("move") => e::TouchClaim::on_move(),
        Some("pan") => {
            let activation = match attrs.get("panActivation") {
                None => Default::default(),
                Some(v) => match Prop::decode(
                    "panActivation",
                    &Input(v),
                    &mut HostCx {
                        element: bits("View"),
                        ..Default::default()
                    },
                ) {
                    Some(Some(Prop::PanActivation(Some(a)))) => a,
                    _ => return Err("Invalid panActivation".into()),
                },
            };
            e::TouchClaim::on_pan(activation)
        }
        _ => return Err("claimTouches expects start, move or pan".into()),
    };
    if let Some(capture) = value.get("capture") {
        if capture.as_bool().ok_or("capture must be boolean")? {
            claim = claim.capture();
        }
    }
    if let Some(block) = value.get("blockNative") {
        claim = claim.block_native(block.as_bool().ok_or("blockNative must be boolean")?);
    }
    Ok(claim)
}

pub(crate) fn events(name: &str) -> impl Iterator<Item = (EventKind, &'static str)> {
    static EVENTS: OnceLock<Vec<(EventKind, u32, String)>> = OnceLock::new();
    let mask = bits(name);
    EVENTS
        .get_or_init(|| {
            host::EVENTS
                .iter()
                .filter_map(|&(kind, on, _, _)| {
                    let mut key = kind.handler_name().strip_prefix("on")?.to_owned();
                    key.get_mut(..1)?.make_ascii_lowercase();
                    Some((kind, on, key))
                })
                .collect()
        })
        .iter()
        .filter(move |(_, on, _)| mask & on != 0)
        .map(|(kind, _, key)| (*kind, key.as_str()))
        .chain((mask != 0).then_some((EventKind::Touch, "touch")))
        .chain((mask != 0).then_some((EventKind::TextDrop, "textDrop")))
}

// Scrollable exposes NSH's generic property setter and typed listener on ElNode.
// Keep this adapter local: no upstream patches and no access to private fields.
struct Host<E>(E);
impl<E: Element> IntoElement for Host<E> {
    fn into_element(self) -> e::AnyElement {
        self.0.into_element()
    }
}
impl<E: Element> Element for Host<E> {
    fn node(&mut self) -> &mut e::ElNode {
        self.0.node()
    }
}
impl<E: Element> Scrollable for Host<E> {}
impl<E: Element> Interactive for Host<E> {}

// NSH requires static attribute names. Bound the process-wide pool so dynamic
// PHP keys cannot retain an unlimited number of strings.
fn data_name(name: &str) -> Result<&'static str, String> {
    use std::{collections::HashSet, sync::Mutex};
    static NAMES: OnceLock<Mutex<HashSet<&'static str>>> = OnceLock::new();
    if name.is_empty()
        || name.len() > 128
        || !name
            .bytes()
            .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == b'-')
    {
        return Err(format!("Invalid data attribute: data-{name}"));
    }
    let mut pool = NAMES
        .get_or_init(Default::default)
        .lock()
        .map_err(|_| "Data attribute pool unavailable")?;
    if let Some(&existing) = pool.get(name) {
        return Ok(existing);
    }
    if pool.len() >= 1024 {
        return Err("Too many distinct data attributes".into());
    }
    let key: &'static str = Box::leak(name.to_owned().into_boxed_str());
    pool.insert(key);
    Ok(key)
}

pub(crate) fn extend<E: Element>(
    el: E,
    name: &str,
    attrs: &serde_json::Map<String, Value>,
    known: &[&str],
    subscribed: &[String],
    handled: &[&str],
    id: &str,
    sink: &EventSink,
) -> Result<E, String> {
    let mut el = Host(el);
    let mut cx = HostCx {
        element: bits(name),
        ..Default::default()
    };
    for (key, value) in attrs {
        if key == "claimTouches" {
            let claims = value
                .as_array()
                .map(Vec::as_slice)
                .unwrap_or_else(|| std::slice::from_ref(value));
            for spec in claims {
                el = el.claim_touches(claim(spec, attrs)?);
            }
            continue;
        }
        if key == "keepTouches" {
            el = el.keep_touches(value.as_bool().ok_or("keepTouches must be boolean")?);
            continue;
        }
        if let Some(attribute) = key.strip_prefix("data-") {
            let enabled = value
                .as_bool()
                .ok_or_else(|| format!("{key} must be boolean"))?;
            el = el.project_data(data_name(attribute)?, enabled);
            continue;
        }
        if known.contains(&key.as_str()) || !props(name).any(|p| p == key) {
            continue;
        }
        if let Some(make) = host::style_patch_prop(key) {
            let patch = crate::nsh_bridge::JsonHost::patch(value)?;
            el = el.set_scroll_prop(make(Some(std::rc::Rc::new(patch))));
            continue;
        }
        if let Some(make) = host::part_class_prop(key, None) {
            el = el.set_scroll_prop(make(
                value.as_str().ok_or("Expected a class string")?.into(),
            ));
            continue;
        }
        match Prop::decode(key, &Input(value), &mut cx) {
            Some(Some(prop)) => el = el.set_scroll_prop(prop),
            Some(None) if value.is_null() => (),
            _ => {
                return Err(format!(
                    "nsh: invalid {name}.{key}: {}",
                    cx.warnings.join("; ")
                ))
            }
        }
    }
    let responder = |name: &'static str| {
        let (id, sink) = (id.to_owned(), sink.clone());
        move |event: &e::ResponderEvent| {
            let g = event.gesture;
            sink(SurfaceEvent {
                id: id.clone(),
                name,
                value: Some(json!({
                    "location":point(event.location),"page":point(event.page),
                    "timestamp":event.timestamp,"modifiers":modifiers(event.modifiers),
                    "gesture":{"position":point(g.position),"origin":point(g.origin),
                        "delta":point(g.delta),"vx":g.vx,"vy":g.vy,"activeTouches":g.active_touches}
                })),
            });
        }
    };
    for &key in RESPONDER_EVENTS {
        if subscribed.iter().any(|s| s == key) {
            let listener = responder(key);
            el = match key {
                "responderGrant" => el.on_responder_grant(listener),
                "responderReject" => el.on_responder_reject(listener),
                "responderStart" => el.on_responder_start(listener),
                "responderMove" => el.on_responder_move(listener),
                "responderEnd" => el.on_responder_end(listener),
                "responderRelease" => el.on_responder_release(listener),
                "responderTerminate" => el.on_responder_terminate(listener),
                _ => unreachable!(),
            };
        }
    }
    for (kind, key) in events(name) {
        if handled.contains(&key) || !subscribed.iter().any(|k| k == key) {
            continue;
        }
        let (id, sink) = (id.to_owned(), sink.clone());
        let listener = move |data: &EventPayload| {
            sink(SurfaceEvent {
                id: id.clone(),
                name: key,
                value: Some(payload(data)),
            })
        };
        el = el.listen_scroll(kind, listener.into_listener(), |v| Some(Cow::Borrowed(v)));
    }
    Ok(el.0)
}

fn point(p: e::Point<e::Points>) -> Value {
    json!({"x":p.x.0,"y":p.y.0})
}
fn bounds(b: e::Bounds<e::Points>) -> Value {
    json!({"x":b.origin.x.0,"y":b.origin.y.0,"width":b.size.width.0,"height":b.size.height.0})
}
fn field(v: &PayloadValue) -> Value {
    match v {
        PayloadValue::Null => Value::Null,
        PayloadValue::Bool(b) => json!(b),
        PayloadValue::Number(n) => json!(n),
        PayloadValue::Str(s) => json!(s),
        PayloadValue::Point(p) => point(*p),
        PayloadValue::Bounds(b) => bounds(*b),
        PayloadValue::Size(s) => json!({"width":s.width.0,"height":s.height.0}),
    }
}
fn modifiers(m: nsh_core::keymap::Modifiers) -> Value {
    json!({"ctrl":m.ctrl,"alt":m.alt,"shift":m.shift,"cmd":m.cmd,"altGraph":m.alt_graph})
}
pub(crate) fn payload(data: &EventPayload) -> Value {
    use base64::{engine::general_purpose::STANDARD, Engine};
    use EventPayload::*;
    match data {
        Value(v) => field(v),
        Map(fields) => serde_json::Value::Object(
            fields
                .iter()
                .map(|(k, v)| (k.to_string(), field(v)))
                .collect(),
        ),
        Json(v) => v.clone(),
        Layout(b) => bounds(*b),
        Scroll(p) => point(*p),
        Image(s) => json!({"width":s.width.0,"height":s.height.0}),
        Error { message } => json!({"message":message}),
        Text { text, count } => json!({"text":text,"count":count}),
        Native { name, data } => json!({"name":name.as_ref(),"data":data}),
        TextDrop(t) => json!({"text":t.text,"html":t.html,"pagePosition":point(t.page_position)}),
        Touch(t) => json!({"phase":format!("{:?}",t.phase).to_lowercase(),"timestamp":t.timestamp,
            "modifiers":modifiers(t.modifiers),"activated":t.activated.and_then(crate::refs::id_for_node),
            "points":t.points.iter().map(|p|json!({
                "id":p.id,"target":crate::refs::id_for_node(p.target),"page":point(p.page),
                "location":point(p.location),"changed":p.changed,"pointerType":p.pointer_type.name(),
                "pressure":p.pressure,"tiltX":p.tilt_x,"tiltY":p.tilt_y,"eraser":p.eraser,"barrel":p.barrel,
                "coalesced":p.coalesced.iter().map(|s|json!({"timestamp":s.timestamp,"page":point(s.page),
                    "location":point(s.location),"pressure":s.pressure,"tiltX":s.tilt_x,"tiltY":s.tilt_y})).collect::<Vec<_>>()
            })).collect::<Vec<_>>()}),
        Press(p) => json!({"x":p.position.x.0,"y":p.position.y.0,"clicks":p.clicks,
            "pagePosition":point(p.page_position),"modifiers":modifiers(p.modifiers)}),
        Key(k) => json!({"key":k.key.as_str(),"code":k.code.as_str(),"repeat":k.repeat,
            "timestamp":k.timestamp,"cancelled":k.cancelled,"defaultPrevented":k.default_prevented,"modifiers":modifiers(k.modifiers)}),
        Mouse(m) => json!({"position":point(m.position),"pagePosition":point(m.page_position),
            "button":m.button.map(|b| b.name()),"pointerType":m.pointer_type.name(),
            "pressedButton":m.pressed_button.map(|b| b.name()),
            "pressure":m.pressure,"tiltX":m.tilt_x,"tiltY":m.tilt_y,"modifiers":modifiers(m.modifiers)}),
        ContextMenu(m) => {
            json!({"position":point(m.position),"pagePosition":point(m.page_position),
            "pointerType":m.pointer_type.map(|t| t.name()),"modifiers":modifiers(m.modifiers)})
        }
        Wheel(w) => json!({"position":point(w.position),"pagePosition":point(w.page_position),
            "deltaX":w.delta.xy().0,"deltaY":w.delta.xy().1,"deltaMode":w.delta.mode_name(),"modifiers":modifiers(w.modifiers)}),
        Pinch(p) => json!({"position":point(p.position),"pagePosition":point(p.page_position),
            "delta":p.delta.0,"phase":format!("{:?}",p.phase).to_lowercase(),"modifiers":modifiers(p.modifiers)}),
        Pan {
            origin,
            translation,
            velocity_x,
            velocity_y,
            value_x,
            value_y,
        }
        | PanCancelled {
            origin,
            translation,
            velocity_x,
            velocity_y,
            value_x,
            value_y,
        } => {
            json!({"origin":point(*origin),"translation":point(*translation),"velocityX":velocity_x,"velocityY":velocity_y,
                "valueX":value_x.map(|v| v.0),"valueY":value_y.map(|v| v.0),"cancelled":matches!(data,PanCancelled{..})})
        }
        TextLayout(lines) => {
            json!({"lines":lines.iter().map(|l| json!({"text":l.text,"start":l.start,"end":l.end,
            "x":l.x.0,"y":l.y.0,"width":l.width.0,"height":l.height.0,"ascender":l.ascender.0,"descender":l.descender.0,
            "capHeight":l.cap_height.0,"xHeight":l.x_height.0})).collect::<Vec<_>>()})
        }
        FileDrop(uris) => json!({"uris":uris}),
        FileDropAt {
            uris,
            page_position,
            modifiers: keys,
        } => json!({"uris":uris,"pagePosition":point(*page_position),"modifiers":modifiers(*keys)}),
        FileContents(f) => {
            json!({"uris":f.uris,"links":f.links,"mimeTypes":f.mime_types,"pagePosition":f.page_position.map(point),
            "modifiers":modifiers(f.modifiers),
            "files":f.files.iter().map(|file| json!({"name":file.name,"mime":file.mime,"len":file.len,"base64":STANDARD.encode(file.data.bytes())})).collect::<Vec<_>>()})
        }
        Paste(p) => json!({"text":p.text,"html":p.html,"uris":p.uris,
            "files":p.files.iter().map(|f| json!({"name":f.name,"mime":f.mime,"len":f.len,"base64":STANDARD.encode(&f.data)})).collect::<Vec<_>>(),
            "tooLarge":p.too_large.iter().map(|f| json!({"name":f.name,"mime":f.mime,"len":f.len})).collect::<Vec<_>>()}),
        _ => serde_json::Value::Null,
    }
}

#[test]
fn file_drops_preserve_modifier_keys() {
    let mut keys = nsh_core::keymap::Modifiers::default();
    keys.ctrl = true;
    let mut contents = nsh_core::FileContents::default();
    contents.modifiers = keys;
    for event in [
        EventPayload::FileDropAt {
            uris: vec!["file:///demo".into()],
            page_position: Default::default(),
            modifiers: keys,
        },
        EventPayload::FileContents(Box::new(contents)),
    ] {
        let data = payload(&event);
        assert_eq!(data["modifiers"]["ctrl"], true);
        assert_eq!(data["modifiers"]["shift"], false);
    }
}
