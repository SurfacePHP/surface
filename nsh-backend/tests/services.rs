use std::sync::{Arc, atomic::{AtomicUsize, Ordering}};
use nsh_engine::EngineConfig;
use surface_nsh_backend::{Dispatcher, Node, root_with_dispatcher};
use serde_json::json;

#[cfg(feature = "files")]
fn dialog_probe(
    method: &'static str,
    arguments: serde_json::Value,
    expected: Result<serde_json::Value, ()>,
) -> nsh_testing::Headless {
    let initial = Node::from_json(&json!({
        "id":"choose","type":"button","props":{"text":"Choose"}
    })).unwrap();
    let button = initial.clone();
    let dispatcher = Dispatcher(Arc::new(move |event| {
        if event.name == "click" {
            let mut pending = button.clone();
            pending.props.insert("_surfaceCalls".into(), json!([{
                "id":"dialog","method":method,"arguments":arguments
            }]));
            return Ok(pending);
        }
        assert_eq!(event.name, "__service_result");
        let result = event.value.unwrap();
        assert_eq!(result["id"], "dialog");
        assert_eq!(result["ok"], expected.is_ok(), "{result}");
        match &expected {
            Ok(value) => assert_eq!(result.get("value"), Some(value)),
            Err(()) => assert!(result["error"].as_str().is_some_and(|s| !s.is_empty()), "{result}"),
        }
        Ok(Node::from_json(&json!({
            "id":"status","type":"text","props":{"text":"Dialog answered"}
        })).unwrap())
    }));
    let mut config = EngineConfig::new(root_with_dispatcher(initial, Some(dispatcher)));
    config.environment.os = nsh_core::platform::Os::Linux;
    config.environment.idiom = nsh_core::platform::Idiom::Desktop;
    let mut app = nsh_testing::Headless::start(config).unwrap();
    app.wait_for("Choose").unwrap();
    app
}

#[cfg(feature = "files")]
#[test]
fn file_dialog_preserves_php_selection_and_cancellation_shapes() {
    use nsh_core::file_dialog::{FileRequest, OpenDialogKind};
    for (folders, multiple, paths) in [
        (false, false, vec!["one.txt"]),
        (false, true, vec!["one.txt", "two.txt"]),
        (true, false, vec!["docs"]),
        (true, true, vec!["docs", "photos"]),
        (false, false, vec![]),
        (true, true, vec![]),
    ] {
        let expected = if paths.is_empty() { json!(null) } else { json!(paths) };
        let mut app = dialog_probe("FileDialog.open",
            json!([{"multiple":multiple,"folders":folders,"title":"Pick"}]), Ok(expected));
        app.on_open_dialog(paths.into_iter().map(Into::into).collect()).unwrap();
        app.press("Choose").unwrap();
        app.wait_for("Dialog answered").unwrap();
        let [FileRequest::OpenDialog(dialog)] = app.screen().file_requests() else {
            panic!("Expected one open dialog");
        };
        assert_eq!(dialog.title.as_deref(), Some("Pick"));
        assert_eq!(dialog.multiple, multiple);
        assert_eq!(dialog.kind, if folders { OpenDialogKind::Folders } else { OpenDialogKind::Files });
    }
}

#[cfg(feature = "files")]
#[test]
fn file_dialog_save_distinguishes_success_cancel_and_unavailable() {
    use nsh_core::file_dialog::FileRequest;
    for answer in [Some("report.txt"), None] {
        let mut app = dialog_probe("FileDialog.save",
            json!([{"fileName":"draft.txt","title":"Export"}]), Ok(json!(answer)));
        app.on_save_dialog(answer.map(Into::into)).unwrap();
        app.press("Choose").unwrap();
        app.wait_for("Dialog answered").unwrap();
        let [FileRequest::SaveDialog(dialog)] = app.screen().file_requests() else {
            panic!("Expected one save dialog");
        };
        assert_eq!(dialog.title.as_deref(), Some("Export"));
        assert_eq!(dialog.file_name.as_deref(), Some("draft.txt"));
    }
    let mut app = dialog_probe("FileDialog.save", json!([]), Err(()));
    app.press("Choose").unwrap();
    app.wait_for("Dialog answered").unwrap();
    assert!(app.screen().file_requests().is_empty());
}

