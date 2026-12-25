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

fn pick() -> Outcome<Option<std::path::PathBuf>> {
    #[cfg(target_os = "linux")]
    let output = {
        use std::os::unix::process::CommandExt;
        let mut dialog = std::process::Command::new("zenity");
        let parent = std::process::id();
        unsafe {
            dialog.pre_exec(move || {
                if libc::prctl(libc::PR_SET_PDEATHSIG, libc::SIGKILL) != 0 {
                    return Err(std::io::Error::last_os_error());
                }
                if libc::getppid() as u32 != parent {
                    return Err(std::io::Error::from_raw_os_error(libc::EINTR));
                }
                Ok(())
            });
        }
        let result = dialog
            .args([
                "--file-selection",
                "--title=Choose a vCard",
                "--timeout=300",
            ])
            .env("ZENITY_OK", "0")
            .env("ZENITY_CANCEL", "42")
            .env("ZENITY_ESC", "42")
            .env("ZENITY_ERROR", "43")
            .env("ZENITY_TIMEOUT", "44")
            .output()?;
        // GTK diagnostics on stderr are unrelated to the user's decision.
        match result.status.code() {
            Some(42) => return Ok(None),
            Some(44) => return Err("file picker timed out".into()),
            _ => result,
        }
    };
    #[cfg(target_os = "macos")]
    let output = std::process::Command::new("/usr/bin/osascript")
        .args([
            "-e",
            "try\nreturn POSIX path of (choose file)\non error number -128\nreturn \"\"\nend try",
        ])
        .output()?;
    #[cfg(windows)]
    let output=std::process::Command::new("powershell.exe").args(["-NoProfile","-STA","-Command",
        "[Console]::OutputEncoding=[Text.Encoding]::UTF8; Add-Type -AssemblyName System.Windows.Forms; $d=New-Object Windows.Forms.OpenFileDialog; if ($d.ShowDialog() -eq 'OK') { [Console]::Write($d.FileName) }"]).output()?;
    if !output.status.success() {
        return Err("file picker unavailable".into());
    }
    let path = String::from_utf8(output.stdout)?;
    let path = path.strip_suffix('\n').unwrap_or(&path);
    if path.is_empty() {
        return Ok(None);
    }
    let path = std::path::PathBuf::from(path);
    if !path.is_absolute() || !path.is_file() {
        return Err("invalid selection".into());
    }
    Ok(Some(path))
}

fn card(p: &Value) -> Outcome<String> {
    let name = field(p, "name")?;
    let phone = field(p, "phone")?;
    if name.trim().is_empty() || phone.trim().is_empty() {
        return Err("missing name or number".into());
    }
    Ok(format!("BEGIN:VCARD\r\nVERSION:3.0\r\nFN:{name}\r\nN:{name};;;;\r\nTEL:{phone}\r\nEMAIL:{}\r\nEND:VCARD\r\n",field(p,"email")?))
}
fn parse(text: &str) -> Outcome {
    let mut name = None;
    let mut phone = None;
    let text = text
        .replace("\r\n", "\n")
        .replace("\n ", "")
        .replace("\n\t", "");
    if !text.trim_start().starts_with("BEGIN:VCARD") {
        return Err("expected vCard".into());
    }
    for line in text.lines() {
        if line == "END:VCARD" {
            break;
        }
        let Some((key, value)) = line.split_once(':') else {
            continue;
        };
        let value = value
            .replace("\\,", ",")
            .replace("\\;", ";")
            .replace("\\n", "\n")
            .replace("\\\\", "\\");
        match key
            .split(';')
            .next()
            .unwrap()
            .rsplit('.')
            .next()
            .unwrap()
            .to_ascii_uppercase()
            .as_str()
        {
            "FN" if name.is_none() => name = Some(value),
            "TEL" if phone.is_none() => phone = Some(value.trim_start_matches("tel:").to_owned()),
            _ => {}
        }
    }
    Ok(json!({"name":name,"phone":phone.filter(|s|!s.trim().is_empty()).ok_or("missing phone")?}))
}
fn perform(op: &str, p: &Value) -> Outcome {
    match op {
        "add" => handoff(card(p)?, "vcf", p["waitForResult"] == true),
        "pick" => {
            let Some(path) = pick()? else {
                return Ok(Value::Null);
            };
            if path.metadata()?.len() > 1048576 {
                return Err("vCard too large".into());
            }
            parse(&std::fs::read_to_string(path)?)
        }
        _ => Err("unknown operation".into()),
    }
}
#[test]
fn roundtrip() {
    let v = card(&json!({"name":"Ada, Jane","phone":"+123","email":""})).unwrap();
    assert_eq!(
        parse(&v).unwrap(),
        json!({"name":"Ada, Jane","phone":"+123"})
    );
}
