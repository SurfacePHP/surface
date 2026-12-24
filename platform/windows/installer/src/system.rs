//! What Windows knows about an installed application: its shortcuts and its entry in the list of apps.

use crate::{
    folder::UNINSTALLER,
    package::{App, PROGRAM},
};
use anyhow::{Context, Result};
use std::{
    fs, io,
    path::{Path, PathBuf},
};
use windows::{
    Win32::{
        System::Com::{
            CLSCTX_INPROC_SERVER, COINIT_APARTMENTTHREADED, CoCreateInstance, CoInitializeEx,
            CoTaskMemFree, IPersistFile,
        },
        UI::Shell::{
            FOLDERID_Desktop, FOLDERID_Programs, FOLDERID_UserProgramFiles, IShellLinkW,
            KF_FLAG_CREATE, SHGetKnownFolderPath, ShellLink,
        },
    },
    core::{GUID, HSTRING, Interface},
};
use windows_registry::{CURRENT_USER, LOCAL_MACHINE};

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
        let had_desktop =
            previous.is_some_and(|previous| shortcut(&self.desktop, previous).exists());
        if let Some(previous) = previous.filter(|previous| previous.name != app.name) {
            self.remove_shortcuts(previous)?;
        }
        create_shortcut(&shortcut(&self.start_menu, app), dir)?;
        if desktop || had_desktop {
            create_shortcut(&shortcut(&self.desktop, app), dir)?;
        }

        let uninstaller = format!("\"{}\"", dir.join(UNINSTALLER).display());
        let key = CURRENT_USER.create(self.key(app))?;
        key.set_string("DisplayName", &app.name)?;
        key.set_string("DisplayVersion", &app.version)?;
        key.set_string("Publisher", app.publisher.as_deref().unwrap_or_default())?;
        key.set_string("DisplayIcon", dir.join(PROGRAM).display().to_string())?;
        key.set_string("InstallLocation", dir.display().to_string())?;
        key.set_string("UninstallString", &uninstaller)?;
        key.set_string("QuietUninstallString", format!("{uninstaller} --silent"))?;
        key.set_u32(
            "EstimatedSize",
            (size(dir)? / 1024).try_into().unwrap_or(u32::MAX),
        )?;
        key.set_u32("NoModify", 1)?;
        key.set_u32("NoRepair", 1)?;
        Ok(())
    }

    pub fn unregister(&self, app: &App) -> Result<()> {
        self.remove_shortcuts(app)?;
        if CURRENT_USER.open(self.key(app)).is_ok() {
            CURRENT_USER.remove_tree(self.key(app))?;
        }
        Ok(())
    }

    fn key(&self, app: &App) -> String {
        format!("{}\\{}", self.registry, app.id)
    }

    fn remove_shortcuts(&self, app: &App) -> Result<()> {
        for folder in [&self.start_menu, &self.desktop] {
            match fs::remove_file(shortcut(folder, app)) {
                Err(error) if error.kind() != io::ErrorKind::NotFound => return Err(error.into()),
                _ => {}
            }
        }
        Ok(())
    }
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

fn create_shortcut(path: &Path, dir: &Path) -> Result<()> {
    unsafe {
        // Fails when COM already runs in another mode, which works as well.
        let _ = CoInitializeEx(None, COINIT_APARTMENTTHREADED);
        let link: IShellLinkW = CoCreateInstance(&ShellLink, None, CLSCTX_INPROC_SERVER)?;
        link.SetPath(&HSTRING::from(dir.join(PROGRAM).as_path()))?;
        link.SetWorkingDirectory(&HSTRING::from(dir))?;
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
