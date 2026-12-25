use nsh_extra::push;
use serde_json::Value;
use std::{
    collections::VecDeque,
    io::{BufRead, BufReader, Read},
    path::PathBuf,
    sync::{mpsc, Arc, Mutex, OnceLock},
    thread::{self, JoinHandle},
    time::Duration,
};
use ureq::tls::{Certificate, RootCerts, TlsConfig};

const OPEN_TIMEOUT: Duration = Duration::from_secs(10);
const MAX_LINE: u64 = 65536;
const HISTORY: usize = 256;

static PROVIDER: OnceLock<Option<Arc<Provider>>> = OnceLock::new();

struct Worker {
    agent: Option<ureq::Agent>,
    stop: mpsc::Sender<()>,
    handle: JoinHandle<()>,
}

type Slot = Arc<Mutex<Option<Worker>>>;

struct Provider {
    endpoint: String,
    topic: String,
    worker: Slot,
}

fn segment(s: &str) -> bool {
    !s.is_empty()
        && s.len() <= 128
        && s.bytes()
            .all(|c| c.is_ascii_alphanumeric() || c == b'_' || c == b'-')
}

fn valid_endpoint(endpoint: &str) -> bool {
    let Some(authority) = endpoint.strip_prefix("https://") else {
        return false;
    };
    let host = match authority.split_once(':') {
        Some((host, port))
            if port.bytes().all(|b| b.is_ascii_digit())
                && matches!(port.parse::<u16>(), Ok(1..)) =>
        {
            host
        }
        Some(_) => return false,
        None => authority,
    };
    host.len() <= 253
        && host
            .split('.')
            .all(|part| part.len() <= 63 && segment(part))
}

pub(super) fn install() {
    PROVIDER.get_or_init(|| {
        let endpoint = std::env::var("SURFACE_NTFY_SERVER").ok()?;
        let topic = std::env::var("SURFACE_NTFY_TOPIC").ok()?;
        if !valid_endpoint(&endpoint) || !segment(&topic) {
            return None;
        }
        let provider = Arc::new(Provider {
            endpoint,
            topic,
            worker: Slot::default(),
        });
        push::set_provider(Some(provider.clone()));
        Some(provider)
    });
}

pub(super) fn shutdown() {
    if let Some(Some(provider)) = PROVIDER.get() {
        let worker = provider.worker.lock().unwrap().take();
        if let Some(worker) = worker {
            let _ = worker.stop.send(());
            if let Some(agent) = worker.agent {
                agent.shutdown();
            }
            let _ = worker.handle.join();
        }
    }
}

fn agent() -> Option<ureq::Agent> {
    let mut config = ureq::Agent::config_builder()
        .https_only(true)
        .max_redirects(0)
        .timeout_resolve(Some(Duration::from_secs(3)))
        .timeout_connect(Some(Duration::from_secs(5)))
        .timeout_recv_response(Some(OPEN_TIMEOUT))
        .timeout_per_read(Some(Duration::from_secs(90)));
    if let Some(path) = std::env::var_os("SURFACE_NTFY_CA_FILE") {
        // Restrict this subscription to the supplied trust root. Never
        // disable certificate or hostname verification, even on loopback.
        let path = PathBuf::from(path);
        if !path.is_absolute() || !path.is_file() {
            return None;
        }
        let mut pem = Vec::new();
        std::fs::File::open(path)
            .ok()?
            .take(MAX_LINE + 1)
            .read_to_end(&mut pem)
            .ok()?;
        if pem.len() as u64 > MAX_LINE {
            return None;
        }
        let cert = Certificate::from_pem(&pem).ok()?;
        let roots = RootCerts::new_with_certs(&[cert]);
        config = config.tls_config(TlsConfig::builder().root_certs(roots).build());
    }
    Some(config.build().into())
}

fn message(value: Value, topic: &str) -> Option<push::RemoteNotification> {
    if value["event"] != "message" || value["topic"] != topic {
        return None;
    }
    let id = value["id"].as_str().filter(|s| segment(s))?.to_owned();
    Some(push::RemoteNotification::new(
        id,
        topic,
        serde_json::from_value(value).ok()?,
    ))
}

fn line(stream: &mut impl BufRead) -> Option<Vec<u8>> {
    let mut bytes = Vec::new();
    let length = stream
        .take(MAX_LINE + 1)
        .read_until(b'\n', &mut bytes)
        .ok()?;
    (length as u64 <= MAX_LINE && bytes.last() == Some(&b'\n')).then_some(bytes)
}

#[derive(Default)]
struct Subscription {
    registered: bool,
    recent: VecDeque<String>,
}

impl Subscription {
    fn remember(&mut self, id: &str) -> bool {
        if self.recent.iter().any(|seen| seen == id) {
            return false;
        }
        if self.recent.len() == HISTORY {
            self.recent.pop_front();
        }
        self.recent.push_back(id.to_owned());
        true
    }

