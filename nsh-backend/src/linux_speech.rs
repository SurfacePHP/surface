//! Optional local dictation for Linux. Audio stays in a private temporary directory.
use serde_json::{json, Value};
use std::{
    ffi::CString,
    fs,
    io::{Read, Write},
    os::unix::{ffi::OsStrExt, fs::DirBuilderExt, process::CommandExt},
    path::{Path, PathBuf},
    process::{Child, Command, Stdio},
    sync::{
        mpsc::{self, Receiver, Sender, TryRecvError},
        Mutex,
    },
    time::{Duration, Instant},
};

struct Session {
    id: String,
    control: Sender<bool>,
    events: Receiver<Value>,
    worker: Option<std::thread::JoinHandle<()>>,
    waiting: bool,
}
static SESSION: Mutex<Option<Session>> = Mutex::new(None);

impl Drop for Session {
    fn drop(&mut self) {
        let _ = self.control.send(false);
        if let Some(worker) = self.worker.take() {
            let _ = worker.join();
        }
    }
}

pub(crate) fn shutdown() {
    let session = SESSION.lock().unwrap_or_else(|e| e.into_inner()).take();
    drop(session);
}

struct Tools {
    recorder: PathBuf,
    recognizer: PathBuf,
}

fn tools() -> Option<Tools> {
    let path = std::env::var_os("PATH")?;
    let find = |name: &str| {
        std::env::split_paths(&path)
            .filter(|dir| dir.is_absolute())
            .map(|dir| dir.join(name))
            .find(|file| {
                file.is_file()
                    && CString::new(file.as_os_str().as_bytes())
                        .is_ok_and(|name| unsafe { libc::access(name.as_ptr(), libc::X_OK) == 0 })
            })
    };
    Some(Tools {
        recorder: find("ffmpeg")?,
        recognizer: find("whisper-cli")?,
    })
}

fn helper(path: &Path) -> Command {
    let mut command = Command::new(path);
    let parent = std::process::id();
    // A watcher restart, crash or forced termination must not leave a process
    // recording after the app exits. Recheck the parent to cover a concurrent
    // exit between fork and prctl. Only async-signal-safe calls after fork.
    unsafe {
        command.pre_exec(move || {
            if libc::prctl(libc::PR_SET_PDEATHSIG, libc::SIGKILL) != 0 {
                return Err(std::io::Error::last_os_error());
            }
            if libc::getppid() as u32 != parent {
                return Err(std::io::Error::from_raw_os_error(libc::EINTR));
            }
            Ok(())
        });
    }
    command
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn stop_finishes_input_and_abort_reaps_child() {
        let mut reader = Command::new("sh")
            .args(["-c", "read line && test \"$line\" = q"])
            .stdin(Stdio::piped())
            .spawn()
            .unwrap();
        let (tx, rx) = mpsc::channel();
        tx.send(true).unwrap();
        wait(&mut reader, &rx, 2).unwrap();
        let mut sleeper = Command::new("sleep").arg("10").spawn().unwrap();
        tx.send(false).unwrap();
        assert!(wait(&mut sleeper, &rx, 2).is_err());
        assert!(sleeper.try_wait().unwrap().is_some());
    }
}

struct Temp(PathBuf);
impl Drop for Temp {
    fn drop(&mut self) {
        let _ = fs::remove_dir_all(&self.0);
    }
}

fn wait(child: &mut Child, control: &Receiver<bool>, limit: u64) -> Result<(), String> {
    let start = Instant::now();
    loop {
        match child.try_wait() {
            Ok(Some(status)) if status.success() => return Ok(()),
            Ok(Some(_)) => return Err("speech process failed".into()),
            Err(_) => break,
            Ok(None) => {}
        }
        if start.elapsed().as_secs() > limit {
            break;
        }
        match control.recv_timeout(Duration::from_millis(60)) {
            Ok(true) => {
                if let Some(mut input) = child.stdin.take() {
                    let _ = input.write_all(b"q\n");
                }
            }
            Err(mpsc::RecvTimeoutError::Timeout) => {}
            _ => break,
        }
    }
    let _ = child.kill();
    let _ = child.wait();
    Err("speech interrupted".into())
}