#[cfg(feature = "files")]
#[test]
fn module_dialog_cancellation_matches_the_upstream_api() {
    for name in ["openFile", "openFolder", "openFiles", "openFolders", "saveFile"] {
        let expected = if name.ends_with('s') { json!([]) } else { json!(null) };
        let mut app = dialog_probe("Module.call", json!(["FileDialog", name]), Ok(expected));
        if name == "saveFile" {
            app.on_save_dialog(None).unwrap();
        } else {
            app.on_open_dialog(vec![]).unwrap();
        }
        app.press("Choose").unwrap();
        app.wait_for("Dialog answered").unwrap();
        assert_eq!(app.screen().file_requests().len(), 1, "{name}");
    }
}

#[test]
fn first_screen_update_preserves_startup_calls() {
    let snapshot = |text: &str| Node::from_snapshot(&json!({
        "watchScreen": true,
        "root": {"id":"root","type":"text","props":{"text":text}}
    })).ok_or_else(|| "Invalid snapshot".to_owned());
    let mut initial = snapshot("Waiting").unwrap();
    initial.props.insert("_surfaceCalls".into(), json!([
        {"id":"startup","method":"Dimensions.get","arguments":[]}
    ]));
    let dispatcher = Dispatcher(Arc::new(move |event| {
        if event.name == "__screen" {
            return snapshot("Measured");
        }
        assert_eq!(event.name, "__service_result");
        assert_eq!(event.value.unwrap()["id"], "startup");
        snapshot("Answered")
    }));
    let mut app = nsh_testing::Headless::start(EngineConfig::new(
        root_with_dispatcher(initial, Some(dispatcher))
    )).unwrap();
    app.wait_for("Answered").unwrap();
}

#[test]
fn pairing_keeps_calls_when_screen_subscription_starts() {
    let launcher = Node::from_json(&json!({
        "id":"pair","type":"button","props":{"text":"Pair"}
    })).unwrap();
    let dispatcher = Dispatcher(Arc::new(move |event| {
        let mut frame = Node::from_snapshot(&json!({
            "watchScreen": true,
            "root":{"id":"remote","type":"text","props":{"text":"Waiting"}}
        })).unwrap();
        match event.name {
            "click" => {
                frame.props.insert("_surfaceCalls".into(), json!([
                    {"id":"paired","method":"Dimensions.get","arguments":[]}
                ]));
            }
            "__screen" => {}
            "__service_result" => {
                assert_eq!(event.value.unwrap()["id"], "paired");
                return Ok(Node::from_snapshot(&json!({
                    "watchScreen":true,
                    "root":{"id":"remote","type":"text","props":{"text":"Paired"}}
                })).unwrap());
            }
            other => panic!("Unexpected event: {other}"),
        }
        Ok(frame)
    }));
    let mut app = nsh_testing::Headless::start(EngineConfig::new(
        root_with_dispatcher(launcher, Some(dispatcher))
    )).unwrap();
    app.wait_for("Pair").unwrap();
    app.press("Pair").unwrap();
    app.wait_for("Paired").unwrap();
}

#[test]
fn native_service_result_reaches_dispatcher_once() {
    let initial = Node::from_json(&json!({
        "id": "root", "type": "text",
        "props": {"text": "Waiting", "_surfaceCalls": [
            {"id": "request-1", "method": "Platform.info", "arguments": []}
        ]}
    })).unwrap();
    let received = Arc::new(AtomicUsize::new(0));
    let count = received.clone();
    let dispatcher = Dispatcher(Arc::new(move |event| {
        assert_eq!(event.name, "__service_result");
        assert!(event.id.is_empty());
        let result = event.value.unwrap();
        assert_eq!(result["id"], "request-1");
        assert_eq!(result["ok"], true);
        assert!(result["value"]["os"].is_string());
        count.fetch_add(1, Ordering::Relaxed);
        Ok(Node::from_json(&json!({
            "id": "root", "type": "text", "props": {"text": "Native service answered"}
        })).unwrap())
    }));
    let mut app = nsh_testing::Headless::start(EngineConfig::new(
        root_with_dispatcher(initial, Some(dispatcher))
    )).unwrap();
    app.wait_for("Native service answered").unwrap();
    assert_eq!(received.load(Ordering::Relaxed), 1);
}

