mod abi;
#[path = "../desktop/stream.rs"]
mod stream;

use base64::{engine::general_purpose::STANDARD, Engine};
use serde_json::{json, Value};
use std::fs::OpenOptions;
use std::io::{Read, Seek, Write};
use std::os::unix::{ffi::OsStrExt, fs::OpenOptionsExt, process::CommandExt};
use std::process::{Command, Stdio};
use std::sync::{
    atomic::{AtomicU64, Ordering},
    mpsc::{self, Receiver, TryRecvError},
    Mutex,
};
use std::thread::JoinHandle;
use std::time::{Duration, Instant};
use stream::Selection;

type Reply = Result<Value, String>;
type Work = Result<Selection, String>;
struct Picker {
    id: String,
    worker: JoinHandle<Work>,
    cancel: mpsc::Sender<()>,
    started: Instant,
}
static PICKER: Mutex<Option<Picker>> = Mutex::new(None);
static NEXT: AtomicU64 = AtomicU64::new(1);
const MAX_BYTES: usize = 1024 * 1024;

#[no_mangle]
pub extern "C" fn surface_plugin_shutdown() {
    let mut slot = PICKER.lock().unwrap_or_else(|e| e.into_inner());
    if let Some(job) = slot.take() {
        let _ = job.cancel.send(());
        let start = Instant::now();
        while !job.worker.is_finished() && start.elapsed() < Duration::from_secs(1) {
            std::thread::sleep(Duration::from_millis(10));
        }
        if job.worker.is_finished() {
            let _ = job.worker.join();
        }
    }
    stream::shutdown();
}

fn dispatch(operation: &str, payload: &Value) -> Reply {
    let mut slot = PICKER.lock().map_err(|_| "Picker state unavailable.")?;
    if operation == "poll" {
        let picker = slot
            .as_ref()
            .filter(|p| payload["request"] == p.id)
            .ok_or("Unknown request.")?;
        if !picker.worker.is_finished() {
            return Ok(json!({"done": false}));
        }
        let picker = slot.take().ok_or("Missing picker.")?;
        let value = picker
            .worker
            .join()
            .map_err(|_| "Picker worker failed.")??
            .collect()?;
        return Ok(json!({"done": true, "value": value}));
    }
    if slot
        .as_ref()
        .is_some_and(|p| !p.worker.is_finished() || p.started.elapsed().as_secs() < 600)
    {
        return Err("A file picker or read is already open.".into());
    }
    let limit = match operation {
        "pick" | "open" => None,
        "pickMany" => Some(
            payload["limit"]
                .as_u64()
                .filter(|n| (1..=16).contains(n))
                .ok_or("Invalid document limit.")? as usize,
        ),
        "read" => {
            let document = stream::take(payload)?;
            return start(&mut slot, move |_| document.read());
        }
        "close" => {
            drop(stream::take(payload)?);
            return Ok(json!(true));
        }
        _ => return Err("Unknown files operation.".into()),
    };
    let mime = payload["mimeType"].as_str().ok_or("Missing MIME type.")?;
    let (major, minor) = mime.split_once('/').ok_or("Invalid MIME type.")?;
    let valid = |s: &str| {
        !s.is_empty()
            && s.bytes()
                .all(|b| b.is_ascii_alphanumeric() || b".+-_".contains(&b))
    };
    if mime != "*/*" && (!valid(major) || !(minor == "*" || valid(minor))) {
        return Err("Invalid MIME type.".into());
    }
    let mime = mime.to_owned();
    let streaming = operation == "open";
    start(&mut slot, move |cancel| {
        pick(&mime, limit, streaming, &cancel)
    })
}

