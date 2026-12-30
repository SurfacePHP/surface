use serde_json::{json, Value};
use std::{
    ffi::{c_char, CStr, CString},
    panic::{catch_unwind, AssertUnwindSafe},
    path::{Path, PathBuf},
    sync::OnceLock,
};

static PLUGIN_DIRECTORY: OnceLock<Option<PathBuf>> = OnceLock::new();

#[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
type Shutdown = unsafe extern "C-unwind" fn();

#[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
thread_local! {
    static SHUTDOWNS: std::cell::RefCell<Vec<Shutdown>> = const { std::cell::RefCell::new(Vec::new()) };
}

// Run after the last PHP shutdown function, on the dispatch thread. The
// plugin libraries stay loaded for the lifetime of the process.
#[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
pub(crate) fn shutdown() {
    for hook in SHUTDOWNS.take().into_iter().rev() {
        let _ = catch_unwind(AssertUnwindSafe(|| unsafe { hook() }));
    }
}

pub(crate) fn configure() -> Option<&'static Path> {
    PLUGIN_DIRECTORY
        .get_or_init(|| {
            // The macOS bundle launcher separates signed dylibs from settings.
            // Preview and CLI checks still use a single staging directory.
            #[cfg(target_os = "macos")]
            if let Some(dir) = std::env::var_os("SURFACE_MACOS_PLUGIN_LIBRARIES") {
                return Some(PathBuf::from(dir));
            }
            std::env::var_os("SURFACE_PLUGIN_DIR").map(PathBuf::from)
        })
        .as_deref()
}

fn error(message: &str) -> Value {
    json!({"ok": false, "error": message})
}

pub(crate) fn valid_id(id: &str) -> bool {
    !id.is_empty()
        && id.len() <= 64
        && id.as_bytes()[0].is_ascii_lowercase()
        && id
            .bytes()
            .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'_')
}

pub(crate) fn valid_operation(operation: &str) -> bool {
    !operation.is_empty()
        && operation.len() <= 128
        && operation.as_bytes()[0].is_ascii_alphabetic()
        && operation
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'_' | b'-' | b'.'))
}

pub(crate) fn dispatch(
    plugin: &[u8],
    operation: &[u8],
    payload: &[u8],
    directory: Option<&Path>,
) -> Value {
    let (Ok(plugin), Ok(operation), Ok(payload)) = (
        std::str::from_utf8(plugin),
        std::str::from_utf8(operation),
        std::str::from_utf8(payload),
    ) else {
        return error("Native plugin arguments must be UTF-8");
    };
    if !valid_id(plugin) {
        return error("Invalid native plugin id");
    }
    if !valid_operation(operation) {
        return error("Invalid native plugin operation");
    }
    if serde_json::from_str::<Value>(payload).is_err() {
        return error("Invalid native plugin JSON payload");
    }
    let Ok(payload) = CString::new(payload) else {
        return error("Invalid native plugin JSON payload");
    };
    let operation = CString::new(operation).unwrap();
    #[cfg(target_os = "android")]
    match android_call(plugin, &operation, &payload) {
        Ok(Some(value)) => return value,
        Ok(None) => {}
        Err(message) => return error(message),
    }
    #[cfg(any(target_os = "ios", target_os = "tvos"))]
    {
        let _ = directory;
        match apple_call(plugin, &operation, &payload) {
            Ok(Some(value)) => value,
            Ok(None) => error("Native plugin unavailable"),
            Err(message) => error(message),
        }
    }
    #[cfg(not(any(target_os = "ios", target_os = "tvos")))]
    {
        let Some(directory) = directory else {
            return error("Native plugin unavailable: SURFACE_PLUGIN_DIR is not configured");
        };
        load_call(directory, plugin, &operation, &payload).unwrap_or_else(error)
    }
}

#[cfg(any(target_os = "ios", target_os = "tvos"))]
extern "C" {
    fn surface_apple_plugin_call(
        id: *const c_char,
        operation: *const c_char,
        payload: *const c_char,
        response: *mut *mut c_char,
    ) -> i32;
    fn surface_apple_plugin_free(response: *mut c_char);
}

