//! The official optional NSH modules, called through the native Rust API.
#[cfg(any(feature = "files", feature = "camera", feature = "photos"))]
use base64::{engine::general_purpose::STANDARD, Engine};
#[cfg(any(feature = "files", feature = "location", feature = "push", feature = "speech"))]
use nsh_core::element as e;
#[cfg(any(feature = "files", feature = "camera", feature = "photos"))]
use nsh_core::{
    geometry::{DevicePixels, Percentage},
    picker,
};
#[cfg(feature = "camera")]
use nsh_extra::camera;
#[cfg(feature = "location")]
use nsh_extra::location;
#[cfg(feature = "photos")]
use nsh_extra::photos;
#[cfg(feature = "push")]
use nsh_extra::push;
#[cfg(feature = "share")]
use nsh_extra::share;
#[cfg(feature = "speech")]
use nsh_extra::speech;
use serde_json::{json, Map, Value};
#[cfg(any(feature = "location", feature = "speech"))]
use std::{cell::RefCell, collections::HashMap, future::poll_fn, rc::Rc};
#[cfg(feature = "location")]
use std::time::Duration;

type Options = Map<String, Value>;

fn options(args: &[Value], index: usize) -> Result<Options, String> {
    match args.get(index) {
        None | Some(Value::Null) => Ok(Map::new()),
        Some(Value::Array(values)) if values.is_empty() => Ok(Map::new()),
        Some(Value::Object(options)) => Ok(options.clone()),
        _ => Err(format!("Argument {} must be an options object", index + 1)),
    }
}

#[cfg(any(feature = "location", feature = "speech", feature = "push", feature = "photos"))]
fn string(args: &[Value], index: usize) -> Result<String, String> {
    args.get(index)
        .and_then(Value::as_str)
        .map(str::to_owned)
        .ok_or_else(|| format!("Argument {} must be a string", index + 1))
}

#[cfg(feature = "photos")]
fn uint(args: &[Value], index: usize) -> Result<u32, String> {
    args.get(index)
        .and_then(Value::as_u64)
        .and_then(|value| u32::try_from(value).ok())
        .ok_or_else(|| format!("Argument {} must be a non-negative integer", index + 1))
}

fn option<T>(
    options: &Options,
    name: &str,
    decode: impl FnOnce(&Value) -> Option<T>,
) -> Result<Option<T>, String> {
    match options.get(name) {
        None | Some(Value::Null) => Ok(None),
        Some(value) => decode(value)
            .map(Some)
            .ok_or_else(|| format!("Invalid option '{name}'")),
    }
}

#[cfg(any(feature = "files", feature = "camera", feature = "photos"))]
fn dimension(options: &Options) -> Result<Option<DevicePixels>, String> {
    option(options, "maxDimension", |value| {
        value
            .as_u64()
            .and_then(|value| i32::try_from(value).ok())
            .filter(|size| *size > 0)
            .map(DevicePixels)
    })
}

#[cfg(any(feature = "files", feature = "camera", feature = "photos"))]
fn quality(options: &Options) -> Result<Option<Percentage>, String> {
    option(options, "quality", |value| {
        value
            .as_f64()
            .filter(|value| (0.0..=1.0).contains(value))
            .map(|value| Percentage(value as f32))
    })
}

#[cfg(any(feature = "files", feature = "camera", feature = "photos"))]
fn picked(file: picker::PickedFile) -> Value {
    // Image pickers can leave len at zero after re-encoding. Report the
    // actual payload length unless the provider withheld an oversized file.
    let read = file.status == picker::PickedStatus::Read;
    let size = if read { file.data.bytes().len() as u64 } else { file.len };
    json!({
        "name": file.name, "mime": file.mime, "size": size,
        "width": file.size.width.0, "height": file.size.height.0,
        "lastModified": file.last_modified.and_then(|time| time.duration_since(std::time::UNIX_EPOCH).ok())
            .map(|time| time.as_secs_f64() * 1000.0),
        "status": if read { "read" } else { "tooLarge" },
        "base64": read.then(|| STANDARD.encode(file.data.bytes())),
    })
}

