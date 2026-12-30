use nsh_engine::EngineConfig;
use surface_nsh_backend::{Node, component_names, root_from_node};

#[test]
fn catalog_components_mount_in_headless_engine() {
    assert_eq!(component_names().len(), 123);
    for name in component_names() {
        let attributes = match name {
            "AccordionItem" => serde_json::json!({"value":"one"}),
            "CarouselPaginationItem" => serde_json::json!({"index":0}),
            "GpuView" => serde_json::json!({"renderer":"surface/gpu-probe"}),
            "OtpInput" => serde_json::json!({"length":6}),
            "Pagination" => serde_json::json!({"page":1,"totalPages":2}),
            "Plot" => serde_json::json!({"data":[]}),
            "Sankey" => serde_json::json!({"links":[]}),
            "ShortcutInput" => serde_json::json!({"defaultValue":"ctrl+shift+t"}),
            "List" => serde_json::json!({"followEnd":24,"followEndAnimated":true}),
            "View" => serde_json::json!({"sharedScope":"card","sharedResize":"scale"}),
            _ => serde_json::json!({}),
        };
        let node = Node::from_json(&serde_json::json!({
            "id":"root","type":"column","children":[
                {"id":"component","type":"nsh","props":{"component":name,"attributes":attributes}},
                {"id":"marker","type":"text","props":{"text":"Mount complete"}}
            ]
        })).unwrap();
        let mut app = nsh_testing::Headless::start(EngineConfig::new(root_from_node(node))).unwrap();
        app.wait_for("Mount complete").unwrap_or_else(|err| panic!("{name}: {err}"));
        let texts = app.screen().texts();
        assert!(!texts.iter().any(|text| text.starts_with("nsh:")), "{name}: {texts:?}");
    }
}

#[test]
fn missing_gpu_renderer_reports_an_error_to_the_php_handler() {
    use serde_json::json;
    use std::sync::Arc;
    use surface_nsh_backend::{root_with_dispatcher, Dispatcher};

    let node = Node::from_json(&json!({
        "id":"gpu","type":"nsh","props":{"component":"GpuView",
        "attributes":{"renderer":"surface/missing"},"events":["error"]}
    }))
    .unwrap();
    let dispatcher = Dispatcher(Arc::new(move |event| {
        assert_eq!((event.id.as_str(), event.name), ("gpu", "error"));
        let data = event.value.unwrap();
        assert!(data["message"].as_str().unwrap().contains("surface/missing"));
        Ok(Node::from_json(&json!({
            "id":"result","type":"text","props":{"text":"Renderer error received"}
        }))
        .unwrap())
    }));
    let config = EngineConfig::new(root_with_dispatcher(node, Some(dispatcher)));
    let mut app = nsh_testing::Headless::start(config).unwrap();
    app.wait_for("Renderer error received").unwrap();
}

#[test]
fn shortcut_input_records_and_clears_through_the_php_event_bridge() {
    use nsh_core::platform::{Idiom, Os};
    use serde_json::json;
    use std::sync::{Arc, Mutex};
    use surface_nsh_backend::{root_with_dispatcher, Dispatcher};

    let node = Node::from_json(&json!({
        "id":"recorder","type":"nsh","props":{"component":"ShortcutInput",
        "attributes":{"placeholder":"Record shortcut"},"events":["change"],"class":"h-12"}
    })).unwrap();
    let changes = Arc::new(Mutex::new(Vec::new()));
    let events = changes.clone();
    let frame = node.clone();
    let dispatcher = Dispatcher(Arc::new(move |event| {
        assert_eq!((event.id.as_str(), event.name), ("recorder", "change"));
        events.lock().unwrap().push(event.value.unwrap());
        Ok(frame.clone())
    }));
    let mut config = EngineConfig::new(root_with_dispatcher(node, Some(dispatcher)));
    config.environment.os = Os::Linux;
    config.environment.idiom = Idiom::Desktop;
    let mut app = nsh_testing::Headless::start(config).unwrap();
    app.wait_for("Record shortcut").unwrap();
    app.press_key("tab").unwrap();
    app.press_key("ctrl+k").unwrap();
    app.wait_for("Ctrl+K").unwrap();
    app.press_key("backspace").unwrap();
    app.wait_for("Record shortcut").unwrap();
    assert_eq!(*changes.lock().unwrap(), [json!({"value":"ctrl+k"}), json!({"value":""})]);
}

#[test]
fn nsh_unknown_component_errors_visibly() {
    let node = Node::from_json(&serde_json::json!({
        "id": "x", "type": "nsh",
        "props": { "component": "NoSuchThing", "attributes": {} },
        "children": []
    })).unwrap();
    let mut app = nsh_testing::Headless::start(EngineConfig::new(root_from_node(node))).unwrap();
    app.wait_for("text:/NoSuchThing/").unwrap();
}

#[test]
fn nsh_button_renders_and_forwards_events() {
    use std::sync::{Arc, Mutex};
    use surface_nsh_backend::{Dispatcher, SurfaceEvent, root_with_dispatcher};

    let events = Arc::new(Mutex::new(Vec::new()));
    let ev2 = events.clone();
    let node = Node::from_json(&serde_json::json!({
        "id": "b", "type": "nsh",
        "props": { "component": "Button", "attributes": {}, "class": "bg-blue-600", "events": ["press"] },
        "children": [{ "id": "t", "type": "text", "props": {"text": "Go"}, "children": [] }]
    })).unwrap();
    let ret = node.clone();
    let dispatcher = Dispatcher(Arc::new(move |e: SurfaceEvent| {
        ev2.lock().unwrap().push((e.id.clone(), e.name));
        Ok(ret.clone())
    }));
    let mut app = nsh_testing::Headless::start(EngineConfig::new(
        root_with_dispatcher(node.clone(), Some(dispatcher)))).unwrap();
    app.wait_for("Go").unwrap();
    app.press("Go").unwrap();
    app.wait_for("Go").unwrap();
    let evs = events.lock().unwrap();
    assert!(evs.iter().any(|(id, name)| id == "b" && *name == "press"), "events: {evs:?}");
    // pressDown/pressUp suppressed because only `press` subscribed.
    assert!(!evs.iter().any(|(_, name)| *name == "pressDown"), "events: {evs:?}");
}

#[test]
fn nsh_switch_generic_attributes() {
    let node = Node::from_json(&serde_json::json!({
        "id": "s", "type": "nsh",
        "props": { "component": "Switch", "attributes": { "checked": true }, "class": "", "children": [] },
        "children": []
    })).unwrap();
    let _app = nsh_testing::Headless::start(EngineConfig::new(root_from_node(node))).unwrap();
}

#[test]
fn registry_has_base_components() {
    let names = component_names();
    assert!(names.contains(&"Button"));
    assert!(names.contains(&"Switch"));
    assert!(names.contains(&"Progress"));
    assert!(names.contains(&"Slider"));
    assert!(names.contains(&"Checkbox"));
    assert!(names.contains(&"Table"));
    assert!(names.len() >= 70, "{}", names.len());
}
