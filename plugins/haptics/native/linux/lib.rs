mod abi;

use serde_json::Value;

fn dispatch(operation: &str, _: &Value) -> Result<Value, String> {
    match operation {
        "feedback" | "vibrate" | "pattern" => {
            Err("Linux desktop has no standardized device haptic feedback API.".into())
        }
        _ => Err("Unknown haptics operation.".into()),
    }
}