#[cfg(all(test, feature = "files"))]
#[test]
fn picker_reports_payload_length_or_withheld_file_size() {
    let image = picked(picker::PickedFile::new(
        "probe.png", "image/png", nsh_core::ImageData::new(vec![1, 2, 3]),
    ));
    assert_eq!(image["size"], 3);
    assert_eq!(image["base64"], "AQID");
    let skipped = picked(picker::PickedFile::too_large("probe.bin", "", 40_000_000));
    assert_eq!(skipped["size"], 40_000_000);
    assert!(skipped["base64"].is_null());
}

#[cfg(feature = "location")]
fn location_request(options: &Options) -> Result<location::LocationRequest, String> {
    let mut request = location::LocationRequest::default();
    if let Some(value) = options.get("accuracy") {
        request.accuracy = e::from_json(value).map_err(|error| error.to_string())?;
    }
    request.distance_filter = option(options, "distanceFilter", |v| v.as_f64())?;
    request.timeout = option(options, "timeout", |v| {
        v.as_u64().map(Duration::from_millis)
    })?;
    request.checked()
}

#[cfg(feature = "location")]
fn position(value: location::Position) -> Value {
    json!({"latitude":value.latitude, "longitude":value.longitude, "accuracy":value.accuracy,
        "altitude":value.altitude, "altitudeAccuracy":value.altitude_accuracy,
        "heading":value.heading, "speed":value.speed, "timestamp":value.timestamp})
}

#[cfg(feature = "photos")]
fn photos_request(options: &Options) -> Result<photos::PhotoRequest, String> {
    let mut request = photos::PhotoRequest::default();
    request.max_dimension = dimension(options)?;
    request.quality = quality(options)?;
    Ok(request)
}

#[cfg(any(feature = "location", feature = "speech"))]
struct Stream<T> {
    value: T,
    pending: bool,
}
#[cfg(any(feature = "location", feature = "speech"))]
type StreamHandle<T> = Rc<RefCell<Stream<T>>>;

#[cfg(any(feature = "location", feature = "speech"))]
#[derive(Default)]
struct Sessions {
    next: u64,
    #[cfg(feature = "location")]
    locations: HashMap<String, StreamHandle<location::Watch>>,
    #[cfg(feature = "speech")]
    speeches: HashMap<String, StreamHandle<speech::SpeechRecognition>>,
}

#[cfg(any(feature = "location", feature = "speech"))]
impl Sessions {
    fn id(&mut self) -> String {
        self.next += 1;
        self.next.to_string()
    }
}

#[cfg(any(feature = "location", feature = "speech"))]
#[derive(Default)]
struct ExtraSessions(Rc<RefCell<Sessions>>);

#[cfg(any(feature = "location", feature = "speech"))]
fn sessions() -> Rc<RefCell<Sessions>> {
    e::global::<ExtraSessions>().with_untracked(|state| state.0.clone())
}

#[cfg(any(feature = "location", feature = "speech"))]
struct Pending<T>(StreamHandle<T>);

#[cfg(any(feature = "location", feature = "speech"))]
impl<T> Pending<T> {
    fn start(stream: StreamHandle<T>) -> Result<Self, String> {
        if stream.borrow().pending {
            return Err("A read is already pending on this NSH session".into());
        }
        stream.borrow_mut().pending = true;
        Ok(Self(stream))
    }
}

#[cfg(any(feature = "location", feature = "speech"))]
impl<T> Drop for Pending<T> {
    fn drop(&mut self) {
        self.0.borrow_mut().pending = false;
    }
}

#[cfg(feature = "location")]
async fn location_next(id: String) -> Result<Value, String> {
    let sessions = sessions();
    let stream = sessions
        .borrow()
        .locations
        .get(&id)
        .cloned()
        .ok_or("Unknown location session")?;
    let _pending = Pending::start(stream.clone())?;
    match poll_fn(|cx| stream.borrow_mut().value.poll_next(cx)).await {
        Some(Ok(value)) => Ok(position(value)),
        Some(Err(error)) => {
            sessions.borrow_mut().locations.remove(&id);
            Err(error.to_string())
        }
        None => {
            sessions.borrow_mut().locations.remove(&id);
            Ok(Value::Null)
        }
    }
}

