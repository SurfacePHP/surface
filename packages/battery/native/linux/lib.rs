mod abi;

use serde_json::{json, Value};
use std::{fs, path::Path};

fn read(path: &Path, name: &str) -> Option<String> {
    fs::read_to_string(path.join(name))
        .ok()
        .map(|value| value.trim().to_owned())
}

fn status(root: &Path) -> Result<Value, String> {
    let mut supplies: Vec<_> = fs::read_dir(root)
        .map_err(|_| "Power supply information unavailable")?
        .filter_map(Result::ok)
        .map(|entry| entry.path())
        .collect();
    supplies.sort();
    for path in supplies {
        if read(&path, "type").as_deref() != Some("Battery")
            || read(&path, "scope").as_deref() == Some("Device")
            || read(&path, "present").as_deref() == Some("0")
        {
            continue;
        }
        let Some(percent @ 0..=100) = read(&path, "capacity").and_then(|s| s.parse::<u8>().ok()) else {
            continue;
        };
        let charging = match read(&path, "status").as_deref() {
            Some("Charging") => Some(true),
            Some("Full" | "Not charging" | "Discharging") => Some(false),
            _ => None,
        };
        return Ok(json!({"percent": percent, "charging": charging}));
    }
    Err("System battery unavailable".into())
}

fn dispatch(operation: &str, _: &Value) -> Result<Value, String> {
    match operation {
        "status" => status(Path::new("/sys/class/power_supply")),
        _ => Err("Unknown battery operation".into()),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn handles_missing_devices_and_changing_status() {
        let root = std::env::temp_dir().join(format!("surface-power-{}", std::process::id()));
        fs::create_dir(&root).unwrap();
        let bat = root.join("BAT0");
        fs::create_dir(&bat).unwrap();
        let put = |key: &str, text: &str| fs::write(bat.join(key), text).unwrap();
        put("type", "Battery\n");
        put("capacity", "101");
        assert!(status(&root).is_err());
        put("capacity", "0\n");
        put("scope", "Device");
        assert!(status(&root).is_err());
        put("scope", "System");
        assert_eq!(status(&root).unwrap(), json!({"percent":0,"charging":null}));
        put("status", "Charging\n");
        assert_eq!(status(&root).unwrap()["charging"], true);
        put("capacity", "100");
        put("status", "Full");
        assert_eq!(status(&root).unwrap(), json!({"percent":100,"charging":false}));
        put("present", "0");
        assert!(status(&root).is_err());
        assert!(dispatch("unknown", &Value::Null).is_err());
        fs::remove_dir_all(root).unwrap();
    }
}
