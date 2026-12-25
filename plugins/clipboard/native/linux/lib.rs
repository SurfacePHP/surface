mod abi;

use serde_json::{json, Value};
use std::io::Write;
use std::process::{Command, Stdio};

fn dispatch(operation: &str, payload: &Value) -> Result<Value, String> {
    let wayland = std::env::var_os("WAYLAND_DISPLAY").is_some();
    if !wayland && std::env::var_os("DISPLAY").is_none() {
        return Err("No graphical clipboard session available.".into());
    }
    match operation {
        "readText" => {
            if wayland {
                let types = Command::new("wl-paste")
                    .arg("--list-types")
                    .output()
                    .map_err(|e| format!("Clipboard helper unavailable: {e}"))?;
                if types.status.success()
                    && !String::from_utf8_lossy(&types.stdout).lines().any(|kind| {
                        kind.starts_with("text/")
                            || matches!(kind, "UTF8_STRING" | "TEXT" | "STRING")
                    })
                {
                    return Ok(Value::Null);
                }
            }
            let output = if wayland {
                Command::new("wl-paste")
                    .args(["--no-newline", "--type", "text"])
                    .output()
            } else {
                Command::new("xclip")
                    .args(["-selection", "clipboard", "-out"])
                    .output()
            }
            .map_err(|e| format!("Clipboard helper unavailable: {e}"))?;
            if !output.status.success() {
                return Err("Clipboard read failed or no text selection is available.".into());
            }
            let text = String::from_utf8(output.stdout)
                .map_err(|_| "Clipboard contains invalid UTF-8.")?;
            Ok(json!(text))
        }
        "writeText" => {
            let text = payload["text"].as_str().ok_or("Missing clipboard text.")?;
            let mut command = if wayland {
                let mut command = Command::new("wl-copy");
                command.args(["--type", "text/plain;charset=utf-8"]);
                command
            } else {
                let mut command = Command::new("xclip");
                command.args(["-selection", "clipboard", "-in"]);
                command
            };
            let mut child = command
                .stdin(Stdio::piped())
                .stdout(Stdio::null())
                .stderr(Stdio::null())
                .spawn()
                .map_err(|e| format!("Clipboard helper unavailable: {e}"))?;
            let written = child.stdin.take().unwrap().write_all(text.as_bytes());
            let status = child.wait().map_err(|e| e.to_string())?;
            written.map_err(|e| e.to_string())?;
            if !status.success() {
                return Err("Clipboard write failed.".into());
            }
            Ok(json!(true))
        }
        _ => Err("Unknown clipboard operation.".into()),
    }
}
