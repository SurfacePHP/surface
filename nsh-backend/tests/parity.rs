//! Independent inventory of the APIs exported by the linked NSH build.
#![cfg(feature = "full")]
use nsh_core::{
    element as e,
    js::host::{self, HostProps},
    Prop, Tag,
};
use serde_json::{json, Value};
use std::{
    collections::BTreeSet,
    sync::{Arc, Mutex},
};
use surface_nsh_backend::{self as surface, Dispatcher, Node};

fn entries(v: &Value) -> &[Value] {
    v.as_array().unwrap()
}

#[test]
fn upstream_api() {
    let components = surface::component_catalog();
    let modules = surface::module_catalog();
    let classes = surface::class_catalog();
    let mut missing = BTreeSet::new();
    let mut counts = std::collections::BTreeMap::new();
    let mut check = |group: &'static str, key: String, ok: bool| {
        let count = counts.entry(group).or_insert((0, 0));
        count.1 += 1;
        if ok {
            count.0 += 1;
        } else {
            missing.insert(format!("{group}: {key}"));
        }
    };
    let base = nsh_base::registry();
    let extra = nsh_extra::registry();
    for registry in base
        .sets()
        .into_iter()
        .chain(extra.sets())
        .chain(nsh_core::runtime::registries())
    {
        let ns = registry
            .namespace()
            .or_else(|| registry.specifier())
            .unwrap_or("nsh");
        for spec in registry.specs() {
            let name = &spec.export;
            let component = entries(&components).iter().find(|c| c["name"] == *name);
            check("components", name.clone(), component.is_some());
            let Some(c) = component else { continue };
            for p in &spec.props {
                let kind = format!("{:?}", p.kind).to_lowercase();
                check(
                    "component props",
                    format!("{name}.{}", p.name),
                    kind != "items"
                        && entries(&c["props"]).iter().any(|v| {
                            v["name"] == p.name && v["kind"] == kind && v["optional"] == p.optional
                        }),
                );
            }
            for slot in spec.slots() {
                check(
                    "slots",
                    format!("{name}.{slot}"),
                    entries(&c["slots"]).iter().any(|v| v == slot),
                );
            }
            for event in &spec.events {
                check(
                    "component events",
                    format!("{name}.{}", event.name),
                    entries(&c["events"]).iter().any(|v| v == event.name),
                );
            }
            for method in &spec.methods {
                check(
                    "component methods",
                    format!("{name}.{}", method.name),
                    entries(&c["methods"])
                        .iter()
                        .any(|v| v["name"] == method.name),
                );
            }
        }
        for spec in registry.module_specs() {
            let name = spec.name;
            let module = entries(&modules)
                .iter()
                .find(|m| m["module"] == ns && m["name"] == name);
            check("modules", format!("{ns}.{name}"), module.is_some());
            let Some(m) = module else { continue };
            for f in &spec.functions {
                let mut member = f.name.to_owned();
                if f.setter {
                    member[..1].make_ascii_uppercase();
                    member.insert_str(0, "set");
                }
                check(
                    "module functions",
                    format!("{ns}.{name}.{member}"),
                    entries(&m["functions"])
                        .iter()
                        .any(|v| v["name"] == member && v["setter"] == f.setter
                            && v["getter"] == f.getter && v["dispatchable"] == true),
                );
            }
            for c in &spec.constants {
                check(
                    "constants",
                    format!("{ns}.{name}.{}", c.name),
                    entries(&m["constants"]).iter().any(|v| v == c.name),
                );
            }
        }
        for spec in registry.class_specs() {
            let name = spec.name;
            let class = entries(&classes)
                .iter()
                .find(|m| m["module"] == ns && m["name"] == name);
            check("classes", format!("{ns}.{name}"), class.is_some());
            let Some(c) = class else { continue };
            for member in &spec.members {
                let kind = format!("{:?}", member.kind).to_lowercase();
                check(
                    "class members",
                    format!("{ns}.{name}.{kind}:{}", member.name),
                    entries(&c["members"])
                        .iter()
                        .any(|v| v["name"] == member.name && v["kind"] == kind),
                );
            }
        }
    }
    let mut props = vec![];
    Prop::specs(&mut e::TsTypes::default(), &mut props);
    assert!(!props.is_empty(), "NSH declarations unavailable");
    for (name, tag) in [
        ("View", Tag::View),
        ("Text", Tag::Text),
        ("Image", Tag::Image),
        ("Svg", Tag::Image),
        ("Input", Tag::Input),
        ("InputAccessoryView", Tag::InputAccessory),
        ("Scroll", Tag::Scroll),
        ("List", Tag::List),
        ("WebView", Tag::WebView),
        ("Video", Tag::Video),
        ("Canvas", Tag::Canvas),
        ("GpuView", Tag::GpuView),
        ("ShaderView", Tag::Shader),
        ("ShaderEffect", Tag::ShaderEffect),
        ("ShaderTransition", Tag::ShaderTransition),
        ("ScreenEffect", Tag::ScreenEffect),
        ("ScreenTransition", Tag::ScreenTransition),
        ("NavPage", Tag::Screen),
        ("NavStack", Tag::Stack),
        ("Native", Tag::Native),
        ("Overlay", Tag::Overlay),
        ("Dialog", Tag::Modal),
    ] {
        let mask = host::element_bits(tag)
            | if name == "Overlay" {
                host::on::OVERLAY
            } else {
                0
            };
        let component = entries(&components).iter().find(|c| c["name"] == name);
        check("host elements", name.into(), component.is_some());
        let Some(c) = component else { continue };
        for p in props.iter().filter(|p| p.on & mask != 0) {
            check(
                "host props",
                format!("{name}.{}", p.name),
                entries(&c["props"]).iter().any(|v| v["name"] == p.name),
            );
        }
        for &(kind, on, _, _) in host::EVENTS {
            if on & mask == 0 {
                continue;
            }
            let mut key = kind.handler_name().trim_start_matches("on").to_owned();
            key[..1].make_ascii_lowercase();
            check(
                "host events",
                format!("{name}.{key}"),
                entries(&c["events"]).iter().any(|v| v == &key),
            );
        }
    }
    if let Ok(file) = std::env::var("SURFACE_NSH_REFS") {
        for method in std::fs::read_to_string(file).unwrap().lines() {
            check(
                "element methods",
                method.into(),
                surface::SERVICE_NAMES.contains(&method),
            );
        }
    }
    if let Ok(file) = std::env::var("SURFACE_NSH_REPORT") {
        let report = json!({"components":components, "classes":classes, "modules":modules,
            "services":surface::SERVICE_NAMES,"counts":counts,"missing":missing});
        std::fs::write(file, serde_json::to_vec_pretty(&report).unwrap()).unwrap();
    }
    println!("\nNSH API inventory (registered / upstream)");
    for (group, (ok, total)) in counts {
        println!("{group:20} {ok}/{total}");
    }
    assert!(
        missing.is_empty(),
        "Missing:\n{}",
        missing.into_iter().collect::<Vec<_>>().join("\n")
    );
}

