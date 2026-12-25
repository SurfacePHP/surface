mod abi;

use serde_json::{json, Value};
use std::{
    sync::{
        mpsc::{self, Receiver, TryRecvError},
        Mutex,
    },
    time::Instant,
};
type Reply = Result<Value, String>;
struct Job {
    id: String,
    start: Instant,
    rx: Receiver<Reply>,
}
static JOB: Mutex<Option<Job>> = Mutex::new(None);
fn dispatch(op: &str, p: &Value) -> Reply {
    let mut slot = JOB.lock().map_err(|_| "worker unavailable")?;
    if op == "poll" {
        let job = slot
            .as_ref()
            .filter(|j| p["request"] == j.id)
            .ok_or("unknown request")?;
        let result = match job.rx.try_recv() {
            Ok(v) => v.map(|v| json!({"done":true,"value":v})),
            Err(TryRecvError::Empty) if job.start.elapsed().as_secs() < 600 => {
                return Ok(json!({"done":false}))
            }
            _ => Err("worker interrupted or timed out".into()),
        };
        *slot = None;
        return result;
    }
    if slot
        .as_ref()
        .is_some_and(|j| j.start.elapsed().as_secs() < 600)
    {
        return Err("busy".into());
    }
    static NEXT: std::sync::atomic::AtomicU64 = std::sync::atomic::AtomicU64::new(1);
    let id = NEXT
        .fetch_add(1, std::sync::atomic::Ordering::Relaxed)
        .to_string();
    let (tx, rx) = mpsc::channel();
    let op = op.to_owned();
    let p = p.clone();
    std::thread::Builder::new()
        .spawn(move || {
            let _ = tx.send(perform(&op, &p).map_err(|e| e.to_string()));
        })
        .map_err(|_| "cannot spawn worker")?;
    *slot = Some(Job {
        id: id.clone(),
        rx,
        start: Instant::now(),
    });
    Ok(json!({"request":id}))
}
type Outcome<T = Value> = Result<T, Box<dyn std::error::Error>>;
use std::path::PathBuf;
fn root() -> Outcome<PathBuf> {
    if let Some(dir) = std::env::var_os("SURFACE_DATA_DIR") {
        return Ok(dir.into());
    }
    let id = std::env::var("SURFACE_APP_ID")?;
    if id.is_empty()
        || id.starts_with('.')
        || !id
            .bytes()
            .all(|c| c.is_ascii_alphanumeric() || b".-_".contains(&c))
    {
        return Err("invalid app ID".into());
    }
    let base = if cfg!(windows) {
        PathBuf::from(std::env::var("APPDATA")?)
    } else if cfg!(target_os = "macos") {
        PathBuf::from(std::env::var("HOME")?).join("Library/Application Support")
    } else {
        std::env::var_os("XDG_DATA_HOME")
            .map(PathBuf::from)
            .unwrap_or(PathBuf::from(std::env::var("HOME")?).join(".local/share"))
    };
    Ok(base.join(id))
}

fn directory() -> Outcome<PathBuf> {
    let path = root()?.join(env!("CARGO_PKG_NAME"));
    if !path.is_absolute() {
        return Err("absolute app data directory required".into());
    }
    std::fs::create_dir_all(&path)?;
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        std::fs::set_permissions(&path, std::fs::Permissions::from_mode(0o700))?;
    }
    Ok(path)
}

fn transaction(run: impl FnOnce(&mut serde_json::Map<String, Value>) -> Outcome) -> Outcome {
    use std::fs::OpenOptions;
    let dir = directory()?;
    let lock = OpenOptions::new()
        .create(true)
        .truncate(false)
        .read(true)
        .write(true)
        .open(dir.join("lock"))?;
    lock.lock()?;
    let file = dir.join("state.json");
    let mut rows = match std::fs::read(&file) {
        Ok(raw) => serde_json::from_slice(&raw)?,
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => serde_json::Map::new(),
        Err(e) => return Err(e.into()),
    };
    let previous = rows.clone();
    let result = run(&mut rows)?;
    if rows == previous {
        return Ok(result);
    }
    let mut tmp = tempfile::NamedTempFile::new_in(dir)?;
    serde_json::to_writer(&mut tmp, &rows)?;
    tmp.as_file().sync_all()?;
    tmp.persist(file)?;
    Ok(result)
}

