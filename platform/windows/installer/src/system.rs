//! What Windows knows about an installed application: its shortcuts and its entry in the list of apps.

use crate::{
    folder::UNINSTALLER,
    package::{App, PROGRAM},
};
use anyhow::{Context, Result, ensure};
use sha2::{Digest, Sha256};
use std::{
    fs, io,
    path::{Path, PathBuf},
};
use tempfile::TempDir;
use windows::{
    Win32::{
        Storage::FileSystem::MoveFileW,
        System::Com::{
            CLSCTX_INPROC_SERVER, COINIT_APARTMENTTHREADED, CoCreateInstance, CoInitializeEx,
            CoTaskMemFree, IPersistFile,
        },
        System::Registry::{HKEY_CURRENT_USER, RegDeleteKeyW},
        UI::Shell::{
            FOLDERID_Desktop, FOLDERID_Programs, FOLDERID_UserProgramFiles, IShellLinkW,
            KF_FLAG_CREATE, SHGetKnownFolderPath, ShellLink,
        },
    },
    core::{GUID, HSTRING, Interface},
};
use windows_registry::{CURRENT_USER, LOCAL_MACHINE, Transaction};

// Keep each original link on its own volume until the registry change succeeds.
// MoveFileW refuses to overwrite a link created by somebody else in the meantime.
#[derive(Default)]
struct Shortcuts {
    saved: Vec<(PathBuf, TempDir)>,
    created: Vec<(PathBuf, String)>,
}

fn move_link(from: &Path, to: &Path) -> Result<()> {
    unsafe { MoveFileW(&HSTRING::from(from), &HSTRING::from(to)) }
        .with_context(|| format!("Cannot move {} to {}", from.display(), to.display()))
}

impl Shortcuts {
    fn change(action: impl FnOnce(&mut Self) -> Result<()>) -> Result<()> {
        let mut links = Self::default();
        if let Err(error) = action(&mut links) {
            let mut failures = Vec::new();
            for (path, hash) in links.created {
                if link_hash(&path).is_ok_and(|current| current == hash)
                    && let Err(e) = fs::remove_file(&path)
                {
                    failures.push(format!("{}: {e}", path.display()));
                }
            }
            for (path, backup) in links.saved {
                if let Err(e) = move_link(&backup.path().join("previous"), &path) {
                    failures.push(format!("{e}; backup: {}", backup.keep().display()));
                }
            }
            if !failures.is_empty() {
                return Err(error.context(failures.join("; ")));
            }
            return Err(error);
        }
        Ok(())
    }

    fn save(&mut self, path: PathBuf, expected: &str) -> Result<()> {
        let backup = tempfile::tempdir_in(path.parent().context("Missing shortcut folder")?)?;
        let saved = backup.path().join("previous");
        move_link(&path, &saved)?;
        self.saved.push((path, backup));
        // A shell or another installer may have replaced the link since the
        // ownership check. Roll back before discarding anything in that case.
        ensure!(
            link_hash(&saved)? == expected,
            "Shortcut changed during setup"
        );
        Ok(())
    }

    fn create(&mut self, path: PathBuf, dir: &Path) -> Result<String> {
        let stage = tempfile::tempdir_in(path.parent().context("Missing shortcut folder")?)?;
        let link = stage.path().join("new.lnk");
        create_shortcut(&link, dir)?;
        let hash = link_hash(&link)?;
        move_link(&link, &path)?;
        self.created.push((path, hash.clone()));
        Ok(hash)
    }
}

/// Where applications are installed and announced for the current user.
pub struct Places {
    pub installations: PathBuf,
    pub start_menu: PathBuf,
    pub desktop: PathBuf,
    /// The key below `HKEY_CURRENT_USER` that lists installed applications.
    pub registry: String,
}

impl Places {
    pub fn current() -> Result<Self> {
        Ok(Self {
            installations: known_folder(&FOLDERID_UserProgramFiles)?,
            start_menu: known_folder(&FOLDERID_Programs)?,
            desktop: known_folder(&FOLDERID_Desktop)?,
            registry: r"Software\Microsoft\Windows\CurrentVersion\Uninstall".into(),
        })
    }

