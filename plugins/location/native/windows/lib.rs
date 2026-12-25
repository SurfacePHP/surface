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
    b"location\0".as_ptr().cast()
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
    if operation != "current" {
        return Err("Unknown operation".into());
    }
    let operation = operation.to_owned();
    let payload = payload.clone();
    let mut requests = REQUESTS.lock().map_err(|_| "Request state unavailable")?;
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
use windows::{Devices::Geolocation::Geolocator, Foundation::TimeSpan};
fn platform_call(operation: &str, _: &Value) -> windows::core::Result<Value> {
    if operation != "current" {
        return Err(windows::core::Error::from_hresult(windows::core::HRESULT(
            0x80070057u32 as i32,
        )));
    }
    let locator = Geolocator::new()?;
    let position = locator
        .GetGeopositionAsyncWithAgeAndTimeout(
            TimeSpan { Duration: 0 },
            TimeSpan {
                Duration: 150_000_000,
            },
        )
        .and_then(|request| request.get());
    let position = match position {
        Ok(position) => position,
        Err(error) if error.code().0 == 0x80070005u32 as i32 => return Ok(Value::Null),
        Err(error) => return Err(error),
    };
    let coordinate = position.Coordinate()?;
    let point = coordinate.Point()?.Position()?;
    Ok(
        json!({"latitude": point.Latitude, "longitude": point.Longitude, "accuracy": coordinate.Accuracy()?, "timestamp": coordinate.Timestamp()?.UniversalTime / 10_000 - 11_644_473_600_000i64}),
    )
}
