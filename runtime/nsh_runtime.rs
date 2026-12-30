use crate::native_plugins;
use nsh_backend::{Dispatcher, Node, SurfaceEvent};
use serde::Deserialize;
use serde_json::Value;
use std::{
    collections::HashSet,
    ffi::{c_char, c_int, CStr, CString},
    io::{self, Write},
    path::{Path, PathBuf},
    process::ExitCode,
    ptr,
    sync::{mpsc, Arc, Mutex, MutexGuard},
};

extern "C" {
    fn surface_php_start(path: *const c_char) -> c_int;
    fn surface_php_render(
        id: *const c_char,
        id_len: usize,
        event: *const c_char,
        kind: c_int,
        value: *const c_char,
        value_len: usize,
        number: f64,
    ) -> *mut c_char;
    fn surface_php_tick(status: *mut c_int) -> *mut c_char;
    fn surface_php_free(value: *mut c_char);
    fn surface_php_stop();
}

#[derive(Deserialize)]
struct WindowConfig {
    title: String,
    width: i32,
    height: i32,
}

#[derive(Deserialize)]
struct SnapshotHeader {
    version: u32,
    window: WindowConfig,
}

fn validate_snapshot(raw: &Value) -> Result<(), String> {
    let snapshot = SnapshotHeader::deserialize(raw).map_err(|e| e.to_string())?;
    for flag in ["safeArea", "avoidKeyboard", "watchScreen", "autoScale"] {
        if raw.get(flag).is_some_and(|value| !value.is_boolean()) {
            return Err(format!("Invalid {flag} flag"));
        }
    }
    if snapshot.version != 1 {
        return Err(format!("Unsupported snapshot version {}", snapshot.version));
    }
    if snapshot.window.title.trim().is_empty()
        || snapshot.window.title.contains('\0')
        || !(1..=16384).contains(&snapshot.window.width)
        || !(1..=16384).contains(&snapshot.window.height)
    {
        return Err("Invalid window title or dimensions".into());
    }
    fn validate<'a>(node: &'a Value, ids: &mut HashSet<&'a str>) -> Result<(), String> {
        let id = node["id"]
            .as_str()
            .filter(|id| !id.is_empty() && id.trim() == *id && !id.contains('\0'))
            .ok_or("Invalid node ID")?;
        if !ids.insert(id) {
            return Err(format!("Duplicate node ID '{id}'"));
        }
        if node["type"]
            .as_str()
            .is_none_or(|name| name.trim().is_empty())
            || !node["props"].is_object()
        {
            return Err(format!("Invalid node '{id}'"));
        }
        for child in node["children"].as_array().ok_or("Invalid node children")? {
            validate(child, ids)?;
        }
        Ok(())
    }
    validate(&raw["root"], &mut HashSet::new())
}

static PHP_SESSION_LOCK: Mutex<()> = Mutex::new(());

struct Php {
    _guard: MutexGuard<'static, ()>,
}

impl Php {
    fn start(path: &Path) -> Result<Self, String> {
        let guard = PHP_SESSION_LOCK
            .try_lock()
            .map_err(|_| "PHP application request is already active")?;
        let path = path.canonicalize().map_err(|e| e.to_string())?;
        #[cfg(target_os = "windows")]
        let path = {
            let text = path
                .to_str()
                .ok_or("Invalid Windows PHP application path")?;
            if let Some(unc) = text.strip_prefix(r"\\?\UNC\") {
                PathBuf::from(format!(r"\\{unc}"))
            } else if let Some(disk) = text.strip_prefix(r"\\?\") {
                PathBuf::from(disk)
            } else {
                path
            }
        };
        let path = CString::new(path.as_os_str().as_encoded_bytes()).map_err(|e| e.to_string())?;
        let _ = native_plugins::configure();
        if unsafe { surface_php_start(path.as_ptr()) } == 0 {
            #[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
            native_plugins::shutdown();
            return Err("Failed to start PHP application".into());
        }
        Ok(Self { _guard: guard })
    }

