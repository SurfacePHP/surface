//! The application package that follows the setup program's own code.
//!
//! It starts where the last PE section ends, not at the end of the file, because
//! signing the setup program appends the certificate there:
//!
//! `code | MAGIC | details length | archive length | SHA-256 | details (JSON) | archive (ZIP) | certificate`

use anyhow::{Context, Result, bail, ensure};
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};
use std::{
    fs::{self, File},
    io::{self, BufReader, Read, Seek, SeekFrom, Write},
    path::{Component, Path, PathBuf},
};
use zip::{ZipArchive, ZipWriter, write::SimpleFileOptions};

const MAGIC: &[u8; 16] = b"SURFACE-SETUP-01";
const HEADER: u64 = 16 + 8 + 8 + 32;
const MAX_DETAILS: u64 = 64 * 1024;
/// The program every SurfacePHP build starts with.
pub const PROGRAM: &str = "app.exe";

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct App {
    pub id: String,
    pub name: String,
    pub version: String,
    pub publisher: Option<String>,
    /// The oldest Visual C++ runtime the packed PHP works with. [`write`] fills it in.
    pub runtime: Option<(u32, u32)>,
}

impl App {
    /// The ID names the installation folder and the name its shortcuts, so both must be plain file names.
    pub fn validate(&self) -> Result<()> {
        ensure!(
            self.id.len() <= 100
                && is_file_name(&self.id)
                && !self.id.to_ascii_lowercase().ends_with(".surface-old"),
            "Invalid application ID: {:?}",
            self.id
        );
        ensure!(
            self.name.encode_utf16().count() <= 100 && is_file_name(&self.name),
            "Invalid application name: {:?}",
            self.name
        );
        for text in [Some(&self.version), self.publisher.as_ref()]
            .into_iter()
            .flatten()
        {
            ensure!(
                !text.trim().is_empty() && text.len() <= 100 && !text.contains(char::is_control),
                "Invalid application version or publisher: {text:?}"
            );
        }
        Ok(())
    }
}