fn start(
    slot: &mut Option<Picker>,
    task: impl FnOnce(Receiver<()>) -> Work + Send + 'static,
) -> Reply {
    let id = NEXT.fetch_add(1, Ordering::Relaxed).to_string();
    let (cancel, wait) = mpsc::channel();
    let worker = std::thread::Builder::new()
        .spawn(move || task(wait))
        .map_err(|_| "Cannot start document picker.")?;
    *slot = Some(Picker {
        id: id.clone(),
        worker,
        cancel,
        started: Instant::now(),
    });
    Ok(json!({"request": id}))
}

fn picker_output(
    command: &mut Command,
    cancel: &Receiver<()>,
) -> std::io::Result<std::process::Output> {
    // Do not leave an orphaned dialog behind when the app is closed.
    let parent = std::process::id();
    unsafe {
        command.pre_exec(move || {
            if libc::prctl(libc::PR_SET_PDEATHSIG, libc::SIGTERM) < 0 {
                return Err(std::io::Error::last_os_error());
            }
            if libc::getppid() as u32 != parent {
                return Err(std::io::Error::from_raw_os_error(libc::ESRCH));
            }
            Ok(())
        });
    }
    let mut child = command
        .stdin(Stdio::null())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()?;
    let start = Instant::now();
    std::thread::scope(|scope| {
        // Drain both pipes while the picker is running, even on a large selection.
        let stdout = child.stdout.take().unwrap();
        let stderr = child.stderr.take().unwrap();
        let read = |mut input: Box<dyn Read + Send>| -> std::io::Result<Vec<u8>> {
            let mut data = Vec::new();
            input.by_ref().take(131073).read_to_end(&mut data)?;
            Ok(data)
        };
        let out = scope.spawn(move || read(Box::new(stdout)));
        let err = scope.spawn(move || read(Box::new(stderr)));
        let status = loop {
            if let Some(status) = child.try_wait()? {
                break status;
            }
            let interrupted = !matches!(cancel.try_recv(), Err(TryRecvError::Empty));
            if interrupted || start.elapsed().as_secs() >= 300 {
                let _ = child.kill();
                let _ = child.wait();
                return Err(if interrupted {
                    std::io::ErrorKind::Interrupted
                } else {
                    std::io::ErrorKind::TimedOut
                }
                .into());
            }
            std::thread::sleep(Duration::from_millis(25));
        };
        Ok(std::process::Output {
            status,
            stdout: out.join().unwrap()?,
            stderr: err.join().unwrap()?,
        })
    })
}

fn pick(mime: &str, limit: Option<usize>, streaming: bool, cancel: &Receiver<()>) -> Work {
    let mut cmd = Command::new("zenity");
    // Exit 1 is also used on GTK startup failures. Request a distinct code so
    // cancellation is independent of the locale and graphics driver warnings.
    cmd.env("ZENITY_CANCEL", "42")
        .env("ZENITY_ESC", "42")
        .env("ZENITY_ERROR", "43")
        .env("ZENITY_TIMEOUT", "44")
        .env("ZENITY_OK", "0")
        .args(["--file-selection", "--title=Select a file", "--timeout=300"]);
    // Newlines, pipes and other fixed delimiters are legal in Linux file names.
    let mut separator = String::new();
    if limit.is_some() {
        let mut random = [0; 16];
        std::fs::File::open("/dev/urandom")
            .and_then(|mut f| f.read_exact(&mut random))
            .map_err(|_| "Cannot create document separator.")?;
        separator = format!("surface-{:032x}", u128::from_ne_bytes(random));
        cmd.arg("--multiple")
            .arg(format!("--separator={separator}"));
    }
    let output = picker_output(&mut cmd, cancel)
        .or_else(|e| {
            if limit.is_none() && e.kind() == std::io::ErrorKind::NotFound {
                picker_output(
                    Command::new("kdialog").args(["--getopenfilename", ".", mime]),
                    cancel,
                )
            } else {
                Err(e)
            }
        })
        .map_err(|e| format!("Desktop picker unavailable: {e}"))?;
    if output.status.code() == Some(42) && output.stdout.is_empty() {
        return Ok(Value::Null.into());
    }
    if output.status.code() == Some(44) {
        return Err("Desktop picker timed out.".into());
    }
    if output.status.code() == Some(1) {
        let message = String::from_utf8_lossy(&output.stderr).to_ascii_lowercase();
        return if output.stdout.is_empty()
            && (message.is_empty()
                || (!message.contains("cannot open display")
                    && !message.contains("failed to open display")
                    && message.lines().all(|line| {
                        line.trim().is_empty()
                            || line.contains("gtk-warning")
                            || line.contains("gtk-message")
                    })))
        {
            Ok(Value::Null.into())
        } else {
            Err("Desktop picker failed.".into())
        };
    }
    if !output.status.success() || output.stdout.len() > 131072 {
        return Err("Desktop picker failed.".into());
    }
    let mut paths = output.stdout.strip_suffix(b"\n").unwrap_or(&output.stdout);
    let mut remaining = MAX_BYTES;
    let Some(limit) = limit else {
        return read_file(paths, mime, &mut remaining, streaming);
    };
    let mut files = Vec::new();
    loop {
        if files.len() == limit {
            return Err("Too many documents selected.".into());
        }
        let end = paths
            .windows(separator.len())
            .position(|s| s == separator.as_bytes());
        files.push(
            read_file(
                &paths[..end.unwrap_or(paths.len())],
                mime,
                &mut remaining,
                false,
            )?
            .collect()?,
        );
        let Some(end) = end else { break };
        paths = &paths[end + separator.len()..];
    }
    Ok(Value::Array(files).into())
}

