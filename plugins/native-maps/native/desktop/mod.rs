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

fn link(op: &str, p: &Value) -> Outcome<String> {
    let encode = |v: &str| url::form_urlencoded::byte_serialize(v.as_bytes()).collect::<String>();
    if op == "search" {
        let q = p["query"]
            .as_str()
            .filter(|q| !q.trim().is_empty() && q.len() <= 2048)
            .ok_or("invalid query")?;
        return Ok(format!(
            "https://www.openstreetmap.org/search?query={}",
            encode(q)
        ));
    }
    let lat = p["latitude"]
        .as_f64()
        .filter(|n| n.abs() <= 90.)
        .ok_or("invalid latitude")?;
    let lon = p["longitude"]
        .as_f64()
        .filter(|n| n.abs() <= 180.)
        .ok_or("invalid longitude")?;
    match op {
        "directions" => Ok(format!(
            "https://www.google.com/maps/dir/?api=1&destination={lat},{lon}"
        )),
        "open" | "show" => {
            let zoom = p["zoom"].as_u64().unwrap_or(14).clamp(2, 19);
            Ok(format!(
                "https://www.openstreetmap.org/?mlat={lat}&mlon={lon}#map={zoom}/{lat}/{lon}"
            ))
        }
        _ => Err("unknown operation".into()),
    }
}
fn perform(op: &str, p: &Value) -> Outcome {
    open::that(link(op, p)?)?;
    Ok(json!(true))
}
#[test]
fn query() {
    assert!(link("search", &json!({"query":"a&b"}))
        .unwrap()
        .ends_with("a%26b"));
}
