use nsh_engine::EngineConfig;
use serde_json::json;
use std::sync::Arc;
use surface_nsh_backend::{root_with_dispatcher, Dispatcher, Node};

#[test]
fn component_api_decodes_arguments_and_preserves_native_editor_state() {
    let root = |calls: serde_json::Value, status: &str| {
        Node::from_json(&json!({
        "id":"root","type":"column","props":{"_surfaceCalls":calls},
        "children":[
            {"id":"editor","type":"nsh","props":{
                "component":"Editor", "componentRef":true, "attributes":{"defaultValue":"Original"},
                "class":"h-48", "events":[]
            }},
            {"id":"status","type":"text","props":{"text":status}}
        ]
    })).unwrap()
    };
    let call = |id: &str, arguments: serde_json::Value| {
        json!([
            {"id":id,"method":"Component.call","arguments":arguments}
        ])
    };
    let initial = root(call("get", json!(["editor", "value"])), "Waiting");
    let dispatcher = Dispatcher(Arc::new(move |event| {
        let result = event.value.unwrap();
        match result["id"].as_str().unwrap() {
            "get" => {
                assert_eq!(result["ok"], true, "{result}");
                assert_eq!(result["value"], "Original");
                Ok(root(
                    call("set", json!(["editor", "setValue", "Changed by PHP"])),
                    "Read",
                ))
            }
            "set" => {
                assert_eq!(result["ok"], true, "{result}");
                Ok(root(call("verify", json!(["editor", "value"])), "Set"))
            }
            "verify" => {
                assert_eq!(result["ok"], true, "{result}");
                assert_eq!(result["value"], "Changed by PHP");
                Ok(root(
                    call("invalid", json!(["editor", "setValue", 123])),
                    "Verified",
                ))
            }
            "invalid" => {
                assert_eq!(result["ok"], false, "{result}");
                Ok(root(json!([]), "API verified"))
            }
            _ => panic!("Unexpected response: {result}"),
        }
    }));
    let mut app = nsh_testing::Headless::start(EngineConfig::new(root_with_dispatcher(
        initial,
        Some(dispatcher),
    )))
    .unwrap();
    app.wait_for("API verified").unwrap();
}

#[test]
fn table_diff_and_editor_expose_the_new_navigation_methods() {
    let calls = [
        json!(["table", "scrollToOffset", {"x":0,"y":0}, false]),
        json!(["table", "scrollOffset"]),
        json!(["diff", "revealLine", "new", 0]),
        json!(["diff", "visibleRange"]),
        json!(["editor", "revealLineAtTop", 0]),
        json!(["editor", "offsetAt", {"x":0,"y":0}]),
        json!(["editor", "offsetAt", "invalid"]),
    ];
    let frame = move |step: usize| {
        let (pending, status) = match calls.get(step) {
            Some(args) => (
                json!([{"id":step.to_string(), "method":"Component.call", "arguments":args}]),
                "Waiting",
            ),
            None => (json!([]), "Navigation verified"),
        };
        let component = |id: &str, name: &str, attrs: serde_json::Value| {
            json!({"id":id, "type":"nsh", "props":{
                "component":name, "componentRef":true, "class":"h-32", "attributes":attrs, "events":[]
            }})
        };
        Node::from_json(&json!({
            "id":"root", "type":"column", "props":{"_surfaceCalls":pending},
            "children":[
                {"id":"status","type":"text","props":{"text":status}},
                component("table", "DataTable", json!({})),
                component("diff", "DiffView", json!({"oldValue":"old","newValue":"new"})),
                component("editor", "Editor", json!({"defaultValue":"Original"}))
            ]
        }))
        .unwrap()
    };
    let initial = frame(0);
    let dispatcher = Dispatcher(Arc::new(move |event| {
        let result = event.value.unwrap();
        let step = result["id"].as_str().unwrap().parse::<usize>().unwrap();
        assert_eq!(result["ok"], step != 6, "{result}");
        let value = &result["value"];
        match step {
            1 => {
                assert_eq!(value["x"].as_f64(), Some(0.0));
                assert_eq!(value["y"].as_f64(), Some(0.0));
            }
            3 => assert!(
                value["old"].is_array() && value["new"].is_array(),
                "{result}"
            ),
            // NSH reports null before the view has layout information.
            5 => assert!(value.is_null() || value.as_f64() == Some(0.0), "{result}"),
            6 => assert!(result["error"].is_string(), "{result}"),
            _ => assert!(value.is_null(), "{result}"),
        }
        Ok(frame(step + 1))
    }));
    let mut app = nsh_testing::Headless::start(EngineConfig::new(root_with_dispatcher(
        initial,
        Some(dispatcher),
    )))
    .unwrap();
    app.wait_for("Navigation verified").unwrap();
}
