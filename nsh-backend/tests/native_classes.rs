use nsh_engine::EngineConfig;
use serde_json::json;
use std::sync::Arc;
use surface_nsh_backend::{root_with_dispatcher, Dispatcher, Node};

#[test]
fn native_class_constructor_methods_and_disposal_cross_json() {
    let root = |id: &str, method: &str, args: serde_json::Value, status: &str| {
        Node::from_json(&json!({"id":"root","type":"text","props":{
            "text":status,"_surfaceCalls":[{"id":id,"method":method,"arguments":args}]
        }}))
        .unwrap()
    };
    let root_initial = root("new", "Class.new", json!(["ToastManager"]), "Waiting");
    let handle = std::sync::Mutex::new(serde_json::Value::Null);
    let dispatcher = Dispatcher(Arc::new(move |event| {
        let result = event.value.unwrap();
        let id = result["id"].as_str().unwrap();
        if id != "disposed" {
            assert_eq!(result["ok"], true, "{result}");
        }
        match id {
            "new" => {
                assert_eq!(result["value"]["class"], "ToastManager");
                *handle.lock().unwrap() = result["value"].clone();
                Ok(root(
                    "push",
                    "Class.call",
                    json!([result["value"],"push","notice",{"text":"Hello"}]),
                    "Created",
                ))
            }
            "push" => Ok(root(
                "len",
                "Class.call",
                json!([*handle.lock().unwrap(), "len"]),
                "Pushed",
            )),
            "len" => {
                assert_eq!(result["value"], 1);
                Ok(root(
                    "dispose",
                    "Class.dispose",
                    json!([*handle.lock().unwrap()]),
                    "Counted",
                ))
            }
            "dispose" => Ok(root(
                "disposed",
                "Class.call",
                json!([*handle.lock().unwrap(), "len"]),
                "Disposed",
            )),
            "disposed" => {
                assert_eq!(result["ok"], false);
                Ok(Node::from_json(
                    &json!({"id":"root","type":"text","props":{"text":"Class verified"}}),
                )
                .unwrap())
            }
            _ => panic!("Unexpected response: {result}"),
        }
    }));
    let mut app = nsh_testing::Headless::start(EngineConfig::new(root_with_dispatcher(
        root_initial,
        Some(dispatcher),
    )))
    .unwrap();
    app.wait_for("Class verified").unwrap();
}

#[test]
fn animated_value_is_registered_and_can_be_updated() {
    let root = |id: &str, method: &str, args: serde_json::Value, status: &str| {
        Node::from_json(&json!({"id":"root","type":"column","props":{
            "_surfaceCalls":[{"id":id,"method":method,"arguments":args}]
        },"children":[
            {"id":"animated","type":"nsh","props":{"component":"View","class":"h-10 bg-blue-600",
                "attributes":{"animations":{"opacity":{"id":"fade","initial":0.25}}}}},
            {"id":"status","type":"text","props":{"text":status}}
        ]}))
        .unwrap()
    };
    let initial = root("set", "Animation.set", json!(["fade", 0.75]), "Waiting");
    let dispatcher = Dispatcher(Arc::new(move |event| {
        let result = event.value.unwrap();
        assert_eq!(result["ok"], true, "{result}");
        match result["id"].as_str().unwrap() {
            "set" => Ok(root(
                "derive",
                "Animation.derive",
                json!(["scaled", "fade", "mul", 2]),
                "Set",
            )),
            "derive" => {
                assert_eq!(result["value"], "scaled");
                Ok(root(
                    "compose",
                    "Animation.compose",
                    json!(["sequence", {
                        "type":"sequence", "steps":[{"type":"timing","id":"fade","to":1,"duration":100},{"type":"delay","duration":10}]
                    }]),
                    "Derived",
                ))
            }
            "compose" => {
                assert_eq!(result["value"], "sequence");
                Ok(root("read", "Animation.value", json!(["fade"]), "Composed"))
            }
            "read" => {
                assert_eq!(result["value"], 0.75);
                Ok(Node::from_json(
                    &json!({"id":"root","type":"text","props":{"text":"Animation verified"}}),
                )
                .unwrap())
            }
            _ => panic!("Unexpected response: {result}"),
        }
    }));
    let mut app = nsh_testing::Headless::start(EngineConfig::new(root_with_dispatcher(
        initial,
        Some(dispatcher),
    )))
    .unwrap();
    app.wait_for("Animation verified").unwrap();
}

#[test]
fn native_module_metadata_dispatches_real_function() {
    let initial = Node::from_json(
        &json!({"id":"root","type":"text","props":{"text":"Waiting","_surfaceCalls":[
            {"id":"os","method":"Module.call","arguments":["Os","platform"]}
        ]}}),
    )
    .unwrap();
    let dispatcher = Dispatcher(Arc::new(|event| {
        let result = event.value.unwrap();
        assert_eq!(result["ok"], true, "{result}");
        assert_eq!(result["value"], std::env::consts::OS);
        Ok(
            Node::from_json(&json!({"id":"root","type":"text","props":{"text":"Module verified"}}))
                .unwrap(),
        )
    }));
    let mut app = nsh_testing::Headless::start(EngineConfig::new(root_with_dispatcher(
        initial,
        Some(dispatcher),
    )))
    .unwrap();
    app.wait_for("Module verified").unwrap();
}

#[test]
fn media_session_setters_and_getters_do_not_shadow_each_other() {
    let call = |id: &str, arguments: serde_json::Value| {
        Node::from_json(&json!({"id":"root","type":"text","props":{
            "text":id,"_surfaceCalls":[{"id":id,"method":"Module.call","arguments":arguments}]
        }})).unwrap()
    };
    let initial = call("write", json!(["MediaSession","setMetadata",{"title":"Probe"}]));
    let dispatcher = Dispatcher(Arc::new(move |event| {
        let result = event.value.unwrap();
        assert_eq!(result["ok"], true, "{result}");
        match result["id"].as_str().unwrap() {
            "write" => Ok(call("read", json!(["MediaSession","metadata"]))),
            "read" => {
                assert_eq!(result["value"]["title"], "Probe");
                Ok(call("pause", json!(["MediaSession","setPlaybackState","paused"])))
            }
            "pause" => Ok(call("state", json!(["MediaSession","playbackState"]))),
            "state" => {
                assert_eq!(result["value"], "paused");
                Ok(Node::from_json(&json!({"id":"root","type":"text","props":{"text":"Media verified"}})).unwrap())
            }
            _ => panic!("Unexpected media response: {result}"),
        }
    }));
    let mut app = nsh_testing::Headless::start(EngineConfig::new(root_with_dispatcher(
        initial, Some(dispatcher),
    ))).unwrap();
    app.wait_for("Media verified").unwrap();
}