    fn decode(raw: *mut c_char) -> Result<Value, String> {
        if raw.is_null() {
            return Err("PHP application did not return a snapshot".into());
        }
        let result = unsafe { serde_json::from_slice(CStr::from_ptr(raw).to_bytes()) };
        unsafe { surface_php_free(raw) };
        let value: Value = result.map_err(|e| e.to_string())?;
        validate_snapshot(&value)?;
        Ok(value)
    }

    fn render(&self, event: Option<(&str, &str, Option<&Value>)>) -> Result<Value, String> {
        let raw = match event {
            None => unsafe {
                surface_php_render(ptr::null(), 0, ptr::null(), 0, ptr::null(), 0, 0.0)
            },
            Some((id, event, value)) => {
                let event = CString::new(event).map_err(|e| e.to_string())?;
                let encoded;
                let (kind, text, number) = match value {
                    None | Some(Value::Null) => (0, "", 0.0),
                    Some(Value::String(s)) => (1, s.as_str(), 0.0),
                    Some(Value::Bool(false)) => (2, "", 0.0),
                    Some(Value::Bool(true)) => (3, "", 0.0),
                    Some(Value::Number(n)) if n.is_f64() => {
                        (4, "", n.as_f64().ok_or("Invalid event number")?)
                    }
                    Some(other) => {
                        encoded = other.to_string();
                        (5, encoded.as_str(), 0.0)
                    }
                };
                unsafe {
                    surface_php_render(
                        id.as_ptr().cast(),
                        id.len(),
                        event.as_ptr(),
                        kind,
                        text.as_ptr().cast(),
                        text.len(),
                        number,
                    )
                }
            }
        };
        Self::decode(raw)
    }

    fn tick(&self) -> Result<Option<Value>, String> {
        let mut status = -1;
        let raw = unsafe { surface_php_tick(&mut status) };
        match status {
            0 => Ok(None),
            1 => Self::decode(raw).map(Some),
            _ => {
                unsafe { surface_php_free(raw) };
                Err("PHP native plugin callback failed".into())
            }
        }
    }
}

impl Drop for Php {
    fn drop(&mut self) {
        unsafe { surface_php_stop() }
        #[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
        native_plugins::shutdown();
    }
}

fn node(snapshot: &Value) -> Result<Node, String> {
    let mut node = Node::from_snapshot(snapshot).ok_or("Invalid PHP snapshot")?;
    node.props.insert(
        "_surfaceColorScheme".into(),
        Value::String(
            snapshot["colorScheme"]
                .as_str()
                .unwrap_or("system")
                .to_owned(),
        ),
    );
    if let Some(calls) = snapshot["calls"].as_array() {
        node.props
            .insert("_surfaceCalls".into(), Value::Array(calls.clone()));
    }
    Ok(node)
}

enum Request {
    Event(SurfaceEvent, mpsc::SyncSender<Result<Node, String>>),
    Stop,
}

struct RuntimeWorker {
    requests: mpsc::Sender<Request>,
    thread: std::thread::JoinHandle<()>,
}

impl RuntimeWorker {
    fn stop(self) {
        let _ = self.requests.send(Request::Stop);
        let _ = self.thread.join();
    }
}