#[cfg(feature = "speech")]
async fn speech_next(id: String) -> Result<Value, String> {
    let sessions = sessions();
    let stream = sessions
        .borrow()
        .speeches
        .get(&id)
        .cloned()
        .ok_or("Unknown speech session")?;
    let _pending = Pending::start(stream.clone())?;
    let event = poll_fn(|cx| stream.borrow_mut().value.poll_next(cx)).await;
    Ok(match event {
        Some(speech::SpeechEvent::Start) => json!({"type":"start"}),
        Some(speech::SpeechEvent::Result { text, is_final }) => {
            json!({"type":"result","text":text,"isFinal":is_final})
        }
        Some(speech::SpeechEvent::End { error }) => {
            sessions.borrow_mut().speeches.remove(&id);
            json!({"type":"end","error":error.map(|error| error.as_str())})
        }
        None => {
            sessions.borrow_mut().speeches.remove(&id);
            Value::Null
        }
        _ => return Err("Unknown NSH speech event".into()),
    })
}

#[cfg(feature = "share")]
fn share_request(options: &Options) -> Result<share::ShareRequest, String> {
    let mut request = share::ShareRequest::new();
    request.title = option(options, "title", |value| value.as_str().map(str::to_owned))?;
    request.text = option(options, "text", |value| value.as_str().map(str::to_owned))?;
    request.url = option(options, "url", |value| value.as_str().map(str::to_owned))?;
    if let Some(files) = options.get("files") {
        request.files = files
            .as_array()
            .and_then(|files| {
                files
                    .iter()
                    .map(|file| file.as_str().map(std::path::PathBuf::from))
                    .collect::<Option<Vec<_>>>()
            })
            .ok_or("Share files must be an array of paths")?;
    }
    if let Some(anchor) = options.get("anchor") {
        let handle =
            crate::refs::resolve(anchor.as_str().ok_or("Share anchor must be a node ID")?)?;
        request = request.anchor(&handle);
    }
    Ok(request)
}

#[cfg(feature = "push")]
fn presentation(options: &Options) -> Result<push::ForegroundPresentation, String> {
    let mut value = push::ForegroundPresentation::default();
    value.banner = option(options, "banner", Value::as_bool)?.unwrap_or(value.banner);
    value.list = option(options, "list", Value::as_bool)?.unwrap_or(value.list);
    value.sound = option(options, "sound", Value::as_bool)?.unwrap_or(value.sound);
    value.badge = option(options, "badge", Value::as_bool)?.unwrap_or(value.badge);
    Ok(value)
}

#[cfg(feature = "files")]
fn pick_limit(options: &Options) -> Result<(bool, u32), String> {
    let limit = option(options, "limit", |v| {
        v.as_u64().and_then(|n| u32::try_from(n).ok())
    })?
    .unwrap_or(0);
    let multiple = option(options, "multiple", Value::as_bool)?.unwrap_or(limit > 1);
    Ok((multiple, limit))
}

#[cfg(all(feature = "speech", target_os = "linux"))]
#[path = "linux_speech.rs"]
pub(crate) mod linux_speech;

#[cfg(all(feature = "files", any(target_os = "linux", target_os = "windows")))]
#[path = "desktop_photos.rs"]
mod desktop_photos;

