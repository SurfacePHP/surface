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

use btleplug::{
    api::{Central, CentralState, Manager as _, Peripheral as _, ScanFilter, WriteType},
    platform::{Adapter, Manager, Peripheral},
};
use std::sync::OnceLock;
use std::time::Duration;
use tokio::runtime::Runtime;
static RT: OnceLock<Runtime> = OnceLock::new();
static SESSION: Mutex<Option<(Adapter, Option<Peripheral>)>> = Mutex::new(None);
fn address(peer: &Peripheral) -> String {
    #[cfg(target_os = "macos")]
    {
        peer.id().to_string()
    }
    #[cfg(not(target_os = "macos"))]
    {
        peer.address().to_string()
    }
}
async fn operation(
    op: &str,
    p: &Value,
    adapter: &Adapter,
    connected: &mut Option<Peripheral>,
) -> Outcome {
    if op == "available" {
        return Ok(json!(true));
    }
    if op == "authorize" || op == "requestEnable" {
        return Ok(json!(matches!(
            adapter.adapter_state().await?,
            CentralState::PoweredOn
        )));
    }
    if op == "scan" {
        let seconds = p["seconds"]
            .as_u64()
            .filter(|n| (1..=30).contains(n))
            .ok_or("invalid scan duration")?;
        adapter.start_scan(ScanFilter::default()).await?;
        tokio::time::sleep(Duration::from_secs(seconds)).await;
        adapter.stop_scan().await?;
        let mut rows = Vec::new();
        for peer in adapter.peripherals().await?.into_iter().take(256) {
            if let Some(info) = peer.properties().await? {
                rows.push(json!({"address":address(&peer),"name":info.local_name,"rssi":info.rssi,"connectable":null}));
            }
        }
        return Ok(json!(rows));
    }
    if op == "connect" {
        let id = p["address"].as_str().ok_or("missing address")?;
        let peer = adapter
            .peripherals()
            .await?
            .into_iter()
            .find(|d| address(d).eq_ignore_ascii_case(id))
            .ok_or("scan first")?;
        if let Some(old) = connected.as_ref() {
            if old.is_connected().await? {
                old.disconnect().await?
            }
        }
        *connected = Some(peer.clone());
        peer.connect().await?;
        if let Err(error) = peer.discover_services().await {
            let _ = peer.disconnect().await;
            *connected = None;
            return Err(error.into());
        }
        return Ok(json!(true));
    }
    if op == "disconnect" {
        if let Some(peer) = connected.as_ref() {
            if peer.is_connected().await? {
                peer.disconnect().await?
            }
        }
        *connected = None;
        return Ok(json!(true));
    }
    if op == "state" {
        let live = match connected {
            Some(peer) => peer.is_connected().await?,
            None => false,
        };
        return Ok(json!(if live { "connected" } else { "disconnected" }));
    }
    let peer = connected.as_ref().ok_or("disconnected")?;
    if op == "connectedName" {
        return Ok(json!(peer.properties().await?.and_then(|v| v.local_name)));
    }
    let service = p["service"].as_str().ok_or("missing service")?;
    let target = p["characteristic"]
        .as_str()
        .ok_or("missing characteristic")?;
    let field = peer
        .characteristics()
        .into_iter()
        .find(|c| {
            c.service_uuid.to_string().eq_ignore_ascii_case(service)
                && c.uuid.to_string().eq_ignore_ascii_case(target)
        })
        .ok_or("characteristic not found")?;
    match op {
        "read" => Ok(json!(peer.read(&field).await?)),
        "write" => {
            let bytes: Vec<u8> = serde_json::from_value(p["bytes"].clone())?;
            if bytes.len() > 512 {
                return Err("invalid length".into());
            }
            peer.write(&field, &bytes, WriteType::WithResponse).await?;
            Ok(json!(true))
        }
        _ => Err("invalid operation".into()),
    }
}
fn perform(op: &str, p: &Value) -> Outcome {
    let mut slot = SESSION.lock().map_err(|_| "bluetooth unavailable")?;
    let rt = RT.get_or_init(|| {
        tokio::runtime::Builder::new_multi_thread()
            .worker_threads(2)
            .enable_all()
            .build()
            .expect("runtime")
    });
    rt.block_on(async {
        if slot.is_none() {
            let adapter = tokio::time::timeout(Duration::from_secs(10), async {
                Manager::new().await?.adapters().await
            })
            .await?;
            match adapter {
                Ok(adapters) if !adapters.is_empty() => *slot = Some((adapters[0].clone(), None)),
                _ if op == "available" => return Ok(json!(false)),
                _ => return Err("missing bluetooth adapter".into()),
            }
        }
        let (adapter, peer) = slot.as_mut().unwrap();
        match tokio::time::timeout(Duration::from_secs(50), operation(op, p, adapter, peer)).await {
            Ok(result) => result,
            Err(_) => {
                if op == "scan" {
                    let _ = adapter.stop_scan().await;
                }
                if op == "connect" {
                    if let Some(d) = peer.take() {
                        let _ = d.disconnect().await;
                    }
                }
                Err("bluetooth timeout".into())
            }
        }
    })
}