fn start_runtime(path: PathBuf) -> Result<(Value, Dispatcher, RuntimeWorker), String> {
    let (request_tx, request_rx) = mpsc::channel::<Request>();
    let (initial_tx, initial_rx) = mpsc::sync_channel(0);
    let worker = std::thread::spawn(move || {
        let (php, initial) = match Php::start(&path).and_then(|php| {
            let snapshot = php.render(None)?;
            Ok((php, snapshot))
        }) {
            Ok(result) => result,
            Err(error) => {
                let _ = initial_tx.send(Err(error));
                return;
            }
        };
        if initial_tx.send(Ok(initial)).is_err() {
            return;
        }
        for request in request_rx {
            let Request::Event(event, reply) = request else {
                break;
            };
            // Renderer replies are private subtrees, never the current app
            // snapshot (and must not replace its pending service requests).
            if matches!(
                event.name,
                "__nsh_render" | "__nsh_release" | "__nsh_callback"
            ) {
                let result = php
                    .render(Some((&event.id, event.name, event.value.as_ref())))
                    .and_then(|snapshot| {
                        Node::from_json(&snapshot["root"])
                            .ok_or("Invalid PHP renderer result".into())
                    });
                let _ = reply.send(result);
                continue;
            }
            let result = if event.id.is_empty() && event.name == "__tick" {
                php.tick()
            } else {
                php.render(Some((&event.id, event.name, event.value.as_ref())))
                    .map(Some)
            };
            let result = result.and_then(|updated| match updated {
                Some(snapshot) => node(&snapshot),
                None => Ok(Node::idle_tick()),
            });
            let _ = reply.send(result);
        }
    });
    let initial = initial_rx.recv().map_err(|e| e.to_string())??;
    let worker = RuntimeWorker {
        requests: request_tx.clone(),
        thread: worker,
    };
    let dispatcher = Dispatcher(Arc::new(move |event| {
        let (tx, rx) = mpsc::sync_channel(0);
        request_tx
            .send(Request::Event(event, tx))
            .map_err(|e| e.to_string())?;
        rx.recv().map_err(|e| e.to_string())?
    }));
    Ok((initial, dispatcher, worker))
}

#[cfg(test)]
#[test]
fn idle_worker() {
    let (initial, dispatcher, worker) = start_runtime("tests/runtime/idle/app.php".into()).unwrap();
    let root = node(&initial).unwrap();
    drop(initial);
    assert_eq!(root.children.len(), 5004);
    assert!(!root.props.contains_key("_surfaceIdle"));
    let send = |id: &str, name| {
        (dispatcher.0)(SurfaceEvent {
            id: id.into(),
            name,
            value: None,
        })
        .unwrap()
    };
    let idle = Node::idle_tick();
    assert_eq!(send("", "__tick"), idle);
    let start = std::time::Instant::now();
    for _ in 0..100 {
        assert_eq!(send("", "__tick"), idle);
    }
    eprintln!("100 idle ticks: {:?}", start.elapsed());
    #[cfg(target_os = "linux")]
    if let Ok(stats) = std::fs::read_to_string("/proc/self/smaps_rollup") {
        if let Some(pss) = stats.lines().find(|line| line.starts_with("Pss:")) {
            eprintln!("{pss}");
        }
    }
    let updated = send("increment", "click");
    assert_eq!(updated.children[0].text.as_deref(), Some("Count: 1"));
    assert_eq!(send("", "__tick"), idle);
    let callback = root.children[0].props["data"]["callback"].as_str().unwrap();
    let reply = (dispatcher.0)(SurfaceEvent {
        id: callback.into(),
        name: "__nsh_callback",
        value: Some(Value::Array(vec![])),
    })
    .unwrap();
    assert_eq!(reply.id, "callback");
    let refreshed = send("", "__tick");
    assert_eq!(refreshed.children[0].text.as_deref(), Some("Count: 2"));
    assert_eq!(send("", "__tick"), idle);
    assert_eq!(send("release", "click").props["_surfaceIdle"], true);
    assert!(!send("schedule", "click").props.contains_key("_surfaceIdle"));
    let completed = send("", "__tick");
    assert_eq!(completed.children[0].text.as_deref(), Some("Count: 3"));
    assert_eq!(completed.props["_surfaceIdle"], true);
    worker.stop();
}

#[cfg(target_os = "linux")]
use nsh_platform_linux as platform;
#[cfg(target_os = "macos")]
use nsh_platform_macos as platform;
#[cfg(target_os = "windows")]
use nsh_platform_windows as platform;

