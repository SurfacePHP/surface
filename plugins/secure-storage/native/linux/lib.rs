mod abi;

use base64::{engine::general_purpose::STANDARD, Engine};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use std::ffi::{c_char, c_int, c_void, CStr, CString};
use std::ptr::null_mut;

#[link(name = "secret-1")]
extern "C" {
    fn secret_schema_new(name: *const c_char, flags: c_int, ...) -> *mut c_void;
    fn secret_schema_unref(schema: *mut c_void);
    fn secret_password_store_sync(
        schema: *mut c_void,
        collection: *const c_char,
        label: *const c_char,
        password: *const c_char,
        cancellable: *mut c_void,
        error: *mut *mut c_void,
        ...
    ) -> c_int;
    fn secret_password_lookup_sync(
        schema: *mut c_void,
        cancellable: *mut c_void,
        error: *mut *mut c_void,
        ...
    ) -> *mut c_char;
    fn secret_password_clear_sync(
        schema: *mut c_void,
        cancellable: *mut c_void,
        error: *mut *mut c_void,
        ...
    ) -> c_int;
    fn secret_password_free(password: *mut c_char);
}

#[link(name = "glib-2.0")]
extern "C" {
    fn g_error_free(error: *mut c_void);
}

fn dispatch(operation: &str, payload: &Value) -> Result<Value, String> {
    let key = payload["key"]
        .as_str()
        .ok_or("Missing secure storage key.")?;
    if key.is_empty() || key.encode_utf16().count() > 256 {
        return Err("Invalid secure storage key length.".into());
    }
    let key = CString::new(format!("{:x}", Sha256::digest(key.as_bytes()))).unwrap();
    let scope = std::env::var("SURFACE_APP_ID")
        .ok()
        .filter(|id| !id.is_empty())
        .or_else(|| {
            std::env::var("SURFACE_DATA_DIR")
                .ok()
                .filter(|dir| std::path::Path::new(dir).is_absolute())
        })
        .ok_or(
            "Secure storage requires an application-specific SURFACE_APP_ID or SURFACE_DATA_DIR.",
        )?;
    let scope = CString::new(scope).map_err(|_| "Invalid secure storage application scope.")?;
    let value = if operation == "set" {
        let value = payload["value"]
            .as_str()
            .ok_or("Missing secure storage value.")?;
        if value.encode_utf16().count() > 65536 {
            return Err("Secure storage value exceeds 65536 UTF-16 code units.".into());
        }
        Some(CString::new(STANDARD.encode(value.as_bytes())).unwrap())
    } else {
        None
    };
    if !matches!(operation, "set" | "get" | "delete") {
        return Err("Unknown secure storage operation.".into());
    }
    let end = std::ptr::null::<c_char>();
    // Secret Service stores the password; only app scope and key digest are
    // search attributes. Provider error details may include user data.
    unsafe {
        let schema = secret_schema_new(
            c"org.surfacephp.SecureStorage".as_ptr(),
            0,
            c"application".as_ptr(),
            0 as c_int,
            c"key".as_ptr(),
            0 as c_int,
            end,
        );
        if schema.is_null() {
            return Err("Secret Service schema creation failed.".into());
        }
        let mut error = null_mut();
        let result = match operation {
            "set" => {
                let stored = secret_password_store_sync(
                    schema,
                    c"default".as_ptr(),
                    c"SurfacePHP secure storage".as_ptr(),
                    value.as_ref().unwrap().as_ptr(),
                    null_mut(),
                    &mut error,
                    c"application".as_ptr(),
                    scope.as_ptr(),
                    c"key".as_ptr(),
                    key.as_ptr(),
                    end,
                );
                if stored != 0 {
                    Ok(json!(true))
                } else {
                    Err("Secret Service could not store the value.".into())
                }
            }
            "get" => {
                let password = secret_password_lookup_sync(
                    schema,
                    null_mut(),
                    &mut error,
                    c"application".as_ptr(),
                    scope.as_ptr(),
                    c"key".as_ptr(),
                    key.as_ptr(),
                    end,
                );
                if password.is_null() {
                    Ok(Value::Null)
                } else {
                    let result = STANDARD
                        .decode(CStr::from_ptr(password).to_bytes())
                        .ok()
                        .and_then(|bytes| String::from_utf8(bytes).ok())
                        .map(|value| json!(value))
                        .ok_or_else(|| "Secret Service returned an invalid stored value.".into());
                    secret_password_free(password);
                    result
                }
            }
            "delete" => {
                secret_password_clear_sync(
                    schema,
                    null_mut(),
                    &mut error,
                    c"application".as_ptr(),
                    scope.as_ptr(),
                    c"key".as_ptr(),
                    key.as_ptr(),
                    end,
                );
                Ok(json!(true))
            }
            _ => unreachable!(),
        };
        secret_schema_unref(schema);
        if !error.is_null() {
            g_error_free(error);
            return Err("Secret Service operation failed.".into());
        }
        result
    }
}