    /// Announces `app`, installed in `dir`, in place of its `previous` version.
    pub fn register(
        &self,
        app: &App,
        previous: Option<&App>,
        dir: &Path,
        desktop: bool,
    ) -> Result<()> {
        let old = previous.unwrap_or(app);
        ensure!(old.id == app.id, "Application ID mismatch");
        let desktop = desktop || self.owns_link(old, &self.desktop, "DesktopLink");
        self.check_registration(app, dir, desktop)?;
        Shortcuts::change(|links| {
            self.save_shortcuts(old, links)?;
            let start = links.create(shortcut(&self.start_menu, app), dir)?;
            let desktop = desktop
                .then(|| links.create(shortcut(&self.desktop, app), dir))
                .transpose()?;
            self.write_entry(app, dir, &start, desktop.as_deref())
        })
    }

    fn write_entry(&self, app: &App, dir: &Path, start: &str, desktop: Option<&str>) -> Result<()> {
        let transaction = Transaction::new()?;
        let uninstaller = format!("\"{}\"", dir.join(UNINSTALLER).display());
        let key = CURRENT_USER
            .options()
            .transaction(&transaction)
            .read()
            .write()
            .create()
            .open(self.key(app))?;
        key.set_string("DisplayName", &app.name)?;
        key.set_string("DisplayVersion", &app.version)?;
        key.set_string("Publisher", app.publisher.as_deref().unwrap_or_default())?;
        key.set_string("DisplayIcon", icon(dir).display().to_string())?;
        key.set_string("StartLink", start)?;
        key.set_string("DesktopLink", desktop.unwrap_or_default())?;
        key.set_string("InstallLocation", dir.display().to_string())?;
        key.set_string("UninstallString", &uninstaller)?;
        key.set_string("QuietUninstallString", format!("{uninstaller} --silent"))?;
        key.set_u32(
            "EstimatedSize",
            (size(dir)? / 1024).try_into().unwrap_or(u32::MAX),
        )?;
        key.set_u32("NoModify", 1)?;
        key.set_u32("NoRepair", 1)?;
        drop(key);
        transaction.commit()?;
        Ok(())
    }

    pub fn check_registration(&self, app: &App, dir: &Path, desktop: bool) -> Result<()> {
        self.check_location(app, dir)?;
        for (folder, value) in [
            (&self.start_menu, "StartLink"),
            (&self.desktop, "DesktopLink"),
        ] {
            let link = shortcut(folder, app);
            if (desktop || value == "StartLink") && fs::symlink_metadata(&link).is_ok() {
                ensure!(
                    self.owns_link(app, folder, value),
                    "Shortcut already exists: {}",
                    link.display()
                );
            }
        }
        Ok(())
    }

    fn owns_link(&self, app: &App, folder: &Path, value: &str) -> bool {
        self.owned_hash(app, folder, value).is_some()
    }

    fn owned_hash(&self, app: &App, folder: &Path, value: &str) -> Option<String> {
        let hash = link_hash(&shortcut(folder, app)).ok()?;
        CURRENT_USER
            .open(self.key(app))
            .and_then(|key| key.get_string(value))
            .ok()
            .filter(|saved| *saved == hash)
    }

    fn check_location(&self, app: &App, dir: &Path) -> Result<bool> {
        let key = match CURRENT_USER.open(self.key(app)) {
            Ok(key) => key,
            // HRESULT_FROM_WIN32(ERROR_FILE_NOT_FOUND). Access errors must propagate.
            Err(e) if e.code().0 as u32 == 0x80070002 => return Ok(false),
            Err(e) => return Err(e.into()),
        };
        ensure!(
            Path::new(&key.get_string("InstallLocation")?) == dir,
            "Application ID already registered elsewhere"
        );
        Ok(true)
    }

