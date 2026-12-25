use serde_json::{json, Value};
use std::ffi::{c_char, CStr, CString};
use std::{
    collections::BTreeMap,
    sync::{
        atomic::{AtomicU64, Ordering},
        Mutex,
    },
    thread::JoinHandle,
};
type ResultValue = Result<Value, String>;
static NEXT_REQUEST: AtomicU64 = AtomicU64::new(1);
static REQUESTS: Mutex<BTreeMap<String, JoinHandle<ResultValue>>> = Mutex::new(BTreeMap::new());

#[no_mangle]
pub extern "C" fn surface_plugin_abi_version() -> u32 {
    1
}
#[no_mangle]
pub extern "C" fn surface_plugin_id() -> *const c_char {
    b"haptics\0".as_ptr().cast()
}
#[no_mangle]
pub unsafe extern "C" fn surface_plugin_call(
    operation: *const c_char,
    payload: *const c_char,
) -> *mut c_char {
    let result = std::panic::catch_unwind(|| -> ResultValue {
        if operation.is_null() || payload.is_null() {
            return Err("Invalid request".into());
        }
        let operation = CStr::from_ptr(operation)
            .to_str()
            .map_err(|_| "Invalid operation")?;
        let payload: Value = serde_json::from_slice(CStr::from_ptr(payload).to_bytes())
            .map_err(|_| "Invalid payload")?;
        call(operation, &payload)
    })
    .unwrap_or_else(|_| Err("Plugin failed".into()));
    let envelope = match result {
        Ok(value) => json!({"ok": true, "value": value}),
        Err(error) => json!({"ok": false, "error": error}),
    };
    CString::new(envelope.to_string()).unwrap().into_raw()
}
#[no_mangle]
pub unsafe extern "C" fn surface_plugin_free(response: *mut c_char) {
    if !response.is_null() {
        drop(CString::from_raw(response));
    }
}

fn call(operation: &str, payload: &Value) -> ResultValue {
    if operation == "poll" {
        let id = payload["request"].as_str().ok_or("Invalid request ID")?;
        let mut requests = REQUESTS.lock().map_err(|_| "Request state unavailable")?;
        let worker = requests.get(id).ok_or("Unknown request")?;
        if !worker.is_finished() {
            return Ok(json!({"done": false}));
        }
        let worker = requests.remove(id).ok_or("Unknown request")?;
        drop(requests);
        let value = worker.join().map_err(|_| "Windows worker failed")??;
        return Ok(json!({"done": true, "value": value}));
    }
    if !matches!(operation, "feedback" | "vibrate" | "pattern") {
        return Err("Unknown operation".into());
    }
    let operation = operation.to_owned();
    let payload = payload.clone();
    let mut requests = REQUESTS.lock().map_err(|_| "Request state unavailable")?;
    if requests.len() >= 128 {
        return Err("Too many pending vibration requests".into());
    }
    let id = NEXT_REQUEST.fetch_add(1, Ordering::Relaxed).to_string();
    let worker = std::thread::spawn(move || {
        use windows::Win32::System::WinRT::{RoInitialize, RoUninitialize, RO_INIT_MULTITHREADED};
        unsafe { RoInitialize(RO_INIT_MULTITHREADED) }.map_err(|e| e.to_string())?;
        struct Apartment;
        impl Drop for Apartment {
            fn drop(&mut self) {
                unsafe { RoUninitialize() }
            }
        }
        let _apartment = Apartment;
        platform_call(&operation, &payload).map_err(|e| e.to_string())
    });
    requests.insert(id.clone(), worker);
    Ok(json!({"request": id}))
}
use windows::{Devices::Haptics::*, Foundation::TimeSpan};
fn platform_call(operation: &str, payload: &Value) -> windows::core::Result<Value> {
    let invalid =
        || windows::core::Error::from_hresult(windows::core::HRESULT(0x80070057u32 as i32));
    let duration = |ms: &Value| {
        ms.as_u64()
            .filter(|n| (1..=1000).contains(n))
            .ok_or_else(invalid)
    };
    let timings = match operation {
        "feedback" => Vec::new(),
        "vibrate" => vec![duration(&payload["milliseconds"])?],
        "pattern" => {
            let input = payload["timings"]
                .as_array()
                .filter(|v| v.len() <= 31 && v.len() % 2 == 1)
                .ok_or_else(invalid)?;
            let times = input
                .iter()
                .map(duration)
                .collect::<windows::core::Result<Vec<_>>>()?;
            if times.iter().sum::<u64>() > 5000 {
                return Err(invalid());
            }
            times
        }
        _ => return Err(invalid()),
    };
    let amplitude = payload
        .get("amplitude")
        .map(|v| {
            v.as_u64()
                .filter(|n| (1..=255).contains(n))
                .ok_or_else(invalid)
        })
        .transpose()?;
    if VibrationDevice::RequestAccessAsync()?.get()? != VibrationAccessStatus::Allowed {
        return Ok(json!(false));
    }
    let device = match VibrationDevice::GetDefaultAsync()?.get() {
        Ok(device) => device,
        // WinRT returns a null device when no vibration hardware is present.
        // windows-rs represents the null interface as an error with S_OK.
        Err(error) if error.code().is_ok() => return Ok(json!(false)),
        Err(error) => return Err(error),
    };
    let controller = device.SimpleHapticsController()?;
    if amplitude.is_some() && !controller.IsIntensitySupported()? {
        return Ok(json!(false));
    }
    let waveform = if !timings.is_empty() {
        if !controller.IsPlayDurationSupported()? {
            return Ok(json!(false));
        }
        KnownSimpleHapticsControllerWaveforms::BuzzContinuous()?
    } else {
        KnownSimpleHapticsControllerWaveforms::Click()?
    };
    let supported = controller.SupportedFeedback()?;
    for index in 0..supported.Size()? {
        let feedback = supported.GetAt(index)?;
        if feedback.Waveform()? != waveform {
            continue;
        }
        if timings.is_empty() {
            controller.SendHapticFeedback(&feedback)?;
        } else {
            for (i, pulse) in timings.chunks(2).enumerate() {
                controller.SendHapticFeedbackForDuration(
                    &feedback,
                    amplitude.unwrap_or(255) as f64 / 255.0,
                    TimeSpan {
                        Duration: pulse[0] as i64 * 10_000,
                    },
                )?;
                if i * 2 + 1 < timings.len() {
                    std::thread::sleep(std::time::Duration::from_millis(pulse[0] + pulse[1]));
                }
            }
        }
        return Ok(json!(true));
    }
    Ok(json!(false))
}
