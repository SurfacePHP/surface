#![allow(dead_code)]
use installer::package::App;
use std::{fs, path::Path};

pub fn app() -> App {
    App {
        id: "dev.example.hello".into(),
        name: "Hello".into(),
        version: "1.2.3".into(),
        publisher: Some("Example".into()),
        runtime: None,
    }
}

/// The smallest file with the PE fields the packer reads: one section that ends at byte 1024.
pub fn stub(path: &Path) {
    let mut bytes = vec![0u8; 1024];
    bytes[..2].copy_from_slice(b"MZ");
    bytes[0x3c..0x40].copy_from_slice(&0x80u32.to_le_bytes());
    bytes[0x80..0x84].copy_from_slice(b"PE\0\0");
    bytes[0x86..0x88].copy_from_slice(&1u16.to_le_bytes());
    bytes[0x94..0x96].copy_from_slice(&240u16.to_le_bytes());
    let section = 0x80 + 24 + 240;
    bytes[section + 16..section + 20].copy_from_slice(&512u32.to_le_bytes());
    bytes[section + 20..section + 24].copy_from_slice(&512u32.to_le_bytes());
    fs::write(path, bytes).unwrap();
}

pub fn write(root: &Path, files: &[(&str, &str)]) {
    for (name, text) in files {
        let path = root.join(name);
        fs::create_dir_all(path.parent().unwrap()).unwrap();
        fs::write(path, text).unwrap();
    }
}
