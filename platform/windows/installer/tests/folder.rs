mod common;
use common::{app, stub, write};
use installer::{folder, package};
use std::{
    fs::{self, File},
    path::{Path, PathBuf},
};
use tempfile::TempDir;

struct Test {
    work: TempDir,
}

impl Test {
    fn new() -> Self {
        let work = TempDir::new().unwrap();
        stub(&work.path().join("stub.exe"));
        fs::create_dir(work.path().join("trash")).unwrap();
        fs::create_dir(work.path().join("programs")).unwrap();
        Self { work }
    }

    fn dir(&self) -> PathBuf {
        self.work.path().join("programs/dev.example.hello")
    }

    fn install(&self, version: &str, files: &[(&str, &str)]) -> anyhow::Result<()> {
        let path = |name: &str| self.work.path().join(format!("{name}-{version}"));
        let (built, setup) = (path("built"), path("setup"));
        write(&built, files);
        let mut details = app();
        details.version = version.into();
        package::write(&self.work.path().join("stub.exe"), &built, &details, &setup)?;
        let mut package = package::open(&setup)?.unwrap();
        folder::install(&setup, &mut package, &self.dir(), &mut |_, _| {})
    }

    fn uninstall(&self) -> anyhow::Result<folder::Record> {
        folder::uninstall(&self.dir(), &self.work.path().join("trash"))
    }

    /// Everything beside the installed folder, where interrupted work would be left behind.
    fn siblings(&self) -> Vec<String> {
        names(&self.work.path().join("programs"))
    }
}

fn names(dir: &Path) -> Vec<String> {
    let mut names: Vec<_> = fs::read_dir(dir)
        .unwrap()
        .map(|entry| entry.unwrap().file_name().into_string().unwrap())
        .collect();
    names.sort();
    names
}

const ONE: &[(&str, &str)] = &[
    ("app.exe", "one"),
    ("app/app.php", "one"),
    ("app/old/gone.php", "one"),
];
const TWO: &[(&str, &str)] = &[("app.exe", "two"), ("app/app.php", "two")];

#[test]
fn installs_the_application_with_an_uninstaller() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    assert_eq!(
        fs::read_to_string(test.dir().join("app/app.php")).unwrap(),
        "one"
    );
    assert!(
        package::open(&test.dir().join("uninstall.exe"))
            .unwrap()
            .is_none()
    );
    assert_eq!(
        folder::record(&test.dir()).unwrap().unwrap().app.version,
        "1.0"
    );
    assert_eq!(test.siblings(), ["dev.example.hello"]);
}

#[test]
fn an_update_replaces_the_files_of_the_old_version() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    test.install("2.0", TWO).unwrap();
    assert_eq!(
        fs::read_to_string(test.dir().join("app.exe")).unwrap(),
        "two"
    );
    assert!(!test.dir().join("app/old").exists());
    assert_eq!(
        folder::record(&test.dir()).unwrap().unwrap().app.version,
        "2.0"
    );
    assert_eq!(test.siblings(), ["dev.example.hello"]);
}

#[test]
fn an_update_keeps_files_it_did_not_install() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    write(&test.dir(), &[("app/storage/notes.txt", "mine")]);
    test.install("2.0", TWO).unwrap();
    assert_eq!(
        fs::read_to_string(test.dir().join("app/storage/notes.txt")).unwrap(),
        "mine"
    );
}

#[test]
fn refuses_a_folder_that_belongs_to_something_else() {
    let test = Test::new();
    write(&test.dir(), &[("photo.jpg", "mine")]);
    let error = test.install("1.0", ONE).unwrap_err().to_string();
    assert!(error.contains("already contains other files"), "{error}");
    assert_eq!(names(&test.dir()), ["photo.jpg"]);
}

#[test]
#[cfg(windows)]
fn an_update_changes_nothing_while_the_application_runs() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    let running = File::open(test.dir().join("app.exe")).unwrap();
    let error = test.install("2.0", TWO).unwrap_err().to_string();
    drop(running);
    assert!(error.contains("Close Hello"), "{error}");
    assert_eq!(
        fs::read_to_string(test.dir().join("app.exe")).unwrap(),
        "one"
    );
    assert_eq!(test.siblings(), ["dev.example.hello"]);
}