fn record(
    dir: Temp,
    tools: Tools,
    model: PathBuf,
    language: String,
    control: Receiver<bool>,
    events: &Sender<Value>,
) -> Result<(), String> {
    let wav = dir.0.join("audio.wav");
    let output = dir.0.join("result");
    let mut recorder = helper(&tools.recorder)
        .args([
            "-v", "error", "-f", "pulse", "-i", "default", "-t", "30", "-ac", "1", "-ar", "16000",
        ])
        .arg(&wav)
        .stdin(Stdio::piped())
        .stdout(Stdio::null())
        .stderr(Stdio::null())
        .spawn()
        .map_err(|_| "microphone unavailable")?;
    let _ = events.send(json!({"type":"start"}));
    wait(&mut recorder, &control, 40)?;
    let mut worker = helper(&tools.recognizer)
        .arg("-m")
        .arg(model)
        .arg("-f")
        .arg(wav)
        .args(["-l", &language, "-otxt", "-of"])
        .arg(&output)
        .stdin(Stdio::null())
        .stdout(Stdio::null())
        .stderr(Stdio::null())
        .spawn()
        .map_err(|_| "whisper unavailable")?;
    wait(&mut worker, &control, 180)?;
    let text =
        fs::read_to_string(output.with_extension("txt")).map_err(|_| "missing transcript")?;
    let _ = events.send(json!({"type":"result","text":text.trim(),"isFinal":true}));
    Ok(())
}

pub async fn invoke(method: &str, args: &[Value]) -> Result<Value, String> {
    let model = PathBuf::from(std::env::var_os("SURFACE_WHISPER_MODEL").unwrap_or_default());
    let valid_model = || model.is_absolute() && model.is_file() && fs::File::open(&model).is_ok();
    if method == "Speech.available" {
        return Ok(json!(valid_model() && tools().is_some()));
    }
    if method == "Speech.recognize" {
        let mut slot = SESSION.lock().map_err(|_| "speech unavailable")?;
        if slot.is_some() {
            return Err("speech busy".into());
        }
        if !valid_model() {
            return Err("invalid speech model".into());
        }
        let tools = tools().ok_or("speech tools unavailable")?;
        let language = args
            .first()
            .and_then(|v| v["lang"].as_str())
            .unwrap_or("auto")
            .split('-')
            .next()
            .unwrap()
            .to_lowercase();
        if language.is_empty()
            || language.len() > 4
            || !language.bytes().all(|b| b.is_ascii_lowercase())
        {
            return Err("invalid language".into());
        }
        let mut bytes = [0u8; 16];
        fs::File::open("/dev/urandom")
            .and_then(|mut file| file.read_exact(&mut bytes))
            .map_err(|_| "no randomness")?;
        let id = format!("{:032x}", u128::from_ne_bytes(bytes));
        let path = std::env::temp_dir().join(format!("surface-speech-{id}"));
        fs::DirBuilder::new()
            .mode(0o700)
            .create(&path)
            .map_err(|_| "cannot create temporary directory")?;
        let dir = Temp(path);
        let (control, commands) = mpsc::channel();
        let (tx, events) = mpsc::channel();
        let worker = std::thread::Builder::new()
            .spawn(move || {
                let error = record(dir, tools, model, language, commands, &tx).err();
                let _ = tx.send(json!({"type":"end","error":error}));
            })
            .map_err(|_| "worker unavailable")?;
        *slot = Some(Session {
            id: id.clone(),
            control,
            events,
            worker: Some(worker),
            waiting: false,
        });
        return Ok(json!(id));
    }
    let id = args
        .first()
        .and_then(Value::as_str)
        .ok_or("missing session")?;
    let mut first = true;
    loop {
        {
            let mut slot = SESSION.lock().map_err(|_| "speech unavailable")?;
            let Some(session) = slot.as_mut().filter(|s| s.id == id) else {
                return Err("unknown speech session".into());
            };
            match method {
                "Speech.abort" => {
                    *slot = None;
                    return Ok(Value::Null);
                }
                "Speech.stop" => {
                    let _ = session.control.send(true);
                    return Ok(Value::Null);
                }
                "Speech.next" => {
                    if first && session.waiting {
                        return Err("already waiting".into());
                    }
                    session.waiting = true;
                    first = false;
                    match session.events.try_recv() {
                        Ok(event) => {
                            session.waiting = false;
                            if event["type"] == "end" {
                                *slot = None;
                            }
                            return Ok(event);
                        }
                        Err(TryRecvError::Disconnected) => {
                            *slot = None;
                            return Err("speech interrupted".into());
                        }
                        Err(TryRecvError::Empty) => {}
                    }
                }
                _ => return Err("invalid operation".into()),
            }
        }
        nsh_core::element::timer(Duration::from_millis(60)).await;
    }
}
