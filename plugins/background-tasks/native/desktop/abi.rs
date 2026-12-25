use serde_json::{json, Value};
use std::ffi::{c_char, CStr, CString};

#[no_mangle]
pub extern "C" fn surface_plugin_abi_version() -> u32 {
    1
}

#[no_mangle]
pub extern "C" fn surface_plugin_id() -> *const c_char {
    c"background_tasks".as_ptr()
}

/// # Safety
/// Both arguments must point to valid NUL-terminated strings or be null.
#[no_mangle]
pub unsafe extern "C" fn surface_plugin_call(
    operation: *const c_char,
    payload: *const c_char,
) -> *mut c_char {
    let result = std::panic::catch_unwind(|| {
        if operation.is_null() || payload.is_null() {
            return Err("Missing operation or payload.".to_owned());
        }
        let operation = CStr::from_ptr(operation)
            .to_str()
            .map_err(|_| "Invalid operation UTF-8.")?;
        let payload: Value = serde_json::from_slice(CStr::from_ptr(payload).to_bytes())
            .map_err(|_| "Invalid JSON payload.")?;
        super::dispatch(operation, &payload)
    })
    .unwrap_or_else(|_| Err("Native plugin panicked.".to_owned()));
    let envelope = match result {
        Ok(value) => json!({"ok": true, "value": value}),
        Err(message) => json!({"ok": false, "error": message}),
    };
    CString::new(envelope.to_string()).unwrap().into_raw()
}

/// # Safety
/// The pointer must be null or an unfreed pointer returned by this plugin.
#[no_mangle]
pub unsafe extern "C" fn surface_plugin_free(response: *mut c_char) {
    if !response.is_null() {
        drop(CString::from_raw(response));
    }
}
