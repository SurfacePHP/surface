use embed_manifest::{embed_manifest, new_manifest};

fn main() {
    println!("cargo:rerun-if-changed=build.rs");
    if std::env::var_os("CARGO_CFG_WINDOWS").is_some() {
        // Current dialogs, sharp text, and no administrator prompt for a program called "setup".
        embed_manifest(new_manifest("SurfacePHP.Setup")).expect("Cannot embed the manifest");
    }
}
