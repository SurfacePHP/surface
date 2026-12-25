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

fn check(build: &str, p: &Value) -> Outcome {
    let installed = build.parse::<u64>()?;
    let minimum = p["minimum"]
        .as_u64()
        .filter(|n| *n > 0)
        .ok_or("invalid minimum")?;
    if installed == 0 || installed > i64::MAX as u64 {
        return Err("invalid build number".into());
    }
    Ok(json!({"installed":installed,"minimum":minimum,"required":installed<minimum}))
}

// The launcher supplies an absolute directory for the selected libraries.
// A local CLI build can provide settings for a single app without recompiling
// its library. Keep the Cargo defaults for older, app-specific binaries.
fn settings() -> Outcome {
    let Some(dir) = std::env::var_os("SURFACE_PLUGIN_DIR") else {
        return Ok(Value::Null);
    };
    let file = std::path::PathBuf::from(dir).join("force-update.json");
    if !file.is_absolute() {
        return Err("invalid plugin directory".into());
    }
    let bytes = match std::fs::read(file) {
        Ok(bytes) => bytes,
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => return Ok(Value::Null),
        Err(e) => return Err(e.into()),
    };
    let value: Value = serde_json::from_slice(&bytes)?;
    if !value.is_object() {
        return Err("invalid update settings".into());
    }
    Ok(value)
}

fn page(value: &str) -> Outcome<url::Url> {
    if value.len() > 2048
        || value.chars().any(|c| c.is_control() || c == '\\')
        || !value.starts_with("https://")
    {
        return Err("expected HTTPS update page".into());
    }
    let url = url::Url::parse(value)?;
    if url.host().is_none() || !url.username().is_empty() || url.password().is_some() {
        return Err("expected HTTPS update page".into());
    }
    Ok(url)
}

fn perform(op: &str, p: &Value) -> Outcome {
    match op {
        "check" => check(
            settings()?["build"]
                .as_str()
                .or(option_env!("SURFACE_APP_BUILD"))
                .ok_or("build the application with SURFACE_APP_BUILD")?,
            p,
        ),
        "openStore" => {
            let url = page(
                settings()?["url"]
                    .as_str()
                    .or(option_env!("SURFACE_UPDATE_URL"))
                    .ok_or("build the application with SURFACE_UPDATE_URL")?,
            )?;
            open::that(url.as_str())?;
            Ok(json!(true))
        }
        _ => Err("unknown operation".into()),
    }
}
#[test]
fn compare() {
    assert_eq!(check("3", &json!({"minimum":4})).unwrap()["required"], true);
    assert_eq!(
        check("4", &json!({"minimum":4})).unwrap()["required"],
        false
    );
    assert!(check("0", &json!({"minimum":1})).is_err());
    assert!(check("9223372036854775808", &json!({"minimum":1})).is_err());
    assert!(check("1", &json!({"minimum":0})).is_err());
}
#[test]
fn trusted_page() {
    assert!(page("https://example.invalid/surface?a=2").is_ok());
    for bad in [
        "file:///tmp/app",
        "http://example.invalid",
        "https://user@example.invalid/path",
        "https://example.invalid/\n",
        "https://example.invalid\\@test.invalid",
    ] {
        assert!(page(bad).is_err());
    }
}