#[cfg(any(target_os = "ios", target_os = "tvos"))]
fn apple_call(id: &str, operation: &CStr, payload: &CStr) -> Result<Option<Value>, &'static str> {
    let id = CString::new(id).unwrap();
    let mut response = std::ptr::null_mut();
    let status = unsafe {
        surface_apple_plugin_call(
            id.as_ptr(),
            operation.as_ptr(),
            payload.as_ptr(),
            &mut response,
        )
    };
    let result = if response.is_null() {
        None
    } else {
        Some(unsafe {
            let result = serde_json::from_slice(CStr::from_ptr(response).to_bytes());
            surface_apple_plugin_free(response);
            result
        })
    };
    match (status, result) {
        (0, None) => Ok(None),
        (1, Some(result)) => {
            let value = result.map_err(|_| "Invalid native plugin JSON result")?;
            validate_envelope(value).map(Some)
        }
        _ => Err("Apple native plugin bridge failed"),
    }
}

#[cfg(target_os = "android")]
extern "C" {
    fn surface_android_install_plugin_host(
        env: *mut std::ffi::c_void,
        activity: *mut std::ffi::c_void,
        install: u8,
    );
    fn surface_android_plugin_call(
        id: *const c_char,
        operation: *const c_char,
        payload: *const c_char,
        response: *mut *mut c_char,
    ) -> i32;
    fn surface_android_plugin_free(response: *mut c_char);
}

#[cfg(target_os = "android")]
#[no_mangle]
unsafe extern "system" fn Java_dev_surfacephp_app_SurfaceActivity_nativeInstallPluginHost(
    env: *mut std::ffi::c_void,
    activity: *mut std::ffi::c_void,
    install: u8,
) {
    surface_android_install_plugin_host(env, activity, install);
}

#[cfg(target_os = "android")]
fn android_call(id: &str, operation: &CStr, payload: &CStr) -> Result<Option<Value>, &'static str> {
    let id = CString::new(id).unwrap();
    let mut response = std::ptr::null_mut();
    let status = unsafe {
        surface_android_plugin_call(
            id.as_ptr(),
            operation.as_ptr(),
            payload.as_ptr(),
            &mut response,
        )
    };
    match status {
        0 => Ok(None),
        1 if !response.is_null() => {
            let result = unsafe {
                let result = serde_json::from_slice(CStr::from_ptr(response).to_bytes());
                surface_android_plugin_free(response);
                result
            };
            let value = result.map_err(|_| "Invalid native plugin JSON result")?;
            validate_envelope(value).map(Some)
        }
        _ => Err("Android native plugin bridge failed"),
    }
}

fn validate_envelope(value: Value) -> Result<Value, &'static str> {
    match value.get("ok").and_then(Value::as_bool) {
        Some(true) if value.get("value").is_some() && value.get("error").is_none() => Ok(value),
        Some(false)
            if value.get("error").and_then(Value::as_str).is_some()
                && value.get("value").is_none() =>
        {
            Ok(value)
        }
        _ => Err("Invalid native plugin result envelope"),
    }
}

#[cfg(any(
    target_os = "linux",
    target_os = "android",
    target_os = "macos",
    target_os = "windows"
))]
pub(crate) fn plugin_path(directory: &Path, id: &str) -> Result<PathBuf, &'static str> {
    if !directory.is_absolute() {
        return Err("Native plugin directory must be absolute");
    }
    let directory = directory
        .canonicalize()
        .map_err(|_| "Native plugin directory unavailable")?;
    let filename = format!(
        "{}surface_plugin_{id}{}",
        std::env::consts::DLL_PREFIX,
        std::env::consts::DLL_SUFFIX
    );
    let path = directory
        .join(filename)
        .canonicalize()
        .map_err(|_| "Native plugin unavailable")?;
    if path.parent() != Some(directory.as_path()) || !path.is_file() {
        return Err("Native plugin path is outside its packaged directory");
    }
    Ok(path)
}

// Loading a DLL can take seconds on Windows. Prepare it on a worker, then
// call its ABI on the application thread (including window-bound plugins).
#[cfg(target_os = "windows")]
enum Preparation {
    Loading(std::thread::JoinHandle<Result<libloading::Library, libloading::Error>>),
    Ready(std::sync::Arc<libloading::Library>),
}
#[cfg(target_os = "windows")]
static PREPARATIONS: OnceLock<std::sync::Mutex<std::collections::HashMap<PathBuf, Preparation>>> =
    OnceLock::new();

