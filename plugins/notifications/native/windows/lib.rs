use serde_json::{json, Value};
use std::ffi::{c_char, CStr, CString};
type ResultValue = Result<Value, String>;

#[no_mangle]
pub extern "C" fn surface_plugin_abi_version() -> u32 {
    1
}
#[no_mangle]
pub extern "C" fn surface_plugin_id() -> *const c_char {
    b"notifications\0".as_ptr().cast()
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
use windows::{
    core::{HSTRING, PCWSTR},
    Data::Xml::Dom::XmlDocument,
    Win32::{
        System::{
            Com::CoTaskMemFree,
            Registry::{RegSetKeyValueW, HKEY_CURRENT_USER, REG_SZ},
        },
        UI::Shell::{
            GetCurrentProcessExplicitAppUserModelID, SetCurrentProcessExplicitAppUserModelID,
        },
    },
    UI::Notifications::*,
};

fn desktop_notifier() -> windows::core::Result<ToastNotifier> {
    let id = std::env::var("SURFACE_APP_ID").unwrap_or_default();
    if id.is_empty()
        || id.len() > 128
        || !id
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'.' | b'_' | b'-'))
    {
        return Err(windows::core::Error::new(
            windows::core::HRESULT(0x80070057u32 as i32),
            "A valid SurfacePHP application ID is required for desktop notifications",
        ));
    }
    let name = std::env::var("SURFACE_APP_NAME").unwrap_or_else(|_| id.clone());
    let name: Vec<u16> = name.encode_utf16().chain(Some(0)).collect();
    let key = HSTRING::from(format!(r"Software\Classes\AppUserModelId\{id}"));
    let display_name = HSTRING::from("DisplayName");
    unsafe {
        RegSetKeyValueW(
            HKEY_CURRENT_USER,
            PCWSTR(key.as_ptr()),
            PCWSTR(display_name.as_ptr()),
            REG_SZ.0,
            Some(name.as_ptr().cast()),
            (name.len() * 2) as u32,
        )
        .ok()
        .map_err(|error| {
            windows::core::Error::new(
                error.code(),
                "Cannot register desktop notification identity",
            )
        })?;
        match GetCurrentProcessExplicitAppUserModelID() {
            Ok(existing) => CoTaskMemFree(Some(existing.0.cast())),
            Err(_) => {
                SetCurrentProcessExplicitAppUserModelID(&HSTRING::from(&id)).map_err(|error| {
                    windows::core::Error::new(
                        error.code(),
                        "Cannot set desktop notification identity",
                    )
                })?
            }
        }
    }
    ToastNotificationManager::CreateToastNotifierWithId(&HSTRING::from(id)).map_err(|error| {
        windows::core::Error::new(error.code(), "Cannot create desktop notification notifier")
    })
}
fn platform_call(operation: &str, payload: &Value) -> windows::core::Result<Value> {
    let invalid =
        || windows::core::Error::from_hresult(windows::core::HRESULT(0x80070057u32 as i32));
    if operation != "show" {
        return Err(invalid());
    }
    let title = payload["title"].as_str().ok_or_else(invalid)?;
    let body = payload["body"].as_str().ok_or_else(invalid)?;
    let notifier = match ToastNotificationManager::CreateToastNotifier() {
        Ok(notifier) => notifier,
        Err(error) if error.code().0 == 0x80070490u32 as i32 => desktop_notifier()?,
        Err(error) => return Err(error),
    };
    match notifier.Setting() {
        Ok(setting) if setting != NotificationSetting::Enabled => return Ok(json!(false)),
        Ok(_) => {}
        // A newly registered desktop identity may not have a settings entry
        // yet. Let Windows evaluate the first notification in Show().
        Err(error) if error.code().0 == 0x80070490u32 as i32 => {}
        Err(error) => {
            return Err(windows::core::Error::new(
                error.code(),
                "Cannot query notification settings",
            ))
        }
    }
    let document = XmlDocument::new().map_err(|error| {
        windows::core::Error::new(error.code(), "Cannot create notification XML document")
    })?;
    document.LoadXml(&HSTRING::from(
        r#"<toast><visual><binding template="ToastGeneric"><text></text><text></text></binding></visual></toast>"#,
    )).map_err(|error| windows::core::Error::new(error.code(), "Cannot load notification XML"))?;
    let text_nodes = document
        .GetElementsByTagName(&HSTRING::from("text"))
        .map_err(|error| {
            windows::core::Error::new(error.code(), "Cannot find notification text nodes")
        })?;
    text_nodes
        .Item(0)
        .and_then(|node| node.SetInnerText(&HSTRING::from(title)))
        .map_err(|error| {
            windows::core::Error::new(error.code(), "Cannot set notification title")
        })?;
    text_nodes
        .Item(1)
        .and_then(|node| node.SetInnerText(&HSTRING::from(body)))
        .map_err(|error| windows::core::Error::new(error.code(), "Cannot set notification body"))?;
    let toast = ToastNotification::CreateToastNotification(&document)
        .map_err(|error| windows::core::Error::new(error.code(), "Cannot create desktop toast"))?;
    notifier.Show(&toast).map_err(|error| {
        windows::core::Error::new(error.code(), "Cannot show desktop notification")
    })?;
    Ok(json!(true))
}
