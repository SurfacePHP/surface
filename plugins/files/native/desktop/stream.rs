//! A handle only grants access to the descriptor returned by the picker.
//! Neither the path nor the seek position can be supplied by the caller.
use base64::{engine::general_purpose::STANDARD, Engine};
use serde_json::{json, Value};
use std::{fs::File, io::Read, path::Path, sync::Mutex};

const CHUNK: usize = 64 * 1024;
const CLOSED: &str = "Document stream is closed or unknown.";
static CURRENT: Mutex<Option<Document>> = Mutex::new(None);

pub struct Document {
    file: File,
    id: String,
    left: u64,
}

// A Linux worker can finish after teardown. Publish the handle only when
// the host actually collects the result; otherwise dropping it closes the file.
pub struct Selection {
    value: Value,
    document: Option<Document>,
}

impl From<Value> for Selection {
    fn from(value: Value) -> Self {
        Self {
            value,
            document: None,
        }
    }
}

impl Selection {
    pub fn open(file: File, path: &Path, mime: Option<&str>) -> Result<Self, String> {
        let metadata = file
            .metadata()
            .map_err(|_| "Cannot inspect selected document.")?;
        if !metadata.is_file() || metadata.len() > i64::MAX as u64 {
            return Err("Select a regular document.".into());
        }
        let mut bytes = [0; 16];
        getrandom::fill(&mut bytes).map_err(|_| "Cannot create document handle.")?;
        let id = format!("{:032x}", u128::from_ne_bytes(bytes));
        let name = path.file_name().and_then(|s| s.to_str());
        let left = metadata.len();
        let value = json!({"id":id, "name":name, "size":left, "mimeType":mime});
        Ok(Self {
            value,
            document: Some(Document { file, id, left }),
        })
    }

    pub fn collect(self) -> Result<Value, String> {
        if let Some(document) = self.document {
            *CURRENT.lock().map_err(|_| CLOSED)? = Some(document);
        }
        Ok(self.value)
    }
}

pub fn take(payload: &Value) -> Result<Document, String> {
    let mut stream = CURRENT.lock().map_err(|_| CLOSED)?;
    stream
        .take_if(|doc| payload["id"].as_str() == Some(doc.id.as_str()))
        .ok_or_else(|| CLOSED.into())
}

impl Document {
    pub fn read(mut self) -> Result<Selection, String> {
        // Bound both the read and the response. The extra read at EOF detects
        // a growing document without ever yielding more than its advertised size.
        let mut bytes = vec![0; CHUNK];
        let count = self
            .file
            .read(&mut bytes)
            .map_err(|_| "Cannot read document stream.")?;
        if count as u64 > self.left || (count == 0 && self.left != 0) {
            return Err("Selected document changed while reading.".into());
        }
        self.left -= count as u64;
        let value = json!({"base64": STANDARD.encode(&bytes[..count]), "eof": count == 0});
        Ok(Selection {
            value,
            document: Some(self),
        })
    }
}

pub fn shutdown() {
    *CURRENT.lock().unwrap_or_else(|e| e.into_inner()) = None;
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::io::{Seek, Write};

    fn open(data: &[u8]) -> (File, Value) {
        let mut file = tempfile::tempfile().unwrap();
        file.write_all(data).unwrap();
        file.rewind().unwrap();
        let selection = Selection::open(
            file.try_clone().unwrap(),
            Path::new("document Ω.txt"),
            Some("text/plain"),
        )
        .unwrap();
        let info = selection.collect().unwrap();
        assert_eq!(info["size"], data.len());
        assert_eq!(info["name"], "document Ω.txt");
        assert_eq!(info["mimeType"], "text/plain");
        (file, info)
    }

    #[test]
    fn bounded_reads_replace_close_and_discard_uncollected_handles() {
        let (_, a) = open(&[]);
        assert_eq!(
            take(&a).unwrap().read().unwrap().collect().unwrap(),
            json!({"base64":"", "eof":true})
        );
        let data = vec![0xff; CHUNK * 2 + 1];
        let (_, b) = open(&data);
        assert_ne!(a["id"], b["id"]);
        assert!(take(&a).is_err());
        assert!(take(&json!({"id":null})).is_err());
        // Dismissing a picker leaves the old handle valid.
        Selection::from(Value::Null).collect().unwrap();
        for chunk in data.chunks(CHUNK) {
            let next = take(&b).unwrap().read().unwrap().collect().unwrap();
            assert_eq!(next, json!({"base64":STANDARD.encode(chunk), "eof":false}));
        }
        assert_eq!(
            take(&b).unwrap().read().unwrap().collect().unwrap()["eof"],
            true
        );
        drop(take(&b).unwrap());
        assert!(take(&b).is_err());
        let (file, c) = open(b"sample");
        file.set_len(0).unwrap();
        assert!(take(&c).unwrap().read().is_err());
        assert!(take(&c).is_err());
        let (file, d) = open(b"a");
        file.set_len(250).unwrap();
        assert!(take(&d).unwrap().read().is_err());
        let (_, e) = open(b"test");
        drop(take(&e).unwrap().read().unwrap());
        assert!(take(&e).is_err());
        let (_, f) = open(b"test");
        shutdown();
        shutdown();
        assert!(take(&f).is_err());
    }
}