// Read the file before starting PHP, including in non-graphical CLI modes.
#[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
fn load_window_options(entry: &Path) -> Result<nsh_backend::MainWindowOptions, String> {
    let mut options = nsh_backend::MainWindowOptions::default();
    match std::fs::read_to_string(entry.with_file_name("window.json")) {
        Ok(contents) => {
            let json = contents.strip_prefix('\u{feff}').unwrap_or(&contents);
            options.attributes = nsh_backend::window_attributes(json)
                .map_err(|error| format!("window.json: {error}"))?;
            std::env::set_var("SURFACE_WINDOW_ATTRIBUTES", json);
        }
        Err(error) if error.kind() == io::ErrorKind::NotFound => {
            std::env::remove_var("SURFACE_WINDOW_ATTRIBUTES");
        }
        Err(error) => return Err(format!("window.json: {error}")),
    }
    Ok(options)
}

#[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
fn desktop_app_info(assets: &Path) -> Option<String> {
    // Only read the host's own export. A project run from source (including
    // one with an unrelated app-info.json) must not inherit package metadata.
    let exe = std::env::current_exe().ok()?;
    #[cfg(target_os = "macos")]
    let root = exe.parent()?.parent()?.join("Resources");
    #[cfg(not(target_os = "macos"))]
    let root = exe.parent()?;
    read_desktop_info(&root, assets, &std::env::var("SURFACE_APP_ID").ok()?)
}

#[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
fn read_desktop_info(root: &Path, assets: &Path, id: &str) -> Option<String> {
    use std::io::Read;

    #[derive(Deserialize)]
    #[serde(deny_unknown_fields)]
    struct DesktopInfo {
        id: String,
        name: String,
        version: String,
        build: i64,
        #[serde(rename = "development")]
        _development: bool,
    }

    let project = root.join("app");
    if !project.symlink_metadata().ok()?.is_dir() || project.canonicalize().ok()? != assets {
        return None;
    }
    let file = root.join("app-info.json");
    let meta = file.symlink_metadata().ok()?;
    const MAX_BYTES: u64 = 32 * 1024;
    if !meta.is_file() || meta.len() > MAX_BYTES {
        return None;
    }
    let mut json = String::new();
    let size = std::fs::File::open(file)
        .ok()?
        .take(MAX_BYTES + 1)
        .read_to_string(&mut json)
        .ok()?;
    if size as u64 != meta.len() {
        return None;
    }
    let info: DesktopInfo = serde_json::from_str(&json).ok()?;
    if info.id != id
        || info.build < 1
        || [&info.id, &info.name, &info.version]
            .iter()
            .any(|s| s.trim().is_empty() || s.chars().any(|c| c < ' '))
    {
        return None;
    }
    Some(json)
}