#[test]
fn element_refs_measure_mounted_nodes_and_report_missing_ids() {
    let root = |calls: serde_json::Value, status: &str| {
        Node::from_json(&json!({
            "id": "root", "type": "column",
            "props": {"_surfaceCalls": calls},
            "children": [
                {"id": "label", "type": "text", "props": {"text": status}},
                {"id": "native-label", "type": "nsh", "props": {
                    "component": "Text", "attributes": {"text": "Native label"}
                }}
            ]
        })).unwrap()
    };
    let initial = root(json!([
        {"id":"measure", "method":"Element.measure", "arguments":["label"]}
    ]), "Waiting");
    let dispatcher = Dispatcher(Arc::new(move |event| {
        let result = event.value.unwrap();
        match result["id"].as_str().unwrap() {
            "measure" => {
                assert_eq!(result["ok"], true, "{result}");
                assert!(result["value"]["bounds"]["size"]["height"].as_f64().unwrap() > 0.0);
                Ok(root(json!([{"id":"text", "method":"Element.textContent",
                    "arguments":["native-label"]}]), "Measured"))
            }
            "text" => {
                assert_eq!(result["ok"], true, "{result}");
                assert_eq!(result["value"], "Native label");
                Ok(root(json!([{"id":"missing", "method":"Element.focus",
                    "arguments":["missing-node"]}]), "Read native label"))
            }
            "missing" => {
                assert_eq!(result["ok"], false);
                assert!(result["error"].as_str().unwrap().contains("not mounted"));
                Ok(root(json!([]), "Refs verified"))
            }
            _ => panic!("Unexpected result: {result}"),
        }
    }));
    let mut app = nsh_testing::Headless::start(EngineConfig::new(
        root_with_dispatcher(initial, Some(dispatcher))
    )).unwrap();
    app.wait_for("Refs verified").unwrap();
}

#[test]
fn pending_service_survives_a_snapshot_update() {
    use std::time::Duration;
    use surface_nsh_backend::root_with_runtime;

    let root = |status: &str, calls: serde_json::Value| Node::from_json(&json!({
        "id":"root", "type":"column", "props":{"_surfaceCalls": calls},
        "children":[
            {"id":"open", "type":"button","props":{"text":"Open dialog"}},
            {"id":"status","type":"text","props":{"text":status}}
        ]
    })).unwrap();
    let phase = Arc::new(AtomicUsize::new(0));
    let state = phase.clone();
    let dispatcher = Dispatcher(Arc::new(move |event| {
        match event.name {
            "click" => {
                state.store(1, Ordering::Relaxed);
                Ok(root("Dialog opened", json!([{"id":"dialog", "method":"AlertDialog.show",
                    "arguments":[{"title":"Confirm","actions":[{"id":"ok","label":"OK"}]}]}])))
            }
            "__tick" if state.load(Ordering::Relaxed) == 1 => {
                state.store(2, Ordering::Relaxed);
                Ok(root("Snapshot changed", json!([])))
            }
            "__tick" => Ok(Node::idle_tick()),
            "__service_result" => {
                let result = event.value.unwrap();
                assert_eq!(result["id"], "dialog");
                assert_eq!(result["ok"], true, "{result}");
                assert_eq!(result["value"]["action"], "ok");
                state.store(3, Ordering::Relaxed);
                Ok(root("Dialog answered", json!([])))
            }
            _ => Ok(root(match state.load(Ordering::Relaxed) {
                0 => "Ready", 1 => "Dialog opened", 2 => "Snapshot changed", _ => "Dialog answered",
            }, json!([]))),
        }
    }));
    let mut app = nsh_testing::Headless::start(EngineConfig::new(
        root_with_runtime(root("Ready", json!([])), dispatcher, None)
    )).unwrap();
    app.wait_for("Open dialog").unwrap();
    app.answer_dialogs_myself();
    app.press("Open dialog").unwrap();
    assert!(app.pending_dialog().is_some());
    app.wait(Duration::from_millis(250)).unwrap();
    assert_eq!(phase.load(Ordering::Relaxed), 2);
    app.wait_for("Snapshot changed").unwrap();
    app.answer_dialog(nsh_testing::DialogAnswer::Press("OK".into())).unwrap();
    app.wait_for("Dialog answered").unwrap();
    assert_eq!(phase.load(Ordering::Relaxed), 3);
}