#[test]
fn host_decoder_and_event_delivery() {
    let node = Node::from_json(&json!({"id":"root","type":"column","children":[
        {"id":"target","type":"nsh","props":{"component":"View","attributes":{"data-current":true,"hitSlop":4,"hoverStyle":{"opacity":0.5}},
         "events":["longPress"]},"children":[{"id":"label","type":"text","props":{"text":"Hold here"}}]},
        {"id":"field","type":"nsh","props":{"component":"Input","attributes":{"maxLength":3,"defaultValue":"ab","spellCheck":false,"keyboardType":"ascii-capable"}}},
        {"id":"scroll","type":"nsh","props":{"component":"Scroll","attributes":{"pagingEnabled":true,"maximumZoomScale":2.0,"smoothWheel":false,"wheelMomentum":true}}},
        {"id":"marker","type":"text","props":{"text":"Ready"}}
    ]})).unwrap();
    let events = Arc::new(Mutex::new(vec![]));
    let out = events.clone();
    let frame = node.clone();
    let dispatcher = Dispatcher(Arc::new(move |event| {
        out.lock()
            .unwrap()
            .push((event.id, event.name, event.value));
        Ok(frame.clone())
    }));
    let mut app = nsh_testing::Headless::start(nsh_engine::EngineConfig::new(
        surface::root_with_dispatcher(node, Some(dispatcher)),
    ))
    .unwrap();
    app.wait_for("Ready").unwrap();
    let texts = app.screen().texts();
    assert!(!texts.iter().any(|s| s.starts_with("nsh:")), "{texts:?}");
    assert_eq!(
        app.screen().input_field_text("id:field").unwrap(),
        Some("ab")
    );
    app.type_text("id:field", "cdef").unwrap();
    assert_eq!(
        app.screen().input_field_text("id:field").unwrap(),
        Some("abc")
    );
    app.long_press("Hold here").unwrap();
    app.wait_for("Ready").unwrap();
    assert!(events
        .lock()
        .unwrap()
        .iter()
        .any(|(id, name, data)| id == "target"
            && *name == "longPress"
            && data.as_ref().is_some_and(|v| v["x"].is_number())));
}