#[cfg(all(
    test,
    any(target_os = "linux", target_os = "macos", target_os = "windows")
))]
#[test]
fn desktop_info_is_scoped_to_a_complete_native_export() {
    use std::fs;

    let root = std::env::temp_dir().join(format!("surface-info-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    fs::create_dir(root.join("app")).unwrap();
    let assets = root.join("app").canonicalize().unwrap();
    let file = root.join("app-info.json");
    let valid =
        r#"{"id":"dev.example","name":"Test Ω","version":"1.2.3","build":42,"development":false}"#;
    let read = || read_desktop_info(&root, &assets, "dev.example");
    fs::write(assets.join("app-info.json"), valid).unwrap();
    assert_eq!(read(), None);
    fs::write(&file, valid).unwrap();
    assert_eq!(read().as_deref(), Some(valid));
    assert_eq!(read_desktop_info(&root, &assets, "dev.other"), None);
    assert_eq!(read_desktop_info(&root, &root, "dev.example"), None);
    for bad in [
        String::from("{"),
        valid.replace("42", "0"),
        valid.replace("42", "-1"),
        valid.replace("42", "9223372036854775808"),
        valid.replace("42", "\"42\""),
        valid.replace("false", "null"),
        valid.replace("false", "\"false\""),
        valid.replace("Test Ω", "  "),
        valid.replace("1.2.3", "\\u0000"),
        valid.replace("42", "42,\"build\":42"),
        valid.replace("42", "42,\"other\":null"),
        valid.replace("Test Ω", &"X".repeat(32768)),
    ] {
        fs::write(&file, bad).unwrap();
        assert_eq!(read(), None);
    }
    fs::remove_file(&file).unwrap();
    #[cfg(unix)]
    {
        std::os::unix::fs::symlink(assets.join("app-info.json"), &file).unwrap();
        assert_eq!(read(), None);
        fs::remove_file(&file).unwrap();
    }
    fs::create_dir(&file).unwrap();
    assert_eq!(read(), None);
    fs::remove_dir_all(root).unwrap();
}

#[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
fn run_app(path: &Path) -> Result<ExitCode, String> {
    let path = path.canonicalize().map_err(|e| e.to_string())?;
    let mut options = load_window_options(&path)?;
    nsh_backend::install_native_modules();
    let assets = path
        .parent()
        .ok_or("Application directory unavailable")?
        .to_path_buf();
    #[cfg(target_os = "macos")]
    if let Some(dir) = native_plugins::configure()
        .filter(|d| d.join("libsurface_plugin_deep_links.dylib").is_file())
    {
        let response = native_plugins::dispatch(b"deep_links", b"scheme", b"{}", Some(dir));
        if let Some(scheme) = response["value"].as_str() {
            nsh_backend::install_link_handler(scheme.to_owned(), |url| {
                if let Ok(payload) = serde_json::to_vec(&serde_json::json!({"url":url})) {
                    native_plugins::dispatch(
                        b"deep_links",
                        b"receive",
                        &payload,
                        native_plugins::configure(),
                    );
                }
            });
        }
    }
    let info = desktop_app_info(&assets);
    let (initial, dispatcher, worker) = start_runtime(path)?;
    let window = WindowConfig::deserialize(&initial["window"]).map_err(|e| e.to_string())?;
    // NSH opens the app's first window separately from the platform host.
    let title = options.attributes.title.get_or_insert(window.title).clone();
    let root = nsh_backend::root_with_runtime(
        node(&initial)?,
        dispatcher,
        initial["colorScheme"].as_str(),
    )
    .main_window(options);
    drop(initial);
    let root = match info {
        Some(json) => root.app_info_json(&json),
        None => root,
    };
    let code = platform::run_app(
        platform::AppSource::Rust(root),
        platform::AppOptions {
            title,
            #[cfg(any(target_os = "linux", target_os = "windows"))]
            app_id: std::env::var("SURFACE_APP_ID").unwrap_or_else(|_| "dev.surfacephp.app".into()),
            size: (window.width, window.height),
            asset_base: Some(platform::AssetBase::Directory(assets)),
            ..Default::default()
        },
    );
    nsh_backend::shutdown_native_modules();
    worker.stop();
    #[cfg(target_os = "linux")]
    let code = ExitCode::from(code.get());
    Ok(code)
}

#[cfg(target_os = "ios")]
fn run_app(path: &Path) -> Result<ExitCode, String> {
    unsafe extern "C" {
        fn surface_apple_plugins_start();
        fn surface_link_scheme() -> *const c_char;
        fn surface_link_open(url: *const c_char);
        fn surface_remote_event(kind: c_int, data: *const std::ffi::c_void, length: usize);
    }
    // Register selected background handlers on the main thread before launch.
    unsafe { surface_apple_plugins_start() };
    let scheme = unsafe { surface_link_scheme() };
    if !scheme.is_null() {
        let scheme = unsafe { CStr::from_ptr(scheme) }
            .to_string_lossy()
            .into_owned();
        nsh_backend::install_link_handler(scheme, |url| {
            if let Ok(url) = CString::new(url) {
                unsafe { surface_link_open(url.as_ptr()) };
            }
        });
    }
    use nsh_platform_ios::ApplicationEvent;
    nsh_platform_ios::on_application_event(|event| match event {
        ApplicationEvent::RegisteredForRemoteNotifications { device_token, .. } => unsafe {
            surface_remote_event(1, device_token.as_ptr().cast(), device_token.len());
        },
        ApplicationEvent::FailedToRegisterForRemoteNotifications { .. } => unsafe {
            surface_remote_event(2, ptr::null(), 0);
        },
        ApplicationEvent::RemoteNotification { user_info, .. } => unsafe {
            surface_remote_event(3, user_info.as_ptr().as_ptr(), 0);
        },
        _ => {}
    });
    nsh_backend::install_native_modules();
    #[cfg(any(feature = "photos", feature = "full"))]
    nsh_platform_ios::set_components(nsh_backend::register_ios_components);
    let path = path.canonicalize().map_err(|e| e.to_string())?;
    let assets = path
        .parent()
        .ok_or("Application directory unavailable")?
        .to_path_buf();
    let info = std::fs::read_to_string(assets.join("app-info.json")).ok();
    let (initial, dispatcher, _worker) = start_runtime(path)?;
    let root = nsh_backend::root_with_runtime(
        node(&initial)?,
        dispatcher,
        initial["colorScheme"].as_str(),
    );
    drop(initial);
    let root = match info {
        Some(json) => root.app_info_json(&json),
        None => root,
    };
    nsh_platform_ios::run_app(
        nsh_platform_ios::AppSource::Rust(root),
        nsh_platform_ios::AppOptions {
            asset_base: Some(nsh_platform_ios::AssetBase::Directory(assets)),
            ..Default::default()
        },
    )
}

#[cfg(not(any(
    target_os = "linux",
    target_os = "macos",
    target_os = "windows",
    target_os = "ios"
)))]
fn run_app(_: &Path) -> Result<ExitCode, String> {
    Err("The NSH application runner is unavailable for this target".into())
}

