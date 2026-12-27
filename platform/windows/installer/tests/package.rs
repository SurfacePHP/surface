mod common;
use common::{app, stub, write};
use installer::package;
use std::{fs, path::PathBuf};
use tempfile::TempDir;

const FILES: &[(&str, &str)] = &[
    ("app.exe", "program"),
    ("app/app.php", "<?php"),
    ("app/lang/عربي.txt", "مرحبا"),
];

fn setup() -> (TempDir, PathBuf) {
    let work = TempDir::new().unwrap();
    stub(&work.path().join("stub.exe"));
    write(&work.path().join("built"), FILES);
    let output = work.path().join("Setup.exe");
    package::write(
        &work.path().join("stub.exe"),
        &work.path().join("built"),
        &app(),
        &output,
    )
    .unwrap();
    (work, output)
}

#[test]
fn extracts_the_files_that_were_packed() {
    let (work, output) = setup();
    let to = work.path().join("out");
    let mut package = package::open(&output).unwrap().unwrap();
    let mut files = package.extract(&to, &mut |_, _| {}).unwrap();
    files.sort();
    assert_eq!(package.app, app());
    assert_eq!(files, ["app.exe", "app/app.php", "app/lang/عربي.txt"]);
    for (name, text) in FILES {
        assert_eq!(fs::read_to_string(to.join(name)).unwrap(), *text);
    }
}

#[test]
fn reports_progress_up_to_the_total_size() {
    let (work, output) = setup();
    let mut seen = vec![];
    let mut package = package::open(&output).unwrap().unwrap();
    package
        .extract(&work.path().join("out"), &mut |done, total| {
            seen.push((done, total))
        })
        .unwrap();
    let total = FILES.iter().map(|(_, text)| text.len() as u64).sum();
    assert_eq!(seen.last(), Some(&(total, total)));
    assert!(seen.is_sorted());
}

#[test]
fn opens_after_a_signature_is_appended() {
    let (work, output) = setup();
    let mut bytes = fs::read(&output).unwrap();
    bytes.extend([0xAB; 4096]);
    fs::write(&output, bytes).unwrap();
    let mut package = package::open(&output).unwrap().unwrap();
    assert_eq!(
        package
            .extract(&work.path().join("out"), &mut |_, _| {})
            .unwrap()
            .len(),
        3
    );
}

#[test]
fn a_program_without_a_package_opens_as_none() {
    let work = TempDir::new().unwrap();
    let path = work.path().join("stub.exe");
    stub(&path);
    assert!(package::open(&path).unwrap().is_none());
}

#[test]
fn packing_a_packed_program_replaces_its_package() {
    let (work, output) = setup();
    let second = work.path().join("Second.exe");
    package::write(&output, &work.path().join("built"), &app(), &second).unwrap();
    assert_eq!(fs::read(&output).unwrap(), fs::read(&second).unwrap());
}

#[test]
fn rejects_a_damaged_package() {
    let (_work, output) = setup();
    let mut bytes = fs::read(&output).unwrap();
    let last = bytes.len() - 30;
    bytes[last] ^= 1;
    fs::write(&output, bytes).unwrap();
    let error = package::open(&output).err().unwrap().to_string();
    assert!(error.contains("damaged"), "{error}");
}

#[test]
fn rejects_an_incomplete_download() {
    let (_work, output) = setup();
    let bytes = fs::read(&output).unwrap();
    fs::write(&output, &bytes[..bytes.len() - 100]).unwrap();
    let error = package::open(&output).err().unwrap().to_string();
    assert!(error.contains("damaged"), "{error}");
}

#[test]
fn rejects_a_folder_without_the_application() {
    let work = TempDir::new().unwrap();
    stub(&work.path().join("stub.exe"));
    write(&work.path().join("built"), &[("readme.txt", "")]);
    let output = work.path().join("Setup.exe");
    let error = package::write(
        &work.path().join("stub.exe"),
        &work.path().join("built"),
        &app(),
        &output,
    )
    .unwrap_err()
    .to_string();
    assert!(error.contains("app.exe"), "{error}");
    assert!(!output.exists());
}

#[test]
fn rejects_details_that_are_unsafe_in_paths() {
    let work = TempDir::new().unwrap();
    stub(&work.path().join("stub.exe"));
    write(&work.path().join("built"), FILES);
    for (id, name, version) in [
        ("", "Hello", "1.0"),
        ("..", "Hello", "1.0"),
        ("a/b", "Hello", "1.0"),
        ("a\\b", "Hello", "1.0"),
        ("dev.example.", "Hello", "1.0"),
        ("dev.example", "", "1.0"),
        ("dev.example", "a:b", "1.0"),
        ("dev.example", "..", "1.0"),
        ("dev.example", "Hello ", "1.0"),
        ("dev.example", "Hello", ""),
        ("dev.example", "Hello", "1\n2"),
    ] {
        let mut details = app();
        (details.id, details.name, details.version) = (id.into(), name.into(), version.into());
        let output = work.path().join("Setup.exe");
        let result = package::write(
            &work.path().join("stub.exe"),
            &work.path().join("built"),
            &details,
            &output,
        );
        let error = result
            .expect_err(&format!("accepted {details:?}"))
            .to_string();
        assert!(error.starts_with("Invalid application"), "{error}");
    }
}

#[test]
fn only_plain_relative_paths_are_safe() {
    assert!(package::relative(&"я".repeat(255)).is_ok());
    assert!(package::relative(&"😀".repeat(128)).is_err());
    assert_eq!(
        package::relative("app/app.php").unwrap(),
        PathBuf::from("app").join("app.php")
    );
    for path in [
        "",
        "../x",
        "a/../../x",
        "/x",
        "C:/x",
        "C:x",
        "\\\\server\\x",
        "a\\..\\x",
        "a:stream",
        "app/COM¹.txt",
        "app/lpt²",
        "./x",
    ] {
        assert!(package::relative(path).is_err(), "accepted {path}");
    }
}

#[test]
fn records_the_visual_cpp_runtime_php_was_built_with() {
    let work = TempDir::new().unwrap();
    let path = |name: &str| work.path().join(name);
    stub(&path("stub.exe"));
    write(&path("built"), FILES);
    stub(&path("built/php8.dll"));
    let mut bytes = fs::read(path("built/php8.dll")).unwrap();
    bytes[0x80 + 26..0x80 + 28].copy_from_slice(&[14, 44]);
    fs::write(path("built/php8.dll"), bytes).unwrap();
    package::write(
        &path("stub.exe"),
        &path("built"),
        &app(),
        &path("Setup.exe"),
    )
    .unwrap();
    assert_eq!(
        package::open(&path("Setup.exe"))
            .unwrap()
            .unwrap()
            .app
            .runtime,
        Some((14, 44))
    );
}

#[test]
fn keeps_empty_folders() {
    let work = TempDir::new().unwrap();
    let path = |name: &str| work.path().join(name);
    stub(&path("stub.exe"));
    write(&path("built"), FILES);
    fs::create_dir_all(path("built/app/storage/cache")).unwrap();
    package::write(
        &path("stub.exe"),
        &path("built"),
        &app(),
        &path("Setup.exe"),
    )
    .unwrap();
    let mut package = package::open(&path("Setup.exe")).unwrap().unwrap();
    let files = package.extract(&path("out"), &mut |_, _| {}).unwrap();
    assert!(path("out/app/storage/cache").is_dir());
    assert_eq!(files.len(), FILES.len(), "only files are recorded");
}
