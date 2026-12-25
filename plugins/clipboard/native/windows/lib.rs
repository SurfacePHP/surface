use serde_json::{json, Value};
use std::ffi::{c_char, CStr, CString};
type ResultValue = Result<Value, String>;

#[no_mangle]
pub extern "C" fn surface_plugin_abi_version() -> u32 {
    1
}
#[no_mangle]
pub extern "C" fn surface_plugin_id() -> *const c_char {
    b"clipboard\0".as_ptr().cast()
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

use windows_sys::Win32::{
    Foundation::{GlobalFree, HGLOBAL, HWND},
    System::{DataExchange::*, Memory::*},
    UI::Input::KeyboardAndMouse::GetActiveWindow,
    UI::WindowsAndMessaging::{CreateWindowExW, DestroyWindow, HWND_MESSAGE},
};
const CF_UNICODETEXT: u32 = 13;
struct LockedMemory(HGLOBAL);
impl Drop for LockedMemory {
    fn drop(&mut self) {
        unsafe { GlobalUnlock(self.0) };
    }
}
struct OwnerWindow(HWND);
impl Drop for OwnerWindow {
    fn drop(&mut self) {
        unsafe {
            DestroyWindow(self.0);
        }
    }
}
struct Clipboard;
impl Drop for Clipboard {
    fn drop(&mut self) {
        unsafe {
            CloseClipboard();
        }
    }
}
fn call(operation: &str, payload: &Value) -> ResultValue {
    unsafe {
        let active = GetActiveWindow();
        let temporary = if operation == "writeText" && active.is_null() {
            let class = [83u16, 84, 65, 84, 73, 67, 0]; // Built-in STATIC window class.
            let handle = CreateWindowExW(
                0,
                class.as_ptr(),
                std::ptr::null(),
                0,
                0,
                0,
                0,
                0,
                HWND_MESSAGE,
                std::ptr::null_mut(),
                std::ptr::null_mut(),
                std::ptr::null(),
            );
            if handle.is_null() {
                return Err("Cannot create clipboard owner window".into());
            }
            Some(OwnerWindow(handle))
        } else {
            None
        };
        let owner = temporary.as_ref().map_or(active, |window| window.0);
        let opened = (0..6).any(|attempt| {
            if attempt > 0 {
                std::thread::sleep(std::time::Duration::from_millis(10));
            }
            OpenClipboard(owner) != 0
        });
        if !opened {
            return Err("Cannot open clipboard".into());
        }
        let _clipboard = Clipboard;
        match operation {
            "readText" => {
                if IsClipboardFormatAvailable(CF_UNICODETEXT) == 0 {
                    return Ok(Value::Null);
                }
                let mut handle = GetClipboardData(CF_UNICODETEXT);
                for _ in 0..5 {
                    if !handle.is_null() {
                        break;
                    }
                    std::thread::sleep(std::time::Duration::from_millis(10));
                    handle = GetClipboardData(CF_UNICODETEXT);
                }
                if handle.is_null() {
                    return Err("Cannot read clipboard".into());
                }
                let size = GlobalSize(handle);
                if size < 2 || size > isize::MAX as usize || size % 2 != 0 {
                    return Err("Invalid clipboard allocation".into());
                }
                let data = GlobalLock(handle).cast::<u16>();
                if data.is_null() {
                    return Err("Cannot lock clipboard data".into());
                }
                let _lock = LockedMemory(handle);
                if !data.is_aligned() {
                    return Err("Unaligned clipboard text".into());
                }
                // The open clipboard owns the allocation. Keep it locked until
                // the bounded UTF-16 slice has been converted to owned text.
                let units = std::slice::from_raw_parts(data, size / 2);
                let text = units
                    .iter()
                    .position(|&c| c == 0)
                    .map(|end| String::from_utf16_lossy(&units[..end]));
                text.map(|s| json!(s))
                    .ok_or_else(|| "Invalid clipboard text".into())
            }
            "writeText" => {
                let text = payload["text"].as_str().ok_or("text must be a string")?;
                if text.contains('\0') {
                    return Err("Clipboard text cannot contain NUL".into());
                }
                let units: Vec<u16> = text.encode_utf16().chain(Some(0)).collect();
                let handle = GlobalAlloc(GMEM_MOVEABLE, std::mem::size_of_val(units.as_slice()));
                if handle.is_null() {
                    return Err("Cannot allocate clipboard data".into());
                }
                let data = GlobalLock(handle).cast::<u16>();
                if data.is_null() {
                    GlobalFree(handle);
                    return Err("Cannot lock clipboard data".into());
                }
                std::ptr::copy_nonoverlapping(units.as_ptr(), data, units.len());
                GlobalUnlock(handle);
                if EmptyClipboard() == 0 || SetClipboardData(CF_UNICODETEXT, handle).is_null() {
                    GlobalFree(handle);
                    return Err("Cannot write clipboard".into());
                }
                Ok(json!(true))
            }
            _ => Err("Unknown operation".into()),
        }
    }
}