fn is_file_name(text: &str) -> bool {
    let base = text
        .split('.')
        .next()
        .unwrap_or_default()
        .trim_end()
        .to_ascii_uppercase();
    if matches!(
        base.strip_prefix("COM")
            .or_else(|| base.strip_prefix("LPT")),
        Some("¹" | "²" | "³")
    ) || matches!(
        base.as_str(),
        "CON" | "PRN" | "AUX" | "NUL" | "CONIN$" | "CONOUT$"
    ) || matches!(
        base.as_bytes(),
        [b'C', b'O', b'M', b'0'..=b'9'] | [b'L', b'P', b'T', b'0'..=b'9']
    ) {
        return false;
    }
    !text.is_empty()
        && text.encode_utf16().count() <= 255
        && !text.starts_with(' ')
        && !text.ends_with(['.', ' '])
        && !text.contains(|c: char| c.is_control() || r#"<>:"/\|?*"#.contains(c))
}

pub struct Package {
    pub app: App,
    archive: ZipArchive<BufReader<Section>>,
}

impl Package {
    /// Extracts everything and returns the paths of the files, with `/` between folders.
    pub fn extract(
        &mut self,
        to: &Path,
        progress: &mut dyn FnMut(u64, u64),
    ) -> Result<Vec<String>> {
        let mut total = 0;
        for index in 0..self.archive.len() {
            total += self.archive.by_index_raw(index)?.size();
        }
        let (mut done, mut files) = (0, vec![]);
        let mut buffer = vec![0; 128 * 1024];
        for index in 0..self.archive.len() {
            let mut entry = self.archive.by_index(index)?;
            let name = entry.name()?.into_owned();
            if let Some(folder) = name.strip_suffix('/') {
                fs::create_dir_all(to.join(relative(folder)?))?;
                continue;
            }
            let path = to.join(relative(&name)?);
            fs::create_dir_all(path.parent().context("Missing folder")?)?;
            let mut file = File::create_new(&path)
                .with_context(|| format!("Cannot create {}", path.display()))?;
            loop {
                let count = entry.read(&mut buffer)?;
                if count == 0 {
                    break;
                }
                file.write_all(&buffer[..count])
                    .with_context(|| format!("Cannot write {}", path.display()))?;
                done += count as u64;
                progress(done, total);
            }
            files.push(name);
        }
        Ok(files)
    }
}

/// Writes `output`: the setup program `stub` followed by everything in `folder`.
pub fn write(stub: &Path, folder: &Path, app: &App, output: &Path) -> Result<()> {
    let mut app = app.clone();
    app.runtime = runtime(folder)?;
    app.validate()?;
    ensure!(
        folder.join(PROGRAM).is_file(),
        "{} has no {PROGRAM}",
        folder.display()
    );
    let mut source = File::open(stub).with_context(|| format!("Cannot open {}", stub.display()))?;
    let code = code_length(&mut source)?;
    let details = serde_json::to_vec(&app)?;

    let mut file = File::options()
        .read(true)
        .write(true)
        .create_new(true)
        .open(output)?;
    copy_code(&mut source, code, &mut file)?;
    file.write_all(&[0; HEADER as usize])?;
    file.write_all(&details)?;
    let start = code + HEADER + details.len() as u64;
    write_archive(
        folder,
        Section::new(file.try_clone()?, start, u64::MAX - start)?,
    )?;

    let length = file.metadata()?.len() - start;
    let digest = digest(&mut file, code + HEADER, details.len() as u64 + length)?;
    file.seek(SeekFrom::Start(code))?;
    file.write_all(MAGIC)?;
    file.write_all(&(details.len() as u64).to_le_bytes())?;
    file.write_all(&length.to_le_bytes())?;
    file.write_all(&digest)?;
    file.sync_all()?;
    Ok(())
}

/// Opens the package inside `program` after checking it; `None` when it carries none.
pub fn open(program: &Path) -> Result<Option<Package>> {
    let mut file =
        File::open(program).with_context(|| format!("Cannot open {}", program.display()))?;
    let code = code_length(&mut file)?;
    let size = file.metadata()?.len();
    let mut header = [0; HEADER as usize];
    file.seek(SeekFrom::Start(code))?;
    if size < code + HEADER || file.read_exact(&mut header).is_err() || &header[..16] != MAGIC {
        return Ok(None);
    }
    let number = |at: usize| u64::from_le_bytes(header[at..at + 8].try_into().unwrap());
    let (details, archive) = (number(16), number(24));
    let start = code + HEADER;
    let end = start
        .checked_add(details)
        .and_then(|end| end.checked_add(archive));
    ensure!(
        details <= MAX_DETAILS
            && end.is_some_and(|end| end <= size)
            && digest(&mut file, start, details + archive)? == header[32..],
        "This setup program is damaged. Download it again."
    );
    let mut json = vec![0; details as usize];
    file.seek(SeekFrom::Start(start))?;
    file.read_exact(&mut json)?;
    let app: App = serde_json::from_slice(&json)?;
    app.validate()?;
    let archive = ZipArchive::new(BufReader::new(Section::new(
        file,
        start + details,
        archive,
    )?))?;
    Ok(Some(Package { app, archive }))
}

/// Copies the setup program without its package, which leaves the uninstaller.
pub fn write_code(program: &Path, output: &Path) -> Result<()> {
    let mut source = File::open(program)?;
    let code = code_length(&mut source)?;
    copy_code(&mut source, code, &mut File::create_new(output)?)
}

/// Turns a path from a package into one that cannot leave the installation folder.
pub fn relative(path: &str) -> Result<PathBuf> {
    ensure!(
        !path.is_empty() && path.split('/').all(is_file_name),
        "Unsafe path in the package: {path:?}"
    );
    let path: PathBuf = path.split('/').collect();
    ensure!(
        path.components()
            .all(|part| matches!(part, Component::Normal(_))),
        "Unsafe path in the package: {}",
        path.display()
    );
    Ok(path)
}

fn write_archive(folder: &Path, to: Section) -> Result<()> {
    let mut zip = ZipWriter::new(to);
    let mut pending = vec![folder.to_owned()];
    while let Some(directory) = pending.pop() {
        let mut entries = fs::read_dir(&directory)?.collect::<io::Result<Vec<_>>>()?;
        if entries.is_empty() {
            // Applications can depend on an empty folder, such as one for their cache.
            zip.add_directory(
                archive_name(folder, &directory)?,
                SimpleFileOptions::default(),
            )?;
        }
        entries.sort_by_key(|entry| entry.file_name());
        for entry in entries {
            let (path, kind) = (entry.path(), entry.file_type()?);
            if kind.is_dir() {
                pending.push(path);
                continue;
            }
            ensure!(kind.is_file(), "Unsupported file: {}", path.display());
            let large = entry.metadata()?.len() >= u32::MAX as u64;
            zip.start_file(
                archive_name(folder, &path)?,
                SimpleFileOptions::default().large_file(large),
            )?;
            io::copy(&mut File::open(&path)?, &mut zip)?;
        }
    }
    zip.finish()?;
    Ok(())
}

fn archive_name(folder: &Path, path: &Path) -> Result<String> {
    let parts = path.strip_prefix(folder)?.iter().map(|part| {
        part.to_str()
            .with_context(|| format!("Unsupported name: {}", path.display()))
    });
    let name = parts.collect::<Result<Vec<_>>>()?.join("/");
    relative(&name)?;
    Ok(name)
}

fn digest(file: &mut File, start: u64, length: u64) -> Result<Vec<u8>> {
    file.seek(SeekFrom::Start(start))?;
    let mut hash = Sha256::new();
    let mut buffer = vec![0; 128 * 1024];
    let mut rest = file.take(length);
    loop {
        let count = rest.read(&mut buffer)?;
        if count == 0 {
            return Ok(hash.finalize().to_vec());
        }
        hash.update(&buffer[..count]);
    }
}

fn copy_code(source: &mut File, length: u64, to: &mut File) -> Result<()> {
    source.seek(SeekFrom::Start(0))?;
    ensure!(
        io::copy(&mut source.take(length), to)? == length,
        "The setup program is incomplete"
    );
    Ok(())
}

/// PHP needs at least the Visual C++ runtime of the linker that built it.
fn runtime(folder: &Path) -> Result<Option<(u32, u32)>> {
    let path = folder.join("php8.dll");
    if !path.exists() {
        return Ok(None);
    }
    let mut file = File::open(path)?;
    code_length(&mut file).context("php8.dll")?;
    let mut bytes = [0; 4];
    file.seek(SeekFrom::Start(60))?;
    file.read_exact(&mut bytes)?;
    file.seek(SeekFrom::Start(u32::from_le_bytes(bytes) as u64 + 26))?;
    file.read_exact(&mut bytes[..2])?;
    Ok(Some((bytes[0].into(), bytes[1].into())))
}

/// Where the last section of a Windows program ends.
fn code_length(file: &mut File) -> Result<u64> {
    let mut read = |at: u64, length: usize| -> Result<Vec<u8>> {
        let mut bytes = vec![0; length];
        file.seek(SeekFrom::Start(at))?;
        file.read_exact(&mut bytes)
            .context("Not a Windows program")?;
        Ok(bytes)
    };
    let short = |bytes: &[u8], at: usize| u16::from_le_bytes([bytes[at], bytes[at + 1]]) as u64;
    let long =
        |bytes: &[u8], at: usize| u32::from_le_bytes(bytes[at..at + 4].try_into().unwrap()) as u64;
    let dos = read(0, 64)?;
    let pe = long(&dos, 60);
    let header = read(pe, 24)?;
    if &dos[..2] != b"MZ" || &header[..4] != b"PE\0\0" {
        bail!("Not a Windows program");
    }
    let sections = read(
        pe + 24 + short(&header, 20),
        short(&header, 6) as usize * 40,
    )?;
    sections
        .chunks_exact(40)
        .map(|section| long(section, 16) + long(section, 20))
        .max()
        .context("Not a Windows program")
}

/// The part of a file that holds the archive, addressed from zero.
struct Section {
    file: File,
    start: u64,
    length: u64,
    position: u64,
}

impl Section {
    fn new(mut file: File, start: u64, length: u64) -> io::Result<Self> {
        file.seek(SeekFrom::Start(start))?;
        Ok(Self {
            file,
            start,
            length,
            position: 0,
        })
    }
}

impl Read for Section {
    fn read(&mut self, buffer: &mut [u8]) -> io::Result<usize> {
        let rest = self
            .length
            .saturating_sub(self.position)
            .min(buffer.len() as u64) as usize;
        let count = self.file.read(&mut buffer[..rest])?;
        self.position += count as u64;
        Ok(count)
    }
}

impl Write for Section {
    fn write(&mut self, bytes: &[u8]) -> io::Result<usize> {
        let count = self.file.write(bytes)?;
        self.position += count as u64;
        Ok(count)
    }

    fn flush(&mut self) -> io::Result<()> {
        self.file.flush()
    }
}

impl Seek for Section {
    fn seek(&mut self, to: SeekFrom) -> io::Result<u64> {
        let end =
            || Ok::<_, io::Error>((self.file.metadata()?.len() - self.start).min(self.length));
        let position = match to {
            SeekFrom::Start(at) => Some(at),
            SeekFrom::Current(by) => self.position.checked_add_signed(by),
            SeekFrom::End(by) => end()?.checked_add_signed(by),
        }
        .ok_or(io::ErrorKind::InvalidInput)?;
        self.file.seek(SeekFrom::Start(self.start + position))?;
        self.position = position;
        Ok(position)
    }
}
