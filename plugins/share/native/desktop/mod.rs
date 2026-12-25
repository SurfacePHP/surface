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

fn perform(op: &str, p: &Value) -> Outcome {
    if matches!(op, "chooseText" | "chooseFiles") {
        return Err("The desktop mail composer does not report a selected share target".into());
    }
    #[cfg(target_os = "linux")]
    {
        let mut cmd = std::process::Command::new("xdg-email");
        match op {
            "text" => {
                let text = p["text"]
                    .as_str()
                    .filter(|s| !s.trim().is_empty() && !s.starts_with('-') && s.len() <= 16384)
                    .ok_or("invalid body")?;
                cmd.args(["--body", text]);
            }
            "files" => {
                let files = p["paths"]
                    .as_array()
                    .filter(|a| !a.is_empty() && a.len() <= 32)
                    .ok_or("invalid attachments")?;
                for path in files {
                    let file = std::path::Path::new(path.as_str().ok_or("invalid path")?);
                    if !file.is_absolute() || !file.is_file() {
                        return Err("invalid attachment".into());
                    }
                    cmd.arg("--attach").arg(file);
                }
            }
            _ => return Err("unknown operation".into()),
        }
        if !cmd.status()?.success() {
            return Err("mail composer unavailable".into());
        }
    }
    #[cfg(windows)]
    {
        if op == "files" {
            use windows::{core::PWSTR, Win32::System::Mapi::*};
            let paths = p["paths"]
                .as_array()
                .filter(|v| !v.is_empty() && v.len() <= 32)
                .ok_or("invalid attachments")?;
            let mut names = Vec::new();
            for path in paths {
                let path = path.as_str().ok_or("invalid attachment")?;
                if !path.as_bytes().first().is_some_and(u8::is_ascii_alphabetic)
                    || path.as_bytes().get(1) != Some(&b':')
                    || !std::path::Path::new(path).is_absolute()
                    || !std::path::Path::new(path).is_file()
                {
                    return Err("invalid attachment".into());
                }
                names.push(path.encode_utf16().chain([0]).collect::<Vec<_>>());
            }
            let mut files: Vec<_> = names
                .iter_mut()
                .map(|name| MapiFileDescW {
                    nPosition: u32::MAX,
                    lpszPathName: PWSTR(name.as_mut_ptr()),
                    ..Default::default()
                })
                .collect();
            let message = MapiMessageW {
                nFileCount: files.len() as u32,
                lpFiles: files.as_mut_ptr(),
                ..Default::default()
            };
            let status = unsafe {
                let mapi = libloading::os::windows::Library::load_with_flags("mapi32.dll", 0x800)?;
                let send = mapi
                    .get::<LPMAPISENDMAILW>(b"MAPISendMailW\0")?
                    .ok_or("MAPI unavailable")?;
                send(0, 0, &message, MAPI_DIALOG | MAPI_LOGON_UI, 0)
            };
            return match status {
                0 => Ok(json!(true)),
                1 => Ok(json!(false)),
                _ => Err("MAPI composer failed".into()),
            };
        }
        if op != "text" {
            return Err("unknown operation".into());
        }
        let body = p["text"]
            .as_str()
            .filter(|t| !t.is_empty() && t.len() < 2048)
            .ok_or("invalid text")?;
        let body = url::form_urlencoded::byte_serialize(body.as_bytes())
            .collect::<String>()
            .replace('+', "%20");
        open::that(format!("mailto:?body={body}"))?;
    }
    Ok(json!(true))
}
