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

use std::time::{Duration, SystemTime, UNIX_EPOCH};
fn now() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .unwrap_or_default()
        .as_secs()
}
fn due(rows: &mut serde_json::Map<String, Value>, time: u64) -> Vec<u32> {
    let mut ids = Vec::new();
    rows.retain(|key, v| {
        if v["at"].as_u64().is_some_and(|t| t <= time) {
            if let Ok(id) = key.parse() {
                ids.push(id);
            }
            false
        } else {
            true
        }
    });
    ids.sort_unstable();
    ids
}
fn perform(op: &str, p: &Value) -> Outcome {
    if op == "drain" {
        return transaction(|rows| Ok(json!(due(rows, now()))));
    }
    let id = p["id"]
        .as_u64()
        .filter(|n| (1..=2147483647).contains(n))
        .ok_or("invalid id")?
        .to_string();
    if op == "cancel" {
        return transaction(|rows| {
            rows.remove(&id);
            Ok(json!(true))
        });
    }
    if op != "schedule" {
        return Err("unknown operation".into());
    }
    let delay = p["delaySeconds"].as_u64().ok_or("missing delay")?;
    let at = now().checked_add(delay).ok_or("invalid delay")?;
    let title = p["title"].as_str().unwrap_or("");
    let body = p["body"].as_str().unwrap_or("");
    if title.len() + body.len() > 4096 {
        return Err("notification too large".into());
    }
    transaction(|rows| {
        if rows.len() >= 256 && !rows.contains_key(&id) {
            return Err("queue full".into());
        }
        rows.insert(id, json!({"at":at,"title":title,"body":body}));
        Ok(json!(true))
    })?;
    static START: std::sync::Once = std::sync::Once::new();
    START.call_once(|| {
        std::thread::spawn(|| loop {
            std::thread::sleep(Duration::from_secs(1));
            let pending = transaction(|rows| {
                let mut messages = vec![];
                for row in rows.values_mut() {
                    if row["at"].as_u64().is_some_and(|t| t <= now())
                        && row["title"].as_str().is_some_and(|s| !s.is_empty())
                    {
                        messages.push(row.clone());
                        row["title"] = json!("");
                        row["body"] = json!("");
                    }
                }
                Ok(json!(messages))
            });
            if let Ok(Value::Array(items)) = pending {
                for item in items {
                    #[cfg(target_os="macos")]
                    let _ = std::process::Command::new("/usr/bin/osascript")
                        .args(["-e","on run argv\ndisplay notification (item 2 of argv) with title (item 1 of argv)\nend run","--",
                            item["title"].as_str().unwrap_or(""),item["body"].as_str().unwrap_or("")]).status();
                    #[cfg(not(target_os="macos"))]
                    let _ = notify_rust::Notification::new()
                        .summary(item["title"].as_str().unwrap_or(""))
                        .body(item["body"].as_str().unwrap_or(""))
                        .show();
                }
            }
        });
    });
    Ok(json!(true))
}
#[test]
fn completed_once() {
    let mut rows = json!({"2":{"at":11},"5":{"at":10}})
        .as_object()
        .unwrap()
        .clone();
    assert_eq!(due(&mut rows, 10), vec![5]);
    assert!(due(&mut rows, 10).is_empty());
    assert_eq!(due(&mut rows, 12), vec![2]);
}
