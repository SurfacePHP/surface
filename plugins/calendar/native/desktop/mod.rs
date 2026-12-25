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

fn handoff(body: String, extension: &str, wait: bool) -> Outcome {
    use std::io::Write;
    let dir = tempfile::Builder::new()
        .prefix("surface-export-")
        .tempdir()?;
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        std::fs::set_permissions(dir.path(), std::fs::Permissions::from_mode(0o700))?;
    }
    let path = dir.path().join(format!("import.{extension}"));
    std::fs::File::create_new(&path)?.write_all(body.as_bytes())?;
    open::that(&path)?;
    // An external editor may read the document after its launcher exits.
    std::thread::spawn(move || {
        std::thread::sleep(std::time::Duration::from_secs(300));
        drop(dir);
    });
    Ok(if wait {
        json!("unconfirmed")
    } else {
        json!(true)
    })
}
fn field(p: &Value, key: &str) -> Outcome<String> {
    let value = p[key].as_str().ok_or("missing field")?;
    if value.len() > 8192 || value.contains('\0') {
        return Err("invalid field".into());
    }
    Ok(value
        .replace('\\', "\\\\")
        .replace(';', "\\;")
        .replace(',', "\\,")
        .replace("\r\n", "\n")
        .replace(['\r', '\n'], "\\n"))
}

fn event(p: &Value) -> Outcome<String> {
    let start = p["start"].as_i64().ok_or("missing start")?;
    let end = p["end"].as_i64().ok_or("missing end")?;
    let title = field(p, "title")?;
    if title.trim().is_empty() || start >= end {
        return Err("invalid event".into());
    }
    let date = |t| {
        chrono::DateTime::from_timestamp(t, 0)
            .map(|d| d.format("%Y%m%dT%H%M%SZ").to_string())
            .ok_or("invalid date")
    };
    Ok(format!("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SurfacePHP//Calendar//EN\r\nBEGIN:VEVENT\r\nUID:{}@surfacephp.local\r\nDTSTAMP:{}\r\nDTSTART:{}\r\nDTEND:{}\r\nSUMMARY:{}\r\nLOCATION:{}\r\nDESCRIPTION:{}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",uuid::Uuid::new_v4(),date(chrono::Utc::now().timestamp())?,date(start)?,date(end)?,title,field(p,"location")?,field(p,"description")?))
}
fn perform(op: &str, p: &Value) -> Outcome {
    match op {
        "add" => handoff(event(p)?, "ics", p["waitForResult"] == true),
        "show" => {
            let d = chrono::DateTime::from_timestamp(
                p["timestamp"].as_i64().ok_or("missing timestamp")?,
                0,
            )
            .ok_or("invalid date")?
            .with_timezone(&chrono::Local);
            open::that(format!(
                "https://calendar.google.com/calendar/u/0/r/day/{}",
                d.format("%Y/%m/%d")
            ))?;
            Ok(json!(true))
        }
        _ => Err("unknown operation".into()),
    }
}
#[test]
fn safe_event() {
    let e = event(
        &json!({"start":0,"end":1,"title":"A\r\nATTACH:bad","location":"a,b","description":""}),
    )
    .unwrap();
    assert!(
        e.contains("19700101T000001Z")
            && e.contains("SUMMARY:A\\nATTACH:bad")
            && e.contains("LOCATION:a\\,b")
    );
}