#[test]
fn wheel_observer_can_be_replaced_and_removed_without_remounting() {
    use nsh_core::geometry::{point, px};
    let frame = |status: &str, calls: Value| {
        Node::from_json(&json!({
            "id":"root","type":"column","props":{"_surfaceCalls":calls},
            "children":[
                {"id":"target","type":"nsh","props":{"component":"View","class":"w-48 h-12"},
                    "children":[{"id":"area","type":"text","props":{"text":"Wheel here"}}]},
                {"id":"next","type":"button","props":{"text":"Next"}},
                {"id":"status","type":"text","props":{"text":status}}
            ]
        })).unwrap()
    };
    let listen = |id: &str, callback: Value| json!([{
        "id":id,"method":"Element.listenWheel","arguments":["target",callback]
    }]);
    let initial = frame("Starting", listen("First", json!({"$nshCallback":"a"})));
    let seen = Arc::new(Mutex::new(Vec::new()));
    let results = seen.clone();
    let dispatcher = Dispatcher(Arc::new(move |event| match event.name {
        "__nsh_callback" => {
            let args = event.value.unwrap();
            assert_ne!(args[0]["deltaY"].as_f64().unwrap(), 0.0);
            results.lock().unwrap().push(event.id);
            Ok(Node::default())
        }
        "__service_result" => {
            let result = event.value.unwrap();
            assert_eq!(result["ok"], true, "{result}");
            Ok(frame(result["id"].as_str().unwrap(), json!([])))
        }
        "click" => {
            let calls = if results.lock().unwrap().len() == 1 {
                listen("Second", json!({"$nshCallback":"b"}))
            } else {
                listen("Stopped", Value::Null)
            };
            Ok(frame("Updating", calls))
        }
        _ => panic!("Unexpected event {}", event.name),
    }));
    let mut config = nsh_engine::EngineConfig::new(surface::root_with_dispatcher(initial, Some(dispatcher)));
    config.environment.os = nsh_core::platform::Os::Linux;
    config.environment.idiom = nsh_core::platform::Idiom::Desktop;
    let mut app = nsh_testing::Headless::start(config).unwrap();
    for (status, expected) in [("First", &["a"][..]), ("Second", &["a", "b"]), ("Stopped", &["a", "b"])] {
        app.wait_for(status).unwrap();
        app.wheel("Wheel here", point(px(0.0), px(12.0))).unwrap();
        assert_eq!(*seen.lock().unwrap(), expected, "{status}");
        if status != "Stopped" {
            app.press("Next").unwrap();
        }
    }
}

#[test]
fn responder_claims_and_reports_movement() {
    use nsh_core::geometry::{point, px};
    use nsh_testing::{TouchAction, TouchPointer};
    let frame = Node::from_json(&json!({"id":"pad","type":"nsh","props":{
        "component":"View","class":"w-32 h-32","attributes":{"claimTouches":{"phase":"start","capture":true},"keepTouches":true},
        "events":["responderGrant","responderMove","responderRelease"]
    },"children":[{"id":"label","type":"text","props":{"text":"Pad"}}]})).unwrap();
    let initial = frame.clone();
    let events = Arc::new(Mutex::new(Vec::new()));
    let out = events.clone();
    let dispatcher = Dispatcher(Arc::new(move |event| {
        out.lock().unwrap().push((event.name, event.value));
        Ok(frame.clone())
    }));
    let mut app = nsh_testing::Headless::start(nsh_engine::EngineConfig::new(
        surface::root_with_dispatcher(initial, Some(dispatcher)),
    ))
    .unwrap();
    app.wait_for("Pad").unwrap();
    app.touch(&[TouchPointer::new(
        1,
        vec![
            TouchAction::Down {
                target: "id:pad".into(),
                position: Some(point(px(4.), px(5.))),
            },
            TouchAction::Move {
                position: point(px(24.), px(5.)),
            },
            TouchAction::Up,
        ],
    )])
    .unwrap();
    let events = events.lock().unwrap();
    assert_eq!(
        events.iter().map(|e| e.0).collect::<Vec<_>>(),
        ["responderGrant", "responderMove", "responderRelease"]
    );
    assert_eq!(events[1].1.as_ref().unwrap()["gesture"]["delta"]["x"], 20.0);
}

