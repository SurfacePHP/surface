mod abi;

use serde_json::{json, Value};

#[repr(C)]
#[derive(Default)]
struct PowerStatus {
    ac: u8,
    flags: u8,
    percent: u8,
    saver: u8,
    remaining: u32,
    lifetime: u32,
}

#[link(name = "kernel32")]
extern "system" {
    fn GetSystemPowerStatus(status: *mut PowerStatus) -> i32;
}

fn decode(flags: u8, percent: u8) -> Result<Value, String> {
    if percent > 100 || (flags != 255 && flags & 128 != 0) {
        return Err("System battery unavailable".into());
    }
    let charging = (flags != 255).then_some(flags & 8 != 0);
    Ok(json!({"percent":percent, "charging":charging}))
}

fn dispatch(operation: &str, _: &Value) -> Result<Value, String> {
    if operation != "status" {
        return Err("Unknown battery operation".into());
    }
    let mut status = PowerStatus::default();
    // SAFETY: the writable C-layout SYSTEM_POWER_STATUS lives through this call.
    if unsafe { GetSystemPowerStatus(&mut status) } == 0 {
        return Err("Cannot read system power status".into());
    }
    decode(status.flags, status.percent)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn windows_power_flags() {
        assert_eq!(std::mem::size_of::<PowerStatus>(), 12);
        assert!(decode(128, 100).is_err());
        assert!(decode(255, 255).is_err());
        assert_eq!(decode(255, 20).unwrap()["charging"], Value::Null);
        assert_eq!(decode(9, 42).unwrap()["charging"], true);
        assert_eq!(decode(1, 100).unwrap()["charging"], false);
    }
}
