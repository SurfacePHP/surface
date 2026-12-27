//! The setup program. With a package it installs or updates that application;
//! the copy it leaves in the installation folder has none and uninstalls it.
#![cfg_attr(windows, windows_subsystem = "windows")]

#[cfg(windows)]
mod dialog;

#[cfg(not(windows))]
fn main() {
    eprintln!("surface-setup is the Windows setup program");
}

#[cfg(windows)]
fn main() -> std::process::ExitCode {
    let args: Vec<String> = std::env::args().skip(1).collect();
    let silent = args.iter().any(|arg| arg == "--silent");
    match windows::run(&args, silent) {
        Ok(true) => 0,
        Ok(false) => 2,
        Err(error) => {
            if silent {
                eprintln!("{error:#}");
            } else {
                dialog::error(&format!("{error:#}"));
            }
            1
        }
    }
    .into()
}

#[cfg(windows)]
mod windows {
    use super::dialog::{self, Question};
    use anyhow::{Context, Result, bail};
    use installer::{
        folder,
        package::{self, PROGRAM, Package},
        system::{Places, has_runtime, installed_runtime},
    };
    use std::{
        env,
        path::Path,
        process::Command,
        sync::atomic::{AtomicU32, Ordering},
    };

    const RUNTIME_URL: &str = "https://aka.ms/vs/17/release/vc_redist.x64.exe";

    /// Returns `false` when the user cancelled.
    pub fn run(args: &[String], silent: bool) -> Result<bool> {
        let mut desktop = false;
        for arg in args {
            match arg.as_str() {
                "--silent" => {}
                "--desktop-shortcut" => desktop = true,
                _ => bail!("Unknown option: {arg}. Use --silent or --desktop-shortcut."),
            }
        }
        let program = env::current_exe()?;
        if let Some(package) = package::open(&program)? {
            return install(&program, package, silent, desktop);
        }
        let dir = program.parent().context("Missing installation folder")?;
        if folder::record(dir)?.is_none() {
            bail!("This setup program contains no application.");
        }
        uninstall(dir, silent)
    }

    fn install(
        program: &Path,
        mut package: Package,
        silent: bool,
        mut desktop: bool,
    ) -> Result<bool> {
        let app = package.app.clone();
        if !has_runtime(app.runtime, installed_runtime()) {
            let text = format!(
                "{} needs a newer Microsoft Visual C++ runtime (x64).",
                app.name
            );
            if silent {
                bail!("{text} Install it from {RUNTIME_URL}");
            }
            let download = dialog::ask(&Question {
                title: &app.name,
                heading: &text,
                text: "Download and install it from Microsoft, then run this setup again.",
                button: "Download",
                checkbox: None,
                finished: false,
            })?;
            if download.is_some() {
                dialog::open(RUNTIME_URL);
            }
            return Ok(false);
        }

        let places = Places::current()?;
        let dir = places.installations.join(&app.id);
        // A record without files is what an uninstall leaves beside files it kept.
        let previous = folder::record(&dir)?
            .filter(|record| !record.files.is_empty())
            .map(|record| record.app);
        if !silent {
            let publisher = app
                .publisher
                .as_ref()
                .map(|name| format!("Publisher: {name}"))
                .unwrap_or_default();
            let (heading, button, checkbox) = match &previous {
                None => (
                    format!("Install {} {}?", app.name, app.version),
                    "Install",
                    Some("Create a desktop shortcut"),
                ),
                Some(old) => (
                    format!("Replace {} {} with {}?", old.name, old.version, app.version),
                    "Update",
                    None,
                ),
            };
            let question = Question {
                title: &app.name,
                heading: &heading,
                text: &publisher,
                button,
                checkbox,
                finished: false,
            };
            match dialog::ask(&question)? {
                Some(checked) => desktop |= checked,
                None => return Ok(false),
            }
        }

        let percent = AtomicU32::new(0);
        let mut work = || -> Result<()> {
            places.check_registration(&app, &dir, desktop)?;
            folder::install_with(
                program,
                &mut package,
                &dir,
                &mut |done, total| {
                    percent.store((done * 100 / total.max(1)) as u32, Ordering::Relaxed);
                },
                |previous| places.register(&app, previous, &dir, desktop),
            )
        };
        if silent {
            work()?;
            return Ok(true);
        }
        dialog::progress(
            &app.name,
            &format!("Installing {}…", app.name),
            &percent,
            work,
        )?;
        let open = dialog::ask(&Question {
            title: &app.name,
            heading: &format!("{} is installed", app.name),
            text: "You can find it in the Start menu.",
            button: "Open",
            checkbox: None,
            finished: true,
        })?;
        if open.is_some() {
            Command::new(dir.join(PROGRAM)).current_dir(&dir).spawn()?;
        }
        Ok(true)
    }

    fn uninstall(dir: &Path, silent: bool) -> Result<bool> {
        let app = folder::record(dir)?
            .context("Missing installation record")?
            .app;
        if !silent {
            let question = Question {
                title: &app.name,
                heading: &format!("Uninstall {}?", app.name),
                text: "The data you saved with it is kept.",
                button: "Uninstall",
                checkbox: None,
                finished: false,
            };
            if dialog::ask(&question)?.is_none() {
                return Ok(false);
            }
        }
        let places = Places::current()?;
        if places.installations.join(&app.id).canonicalize()? != dir.canonicalize()? {
            bail!("Unexpected uninstaller location");
        }
        // A running program can only be moved within its drive, and a folder in use not at all.
        let temporary = env::temp_dir();
        env::set_current_dir(&temporary)?;
        let same_drive = temporary.components().next() == dir.components().next();
        let trash = if same_drive {
            &temporary
        } else {
            &places.installations
        };
        let work = || -> Result<()> {
            folder::uninstall_with(dir, trash, |installed| {
                places.unregister_from(installed, dir)
            })?;
            Ok(())
        };
        if silent {
            work()?;
        } else {
            let heading = format!("Uninstalling {}…", app.name);
            dialog::progress(&app.name, &heading, &AtomicU32::new(0), work)?;
        }
        if !silent {
            dialog::information(&app.name, &format!("{} was uninstalled", app.name));
        }
        Ok(true)
    }
}
