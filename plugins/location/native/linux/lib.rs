mod abi;

use futures_util::StreamExt;
use serde_json::{json, Value};
use std::{
    collections::HashMap,
    sync::{
        mpsc::{self, Receiver, TryRecvError},
        Mutex,
    },
    time::{Duration, Instant},
};
use tokio::{sync::oneshot, time::timeout};
use zbus::{
    zvariant::{OwnedObjectPath, OwnedValue, Value as Variant},
    Connection, Proxy,
};

type Reply = Result<Value, String>;
struct Job {
    id: String,
    start: Instant,
    rx: Receiver<Reply>,
    cancel: oneshot::Sender<()>,
}
static JOB: Mutex<Option<Job>> = Mutex::new(None);

#[no_mangle]
pub extern "C" fn surface_plugin_shutdown() {
    if let Some(job) = JOB.lock().unwrap_or_else(|e| e.into_inner()).take() {
        let _ = job.cancel.send(());
        let _ = job.rx.recv_timeout(Duration::from_secs(2));
    }
}

fn dispatch(op: &str, p: &Value) -> Reply {
    let mut slot = JOB.lock().map_err(|_| "worker unavailable")?;
    if op == "poll" {
        let job = slot
            .as_ref()
            .filter(|j| p["request"] == j.id)
            .ok_or("unknown request")?;
        let result = match job.rx.try_recv() {
            Ok(v) => v.map(|v| json!({"done":true,"value":v})),
            Err(TryRecvError::Empty) if job.start.elapsed().as_secs() < 65 => {
                return Ok(json!({"done":false}))
            }
            _ => Err("worker interrupted or timed out".into()),
        };
        *slot = None;
        return result;
    }
    match op {
        "current" => {}
        "requestEnable" => return Err("Location settings require Android.".into()),
        _ => return Err("unknown operation".into()),
    }
    if slot
        .as_ref()
        .is_some_and(|j| j.start.elapsed().as_secs() < 65)
    {
        return Err("busy".into());
    }
    static NEXT: std::sync::atomic::AtomicU64 = std::sync::atomic::AtomicU64::new(1);
    let id = NEXT
        .fetch_add(1, std::sync::atomic::Ordering::Relaxed)
        .to_string();
    let (tx, rx) = mpsc::channel();
    let (cancel, wait) = oneshot::channel();
    std::thread::Builder::new()
        .spawn(move || {
            let _ = tx.send(perform(wait).map_err(|e| e.to_string()));
        })
        .map_err(|_| "cannot spawn worker")?;
    *slot = Some(Job {
        id: id.clone(),
        rx,
        cancel,
        start: Instant::now(),
    });
    Ok(json!({"request":id}))
}
type Outcome<T = Value> = Result<T, Box<dyn std::error::Error>>;
type Properties = HashMap<String, OwnedValue>;
const PORTAL: &str = "org.freedesktop.portal.Desktop";
const ROOT: &str = "/org/freedesktop/portal/desktop";

fn perform(cancel: oneshot::Receiver<()>) -> Outcome {
    // A portal session belongs to its connection, and its connection to the
    // async runtime. Never reuse a cached bus from a previous worker thread.
    tokio::runtime::Builder::new_current_thread()
        .enable_all()
        .build()?
        .block_on(async {
            let deadline = tokio::time::Instant::now() + Duration::from_secs(60);
            let connection = timeout(Duration::from_secs(5), Connection::session()).await??;
            let mut session = None;
            let result = tokio::select! {
                result = current(&connection, &mut session) => result,
                _ = cancel => Err("location request cancelled".into()),
                _ = tokio::time::sleep_until(deadline) => Err("location request timed out".into()),
            };
            if let Some(path) = session {
                let _ = timeout(
                    Duration::from_secs(1),
                    connection.call_method(
                        Some(PORTAL),
                        path.as_str(),
                        Some("org.freedesktop.portal.Session"),
                        "Close",
                        &(),
                    ),
                )
                .await;
            }
            let _ = connection.close().await;
            result
        })
}

async fn current(bus: &Connection, active: &mut Option<OwnedObjectPath>) -> Outcome {
    let sender = bus
        .unique_name()
        .ok_or("missing portal sender")?
        .as_str()
        .trim_start_matches(':')
        .replace('.', "_");
    let mut bytes = [0; 16];
    getrandom::fill(&mut bytes).map_err(|_| "cannot create session token")?;
    let token = format!("surface_{:032x}", u128::from_ne_bytes(bytes));
    let proxy = Proxy::new(bus, PORTAL, ROOT, "org.freedesktop.portal.Location").await?;
    let options = HashMap::from([
        ("session_handle_token", Variant::from(token.as_str())),
        ("accuracy", Variant::from(5u32)),
    ]);
    let session: OwnedObjectPath = proxy.call("CreateSession", &(options,)).await?;
    if session.as_str() != format!("{ROOT}/session/{sender}/{token}") {
        return Err("unexpected location session".into());
    }
    *active = Some(session.clone());
    let path = format!("{ROOT}/request/{sender}/{token}");
    let request = Proxy::new(bus, PORTAL, path.as_str(), "org.freedesktop.portal.Request").await?;
    let mut responses = request.receive_signal("Response").await?;
    let mut updates = proxy.receive_signal("LocationUpdated").await?;
    let options = HashMap::from([("handle_token", Variant::from(token.as_str()))]);
    let actual: OwnedObjectPath = proxy.call("Start", &(&session, "", options)).await?;
    if actual.as_str() != path {
        return Err("unexpected location request".into());
    }
    let answer = responses.next().await.ok_or("location portal closed")?;
    let (status, _): (u32, Properties) = answer.body().deserialize()?;
    match status {
        0 => {}
        1 => return Ok(json!(false)),
        _ => return Err("location request denied".into()),
    }
    while let Some(event) = updates.next().await {
        let (target, fields): (OwnedObjectPath, Properties) = event.body().deserialize()?;
        if target == session {
            return fix(fields);
        }
    }
    Err("no location".into())
}

fn fix(mut fields: Properties) -> Outcome {
    let number = |key| {
        fields
            .get(key)
            .and_then(|v| f64::try_from(v).ok())
            .ok_or("invalid location")
    };
    let lat = number("Latitude")?;
    let lon = number("Longitude")?;
    let accuracy = number("Accuracy")?;
    let (seconds, micros): (u64, u64) = fields
        .remove("Timestamp")
        .ok_or("invalid location timestamp")?
        .try_into()?;
    if !(-90.0..=90.0).contains(&lat)
        || !(-180.0..=180.0).contains(&lon)
        || !accuracy.is_finite()
        || accuracy < 0.0
        || micros >= 1_000_000
    {
        return Err("invalid location".into());
    }
    let timestamp = seconds
        .checked_mul(1000)
        .and_then(|v| v.checked_add(micros / 1000))
        .filter(|value| *value <= i64::MAX as u64)
        .ok_or("invalid location timestamp")?;
    Ok(json!({"latitude":lat,"longitude":lon,"accuracy":accuracy,"timestamp":timestamp}))
}