#[cfg(target_os = "android")]
#[no_mangle]
pub extern "system" fn Java_dev_surfacephp_app_SurfaceActivity_nativeWindowMode(
    _: nsh::jni::JNIEnv<'_>,
    _: nsh::jni::objects::JObject<'_>,
    multi: nsh::jni::sys::jboolean,
    pip: nsh::jni::sys::jboolean,
) {
    nsh_backend::update_window_mode(multi != 0, pip != 0);
}

#[cfg(target_os = "android")]
#[no_mangle]
pub extern "system" fn Java_dev_surfacephp_app_SurfaceActivity_nativeFolds(
    env: nsh::jni::JNIEnv<'_>,
    _: nsh::jni::objects::JObject<'_>,
    values: nsh::jni::objects::JIntArray<'_>,
) {
    let Ok(len) = env.get_array_length(&values) else {
        return;
    };
    if len > 6 * 32 || len % 6 != 0 {
        return;
    }
    let mut data = vec![0; len as usize];
    if env.get_int_array_region(&values, 0, &mut data).is_ok() {
        nsh_backend::update_folds(data);
    }
}

#[cfg(target_os = "android")]
#[no_mangle]
pub extern "system" fn Java_dev_surfacephp_app_SurfaceActivity_startSurface(
    mut env: nsh::jni::JNIEnv<'_>,
    _: nsh::jni::objects::JObject<'_>,
    handle: nsh::jni::sys::jlong,
    entry: nsh::jni::objects::JString<'_>,
) -> nsh::jni::sys::jboolean {
    let result = (|| -> Result<(), String> {
        nsh_backend::install_native_modules();
        let entry: String = env.get_string(&entry).map_err(|e| e.to_string())?.into();
        let entry = PathBuf::from(entry);
        let info = std::fs::read_to_string(entry.with_file_name("app-info.json")).ok();
        let (initial, dispatcher, _worker) = start_runtime(entry)?;
        let root = nsh_backend::root_with_runtime(
            node(&initial)?,
            dispatcher,
            initial["colorScheme"].as_str(),
        );
        drop(initial);
        let root = match info {
            Some(json) => root.app_info_json(&json),
            None => root,
        };
        nsh::run_root(handle, root);
        Ok(())
    })();
    match result {
        Ok(()) => nsh::jni::sys::JNI_TRUE,
        Err(error) => {
            let _ = env.throw_new("java/lang/IllegalStateException", error);
            nsh::jni::sys::JNI_FALSE
        }
    }
}

