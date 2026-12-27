#![cfg(windows)]
mod common;
use common::app;
use installer::system::{Places, has_runtime};
use std::{path::PathBuf, process::Command};
use tempfile::TempDir;
use windows_registry::CURRENT_USER;

struct Test {
    _work: TempDir,
    places: Places,
    dir: PathBuf,
}

impl Test {
    fn new(name: &str) -> Self {
        let work = TempDir::new().unwrap();
        let folder = |name: &str| {
            let path = work.path().join(name);
            std::fs::create_dir(&path).unwrap();
            path
        };
        let dir = folder("عربي app");
        std::fs::write(dir.join("app.exe"), vec![0; 3000]).unwrap();
        let places = Places {
            installations: work.path().into(),
            start_menu: folder("start"),
            desktop: folder("desktop"),
            registry: format!(
                "Software\\SurfacePHP installer tests\\{name}-{}",
                std::process::id()
            ),
        };
        Self {
            _work: work,
            places,
            dir,
        }
    }

    fn value(&self, name: &str) -> String {
        let key = format!("{}\\{}", self.places.registry, app().id);
        CURRENT_USER.open(key).unwrap().get_string(name).unwrap()
    }
}

impl Drop for Test {
    fn drop(&mut self) {
        let _ = CURRENT_USER.remove_tree(&self.places.registry);
        // Only succeeds for the last test, when nothing is left in it.
        if let Ok(tests) = CURRENT_USER.open("Software\\SurfacePHP installer tests")
            && tests.keys().is_ok_and(|mut keys| keys.next().is_none())
        {
            let _ = CURRENT_USER.remove_tree("Software\\SurfacePHP installer tests");
        }
    }
}

#[test]
fn lists_the_application_with_its_uninstaller() {
    let test = Test::new("list");
    test.places
        .register(&app(), None, &test.dir, false)
        .unwrap();
    let uninstaller = test.dir.join("uninstall.exe");
    assert_eq!(test.value("DisplayName"), "Hello");
    assert_eq!(test.value("DisplayVersion"), "1.2.3");
    assert_eq!(test.value("Publisher"), "Example");
    assert_eq!(test.value("InstallLocation"), test.dir.to_str().unwrap());
    assert_eq!(
        test.value("UninstallString"),
        format!("\"{}\"", uninstaller.display())
    );
    assert_eq!(
        test.value("QuietUninstallString"),
        format!("\"{}\" --silent", uninstaller.display())
    );
}

#[test]
fn the_start_menu_shortcut_opens_the_application() {
    let test = Test::new("shortcut");
    test.places
        .register(&app(), None, &test.dir, false)
        .unwrap();
    let output = Command::new("powershell")
        .args(["-NoProfile", "-Command", "[Console]::OutputEncoding = [Text.Encoding]::UTF8; $s = (New-Object -ComObject Shell.Application).NameSpace($env:LINK).ParseName('Hello.lnk').GetLink; $s.Path; $s.WorkingDirectory"])
        .env("LINK", &test.places.start_menu)
        .output()
        .unwrap();
    let text = String::from_utf8(output.stdout).unwrap();
    // Compared as files: Windows spells a path in two ways when a folder also has a short name,
    // as the temporary folder of a user with a long name does.
    let opened: Vec<_> = text
        .lines()
        .map(|line| PathBuf::from(line).canonicalize().expect(line))
        .collect();
    assert_eq!(
        opened,
        [
            test.dir.join("app.exe").canonicalize().unwrap(),
            test.dir.canonicalize().unwrap()
        ]
    );
}

#[test]
fn a_desktop_shortcut_is_made_only_when_asked_for_and_then_kept() {
    let test = Test::new("desktop");
    let shortcut = test.places.desktop.join("Hello.lnk");
    test.places
        .register(&app(), None, &test.dir, false)
        .unwrap();
    assert!(!shortcut.exists());
    test.places
        .register(&app(), Some(&app()), &test.dir, true)
        .unwrap();
    assert!(shortcut.exists());
    test.places
        .register(&app(), Some(&app()), &test.dir, false)
        .unwrap();
    assert!(shortcut.exists());
}

#[test]
fn an_update_with_a_new_name_renames_the_shortcuts() {
    let test = Test::new("rename");
    test.places.register(&app(), None, &test.dir, true).unwrap();
    let mut renamed = app();
    renamed.name = "Goodbye".into();
    test.places
        .register(&renamed, Some(&app()), &test.dir, false)
        .unwrap();
    for folder in [&test.places.start_menu, &test.places.desktop] {
        assert!(folder.join("Goodbye.lnk").exists());
        assert!(!folder.join("Hello.lnk").exists());
    }
    assert_eq!(test.value("DisplayName"), "Goodbye");
}

#[test]
fn a_rename_cannot_replace_a_foreign_desktop_shortcut() {
    let test = Test::new("conflict");
    test.places.register(&app(), None, &test.dir, true).unwrap();
    let mut renamed = app();
    renamed.name = "Goodbye".into();
    let link = test.places.desktop.join("Goodbye.lnk");
    std::fs::write(&link, b"mine").unwrap();
    assert!(
        test.places
            .register(&renamed, Some(&app()), &test.dir, false)
            .is_err()
    );
    assert_eq!(test.value("DisplayName"), "Hello");
    assert_eq!(std::fs::read(&link).unwrap(), b"mine");
    for folder in [&test.places.start_menu, &test.places.desktop] {
        assert!(folder.join("Hello.lnk").exists());
    }
}

#[test]
fn unregistering_removes_the_entry_and_shortcuts() {
    let test = Test::new("remove");
    test.places.register(&app(), None, &test.dir, true).unwrap();
    assert!(
        test.places
            .unregister_from(&app(), &test.dir.join("other"))
            .is_err()
    );
    assert_eq!(test.value("DisplayName"), "Hello");
    test.places.unregister_from(&app(), &test.dir).unwrap();
    assert!(!test.places.start_menu.join("Hello.lnk").exists());
    assert!(!test.places.desktop.join("Hello.lnk").exists());
    assert!(
        CURRENT_USER
            .open(format!("{}\\{}", test.places.registry, app().id))
            .is_err()
    );
    // Already gone is fine, so an interrupted uninstall can be repeated.
    test.places.unregister_from(&app(), &test.dir).unwrap();
}

#[test]
fn unrelated_shortcuts_survive_registration_and_uninstall() {
    let test = Test::new("foreign");
    let link = test.places.start_menu.join("Hello.lnk");
    std::fs::write(&link, b"other").unwrap();
    assert!(
        test.places
            .register(&app(), None, &test.dir, false)
            .is_err()
    );
    assert_eq!(std::fs::read(&link).unwrap(), b"other");
    std::fs::remove_file(&link).unwrap();
    test.places.register(&app(), None, &test.dir, true).unwrap();
    std::fs::write(&link, b"replaced").unwrap();
    test.places.unregister_from(&app(), &test.dir).unwrap();
    assert_eq!(std::fs::read(&link).unwrap(), b"replaced");
}

#[test]
fn needs_the_same_or_a_newer_visual_cpp_runtime() {
    assert!(has_runtime(None, None));
    assert!(has_runtime(Some((14, 44)), Some((14, 44))));
    assert!(has_runtime(Some((14, 44)), Some((14, 50))));
    assert!(!has_runtime(Some((14, 44)), Some((14, 38))));
    assert!(!has_runtime(Some((14, 44)), None));
}
