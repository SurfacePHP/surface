//! Installs, updates and removes the application folder.
//!
//! A new version is prepared beside the installed one and then swapped in, so a
//! failure or a running application leaves the installed version as it was.

use crate::package::{self, App, Package};
use anyhow::{Context, Result, ensure};
use serde::{Deserialize, Serialize};
use std::{
    collections::HashSet,
    ffi::OsString,
    fs, io,
    path::{Path, PathBuf},
    thread,
    time::{Duration, Instant},
};

pub const UNINSTALLER: &str = "uninstall.exe";
const RECORD: &str = "uninstall.json";
const PATIENCE: Duration = Duration::from_secs(5);

/// What was installed, so that only this is removed later.
#[derive(Debug, Serialize, Deserialize)]
pub struct Record {
    pub app: App,
    pub files: Vec<String>,
}

impl Record {
    fn save(&self, dir: &Path) -> Result<()> {
        Ok(fs::write(dir.join(RECORD), serde_json::to_vec(self)?)?)
    }
}

/// The record of the application installed in `dir`; `None` when there is none.
pub fn record(dir: &Path) -> Result<Option<Record>> {
    let path = dir.join(RECORD);
    if !path.exists() {
        return Ok(None);
    }
    let record: Record = serde_json::from_slice(&fs::read(&path)?)
        .with_context(|| format!("Cannot read {}", path.display()))?;
    record.app.validate()?;
    Ok(Some(record))
}

/// Installs `package`, which is part of `program`, or updates the version already in `dir`.
pub fn install(
    program: &Path,
    package: &mut Package,
    dir: &Path,
    progress: &mut dyn FnMut(u64, u64),
) -> Result<()> {
    let (new, old) = (beside(dir, ".surface-new"), beside(dir, ".surface-old"));
    fs::create_dir_all(dir.parent().context("Missing installation folder")?)?;
    // Finish or undo an update that was interrupted.
    if old.exists() {
        if dir.exists() {
            fs::remove_dir_all(&old)?;
        } else {
            rename(&old, dir)?;
        }
    }
    remove(&new)?;

    let installed = record(dir)?;
    ensure!(
        installed.is_some() || !dir.exists() || fs::read_dir(dir)?.next().is_none(),
        "{} already contains other files",
        dir.display()
    );
    let result = prepare(program, package, &new, progress).and_then(|()| {
        if let Some(installed) = &installed {
            copy_other_files(dir, &new, installed)?;
        }
        if dir.exists() {
            let name = installed
                .as_ref()
                .map_or(&package.app.name, |record| &record.app.name);
            move_folder(dir, &old, name)?;
        }
        if let Err(error) = rename(&new, dir) {
            if old.exists() {
                rename(&old, dir)?;
            }
            return Err(error.into());
        }
        Ok(())
    });
    if result.is_err() {
        // The first error is the one to report.
        let _ = remove(&new);
    } else {
        // The new version works without this; the next update tries again.
        let _ = remove(&old);
    }
    result
}

/// Removes what was installed in `dir`. The uninstaller itself may be running, and
/// Windows can move but not delete a running program, so it goes to `trash`.
pub fn uninstall(dir: &Path, trash: &Path) -> Result<Record> {
    let mut record = record(dir)?
        .with_context(|| format!("The application is not installed in {}", dir.display()))?;
    let files = record
        .files
        .iter()
        .map(|file| package::relative(file))
        .collect::<Result<Vec<_>>>()?;
    let uninstaller = dir.join(UNINSTALLER);
    let moved = trash.join(format!("surface-uninstall-{}.exe", std::process::id()));
    if uninstaller.exists() {
        fs::rename(&uninstaller, &moved)?;
    }
    let removing = beside(dir, ".surface-old");
    let result = move_folder(dir, &removing, &record.app.name).and_then(|()| {
        let result = remove_files(&removing, &files);
        if result.is_ok() && is_empty_but_record(&removing)? {
            return Ok(fs::remove_dir_all(&removing)?);
        }
        if result.is_ok() {
            // Remember that the folder is ours, so the application can be installed again.
            record.files.clear();
            record.save(&removing)?;
        }
        rename(&removing, dir)?;
        result
    });
    if result.is_err() && moved.exists() && dir.exists() {
        fs::rename(&moved, &uninstaller)?;
    } else {
        // Fails while it runs; Windows cleans its temporary folder later.
        let _ = fs::remove_file(&moved);
    }
    result.map(|()| record)
}