fn print_snapshot(snapshot: &Value) -> Result<bool, String> {
    let mut output = snapshot.to_string();
    if let Ok(url) = std::env::var("SURFACE_HYBRID_URL") {
        if !url.is_empty() {
            output = output.replace(&url, "[hybrid]");
        }
    }
    match writeln!(io::stdout().lock(), "{output}") {
        Ok(()) => Ok(true),
        Err(error) if error.kind() == io::ErrorKind::BrokenPipe => Ok(false),
        Err(error) => Err(error.to_string()),
    }
}

fn first_button(node: &Value) -> Option<&str> {
    if node["type"] == "button" {
        return node["id"].as_str();
    }
    node["children"].as_array()?.iter().find_map(first_button)
}

fn start_cli_php(entry: &Path) -> Result<Php, String> {
    #[cfg(any(target_os = "linux", target_os = "macos", target_os = "windows"))]
    load_window_options(&entry.canonicalize().map_err(|e| e.to_string())?)?;
    Php::start(entry)
}

fn check_app(entry: &Path) -> Result<(), String> {
    let php = start_cli_php(entry)?;
    let mut snapshot = php.render(None)?;
    if print_snapshot(&snapshot)? {
        for _ in 0..2 {
            let Some(id) = first_button(&snapshot["root"]) else {
                break;
            };
            snapshot = php.render(Some((id, "click", None)))?;
            if !print_snapshot(&snapshot)? {
                break;
            }
        }
    }
    Ok(())
}

fn command() -> Result<ExitCode, String> {
    let args: Vec<_> = std::env::args_os().collect();
    if args.len() == 2 && args[1] == "--nsh-api" {
        print_snapshot(&serde_json::json!({
            "protocol": {"snapshot": 1, "pluginAbi": 1, "preview": 1, "web": 1},
            "components": nsh_backend::component_catalog(),
            "services": nsh_backend::SERVICE_NAMES,
            "classes": nsh_backend::class_catalog(),
            "modules": nsh_backend::module_catalog(),
        }))?;
        return Ok(ExitCode::SUCCESS);
    }
    if args.len() == 2 && args[1] == "--nsh-components" {
        print_snapshot(&serde_json::json!(nsh_backend::component_names()))?;
        return Ok(ExitCode::SUCCESS);
    }
    if args.len() == 3 && args[1] == "--check" {
        check_app(Path::new(&args[2]))?;
        return Ok(ExitCode::SUCCESS);
    }
    if (args.len() == 5 || args.len() == 6) && args[1] == "--event" {
        let php = start_cli_php(Path::new(&args[2]))?;
        let id = args[3].to_str().ok_or("Invalid UTF-8 node id")?;
        let event = args[4].to_str().ok_or("Invalid UTF-8 event")?;
        let value = args
            .get(5)
            .map(|json| {
                serde_json::from_str::<Value>(json.to_str().ok_or("Invalid UTF-8 value")?)
                    .map_err(|e| e.to_string())
            })
            .transpose()?;
        php.render(None)?;
        print_snapshot(&php.render(Some((id, event, value.as_ref())))?)?;
        return Ok(ExitCode::SUCCESS);
    }
    #[cfg(target_os = "ios")]
    if args.len() == 1 {
        let executable = std::env::current_exe().map_err(|e| e.to_string())?;
        let bundle = executable
            .parent()
            .ok_or("Application bundle unavailable")?;
        let home = std::env::var_os("HOME").ok_or("Application data directory unavailable")?;
        let data = Path::new(&home).join("Library/Application Support/SurfacePHP");
        std::fs::create_dir_all(&data).map_err(|e| e.to_string())?;
        std::env::set_var("SURFACE_DATA_DIR", data);
        return run_app(&bundle.join("surface-app/app/main.php"));
    }
    #[cfg(target_os = "linux")]
    if (4..=11).contains(&args.len()) && args[2] == "--surface-share" {
        return run_app(Path::new(&args[1]));
    }
    #[cfg(target_os = "linux")]
    if args.len() == 3
        && std::env::var("SURFACE_APP_ID").is_ok_and(|id| {
            !id.is_empty()
                && args[2]
                    .to_str()
                    .is_some_and(|url| url.starts_with(&format!("{id}://open")))
        })
    {
        return run_app(Path::new(&args[1]));
    }
    if args.len() == 2 {
        return run_app(Path::new(&args[1]));
    }
    Err("Usage: surface [--check] app.php | surface --event app.php id event [json-value] | surface --nsh-api | surface --nsh-components".into())
}