fn read_file(bytes: &[u8], mime: &str, remaining: &mut usize, streaming: bool) -> Work {
    let path = std::path::Path::new(std::ffi::OsStr::from_bytes(bytes));
    if !path.is_absolute() {
        return Err("Invalid selected path.".into());
    }
    let (major, minor) = mime.split_once('/').ok_or("Invalid MIME type.")?;
    let mut file = OpenOptions::new()
        .read(true)
        .custom_flags(libc::O_NONBLOCK)
        .open(path)
        .map_err(|_| "Selected file could not be opened.")?;
    let metadata = file
        .metadata()
        .map_err(|_| "Selected file metadata unavailable.")?;
    if !metadata.is_file() {
        return Err("Select a regular document.".into());
    }
    if !streaming && metadata.len() > *remaining as u64 {
        return Err("Select regular files totalling at most 1 MiB.".into());
    }
    let mut bytes = Vec::new();
    Read::by_ref(&mut file)
        .take(if streaming {
            65536
        } else {
            (*remaining + 1) as u64
        })
        .read_to_end(&mut bytes)
        .map_err(|_| "Selected file could not be read.")?;
    let detected = detect_mime(&bytes);
    if mime != "*/*"
        && !detected.as_deref().is_some_and(|actual| {
            actual == mime
                || (minor == "*"
                    && actual
                        .split_once('/')
                        .is_some_and(|(kind, _)| kind == major))
        })
    {
        return Err("Selected file does not match the requested MIME type.".into());
    }
    if streaming {
        file.rewind()
            .map_err(|_| "Cannot rewind selected document.")?;
        return Selection::open(file, path, detected.as_deref());
    }
    *remaining = remaining
        .checked_sub(bytes.len())
        .ok_or("Selection exceeds 1 MiB.")?;
    Ok(
        json!({"base64": STANDARD.encode(&bytes), "size": bytes.len(), "mimeType": detected})
            .into(),
    )
}

fn detect_mime(bytes: &[u8]) -> Option<String> {
    let mut child = Command::new("file")
        .args(["--brief", "--mime-type", "-"])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::null())
        .spawn()
        .ok()?;
    let written = child.stdin.take()?.write_all(bytes);
    let output = child.wait_with_output().ok()?;
    written.ok()?;
    output
        .status
        .success()
        .then(|| String::from_utf8(output.stdout).ok())?
        .map(|s| s.trim().to_owned())
}