#[cfg(target_os = "windows")]
fn prepare_plugin(directory: &Path, id: &str) -> Result<bool, &'static str> {
    use libloading::Library;
    use std::{
        collections::HashMap,
        sync::{Arc, Mutex},
    };

    let path = plugin_path(directory, id)?;
    let mut preparations = PREPARATIONS
        .get_or_init(|| Mutex::new(HashMap::new()))
        .lock()
        .map_err(|_| "Native plugin preparation unavailable")?;
    match preparations.get(&path) {
        Some(Preparation::Ready(_)) => return Ok(true),
        Some(Preparation::Loading(worker)) if !worker.is_finished() => return Ok(false),
        _ => {}
    }
    if let Some(Preparation::Loading(worker)) = preparations.remove(&path) {
        let library = worker
            .join()
            .map_err(|_| "Native plugin preparation failed")?
            .map_err(|_| "Native plugin could not be loaded")?;
        preparations.insert(path, Preparation::Ready(Arc::new(library)));
        return Ok(true);
    }
    let load_path = path.clone();
    let worker = std::thread::spawn(move || unsafe { Library::new(load_path) });
    preparations.insert(path, Preparation::Loading(worker));
    Ok(false)
}

#[cfg(target_os = "windows")]
fn prepared_library(path: &Path) -> Option<std::sync::Arc<libloading::Library>> {
    let preparations = PREPARATIONS.get()?.lock().ok()?;
    match preparations.get(path) {
        Some(Preparation::Ready(library)) => Some(library.clone()),
        _ => None,
    }
}

#[cfg(any(
    target_os = "linux",
    target_os = "android",
    target_os = "macos",
    target_os = "windows"
))]
fn load_call(
    directory: &Path,
    id: &str,
    operation: &CStr,
    payload: &CStr,
) -> Result<Value, &'static str> {
    use libloading::Library;
    use std::{cell::RefCell, collections::HashMap, path::PathBuf, rc::Rc, sync::Arc};

    type Version = unsafe extern "C-unwind" fn() -> u32;
    type Id = unsafe extern "C-unwind" fn() -> *const c_char;
    type Call = unsafe extern "C-unwind" fn(*const c_char, *const c_char) -> *mut c_char;
    type Free = unsafe extern "C-unwind" fn(*mut c_char);

    struct Plugin {
        // A plugin can have background work that outlives the application
        // thread. Keep its code loaded until the process exits.
        _library: std::mem::ManuallyDrop<Arc<Library>>,
        id: String,
        call: Call,
        free: Free,
        #[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
        shutdown: Option<Shutdown>,
    }
    thread_local! {
        static PLUGINS: RefCell<HashMap<PathBuf, Rc<Plugin>>> = RefCell::new(HashMap::new());
    }
    struct ResultBuffer(*mut c_char, Free);
    impl Drop for ResultBuffer {
        fn drop(&mut self) {
            // Do not double-panic if an unwind-capable plugin's destructor fails.
            let _ = catch_unwind(AssertUnwindSafe(|| unsafe { (self.1)(self.0) }));
        }
    }

    let path = plugin_path(directory, id)?;
    let cached = PLUGINS.with(|plugins| plugins.borrow().get(&path).cloned());
    let plugin = if let Some(plugin) = cached {
        if plugin.id != id {
            return Err("Native plugin id mismatch");
        }
        plugin
    } else {
        // Only trusted, packaged libraries may be loaded; native code executes in-process.
        #[cfg(target_os = "windows")]
        let prepared = prepared_library(&path);
        #[cfg(not(target_os = "windows"))]
        let prepared: Option<Arc<Library>> = None;
        let library = match prepared {
            Some(library) => library,
            None => Arc::new(
                unsafe { Library::new(&path) }.map_err(|_| "Native plugin could not be loaded")?,
            ),
        };
        let plugin = unsafe {
            let version = *library
                .get::<Version>(b"surface_plugin_abi_version\0")
                .map_err(|_| "Native plugin ABI symbol missing")?;
            let identity = *library
                .get::<Id>(b"surface_plugin_id\0")
                .map_err(|_| "Native plugin id symbol missing")?;
            let call = *library
                .get::<Call>(b"surface_plugin_call\0")
                .map_err(|_| "Native plugin call symbol missing")?;
            let free = *library
                .get::<Free>(b"surface_plugin_free\0")
                .map_err(|_| "Native plugin free symbol missing")?;
            if version() != 1 {
                return Err("Unsupported native plugin ABI version");
            }
            let identity = identity();
            if identity.is_null() || CStr::from_ptr(identity).to_str().ok() != Some(id) {
                return Err("Native plugin id mismatch");
            }
            Rc::new(Plugin {
                #[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
                shutdown: library
                    .get::<Shutdown>(b"surface_plugin_shutdown\0")
                    .ok()
                    .map(|s| *s),
                _library: std::mem::ManuallyDrop::new(library),
                id: id.to_owned(),
                call,
                free,
            })
        };
        PLUGINS.with(|plugins| plugins.borrow_mut().insert(path, plugin.clone()));
        plugin
    };
    #[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
    if let Some(hook) = plugin.shutdown {
        SHUTDOWNS.with_borrow_mut(|hooks| {
            if !hooks.iter().any(|other| std::ptr::fn_addr_eq(*other, hook)) {
                hooks.push(hook);
            }
        });
    }
    let raw = unsafe { (plugin.call)(operation.as_ptr(), payload.as_ptr()) };
    if raw.is_null() {
        return Err("Native plugin returned no result");
    }
    let result = ResultBuffer(raw, plugin.free);
    let response = unsafe { CStr::from_ptr(result.0) }
        .to_str()
        .map_err(|_| "Native plugin result is not UTF-8")?;
    let value: Value =
        serde_json::from_str(response).map_err(|_| "Invalid native plugin JSON result")?;
    validate_envelope(value)
}

