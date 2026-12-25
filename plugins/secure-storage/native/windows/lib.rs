use serde_json::{json, Value};
use std::ffi::{c_char, CStr, CString};
type ResultValue = Result<Value, String>;

#[no_mangle]
pub extern "C" fn surface_plugin_abi_version() -> u32 {
    1
}
#[no_mangle]
pub extern "C" fn surface_plugin_id() -> *const c_char {
    b"secure_storage\0".as_ptr().cast()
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

use sha2::{Digest, Sha256};
use std::{
    fs,
    io::{Read, Write},
    os::windows::ffi::OsStrExt,
    path::{Path, PathBuf},
    sync::{
        atomic::{AtomicU64, Ordering},
        Mutex,
    },
};
use windows_sys::Win32::{
    Foundation::LocalFree, Security::Cryptography::*, Storage::FileSystem::*,
};
static LOCK: Mutex<()> = Mutex::new(());
static NONCE: AtomicU64 = AtomicU64::new(0);
fn wide(path: &Path) -> Vec<u16> {
    path.as_os_str().encode_wide().chain(Some(0)).collect()
}
fn crypt(input: &[u8], entropy: &[u8], encrypt: bool) -> Result<Vec<u8>, String> {
    let data = CRYPT_INTEGER_BLOB {
        cbData: input.len() as u32,
        pbData: input.as_ptr().cast_mut(),
    };
    let extra = CRYPT_INTEGER_BLOB {
        cbData: entropy.len() as u32,
        pbData: entropy.as_ptr().cast_mut(),
    };
    let mut output = CRYPT_INTEGER_BLOB {
        cbData: 0,
        pbData: std::ptr::null_mut(),
    };
    unsafe {
        let success = if encrypt {
            CryptProtectData(
                &data,
                std::ptr::null(),
                &extra,
                std::ptr::null(),
                std::ptr::null(),
                CRYPTPROTECT_UI_FORBIDDEN,
                &mut output,
            )
        } else {
            CryptUnprotectData(
                &data,
                std::ptr::null_mut(),
                &extra,
                std::ptr::null(),
                std::ptr::null(),
                CRYPTPROTECT_UI_FORBIDDEN,
                &mut output,
            )
        };
        if success == 0 || output.pbData.is_null() {
            return Err("Secure storage unavailable or encrypted data cannot be accessed".into());
        }
        let result = std::slice::from_raw_parts(output.pbData, output.cbData as usize).to_vec();
        LocalFree(output.pbData.cast());
        Ok(result)
    }
}
fn storage_path(key: &str) -> Result<(PathBuf, Vec<u8>), String> {
    let id = std::env::var("SURFACE_APP_ID")
        .ok()
        .filter(|id| !id.is_empty())
        .ok_or("Secure storage requires an application identifier")?;
    let app = Sha256::digest(id.as_bytes());
    let profile = std::env::var_os("LOCALAPPDATA").ok_or("Secure storage unavailable")?;
    let directory = PathBuf::from(profile)
        .join("SurfacePHP")
        .join(format!("{app:x}"))
        .join("secure-storage");
    let entry = Sha256::digest(key.as_bytes());
    let entropy = [app.as_slice(), entry.as_slice()].concat();
    Ok((directory.join(format!("{entry:x}.dpapi")), entropy))
}
fn atomic_write(path: &Path, data: &[u8]) -> std::io::Result<()> {
    let parent = path.parent().unwrap();
    fs::create_dir_all(parent)?;
    let temporary = parent.join(format!(
        ".{}-{}.tmp",
        std::process::id(),
        NONCE.fetch_add(1, Ordering::Relaxed)
    ));
    let mut file = fs::OpenOptions::new()
        .write(true)
        .create_new(true)
        .open(&temporary)?;
    let result = (|| {
        file.write_all(data)?;
        file.sync_all()?;
        drop(file);
        if unsafe {
            MoveFileExW(
                wide(&temporary).as_ptr(),
                wide(path).as_ptr(),
                MOVEFILE_REPLACE_EXISTING | MOVEFILE_WRITE_THROUGH,
            )
        } == 0
        {
            return Err(std::io::Error::last_os_error());
        }
        Ok(())
    })();
    if result.is_err() {
        let _ = fs::remove_file(&temporary);
    }
    result
}
fn call(operation: &str, payload: &Value) -> ResultValue {
    let invalid = "Invalid secure storage operation or input";
    let unavailable = "Secure storage unavailable or encrypted data cannot be accessed";
    let key = payload["key"]
        .as_str()
        .filter(|k| !k.is_empty() && k.encode_utf16().count() <= 256)
        .ok_or(invalid)?;
    let _guard = LOCK.lock().map_err(|_| unavailable)?;
    let (path, entropy) = storage_path(key)?;
    match operation {
        "set" => {
            let value = payload["value"]
                .as_str()
                .filter(|v| v.encode_utf16().count() <= 65536)
                .ok_or(invalid)?;
            let ciphertext = crypt(value.as_bytes(), &entropy, true)?;
            atomic_write(&path, &ciphertext).map_err(|_| unavailable)?;
            Ok(json!(true))
        }
        "get" => {
            let file = match fs::File::open(path) {
                Ok(file) => file,
                Err(e) if e.kind() == std::io::ErrorKind::NotFound => return Ok(Value::Null),
                Err(_) => return Err(unavailable.into()),
            };
            let mut data = Vec::new();
            file.take(1024 * 1024 + 1)
                .read_to_end(&mut data)
                .map_err(|_| unavailable)?;
            if data.len() > 1024 * 1024 {
                return Err(unavailable.into());
            }
            let plaintext = crypt(&data, &entropy, false)?;
            Ok(json!(String::from_utf8(plaintext).map_err(|_| unavailable)?))
        }
        "delete" => {
            match fs::remove_file(path) {
                Ok(()) => (),
                Err(e) if e.kind() == std::io::ErrorKind::NotFound => (),
                Err(_) => return Err(unavailable.into()),
            }
            Ok(json!(true))
        }
        _ => Err(invalid.into()),
    }
}