#[test]
fn a_failed_update_leaves_the_old_version_in_place() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    // The uninstaller's name is taken, so this version cannot be completed.
    test.install("2.0", &[("app.exe", "two"), ("uninstall.exe", "")])
        .unwrap_err();
    assert_eq!(
        fs::read_to_string(test.dir().join("app/app.php")).unwrap(),
        "one"
    );
    assert_eq!(test.siblings(), ["dev.example.hello"]);
}

#[test]
fn failed_registration_restores_the_original_folder() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    write(&test.dir(), &[("notes", "personal")]);
    let setup = test.work.path().join("update.exe");
    let built = test.work.path().join("update");
    write(&built, TWO);
    package::write(&test.work.path().join("stub.exe"), &built, &app(), &setup).unwrap();
    let mut package = package::open(&setup).unwrap().unwrap();
    let result = folder::install_with(
        &setup,
        &mut package,
        &test.dir(),
        &mut |_, _| {},
        |previous| {
            assert_eq!(previous.unwrap().version, "1.0");
            assert_eq!(fs::read_to_string(test.dir().join("app.exe"))?, "two");
            anyhow::bail!("Registration denied")
        },
    );
    assert_eq!(result.unwrap_err().to_string(), "Registration denied");
    assert_eq!(
        fs::read_to_string(test.dir().join("app.exe")).unwrap(),
        "one"
    );
    assert_eq!(
        fs::read_to_string(test.dir().join("notes")).unwrap(),
        "personal"
    );
    assert_eq!(test.siblings(), ["dev.example.hello"]);
}

#[test]
fn an_update_continues_after_an_interrupted_one() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    write(&test.dir(), &[("app/storage/notes.txt", "mine")]);
    let beside = |suffix: &str| {
        test.work
            .path()
            .join(format!("programs/dev.example.hello{suffix}"))
    };
    fs::rename(test.dir(), beside(".surface-old")).unwrap();
    write(&beside(".surface-new"), &[("app.exe", "half")]);
    test.install("2.0", TWO).unwrap();
    assert_eq!(
        fs::read_to_string(test.dir().join("app/app.php")).unwrap(),
        "two"
    );
    assert_eq!(
        fs::read_to_string(test.dir().join("app/storage/notes.txt")).unwrap(),
        "mine"
    );
    assert_eq!(
        fs::read_to_string(beside(".surface-new/app.exe")).unwrap(),
        "half"
    );
}

#[test]
fn foreign_backup_survives_install_update_and_uninstall() {
    let test = Test::new();
    let backup = test.dir().with_extension("hello.surface-old");
    write(&backup, &[("notes", "private")]);
    assert!(test.install("1.0", ONE).is_err());
    assert_eq!(fs::read_to_string(backup.join("notes")).unwrap(), "private");
    fs::rename(&backup, backup.with_extension("saved")).unwrap();
    test.install("1.1", ONE).unwrap();
    fs::rename(backup.with_extension("saved"), &backup).unwrap();
    assert!(test.install("2.0", TWO).is_err());
    assert!(test.uninstall().is_err());
    assert_eq!(fs::read_to_string(backup.join("notes")).unwrap(), "private");
    assert_eq!(
        fs::read_to_string(test.dir().join("app.exe")).unwrap(),
        "one"
    );
}

#[test]
fn reject_another_app_in_the_target_or_backup() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    let path = test.dir().join("uninstall.json");
    let text = fs::read_to_string(&path)
        .unwrap()
        .replace(&app().id, "org.other.app");
    fs::write(path, text).unwrap();
    assert!(test.install("2.0", TWO).is_err());
    assert!(test.uninstall().is_err());
    let backup = test.dir().with_extension("hello.surface-old");
    fs::rename(test.dir(), &backup).unwrap();
    assert!(test.install("3.0", TWO).is_err());
    assert_eq!(fs::read_to_string(backup.join("app.exe")).unwrap(), "one");
}

#[test]
fn update_rolls_back_if_a_user_file_would_be_replaced() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    write(&test.dir(), &[("app/settings.json", "mine")]);
    let err = test
        .install(
            "2.0",
            &[("app.exe", "two"), ("app/settings.json", "default")],
        )
        .unwrap_err();
    assert!(err.to_string().contains("User file conflicts"));
    assert_eq!(
        fs::read_to_string(test.dir().join("app/settings.json")).unwrap(),
        "mine"
    );
    assert_eq!(
        fs::read_to_string(test.dir().join("app.exe")).unwrap(),
        "one"
    );
    assert_eq!(test.siblings(), ["dev.example.hello"]);
}