#[cfg(target_os = "windows")]
#[no_mangle]
unsafe extern "C" fn surface_native_prepare_dispatch(
    plugin: *const c_char,
    plugin_len: usize,
) -> *mut c_char {
    let result = catch_unwind(AssertUnwindSafe(|| {
        if plugin.is_null() {
            return error("Missing native plugin argument");
        }
        let Ok(id) =
            std::str::from_utf8(std::slice::from_raw_parts(plugin.cast::<u8>(), plugin_len))
        else {
            return error("Native plugin arguments must be UTF-8");
        };
        if !valid_id(id) {
            return error("Invalid native plugin id");
        }
        let Some(directory) = PLUGIN_DIRECTORY.get().and_then(Option::as_deref) else {
            return error("Native plugin unavailable: SURFACE_PLUGIN_DIR is not configured");
        };
        match prepare_plugin(directory, id) {
            Ok(ready) => json!({"ok": true, "value": ready}),
            Err(message) => error(message),
        }
    }))
    .unwrap_or_else(|_| error("Native plugin preparation failed"));
    CString::new(result.to_string())
        .map(CString::into_raw)
        .unwrap_or(std::ptr::null_mut())
}

#[cfg(not(any(
    target_os = "linux",
    target_os = "android",
    target_os = "macos",
    target_os = "windows",
    target_os = "ios",
    target_os = "tvos"
)))]
fn load_call(_: &Path, _: &str, _: &CStr, _: &CStr) -> Result<Value, &'static str> {
    Err("Native plugins are unsupported on this platform")
}

#[no_mangle]
unsafe extern "C" fn surface_native_dispatch(
    plugin: *const c_char,
    plugin_len: usize,
    operation: *const c_char,
    operation_len: usize,
    payload: *const c_char,
    payload_len: usize,
) -> *mut c_char {
    let result = catch_unwind(AssertUnwindSafe(|| {
        if plugin.is_null() || operation.is_null() || payload.is_null() {
            return error("Missing native plugin arguments");
        }
        let directory = PLUGIN_DIRECTORY.get().and_then(Option::as_deref);
        let bytes = |ptr: *const c_char, len| std::slice::from_raw_parts(ptr.cast::<u8>(), len);
        dispatch(
            bytes(plugin, plugin_len),
            bytes(operation, operation_len),
            bytes(payload, payload_len),
            directory,
        )
    }))
    .unwrap_or_else(|_| error("Native plugin panicked"));
    CString::new(result.to_string())
        .map(CString::into_raw)
        .unwrap_or(std::ptr::null_mut())
}

