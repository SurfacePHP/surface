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
    let session = SESSION.load(Ordering::Acquire);
    std::thread::Builder::new()
        .spawn(move || {
            let _ = tx.send(perform(&op, &p, session).map_err(|e| e.to_string()));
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

use std::io::Write;
use std::process::{Command, Stdio};
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::Duration;

struct Playback {
    stop: mpsc::Sender<()>,
    worker: std::thread::JoinHandle<bool>,
}

impl Playback {
    fn start(mut command: Command, text: String) -> Outcome<Self> {
        let (started, ready) = mpsc::sync_channel(0);
        let (stop, controls) = mpsc::channel();
        let worker = std::thread::Builder::new().spawn(move || {
            let mut child = match command
                .stdin(Stdio::piped())
                .stdout(Stdio::null())
                .stderr(Stdio::null())
                .spawn()
            {
                Ok(child) => child,
                Err(error) => {
                    let _ = started.send(Err(error));
                    return false;
                }
            };
            // The engine may not drain its input until playback starts. Keep
            // cancellation responsive even when the pipe is full.
            let mut input = child.stdin.take().unwrap();
            let writer =
                std::thread::Builder::new().spawn(move || input.write_all(text.as_bytes()));
            if let Ok(writer) = writer {
                if started.send(Ok(())).is_ok() {
                    loop {
                        match child.try_wait() {
                            Ok(Some(status)) => {
                                return status.success() && matches!(writer.join(), Ok(Ok(())));
                            }
                            Err(_) => break,
                            Ok(None) => {}
                        }
                        if !matches!(
                            controls.recv_timeout(Duration::from_millis(40)),
                            Err(mpsc::RecvTimeoutError::Timeout)
                        ) {
                            break;
                        }
                    }
                }
            }
            let _ = child.kill();
            let _ = child.wait();
            false
        })?;
        ready.recv().map_err(|_| "cannot start speech engine")??;
        Ok(Self { stop, worker })
    }

    fn interrupt(self) {
        let _ = self.stop.send(());
        let _ = self.worker.join();
    }
}

static CURRENT: Mutex<Option<Playback>> = Mutex::new(None);
static SESSION: AtomicU64 = AtomicU64::new(1);

#[no_mangle]
pub extern "C" fn surface_plugin_shutdown() {
    // Invalidate requests queued on the previous PHP dispatch thread.
    SESSION.fetch_add(1, Ordering::AcqRel);
    *JOB.lock().unwrap_or_else(|e| e.into_inner()) = None;
    if let Some(playback) = CURRENT.lock().unwrap_or_else(|e| e.into_inner()).take() {
        playback.interrupt();
    }
}

fn perform(op: &str, p: &Value, session: u64) -> Outcome {
    let mut slot = CURRENT.lock().map_err(|_| "speech unavailable")?;
    if session != SESSION.load(Ordering::Acquire) {
        return Err("speech session closed".into());
    }
    if slot.as_ref().is_some_and(|p| p.worker.is_finished()) {
        let ok = slot.take().unwrap().worker.join().unwrap_or(false);
        if op == "isSpeaking" && !ok {
            return Err("speech engine failed".into());
        }
    }
    if op == "isSpeaking" {
        return Ok(json!(slot.is_some()));
    }
    if op != "speak" && op != "stop" {
        return Err("invalid operation".into());
    }
    if op == "stop" {
        if let Some(playback) = slot.take() {
            playback.interrupt();
        }
        return Ok(json!(true));
    }
    let text = p["text"]
        .as_str()
        .filter(|s| !s.trim().is_empty() && s.len() <= 16384 && !s.contains('\0'))
        .ok_or("invalid text")?;
    let lang = p["language"]
        .as_str()
        .filter(|s| s.len() < 48 && s.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-'))
        .ok_or("invalid language")?;
    let rate = p["rate"]
        .as_f64()
        .filter(|n| (0.1..=4.).contains(n))
        .ok_or("invalid rate")?;
    let speed = (rate * 175.).round().to_string();
    #[cfg(target_os = "linux")]
    let cmd = {
        use std::os::unix::process::CommandExt;
        let mut c = Command::new("espeak-ng");
        c.args(["--stdin", "-s", &speed]);
        if !lang.is_empty() {
            c.args(["-v", lang]);
        }
        let parent = std::process::id();
        // The supervisor thread lives until it reaps this engine. Linux
        // also stops it if the app is killed during an utterance.
        unsafe {
            c.pre_exec(move || {
                if libc::prctl(libc::PR_SET_PDEATHSIG, libc::SIGKILL) != 0 {
                    return Err(std::io::Error::last_os_error());
                }
                if libc::getppid() as u32 != parent {
                    return Err(std::io::Error::from_raw_os_error(libc::EINTR));
                }
                Ok(())
            });
        }
        c
    };
    #[cfg(target_os = "macos")]
    let cmd = {
        let mut c = Command::new("/usr/bin/say");
        c.args(["-r", &speed, "-f", "-"]);
        if !lang.is_empty() {
            let voices = Command::new("/usr/bin/say").args(["-v", "?"]).output()?;
            let voices = String::from_utf8(voices.stdout)?;
            let voice = voices
                .lines()
                .find_map(|line| {
                    let s = line.split('#').next()?.trim();
                    let (name, locale) = s.rsplit_once(char::is_whitespace)?;
                    locale
                        .replace('_', "-")
                        .to_lowercase()
                        .starts_with(&lang.to_lowercase())
                        .then(|| name.trim())
                })
                .ok_or("voice unavailable")?;
            c.args(["-v", voice]);
        }
        c
    };
    #[cfg(windows)]
    let cmd = {
        let _ = speed;
        let mut c = Command::new("powershell.exe");
        c.env("SURFACE_TTS_LANG", lang).env(
            "SURFACE_TTS_RATE",
            (rate.log2() * 5.).round().clamp(-10., 10.).to_string(),
        );
        c.args(["-NoProfile","-NonInteractive","-Command",r#"$ErrorActionPreference='Stop';Add-Type -AssemblyName System.Speech;$s=New-Object System.Speech.Synthesis.SpeechSynthesizer;$s.Rate=[int]$env:SURFACE_TTS_RATE;if($env:SURFACE_TTS_LANG){$v=$s.GetInstalledVoices()|Where-Object {$_.Enabled -and $_.VoiceInfo.Culture.Name.StartsWith($env:SURFACE_TTS_LANG,[StringComparison]::OrdinalIgnoreCase)}|Select-Object -First 1;if(!$v){exit 2};$s.SelectVoice($v.VoiceInfo.Name)};[Console]::InputEncoding=[Text.Encoding]::UTF8;$s.Speak([Console]::In.ReadToEnd())"#]);
        c
    };
    if let Some(playback) = slot.take() {
        playback.interrupt();
    }
    *slot = Some(Playback::start(cmd, text.to_owned())?);
    Ok(json!(true))
}
#[test]
fn idle() {
    let session = SESSION.load(Ordering::Acquire);
    assert_eq!(perform("isSpeaking", &json!({}), session).unwrap(), false);
    assert!(perform("speak", &json!({"text":""}), session).is_err());
    surface_plugin_shutdown();
    assert!(perform("isSpeaking", &json!({}), session).is_err());
    surface_plugin_shutdown();
}
