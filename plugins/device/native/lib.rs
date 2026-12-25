use serde_json::{json, Value};
use std::env::consts::{ARCH, FAMILY, OS};
use std::ffi::{c_char, CStr, CString};
use std::panic::catch_unwind;

#[no_mangle]
pub extern "C" fn surface_plugin_abi_version() -> u32 {
    1
}

#[no_mangle]
pub extern "C" fn surface_plugin_id() -> *const c_char {
    c"device".as_ptr()
}

fn error(message: &str) -> Value {
    json!({"ok": false, "error": message})
}

fn dispatch(operation: &str, payload: &str) -> Value {
    if serde_json::from_str::<Value>(payload).is_err() {
        return error("Invalid JSON payload.");
    }

    match operation {
        "info" => json!({
            "ok": true,
            "value": {"platform": OS, "architecture": ARCH, "family": FAMILY}
        }),
        _ => error("Unknown device operation."),
    }
}

/// # Safety
/// Non-null arguments must point to valid NUL-terminated strings for this call.
#[no_mangle]
pub unsafe extern "C" fn surface_plugin_call(
    operation: *const c_char,
    payload: *const c_char,
) -> *mut c_char {
    let response = catch_unwind(|| {
        let result = if operation.is_null() || payload.is_null() {
            error("Missing operation or payload.")
        } else {
            match (
                CStr::from_ptr(operation).to_str(),
                CStr::from_ptr(payload).to_str(),
            ) {
                (Ok(operation), Ok(payload)) => dispatch(operation, payload),
                _ => error("Operation and payload must be UTF-8."),
            }
        };
        CString::new(result.to_string()).unwrap()
    })
    .unwrap_or_else(|_| CString::from(c"{\"ok\":false,\"error\":\"Device plugin panicked.\"}"));

    response.into_raw()
}

/// # Safety
/// The pointer must be null or an unfreed pointer returned by surface_plugin_call.
#[no_mangle]
pub unsafe extern "C" fn surface_plugin_free(ptr: *mut c_char) {
    if !ptr.is_null() {
        drop(CString::from_raw(ptr));
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn call(operation: *const c_char, payload: *const c_char) -> Value {
        unsafe {
            let ptr = surface_plugin_call(operation, payload);
            assert!(!ptr.is_null());
            let response = CStr::from_ptr(ptr).to_str().unwrap().to_owned();
            surface_plugin_free(ptr);
            serde_json::from_str(&response).unwrap()
        }
    }

    #[test]
    fn exports_identity_and_info() {
        assert_eq!(surface_plugin_abi_version(), 1);
        assert_eq!(unsafe { CStr::from_ptr(surface_plugin_id()) }, c"device");
        assert_eq!(
            call(c"info".as_ptr(), c"{}".as_ptr()),
            json!({"ok": true, "value": {
                "platform": OS, "architecture": ARCH, "family": FAMILY
            }})
        );
    }

    #[test]
    fn exports_error_envelopes() {
        for (operation, payload) in [
            (c"missing".as_ptr(), c"[]".as_ptr()),
            (c"info".as_ptr(), c"{".as_ptr()),
            (std::ptr::null(), c"[]".as_ptr()),
            (c"info".as_ptr(), std::ptr::null()),
            (c"\xff".as_ptr(), c"[]".as_ptr()),
        ] {
            let response = call(operation, payload);
            assert_eq!(response["ok"], false);
            assert!(response["error"].is_string());
        }
        unsafe { surface_plugin_free(std::ptr::null_mut()) };
    }
}