#[test]
fn nested_uncontrolled_input_survives_sibling_update() {
    let frame = |label: &str| {
        Node::from_json(&json!({
            "id":"outer","type":"nsh","props":{"component":"View","events":[]},
            "children":[{"id":"entry","type":"nsh","props":{"component":"Input","events":[],
                "attributes":{"defaultValue":"a"}}},
                {"id":"update","type":"button","props":{"text":label}}]
        }))
        .unwrap()
    };
    let initial = frame("Update");
    let dispatcher = Dispatcher(Arc::new(move |_| Ok(frame("Updated"))));
    let mut app = nsh_testing::Headless::start(nsh_engine::EngineConfig::new(
        surface::root_with_dispatcher(initial, Some(dispatcher)),
    ))
    .unwrap();
    app.wait_for("Update").unwrap();
    app.type_text("id:entry", "bc").unwrap();
    app.press("Update").unwrap();
    app.wait_for("Updated").unwrap();
    assert_eq!(
        app.screen().input_field_text("id:entry").unwrap(),
        Some("abc")
    );
}

#[test]
fn translations_and_download_errors_cross_the_bridge() {
    fn request(method: &str, args: Value) -> Node {
        Node::from_json(&json!({"id":"root","type":"text","props":{"text":method,
            "_surfaceCalls":[{"id":method,"method":method,"arguments":args}]}}))
        .unwrap()
    }
    let initial = request(
        "Locale.addTranslations",
        json!([{"ru":{"hello":"Привет, %{name}!"}}]),
    );
    let dispatcher = Dispatcher(Arc::new(move |event| {
        let result = event.value.unwrap();
        let method = result["id"].as_str().unwrap();
        assert_eq!(result["ok"], !method.starts_with("WebView."), "{result}");
        Ok(match method {
            "Locale.addTranslations" => request("Locale.availableLocales", json!([])),
            "Locale.availableLocales" => {
                assert!(result["value"].as_array().unwrap().contains(&json!("ru")));
                request("Locale.t", json!(["hello",{"locale":"ru-RU","name":"Мир"}]))
            }
            "Locale.t" => {
                assert_eq!(result["value"], "Привет, Мир!");
                request("WebView.acceptDownload", json!(["absent", "id", "/file"]))
            }
            "WebView.acceptDownload" => {
                assert_eq!(result["error"], "Unknown WebView download");
                request("WebView.cancelDownload", json!(["absent", "id"]))
            }
            "WebView.cancelDownload" => {
                assert_eq!(result["error"], "Unknown WebView download");
                Node::from_json(&json!({"id":"root","type":"text","props":{"text":"Verified"}}))
                    .unwrap()
            }
            _ => panic!("Unexpected reply: {result}"),
        })
    }));
    let mut app = nsh_testing::Headless::start(nsh_engine::EngineConfig::new(
        surface::root_with_dispatcher(initial, Some(dispatcher)),
    ))
    .unwrap();
    app.wait_for("Verified").unwrap();
}

#[test]
fn service_results_cross_the_engine_boundary() {
    let calls = [
        ("Desktop.displays", json!([])),
        ("Window.state", json!(["main"])),
        ("Fps.enabled", json!([])),
        ("Keyboard.keyLabel", json!(["mod+k"])),
        ("Platform.roundToNearestPixel", json!([3.0])),
        ("Element.commitComposition", json!(["field"])),
        ("Element.cancelPress", json!(["field"])),
        ("Element.focusBackOrigin", json!(["field"])),
        (
            "Element.animateLayout",
            json!(["field",{"curve":"linear","duration":200}]),
        ),
    ];
    let frame = Node::from_json(&json!({"id":"root","type":"column","children":[
        {"id":"field","type":"nsh","props":{"component":"Input","events":[]}},
        {"id":"status","type":"text","props":{"text":"Waiting"}}
    ]}))
    .unwrap();
    let mut initial = frame.clone();
    initial.props.insert(
        "_surfaceCalls".into(),
        Value::Array(
            calls
                .iter()
                .map(|(method, args)| json!({"id":method,"method":method,"arguments":args}))
                .collect(),
        ),
    );
    let seen = Mutex::new(BTreeSet::new());
    let dispatcher = Dispatcher(Arc::new(move |event| {
        let mut response = frame.clone();
        assert_eq!(event.name, "__service_result");
        let result = event.value.unwrap();
        assert_eq!(result["ok"], true, "{result}");
        let mut seen = seen.lock().unwrap();
        assert!(seen.insert(result["id"].as_str().unwrap().to_owned()));
        if seen.len() == calls.len() {
            let children = Arc::make_mut(&mut response.children);
            children[1].text = Some("Done".into());
            children[1].props.insert("text".into(), json!("Done"));
        }
        Ok(response)
    }));
    let mut app = nsh_testing::Headless::start(nsh_engine::EngineConfig::new(
        surface::root_with_dispatcher(initial, Some(dispatcher)),
    ))
    .unwrap();
    app.wait_for("Done").unwrap();
}