#[no_mangle]
unsafe extern "C" fn surface_native_result_free(result: *mut c_char) {
    if !result.is_null() {
        drop(CString::from_raw(result));
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
    #[test]
    fn cleanup_hooks_run_in_reverse_only_once() {
        use std::sync::Mutex;
        static CALLS: Mutex<Vec<u8>> = Mutex::new(Vec::new());
        unsafe extern "C-unwind" fn first() {
            CALLS.lock().unwrap().push(1);
        }
        unsafe extern "C-unwind" fn second() {
            CALLS.lock().unwrap().push(2);
        }
        SHUTDOWNS.with_borrow_mut(|hooks| hooks.extend([first as Shutdown, second as Shutdown]));
        shutdown();
        shutdown();
        assert_eq!(CALLS.lock().unwrap().as_slice(), &[2, 1]);
    }

    #[test]
    fn unavailable_and_invalid() {
        for (id, op, payload, message) in [
            (
                b"missing".as_slice(),
                b"get".as_slice(),
                b"{}".as_slice(),
                "Native plugin unavailable",
            ),
            (b"../bad", b"get", b"{}", "Invalid native plugin id"),
            (b"demo", b"bad/op", b"{}", "Invalid native plugin operation"),
            (b"demo", b"get", b"{", "Invalid native plugin JSON payload"),
            (
                b"demo",
                b"get",
                b"\xff",
                "Native plugin arguments must be UTF-8",
            ),
            (b"demo\0", b"get", b"{}", "Invalid native plugin id"),
        ] {
            let value = dispatch(id, op, payload, None);
            assert_eq!(value["ok"], false);
            assert!(value["error"].as_str().unwrap().starts_with(message));
        }
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn packaged_plugin_abi_and_results() {
        use std::{fs, process::Command};
        let directory = std::env::temp_dir().join(format!(
            "surface-plugin-test-{}-{}",
            std::process::id(),
            std::time::SystemTime::now()
                .duration_since(std::time::UNIX_EPOCH)
                .unwrap()
                .as_nanos()
        ));
        fs::create_dir(&directory).unwrap();
        struct Cleanup(PathBuf);
        impl Drop for Cleanup {
            fn drop(&mut self) {
                let _ = fs::remove_dir_all(&self.0);
            }
        }
        let _cleanup = Cleanup(directory.clone());
        let source = Path::new(env!("CARGO_MANIFEST_DIR")).join("runtime/tests/native_plugin.c");
        for (name, version, identity) in [
            ("demo", "1", "demo"),
            ("old", "2", "old"),
            ("wrong", "1", "other"),
        ] {
            let status = Command::new("cc")
                .args([
                    "-shared",
                    "-fPIC",
                    &format!("-DABI_VERSION={version}"),
                    &format!("-DPLUGIN_ID=\"{identity}\""),
                ])
                .arg(&source)
                .arg("-o")
                .arg(directory.join(format!("libsurface_plugin_{name}.so")))
                .status()
                .unwrap();
            assert!(status.success());
        }
        let call = |id: &str, operation: &str| {
            dispatch(
                id.as_bytes(),
                operation.as_bytes(),
                b"{\"test\":true}",
                Some(&directory),
            )
        };
        assert_eq!(
            call("demo", "echo"),
            json!({"ok": true, "value": {"test": true}})
        );
        assert_eq!(call("demo", "count"), json!({"ok": true, "value": 1}));
        assert_eq!(call("demo", "count"), json!({"ok": true, "value": 2}));
        assert_eq!(call("demo", "fail"), error("fixture error"));
        for operation in ["null", "badJson", "badEnvelope", "badUtf8"] {
            assert_eq!(call("demo", operation)["ok"], false);
        }
        assert_eq!(
            call("old", "echo"),
            error("Unsupported native plugin ABI version")
        );
        assert_eq!(call("wrong", "echo"), error("Native plugin id mismatch"));
        assert_eq!(call("missing", "echo"), error("Native plugin unavailable"));
        std::os::unix::fs::symlink(
            directory.join("libsurface_plugin_demo.so"),
            directory.join("libsurface_plugin_alias.so"),
        )
        .unwrap();
        assert_eq!(call("alias", "echo"), error("Native plugin id mismatch"));
    }
}