#[test]
#[cfg(unix)]
fn refuse_links_inside_the_installed_tree() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    std::os::unix::fs::symlink(test.work.path(), test.dir().join("link")).unwrap();
    assert!(test.install("2.0", TWO).is_err());
    assert!(test.uninstall().is_err());
    assert!(test.dir().join("app.exe").is_file());
}

#[test]
fn failed_unregistration_restores_the_uninstaller_and_user_data() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    write(&test.dir(), &[("notes", "personal")]);
    let error = folder::uninstall_with(&test.dir(), &test.work.path().join("trash"), |_| {
        anyhow::bail!("Registry denied")
    })
    .unwrap_err();
    assert_eq!(error.to_string(), "Registry denied");
    assert!(test.dir().join("uninstall.exe").is_file());
    assert_eq!(
        fs::read_to_string(test.dir().join("app.exe")).unwrap(),
        "one"
    );
    assert_eq!(
        fs::read_to_string(test.dir().join("notes")).unwrap(),
        "personal"
    );
    assert_eq!(test.siblings(), ["dev.example.hello"]);
    test.uninstall().unwrap();
    assert_eq!(
        fs::read_to_string(test.dir().join("notes")).unwrap(),
        "personal"
    );
}

#[test]
fn uninstalling_removes_the_folder() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    assert_eq!(test.uninstall().unwrap().app.name, "Hello");
    assert!(test.siblings().is_empty());
}

#[test]
fn uninstalling_keeps_files_it_did_not_install() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    write(&test.dir(), &[("app/storage/notes.txt", "mine")]);
    test.uninstall().unwrap();
    assert_eq!(
        fs::read_to_string(test.dir().join("app/storage/notes.txt")).unwrap(),
        "mine"
    );
    assert_eq!(names(&test.dir()), ["app", "uninstall.json"]);
    assert_eq!(names(&test.dir().join("app")), ["storage"]);
}

#[test]
#[cfg(windows)]
fn uninstalling_changes_nothing_while_the_application_runs() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    let before = names(&test.dir());
    let running = File::open(test.dir().join("app.exe")).unwrap();
    let error = test.uninstall().unwrap_err().to_string();
    drop(running);
    assert!(error.contains("Close Hello"), "{error}");
    assert_eq!(names(&test.dir()), before);
    test.uninstall().unwrap();
}

#[test]
fn uninstalling_refuses_a_folder_it_did_not_install() {
    let test = Test::new();
    write(&test.dir(), &[("photo.jpg", "mine")]);
    let error = test.uninstall().unwrap_err().to_string();
    assert!(error.contains("not installed"), "{error}");
    assert_eq!(names(&test.dir()), ["photo.jpg"]);
}

#[test]
fn installs_again_over_files_an_uninstall_kept() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    write(&test.dir(), &[("app/storage/notes.txt", "mine")]);
    test.uninstall().unwrap();
    test.install("2.0", TWO).unwrap();
    assert_eq!(
        fs::read_to_string(test.dir().join("app/app.php")).unwrap(),
        "two"
    );
    assert_eq!(
        fs::read_to_string(test.dir().join("app/storage/notes.txt")).unwrap(),
        "mine"
    );
}

#[test]
fn uninstalling_never_leaves_the_folder() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    write(&test.work.path().join("programs"), &[("other.txt", "mine")]);
    let path = test.dir().join("uninstall.json");
    fs::write(
        &path,
        fs::read_to_string(&path)
            .unwrap()
            .replace("app/old/gone.php", "../other.txt"),
    )
    .unwrap();
    let error = test.uninstall().unwrap_err().to_string();
    assert!(error.contains("Unsafe path"), "{error}");
    assert!(test.work.path().join("programs/other.txt").exists());
}

#[test]
#[cfg(windows)]
fn waits_for_files_windows_releases_shortly_after_the_application_closed() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    let release_later = || {
        let file = File::open(test.dir().join("app.exe")).unwrap();
        std::thread::spawn(move || {
            std::thread::sleep(std::time::Duration::from_millis(1500));
            drop(file);
        })
    };
    release_later();
    test.install("2.0", TWO).unwrap();
    release_later();
    test.uninstall().unwrap();
}

#[test]
fn uninstalling_does_not_keep_empty_folders() {
    let test = Test::new();
    test.install("1.0", ONE).unwrap();
    fs::create_dir_all(test.dir().join("app/storage/cache")).unwrap();
    test.uninstall().unwrap();
    assert!(test.siblings().is_empty());
}
