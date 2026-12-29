//! Private PHP server → native plugin transport. No HTTP plugin endpoint.
use super::{native_plugins, random_token, Result};
use serde::Deserialize;
use serde_json::{json, Value};
use std::{
    collections::BTreeSet,
    env, fs,
    io::{BufRead, BufReader, Read, Write},
    os::unix::{
        fs::DirBuilderExt,
        io::AsRawFd,
        net::{SocketAddr, UnixListener, UnixStream},
    },
    path::{Path, PathBuf},
    sync::{
        atomic::{AtomicBool, Ordering},
        Arc,
    },
    thread,
    time::Duration,
};

pub struct Bridge {
    pub socket: PathBuf,
    stopping: Arc<AtomicBool>,
    listener: Option<UnixListener>,
    worker: Option<thread::JoinHandle<()>>,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Request {
    version: u8,
    plugin: String,
    operation: String,
    payload: Value,
}

impl Bridge {
    pub fn start(allowed: BTreeSet<String>) -> Result<Self> {
        let directory = native_plugins::configure().ok_or("Missing plugin directory")?;
        Self::bind(allowed, directory)
    }

    fn bind(allowed: BTreeSet<String>, directory: &'static Path) -> Result<Self> {
        for route in &allowed {
            let (id, op) = route.split_once('.').ok_or("Expected plugin.operation")?;
            if !native_plugins::valid_id(id) || !native_plugins::valid_operation(op) {
                return Err(format!("Invalid Web Mode operation: {route}").into());
            }
            native_plugins::plugin_path(directory, id)?;
        }
        let name = format!("surface-{}", &random_token()?[..24]);
        let mut dir = env::temp_dir().join(&name);
        // PHP starts in the project directory. Give both processes the same
        // absolute pathname, even when TMPDIR is relative or exceeds sun_path.
        if !dir.is_absolute() || SocketAddr::from_pathname(dir.join("native")).is_err() {
            dir = Path::new("/tmp").join(name);
        }
        fs::DirBuilder::new().mode(0o700).create(&dir)?;
        let stopping = Arc::new(AtomicBool::new(false));
        let mut bridge = Self {
            socket: dir.join("native"),
            stopping: stopping.clone(),
            listener: None,
            worker: None,
        };
        let listener = UnixListener::bind(&bridge.socket)?;
        bridge.listener = Some(listener.try_clone()?);
        bridge.worker = Some(
            thread::Builder::new()
                .name("surface-web-plugins".into())
                .spawn(move || {
                    for stream in listener.incoming() {
                        if stopping.load(Ordering::Acquire) {
                            break;
                        }
                        let stream = match stream {
                            Ok(stream) => stream,
                            Err(error) if error.kind() == std::io::ErrorKind::Interrupted => {
                                continue
                            }
                            Err(_) => break,
                        };
                        let _ = serve(stream, &allowed, directory);
                    }
                    native_plugins::shutdown();
                })?,
        );
        Ok(bridge)
    }
}

fn serve(mut stream: UnixStream, allowed: &BTreeSet<String>, directory: &Path) -> Result<()> {
    stream.set_read_timeout(Some(Duration::from_secs(5)))?;
    stream.set_write_timeout(Some(Duration::from_secs(5)))?;
    let mut input = String::new();
    BufReader::new((&stream).take(1_048_576)).read_line(&mut input)?;
    let request: Request = serde_json::from_str(&input)?;
    let reply = if input.ends_with('\n')
        && request.version == 1
        && native_plugins::valid_id(&request.plugin)
        && (request.payload.is_object() || request.payload.is_array())
        && allowed.contains(&format!("{}.{}", request.plugin, request.operation))
    {
        native_plugins::dispatch(
            request.plugin.as_bytes(),
            request.operation.as_bytes(),
            &serde_json::to_vec(&request.payload)?,
            Some(directory),
        )
    } else {
        json!({"ok":false,"error":"Operation not enabled for Web Mode"})
    };
    serde_json::to_writer(&mut stream, &reply)?;
    stream.write_all(b"\n")?;
    Ok(())
}

impl Drop for Bridge {
    fn drop(&mut self) {
        if let Some(worker) = self.worker.take() {
            self.stopping.store(true, Ordering::Release);
            // Wake accept() even on an idle bridge. A stalled client has a
            // read deadline; never wait indefinitely for a third-party plugin.
            if let Some(listener) = self.listener.take() {
                unsafe extern "C" {
                    fn shutdown(fd: std::ffi::c_int, how: std::ffi::c_int) -> std::ffi::c_int;
                }
                // Linux SHUT_RDWR also interrupts accept() on a duplicated
                // listener, including when the pending connection queue is full.
                unsafe { shutdown(listener.as_raw_fd(), 2) };
            }
            let start = std::time::Instant::now();
            while !worker.is_finished() && start.elapsed() < Duration::from_secs(2) {
                thread::sleep(Duration::from_millis(5));
            }
            if worker.is_finished() {
                let _ = worker.join();
            }
        }
        let _ = fs::remove_file(&self.socket);
        if let Some(dir) = self.socket.parent() {
            let _ = fs::remove_dir(dir);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn bridge_releases_its_socket_and_idle_worker() {
        // No actual libraries are needed when no routes are enabled.
        for _ in 0..3 {
            let bridge = Bridge::bind(BTreeSet::new(), Path::new("/unused")).unwrap();
            let socket = bridge.socket.clone();
            let mut client = UnixStream::connect(&socket).unwrap();
            let request = json!({"version":1,"plugin":"device","operation":"info","payload":{}});
            writeln!(client, "{request}").unwrap();
            client
                .set_read_timeout(Some(Duration::from_secs(2)))
                .unwrap();
            let reply: Value = serde_json::from_reader(client).unwrap();
            assert_eq!(reply["ok"], false);
            let start = std::time::Instant::now();
            drop(bridge);
            assert!(start.elapsed() < Duration::from_secs(1));
            assert!(!socket.parent().unwrap().exists());
        }
    }
}