fn prepare(
    program: &Path,
    package: &mut Package,
    new: &Path,
    progress: &mut dyn FnMut(u64, u64),
) -> Result<()> {
    fs::create_dir(new)?;
    let files = package.extract(new, progress)?;
    package::write_code(program, &new.join(UNINSTALLER))?;
    Record {
        app: package.app.clone(),
        files,
    }
    .save(new)
}

/// Copies what the application or its user added, unless the new version has the same file.
fn copy_other_files(from: &Path, to: &Path, installed: &Record) -> Result<()> {
    let mut known: HashSet<PathBuf> = [UNINSTALLER, RECORD].map(PathBuf::from).into();
    for file in &installed.files {
        known.insert(package::relative(file)?);
    }
    let mut pending = vec![from.to_owned()];
    while let Some(directory) = pending.pop() {
        for entry in fs::read_dir(&directory)? {
            let path = entry?.path();
            let name = path.strip_prefix(from)?;
            let target = to.join(name);
            if path.is_dir() {
                pending.push(path);
            } else if !known.contains(name) && !target.exists() {
                fs::create_dir_all(target.parent().context("Missing folder")?)?;
                fs::copy(&path, &target)
                    .with_context(|| format!("Cannot keep {}", path.display()))?;
            }
        }
    }
    Ok(())
}

fn remove_files(dir: &Path, files: &[PathBuf]) -> Result<()> {
    for file in files {
        let path = dir.join(file);
        if path.exists() {
            fs::remove_file(&path).with_context(|| format!("Cannot remove {}", path.display()))?;
        }
    }
    remove_empty_folders(dir)
}

fn remove_empty_folders(dir: &Path) -> Result<()> {
    for entry in fs::read_dir(dir)? {
        let entry = entry?;
        if entry.file_type()?.is_dir() {
            remove_empty_folders(&entry.path())?;
            // Fails while it still contains something, which is then kept.
            let _ = fs::remove_dir(entry.path());
        }
    }
    Ok(())
}

fn is_empty_but_record(dir: &Path) -> Result<bool> {
    for entry in fs::read_dir(dir)? {
        if entry?.file_name() != RECORD {
            return Ok(false);
        }
    }
    Ok(true)
}

/// Moves an installed folder, which Windows refuses while a program in it runs or a file in it is open.
fn move_folder(from: &Path, to: &Path, name: &str) -> Result<()> {
    rename(from, to).with_context(|| format!("Close {name} and try again"))
}

/// Windows and virus scanners hold files for a moment after a program closed or a file was written.
fn rename(from: &Path, to: &Path) -> io::Result<()> {
    let start = Instant::now();
    loop {
        match fs::rename(from, to) {
            Err(error)
                if error.kind() == io::ErrorKind::PermissionDenied
                    && start.elapsed() < PATIENCE =>
            {
                thread::sleep(Duration::from_millis(100));
            }
            result => return result,
        }
    }
}

fn remove(dir: &Path) -> Result<()> {
    if dir.exists() {
        fs::remove_dir_all(dir).with_context(|| format!("Cannot remove {}", dir.display()))?;
    }
    Ok(())
}

fn beside(dir: &Path, suffix: &str) -> PathBuf {
    let mut name = OsString::from(dir);
    name.push(suffix);
    name.into()
}
