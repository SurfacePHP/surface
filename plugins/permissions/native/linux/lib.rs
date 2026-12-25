mod abi;

use serde_json::Value;

fn dispatch(operation: &str, _: &Value) -> Result<Value, String> {
    match operation {
        "status" | "request" => Err("Linux desktop has no Android-style manifest runtime permission API; access is governed by OS and desktop service policy.".into()),
        _ => Err("Unknown permissions operation.".into()),
    }
}
