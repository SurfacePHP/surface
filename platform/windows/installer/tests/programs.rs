//! Runs the real programs. They install for the current user, under an ID only this test uses.
#![cfg(windows)]
mod common;
use common::write;
use installer::{folder, system::Places};
use std::{
    fs,
    path::{Path, PathBuf},
    process::{Command, Output},
};
use tempfile::TempDir;

struct Installed(String);

impl Installed {
    fn dir(&self) -> PathBuf {
        Places::current().unwrap().installations.join(&self.0)
    }
}

impl Drop for Installed {
    fn drop(&mut self) {
        let dir = self.dir();
        if dir.join("uninstall.exe").exists() {
            let _ = run(&dir.join("uninstall.exe"), &["--silent"]);
        }
        let _ = fs::remove_dir_all(dir);
    }
}

fn run(program: &Path, args: &[&str]) -> Output {
    Command::new(program).args(args).output().unwrap()
}

fn pack(built: &Path, output: &Path, version: &str) -> Output {
    let stub = env!("CARGO_BIN_EXE_surface-setup");
    run(
        env!("CARGO_BIN_EXE_surface-pack").as_ref(),
        &[
            stub,
            built.to_str().unwrap(),
            output.to_str().unwrap(),
            version,
            "Example",
        ],
    )
}

fn succeeded(output: Output) {
    assert!(
        output.status.success(),
        "{:?}: {}",
        output.status,
        String::from_utf8_lossy(&output.stderr)
    );
}

#[test]
fn installs_updates_and_uninstalls_silently() {
    let id = format!("dev.surfacephp.installer-test-{}", std::process::id());
    let name = format!("Installer test {}", std::process::id());
    let installed = Installed(id.clone());
    let places = Places::current().unwrap();
    let shortcut = |folder: &Path| folder.join(format!("{name}.lnk"));
    let work = TempDir::new().unwrap();
    let built = work.path().join("built");
    // Windows PowerShell writes the name with a byte order mark and a line break.
    write(
        &built,
        &[
            ("app.exe", "one"),
            ("app-id", &format!("{id}\r\n")),
            ("app-name", &format!("\u{feff}{name}\r\n")),
        ],
    );

    succeeded(pack(&built, &work.path().join("One.exe"), "1.0"));
    succeeded(run(
        &work.path().join("One.exe"),
        &["--silent", "--desktop-shortcut"],
    ));
    assert_eq!(
        fs::read_to_string(installed.dir().join("app.exe")).unwrap(),
        "one"
    );
    assert!(shortcut(&places.start_menu).exists() && shortcut(&places.desktop).exists());

    write(&built, &[("app.exe", "two")]);
    succeeded(pack(&built, &work.path().join("Two.exe"), "2.0"));
    succeeded(run(&work.path().join("Two.exe"), &["--silent"]));
    assert_eq!(
        fs::read_to_string(installed.dir().join("app.exe")).unwrap(),
        "two"
    );
    assert_eq!(
        folder::record(&installed.dir())
            .unwrap()
            .unwrap()
            .app
            .version,
        "2.0"
    );

    succeeded(run(&installed.dir().join("uninstall.exe"), &["--silent"]));
    assert!(!installed.dir().exists());
    assert!(!shortcut(&places.start_menu).exists() && !shortcut(&places.desktop).exists());
}

#[test]
fn a_silent_failure_says_why() {
    let output = run(env!("CARGO_BIN_EXE_surface-setup").as_ref(), &["--silent"]);
    assert_eq!(output.status.code(), Some(1));
    let text = String::from_utf8_lossy(&output.stderr).into_owned();
    assert!(text.contains("no application"), "{text}");
}

#[test]
fn rejects_unknown_options() {
    let output = run(
        env!("CARGO_BIN_EXE_surface-setup").as_ref(),
        &["--silent", "--what"],
    );
    assert_eq!(output.status.code(), Some(1));
    let text = String::from_utf8_lossy(&output.stderr).into_owned();
    assert!(text.contains("--what"), "{text}");
}

#[test]
fn packing_reports_what_is_missing() {
    let work = TempDir::new().unwrap();
    write(work.path(), &[("app.exe", "")]);
    let output = pack(work.path(), &work.path().join("Setup.exe"), "1.0");
    assert!(!output.status.success());
    let text = String::from_utf8_lossy(&output.stderr).into_owned();
    assert!(text.contains("app-id"), "{text}");
}

#[test]
fn the_setup_program_needs_no_visual_cpp_runtime() {
    let bytes = fs::read(env!("CARGO_BIN_EXE_surface-setup")).unwrap();
    for name in [&b"VCRUNTIME140"[..], b"vcruntime140"] {
        assert!(!bytes.windows(name.len()).any(|part| part == name));
    }
}