    fn stream(&mut self, agent: ureq::Agent, url: &str, topic: &str) -> Option<()> {
        let mut request = agent.get(url);
        if let Some(id) = self.recent.back() {
            request = request.query("since", id);
        }
        if let Ok(secret) = std::env::var("SURFACE_NTFY_TOKEN") {
            request = request.header("Authorization", format!("Bearer {secret}"));
        }
        // A server can send headers and never send the first event. Bound
        // the handshake separately from the long-lived notification stream.
        let (opened, wait) = mpsc::channel();
        let deadline = thread::Builder::new()
            .name("surface-push-open".into())
            .spawn(move || {
                if wait.recv_timeout(OPEN_TIMEOUT) == Err(mpsc::RecvTimeoutError::Timeout) {
                    agent.shutdown();
                }
            })
            .ok()?;
        let mut response = request.call().ok()?;
        if !response.status().is_success() {
            return None;
        }
        let mut stream = BufReader::new(response.body_mut().as_reader());
        let first: Value = serde_json::from_slice(&line(&mut stream)?).ok()?;
        if first["event"] != "open" || first["topic"] != topic {
            return None;
        }
        opened.send(()).ok()?;
        deadline.join().ok()?;
        if !self.registered {
            self.registered = true;
            push::provide_token(push::DeviceToken::from_string(topic));
        }
        while let Some(bytes) = line(&mut stream) {
            if let Ok(value) = serde_json::from_slice(&bytes) {
                if let Some(notice) = message(value, topic) {
                    if self.remember(&notice.id) {
                        push::provide_notification(notice);
                    }
                }
            }
        }
        Some(())
    }

    fn run(mut self, slot: Slot, url: String, topic: String, stop: mpsc::Receiver<()>) {
        let mut delay = 1;
        loop {
            if let Some(client) = agent() {
                {
                    let mut current = slot.lock().unwrap();
                    let Some(worker) = current.as_mut() else {
                        return;
                    };
                    worker.agent = Some(client.clone());
                }
                if self.stream(client, &url, &topic).is_some() {
                    delay = 1;
                }
            }
            if !self.registered {
                // Clear the slot before resolving PHP so an immediate retry
                // starts a new request. Only established streams auto-reconnect.
                let worker = slot.lock().unwrap().take();
                if worker.is_some() {
                    push::provide_registration_failure("Cannot subscribe to ntfy");
                }
                return;
            }
            if stop.recv_timeout(Duration::from_secs(delay)) != Err(mpsc::RecvTimeoutError::Timeout)
            {
                return;
            }
            delay = (delay * 2).min(60);
        }
    }
}

impl push::PushProvider for Provider {
    fn register(&self) {
        let mut current = self.worker.lock().unwrap();
        if current.is_some() {
            drop(current);
            // NSH resolves overlapping registrations with the same answer.
            if let Some(token) = push::token() {
                push::provide_token(token);
            }
            return;
        }
        let topic = self.topic.clone();
        let url = format!("{}/{topic}/json", self.endpoint);
        let slot = self.worker.clone();
        let (stop, wait) = mpsc::channel();
        match thread::Builder::new()
            .name("surface-push".into())
            .spawn(move || Subscription::default().run(slot, url, topic, wait))
        {
            Ok(handle) => {
                *current = Some(Worker {
                    agent: None,
                    handle,
                    stop,
                })
            }
            Err(_) => {
                drop(current);
                push::provide_registration_failure("Cannot start subscription");
            }
        }
    }
}

#[test]
fn only_selected_topic() {
    let v = serde_json::json!({"event":"message","topic":"news","id":"abc","message":"ok"});
    assert!(message(v.clone(), "different").is_none());
    assert_eq!(message(v, "news").unwrap().id, "abc");
    assert!(!segment("bad?since=all"));
}

#[test]
fn endpoints_have_one_authority_and_no_path() {
    for value in [
        "https://localhost",
        "https://127.0.0.1:443",
        "https://push.example.org:9876",
    ] {
        assert!(valid_endpoint(value));
    }
    for value in [
        "http://example.org",
        "https://example.org:",
        "https://example.org:0",
        "https://example.org:65536",
        "https://example.org:+1",
        "https://a:b:4",
        "https://user:pass@example.org",
        "https://example.org/",
        "https://host?query",
        "https://.host",
        "https://",
        "https://host#bad",
    ] {
        assert!(!valid_endpoint(value), "{value}");
    }
}

#[test]
fn bound_lines_and_keep_the_latest_unique_cursor() {
    assert!(line(&mut &b"incomplete"[..]).is_none());
    assert!(line(&mut &[b'x'; MAX_LINE as usize + 1][..]).is_none());
    let mut subscription = Subscription::default();
    for id in 0..=HISTORY {
        assert!(subscription.remember(&id.to_string()));
    }
    assert!(!subscription.remember("1"));
    assert_eq!(subscription.recent.len(), HISTORY);
    assert_eq!(subscription.recent.back(), Some(&HISTORY.to_string()));
    assert!(subscription.remember("0"));
}