fn key(id: &str) -> bool {
    !id.is_empty()
        && id.len() <= 64
        && id
            .bytes()
            .all(|x| x.is_ascii_alphanumeric() || b"_-".contains(&x))
}
fn shortcut_path(id: &str, label: &str) -> Outcome<PathBuf> {
    if label.trim().is_empty() || label.len() > 80 || label.chars().any(char::is_control) {
        return Err("invalid label".into());
    }
    let app = std::env::var("SURFACE_APP_ID")?;
    if !app.split('.').all(key) {
        return Err("invalid app id".into());
    }
    let name = format!("surface-{app}-{id}");
    #[cfg(target_os = "linux")]
    let path = std::env::var_os("XDG_DATA_HOME")
        .map(PathBuf::from)
        .unwrap_or(PathBuf::from(std::env::var("HOME")?).join(".local/share"))
        .join("applications")
        .join(format!("{name}.desktop"));
    #[cfg(windows)]
    let path = {
        if label.contains(['\\', '/', ':', '*', '?', '"', '<', '>', '|'])
            || label.ends_with([' ', '.'])
        {
            return Err("invalid label".into());
        }
        PathBuf::from(std::env::var("APPDATA")?)
            .join("Microsoft/Windows/Start Menu/Programs")
            .join(name)
            .join(format!("{label}.lnk"))
    };
    #[cfg(target_os = "macos")]
    let path = {
        if label.contains('/') || label.starts_with('.') {
            return Err("invalid label".into());
        }
        PathBuf::from(std::env::var("HOME")?)
            .join("Applications")
            .join(name)
            .join(format!("{label}.command"))
    };
    if !path.is_absolute() {
        return Err("invalid shortcut directory".into());
    }
    Ok(path)
}
fn launcher(id: &str, label: &str) -> Outcome<PathBuf> {
    let exe = std::env::current_exe()?;
    let file = shortcut_path(id, label)?;
    let dir = file.parent().ok_or("missing directory")?;
    std::fs::create_dir_all(dir)?;
    #[cfg(target_os = "linux")]
    {
        use std::os::unix::fs::PermissionsExt;
        let binary = exe.with_file_name("surface");
        if !binary.is_file() {
            return Err("packaged app required".into());
        }
        let path = binary.to_str().ok_or("invalid executable")?;
        if path.contains(['\n', '\r', '"', '\\', '$', '`', '%']) {
            return Err("unsafe executable path".into());
        }
        let tmp = tempfile::NamedTempFile::new_in(dir)?;
        std::fs::write(tmp.path(),format!("[Desktop Entry]\nType=Application\nName={}\nExec=\"{path}\" --surface-shortcut={id}\nTerminal=false\n",label.replace('\\',"\\\\")))?;
        tmp.as_file()
            .set_permissions(std::fs::Permissions::from_mode(0o700))?;
        tmp.persist(&file)?;
        Ok(file)
    }
    #[cfg(windows)]
    {
        let status=std::process::Command::new("powershell.exe").env("LINK_FILE",&file).env("LINK_APP",exe).env("LINK_ID",id).args(["-NoProfile","-Command","$ErrorActionPreference='Stop';$s=(New-Object -ComObject WScript.Shell).CreateShortcut($env:LINK_FILE);$s.TargetPath=$env:LINK_APP;$s.Arguments='--surface-shortcut='+$env:LINK_ID;$s.Save()"]).status()?;
        if !status.success() {
            return Err("shortcut failed".into());
        }
        Ok(file)
    }
    #[cfg(target_os = "macos")]
    {
        use std::os::unix::fs::PermissionsExt;
        let tmp = tempfile::NamedTempFile::new_in(dir)?;
        let path = exe.with_file_name("surface");
        if !path.is_file() {
            return Err("missing launcher".into());
        }
        std::fs::write(
            tmp.path(),
            format!(
                "#!/bin/sh\nexec '{}' --surface-shortcut={id}\n",
                path.to_str().ok_or("invalid path")?.replace('\'', "'\\''")
            ),
        )?;
        tmp.as_file()
            .set_permissions(std::fs::Permissions::from_mode(0o700))?;
        tmp.persist(&file)?;
        Ok(file)
    }
}
fn perform(op: &str, p: &Value) -> Outcome {
    if op == "pin" {
        return Ok(json!(false));
    }
    if op == "ids" {
        return transaction(|rows| Ok(json!(rows.keys().collect::<Vec<_>>())));
    }
    if op == "take" {
        static TAKEN: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(false);
        if TAKEN.swap(true, std::sync::atomic::Ordering::SeqCst) {
            return Ok(Value::Null);
        }
        let id = std::env::var("SURFACE_LAUNCH_SHORTCUT").ok().or_else(|| {
            std::env::args_os()
                .nth(1)?
                .to_str()?
                .strip_prefix("--surface-shortcut=")
                .map(str::to_owned)
        });
        return transaction(|rows| Ok(json!(id.filter(|v| key(v) && rows.contains_key(v)))));
    }
    let id = p["id"].as_str().filter(|v| key(v)).ok_or("invalid id")?;
    transaction(|rows| {
        let path = match op {
            "set" => Some(launcher(
                id,
                p["label"]
                    .as_str()
                    .filter(|v| {
                        !v.trim().is_empty() && v.len() <= 80 && !v.chars().any(char::is_control)
                    })
                    .ok_or("invalid label")?,
            )?),
            "remove" => None,
            _ => return Err("unknown operation".into()),
        };
        if let Some(old_label) = rows.remove(id) {
            let old = shortcut_path(id, old_label.as_str().ok_or("invalid shortcut state")?)?;
            if !path.as_ref().is_some_and(|new| {
                new.to_string_lossy()
                    .eq_ignore_ascii_case(&old.to_string_lossy())
            }) && old.is_file()
            {
                std::fs::remove_file(old)?;
            }
        }
        if path.is_some() {
            rows.insert(id.to_owned(), p["label"].clone());
        }
        Ok(json!(true))
    })
}
#[test]
fn keys() {
    assert!(key("inbox-1"));
    assert!(!key("../bad"));
    assert!(!key("a\nb"));
}
