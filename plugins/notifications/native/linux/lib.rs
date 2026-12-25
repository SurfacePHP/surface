mod abi;

use serde_json::{json, Value};
use std::process::Command;

fn dispatch(operation: &str, payload: &Value) -> Result<Value, String> {
    if operation != "show" {
        return Err("Unknown notifications operation.".into());
    }
    let title = payload["title"]
        .as_str()
        .ok_or("Missing notification title.")?;
    let body = payload["body"]
        .as_str()
        .ok_or("Missing notification body.")?;
    let body = body
        .replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;");
    let status = Command::new("notify-send")
        .args(["--", title, &body])
        .status()
        .map_err(|e| format!("Notification helper unavailable: {e}"))?;
    if !status.success() {
        return Err("Desktop notification service rejected the request.".into());
    }
    Ok(json!(true))
}
