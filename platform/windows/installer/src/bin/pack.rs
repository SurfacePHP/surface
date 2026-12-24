//! Turns a folder that `surface build` made into one setup program.

use anyhow::{Context, Result, bail};
use installer::package::{self, App};
use std::{env, fs, path::Path, process::ExitCode};

fn main() -> ExitCode {
    match pack() {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("surface-pack: {error:#}");
            ExitCode::FAILURE
        }
    }
}

fn pack() -> Result<()> {
    let args: Vec<String> = env::args().skip(1).collect();
    let (stub, folder, output, version, publisher) = match args.as_slice() {
        [stub, folder, output, version] => (stub, folder, output, version, None),
        [stub, folder, output, version, publisher] => {
            (stub, folder, output, version, Some(publisher.clone()))
        }
        _ => bail!(
            "Usage: surface-pack <surface-setup.exe> <application folder> <output> <version> [publisher]"
        ),
    };
    let folder = Path::new(folder);
    let read = |name: &str| -> Result<String> {
        let text =
            fs::read_to_string(folder.join(name)).with_context(|| format!("Cannot read {name}"))?;
        // Windows PowerShell starts UTF-8 files with a byte order mark.
        Ok(text.trim_start_matches('\u{feff}').trim().to_owned())
    };
    let app = App {
        id: read("app-id")?,
        name: read("app-name")?,
        version: version.clone(),
        publisher,
        runtime: None,
    };
    package::write(stub.as_ref(), folder, &app, output.as_ref())
}
