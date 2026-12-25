use serde_json::{json, Value};
use std::ffi::{c_char, CStr, CString};
type ResultValue = Result<Value, String>;

#[no_mangle]
pub extern "C" fn surface_plugin_abi_version() -> u32 {
    1
}
#[no_mangle]
pub extern "C" fn surface_plugin_id() -> *const c_char {
    b"network\0".as_ptr().cast()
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
    let operation = operation.to_owned();
    let payload = payload.clone();
    std::thread::spawn(move || {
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
    })
    .join()
    .map_err(|_| "Windows worker failed".to_owned())?
}
use windows::Networking::Connectivity::*;
fn platform_call(operation: &str, _: &Value) -> windows::core::Result<Value> {
    if operation != "status" {
        return Err(windows::core::Error::from_hresult(windows::core::HRESULT(
            0x80070057u32 as i32,
        )));
    }
    let mut transports = Vec::new();
    let mut connected = false;
    let mut internet = false;
    let mut metered = None;
    let profiles = NetworkInformation::GetConnectionProfiles()?;
    for index in 0..profiles.Size()? {
        let profile = profiles.GetAt(index)?;
        let level = profile.GetNetworkConnectivityLevel()?;
        if level == NetworkConnectivityLevel::None {
            continue;
        }
        connected = true;
        internet |= level == NetworkConnectivityLevel::InternetAccess;
        let transport = if profile.IsWlanConnectionProfile()? {
            Some("wifi")
        } else if profile.IsWwanConnectionProfile()? {
            Some("cellular")
        } else {
            match profile
                .NetworkAdapter()
                .and_then(|a| a.IanaInterfaceType())
                .ok()
            {
                Some(6) => Some("ethernet"),
                Some(131) => Some("vpn"),
                Some(71) => Some("wifi"),
                Some(243 | 244) => Some("cellular"),
                _ => None,
            }
        };
        if let Some(name) = transport {
            if !transports.contains(&name) {
                transports.push(name);
            }
        }
    }
    if let Ok(profile) = NetworkInformation::GetInternetConnectionProfile() {
        let cost = profile.GetConnectionCost()?.NetworkCostType()?;
        if cost != NetworkCostType::Unknown {
            metered = Some(cost != NetworkCostType::Unrestricted);
        }
    }
    Ok(
        json!({"connected": connected, "internet": internet, "validated": internet, "metered": metered, "transports": transports}),
    )
}