pub(crate) async fn invoke(method: &str, args: &[Value]) -> Result<Value, String> {
    #[cfg(all(feature = "speech", target_os = "linux"))]
    if method.starts_with("Speech.") && std::env::var_os("SURFACE_WHISPER_MODEL").is_some() {
        return linux_speech::invoke(method, args).await;
    }
    let value = match method {
        #[cfg(feature = "camera")]
        "Camera.available" => json!(camera::available().await),
        #[cfg(feature = "camera")]
        "Camera.takePhoto" => {
            let options = options(args, 0)?;
            let mut request = camera::PhotoRequest::default();
            request.max_dimension = dimension(&options)?;
            request.quality = quality(&options)?;
            json!(camera::take_photo(request)
                .await
                .map_err(|error| error.to_string())?
                .map(picked))
        }
        #[cfg(feature = "location")]
        "Location.available" => json!(location::available()),
        #[cfg(feature = "location")]
        "Location.authorization" => {
            return crate::nsh_bridge::native_json(&location::authorization().await)
        }
        #[cfg(feature = "location")]
        "Location.requestAuthorization" => {
            return crate::nsh_bridge::native_json(
                &location::request_authorization()
                    .await
                    .map_err(|error| error.to_string())?,
            )
        }
        #[cfg(feature = "location")]
        "Location.current" => position(
            location::current(location_request(&options(args, 0)?)?)
                .await
                .map_err(|error| error.to_string())?,
        ),
        #[cfg(feature = "location")]
        "Location.watch" => {
            let watch = location::watch(location_request(&options(args, 0)?)?);
            let sessions = sessions();
            let mut state = sessions.borrow_mut();
            let id = state.id();
            state.locations.insert(
                id.clone(),
                Rc::new(RefCell::new(Stream {
                    value: watch,
                    pending: false,
                })),
            );
            json!(id)
        }
        #[cfg(feature = "location")]
        "Location.next" => return location_next(string(args, 0)?).await,
        #[cfg(feature = "location")]
        "Location.stop" => {
            let id = string(args, 0)?;
            if let Some(stream) = sessions().borrow_mut().locations.remove(&id) {
                stream.borrow_mut().value.stop();
            }
            Value::Null
        }
        #[cfg(feature = "photos")]
        "Photos.access" => return crate::nsh_bridge::native_json(&photos::access()),
        #[cfg(feature = "photos")]
        "Photos.requestAccess" => {
            return crate::nsh_bridge::native_json(&photos::request_access().await)
        }
        #[cfg(feature = "photos")]
        "Photos.recent" => {
            let limit = if args.is_empty() { 100 } else { uint(args, 0)? };
            json!(photos::recent(limit).await.map_err(|error| error.to_string())?.into_iter()
                .map(|asset| json!({"id":asset.id,"width":asset.size.width.0,"height":asset.size.height.0}))
                .collect::<Vec<_>>())
        }
        #[cfg(feature = "photos")]
        "Photos.thumbnail" => {
            let max = i32::try_from(uint(args, 1)?).map_err(|_| "Invalid thumbnail dimension")?;
            picked(
                photos::thumbnail(&string(args, 0)?, DevicePixels(max))
                    .await
                    .map_err(|error| error.to_string())?,
            )
        }
        #[cfg(feature = "photos")]
        "Photos.load" => picked(
            photos::load(&string(args, 0)?, photos_request(&options(args, 1)?)?)
                .await
                .map_err(|error| error.to_string())?,
        ),
        #[cfg(feature = "photos")]
        "Photos.loadPicked" => picked(
            photos::load_picked(&string(args, 0)?, photos_request(&options(args, 1)?)?)
                .await
                .map_err(|error| error.to_string())?,
        ),
        #[cfg(feature = "photos")]
        "Photos.presentLimitedPicker" => json!(photos::present_limited_picker()
            .await
            .map_err(|error| error.to_string())?),
        #[cfg(feature = "photos")]
        "Photos.pickerAvailable" => json!(photos::picker_view_available()),
        #[cfg(feature = "photos")]
        "Photos.nextChange" => return crate::extra_events::next_photo_change().await,
        #[cfg(feature = "push")]
        "Push.available" => json!(push::available().await),
        #[cfg(feature = "push")]
        "Push.register" => json!(push::register()
            .await
            .map_err(|error| error.to_string())?
            .as_str()),
        #[cfg(feature = "push")]
        "Push.token" => json!(push::token().map(|token| token.as_str().to_owned())),
        #[cfg(feature = "push")]
        "Push.getForegroundPresentation" => {
            return crate::nsh_bridge::native_json(&push::foreground_presentation())
        }
        #[cfg(feature = "push")]
        "Push.setForegroundPresentation" => {
            push::set_foreground_presentation(presentation(&options(args, 0)?)?);
            Value::Null
        }
        #[cfg(feature = "push")]
        "Push.getThreadPresentation" => {
            return crate::nsh_bridge::native_json(&push::thread_presentation(&string(args, 0)?))
        }
        #[cfg(feature = "push")]
        "Push.setThreadPresentation" => {
            let value = match args.get(1) {
                None | Some(Value::Null) => None,
                _ => Some(presentation(&options(args, 1)?)?),
            };
            push::set_thread_presentation(string(args, 0)?, value);
            Value::Null
        }
        #[cfg(feature = "push")]
        "Push.closeThread" => {
            push::close_thread(string(args, 0)?)
                .await
                .map_err(|error| error.to_string())?;
            Value::Null
        }
        #[cfg(feature = "push")]
        "Push.nextEvent" => return crate::extra_events::next_push().await,
        #[cfg(feature = "push")]
        "Push.completeBackground" => {
            let result = match args.get(1) {
                None => push::BackgroundResult::NoData,
                Some(value) => e::from_json(value).map_err(|error| error.to_string())?,
            };
            crate::extra_events::complete_background(&string(args, 0)?, result)?;
            Value::Null
        }
        #[cfg(feature = "share")]
        "Share.available" => json!(share::available().await),
        #[cfg(feature = "share")]
        "Share.show" => {
            let result = share::show(share_request(&options(args, 0)?)?)
                .await
                .map_err(|error| error.to_string())?;
            json!({"action":result.action.as_str(),"target":result.target})
        }
        #[cfg(feature = "speech")]
        "Speech.available" => json!(speech::available().await),
        #[cfg(feature = "speech")]
        "Speech.recognize" => {
            let options = options(args, 0)?;
            let mut request = speech::SpeechRequest::default();
            request.lang = option(&options, "lang", |value| value.as_str().map(str::to_owned))?;
            request.interim = option(&options, "interim", Value::as_bool)?.unwrap_or(true);
            let recognition = speech::recognize(request);
            let sessions = sessions();
            let mut state = sessions.borrow_mut();
            let id = state.id();
            state.speeches.insert(
                id.clone(),
                Rc::new(RefCell::new(Stream {
                    value: recognition,
                    pending: false,
                })),
            );
            json!(id)
        }
        #[cfg(feature = "speech")]
        "Speech.next" => return speech_next(string(args, 0)?).await,
        #[cfg(feature = "speech")]
        "Speech.stop" => {
            let id = string(args, 0)?;
            if let Some(stream) = sessions().borrow().speeches.get(&id) {
                stream.borrow().value.stop();
            }
            Value::Null
        }
        #[cfg(feature = "speech")]
        "Speech.abort" => {
            let id = string(args, 0)?;
            if let Some(stream) = sessions().borrow_mut().speeches.remove(&id) {
                stream.borrow().value.abort();
            }
            Value::Null
        }
        #[cfg(feature = "files")]
        "Picker.pickImages" => {
            let options = options(args, 0)?;
            let (multiple, limit) = pick_limit(&options)?;
            let mut request = picker::PickRequest::new(multiple, limit);
            request.max_dimension = dimension(&options)?;
            request.quality = quality(&options)?;
            if let Some(format) = options.get("format") {
                request.format = match format.as_str() {
                    Some("compatible") => picker::PickFormat::Compatible,
                    Some("current") => picker::PickFormat::Current,
                    _ => return Err("Invalid image picker format".into()),
                };
            }
            #[cfg(any(target_os = "linux", target_os = "windows"))]
            if request.format == picker::PickFormat::Compatible {
                return desktop_photos::select(request).await;
            }
            json!(e::pick_images(request)
                .await
                .into_iter()
                .map(picked)
                .collect::<Vec<_>>())
        }
        #[cfg(feature = "files")]
        "Picker.pickFiles" => {
            let options = options(args, 0)?;
            let (multiple, limit) = pick_limit(&options)?;
            let mut request = picker::FilePickRequest::new(multiple, limit);
            request.max_size = option(&options, "maxSize", Value::as_u64)?;
            if let Some(filters) = options.get("filters") {
                for filter in filters
                    .as_array()
                    .ok_or("Picker filters must be an array")?
                {
                    let name = filter["name"].as_str().ok_or("File filter needs a name")?;
                    let extensions = filter["extensions"]
                        .as_array()
                        .and_then(|values| {
                            values.iter().map(Value::as_str).collect::<Option<Vec<_>>>()
                        })
                        .ok_or("File filter needs extensions")?;
                    request =
                        request.filter(nsh_core::file_dialog::FileFilter::new(name, extensions));
                }
            }
            json!(e::pick_files(request)
                .await
                .into_iter()
                .map(picked)
                .collect::<Vec<_>>())
        }
        _ => return Err(format!("Unsupported NSH service '{method}'")),
    };
    Ok(value)
}