pub fn desktop_main() -> ExitCode {
    match command() {
        Ok(code) => code,
        Err(error) => {
            eprintln!("{error}");
            ExitCode::FAILURE
        }
    }
}

#[cfg(target_os = "windows")]
fn set_php_path(key: &str, path: &Path) -> Result<(), String> {
    use std::os::windows::ffi::OsStrExt;
    extern "C" {
        fn _wputenv_s(name: *const u16, value: *const u16) -> c_int;
    }
    // PHP's INI parser reads the CRT environment, which is initialized before
    // main and isn't updated by SetEnvironmentVariableW. Update both copies
    // before starting PHP or any threads, including for a relocated app.
    let name: Vec<_> = key.encode_utf16().chain(Some(0)).collect();
    let value: Vec<_> = path.as_os_str().encode_wide().chain(Some(0)).collect();
    if unsafe { _wputenv_s(name.as_ptr(), value.as_ptr()) } != 0 {
        return Err(format!("Could not configure {key} for embedded PHP"));
    }
    Ok(())
}

#[cfg(target_os = "windows")]
pub fn packaged_windows_main() -> Result<(), String> {
    let executable = std::env::current_exe().map_err(|e| e.to_string())?;
    let root = executable
        .parent()
        .ok_or("Application directory unavailable")?;
    let project = root.join("app");
    let app = project.join("app.php");
    let autoload = root.join("sdk/autoload.php");
    let ini = root.join("php.ini");
    let extensions = root.join("ext");
    if !app.is_file() || !autoload.is_file() || !ini.is_file() || !extensions.is_dir() {
        return Err("The SurfacePHP application package is incomplete.".into());
    }
    let id = std::fs::read_to_string(root.join("app-id")).map_err(|e| e.to_string())?;
    std::env::set_var("SURFACE_AUTOLOAD", autoload);
    set_php_path("PHPRC", &ini)?;
    set_php_path("SURFACE_PHP_EXTENSION_DIR", &extensions)?;
    std::env::set_var("SURFACE_PLUGIN_DIR", root.join("app-plugins"));
    std::env::set_var("SURFACE_APP_ID", id.trim());
    if let Ok(name) = std::fs::read_to_string(root.join("app-name")) {
        std::env::set_var(
            "SURFACE_APP_NAME",
            name.trim_start_matches('\u{feff}').trim(),
        );
    }
    std::env::set_current_dir(&project).map_err(|e| e.to_string())?;
    if std::env::args_os().len() == 2
        && std::env::args_os()
            .nth(1)
            .is_some_and(|arg| arg == "--check")
    {
        return check_app(&app);
    }
    if run_app(&app)? == ExitCode::SUCCESS {
        Ok(())
    } else {
        Err("Application failed".into())
    }
}
