mod abi;

use serde_json::{json, Value};
use std::process::Command;

fn nmcli(args: &[&str]) -> Result<String, String> {
    let output = Command::new("nmcli")
        .env("LC_ALL", "C")
        .args(args)
        .output()
        .map_err(|e| format!("NetworkManager helper unavailable: {e}"))?;
    if !output.status.success() {
        return Err("NetworkManager is unavailable.".into());
    }
    String::from_utf8(output.stdout).map_err(|_| "NetworkManager returned invalid UTF-8.".into())
}

fn dispatch(operation: &str, _: &Value) -> Result<Value, String> {
    if operation != "status" {
        return Err("Unknown network operation.".into());
    }
    let connectivity = nmcli(&["-t", "-f", "CONNECTIVITY", "general"])?;
    let devices = nmcli(&["-t", "-f", "TYPE,STATE,DEVICE", "device", "status"])?;
    let mut transports = Vec::new();
    let mut metered = Some(false);
    let mut connected = false;
    for line in devices.lines() {
        let fields: Vec<_> = line.splitn(3, ':').collect();
        if fields.len() != 3 || fields[1] != "connected" || fields[0] == "loopback" {
            continue;
        }
        connected = true;
        let transport = match fields[0] {
            "wifi" => Some("wifi"),
            "ethernet" => Some("ethernet"),
            "gsm" | "cdma" => Some("cellular"),
            "bluetooth" => Some("bluetooth"),
            "tun" | "wireguard" => Some("vpn"),
            _ => None,
        };
        if let Some(transport) = transport {
            if !transports.contains(&transport) {
                transports.push(transport);
            }
        }
        let value = nmcli(&["-g", "GENERAL.METERED", "device", "show", fields[2]]);
        match value.as_deref().map(str::trim) {
            Ok("yes" | "yes (guessed)") => metered = Some(true),
            Ok("no" | "no (guessed)") => {}
            _ if metered != Some(true) => metered = None,
            _ => {}
        }
    }
    Ok(json!({
        "connected": connected,
        "internet": connected && matches!(connectivity.trim(), "full" | "limited" | "portal"),
        "validated": connected && connectivity.trim() == "full",
        "metered": if connected { metered } else { None },
        "transports": transports
    }))
}