    pub fn unregister_from(&self, app: &App, dir: &Path) -> Result<()> {
        if !self.check_location(app, dir)? {
            return Ok(());
        }
        Shortcuts::change(|links| {
            self.save_shortcuts(app, links)?;
            // Never recursively delete third-party keys under our entry.
            unsafe { RegDeleteKeyW(HKEY_CURRENT_USER, &HSTRING::from(self.key(app))).ok()? };
            Ok(())
        })
    }

    fn key(&self, app: &App) -> String {
        format!("{}\\{}", self.registry, app.id)
    }

    fn save_shortcuts(&self, app: &App, links: &mut Shortcuts) -> Result<()> {
        for (folder, value) in [
            (&self.start_menu, "StartLink"),
            (&self.desktop, "DesktopLink"),
        ] {
            if let Some(hash) = self.owned_hash(app, folder, value) {
                links.save(shortcut(folder, app), &hash)?;
            }
        }
        Ok(())
    }
}

#[test]
fn restores_a_link_replaced_between_inspection_and_backup() {
    let dir = TempDir::new().unwrap();
    let path = dir.path().join("Example.lnk");
    fs::write(&path, b"original").unwrap();
    let hash = link_hash(&path).unwrap();
    fs::write(&path, b"user replacement").unwrap();
    assert!(Shortcuts::change(|links| links.save(path.clone(), &hash)).is_err());
    assert_eq!(fs::read(path).unwrap(), b"user replacement");
}

/// The installed x64 Visual C++ runtime.
pub fn installed_runtime() -> Option<(u32, u32)> {
    let key = LOCAL_MACHINE
        .open(r"SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\X64")
        .ok()?;
    let installed = key.get_u32("Installed").ok()? == 1;
    installed.then_some((key.get_u32("Major").ok()?, key.get_u32("Minor").ok()?))
}

pub fn has_runtime(needed: Option<(u32, u32)>, installed: Option<(u32, u32)>) -> bool {
    needed.is_none() || installed >= needed
}

fn shortcut(folder: &Path, app: &App) -> PathBuf {
    folder.join(format!("{}.lnk", app.name))
}

fn link_hash(path: &Path) -> Result<String> {
    use std::os::windows::fs::MetadataExt;
    let meta = fs::symlink_metadata(path)?;
    ensure!(
        meta.is_file() && meta.file_attributes() & 0x400 == 0 && meta.len() <= 1024 * 1024,
        "Unexpected link"
    );
    Ok(Sha256::digest(fs::read(path)?)
        .iter()
        .map(|byte| format!("{byte:02x}"))
        .collect())
}

fn icon(dir: &Path) -> PathBuf {
    let path = dir.join("app.ico");
    if path.is_file() {
        path
    } else {
        dir.join(PROGRAM)
    }
}

fn create_shortcut(path: &Path, dir: &Path) -> Result<()> {
    unsafe {
        // Fails when COM already runs in another mode, which works as well.
        let _ = CoInitializeEx(None, COINIT_APARTMENTTHREADED);
        let link: IShellLinkW = CoCreateInstance(&ShellLink, None, CLSCTX_INPROC_SERVER)?;
        link.SetPath(&HSTRING::from(dir.join(PROGRAM).as_path()))?;
        link.SetWorkingDirectory(&HSTRING::from(dir))?;
        link.SetIconLocation(&HSTRING::from(icon(dir).as_path()), 0)?;
        link.cast::<IPersistFile>()?
            .Save(&HSTRING::from(path), true)
    }
    .with_context(|| format!("Cannot create {}", path.display()))
}

fn known_folder(id: &GUID) -> Result<PathBuf> {
    unsafe {
        let text = SHGetKnownFolderPath(id, KF_FLAG_CREATE, None)?;
        let path = text.to_string();
        CoTaskMemFree(Some(text.as_ptr().cast()));
        Ok(path?.into())
    }
}

fn size(dir: &Path) -> io::Result<u64> {
    let mut total = 0;
    for entry in fs::read_dir(dir)? {
        let entry = entry?;
        let metadata = entry.metadata()?;
        total += if metadata.is_dir() {
            size(&entry.path())?
        } else {
            metadata.len()
        };
    }
    Ok(total)
}
