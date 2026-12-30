use anyhow::{Context, Result, ensure};
use std::{
    collections::BTreeMap,
    env, fs,
    path::{Component, Path, PathBuf},
    process::Command,
};

include!(concat!(env!("OUT_DIR"), "/modules.rs"));

const MIN_SDK: u32 = 33;
struct Sdk {
    build_tools: PathBuf,
    root: PathBuf,
}
impl Sdk {
    fn tool(&self, name: &str) -> PathBuf {
        self.build_tools.join(name)
    }
    fn android_jar(&self, level: u32) -> Result<PathBuf> {
        Ok(self
            .root
            .join(format!("platforms/android-{level}/android.jar")))
    }
}
struct Apk<'a> {
    libraries: &'a [libraries::Library],
    library_cache: &'a Path,
    package: &'a str,
    min_sdk: u32,
    target_sdk: u32,
    manifest_placeholders: Option<&'a BTreeMap<String, String>>,
    features: &'a [package::AndroidFeature],
    application: &'a [String],
    queries: &'a [String],
    dev: bool,
}
fn hex(bytes: &[u8]) -> String {
    bytes.iter().map(|b| format!("{b:02x}")).collect()
}
fn java_tool(name: &str) -> PathBuf {
    name.into()
}
fn xml_attribute(value: &str) -> String {
    quick_xml::escape::escape(value)
        .replace('\n', "&#10;")
        .replace('\r', "&#13;")
        .replace('\t', "&#9;")
}
mod ui {
    pub fn warn(message: String) {
        eprintln!("{message}");
    }
    pub use warn as note;
}
// Adapter for nsh-cli's manifest merger. Surface stages app and plugin
// permissions in AndroidManifest.xml before the AAR merge. Their attributes
// stay in that manifest; the merger only needs the names for precedence.
mod package {
    pub struct AndroidFeature {
        pub name: String,
        pub required: bool,
        pub owner: Option<String>,
    }

    #[derive(Default)]
    pub struct AndroidPermission {
        pub name: String,
        pub max_sdk_version: Option<u32>,
        pub uses_permission_flags: Option<String>,
    }

    pub fn describe_android_permission_flags(flags: Option<&str>) -> String {
        flags.map_or_else(|| "none".into(), |value| format!("`{value}`"))
    }
}

fn fixed_permissions(_: &Apk) -> Vec<package::AndroidPermission> {
    fs::read_to_string("permissions.txt")
        .expect("Missing permissions.txt")
        .lines()
        .map(|name| package::AndroidPermission {
            name: name.to_owned(),
            ..Default::default()
        })
        .collect()
}
// Surface plugins do not supply extra permissions via Cargo metadata.
fn crate_permissions<'a>(_: &'a Apk<'a>) -> Vec<(&'a package::AndroidPermission, &'a str)> {
    Vec::new()
}
// Unlike the NSH host, Surface doesn't predeclare an AndroidX receiver permission.
fn receiver_permission(_: &str) -> String {
    String::new()
}

fn write_unique(path: &Path, bytes: &[u8]) -> Result<()> {
    ensure!(
        path.components().all(|c| matches!(c, Component::Normal(_))),
        "Invalid path: {path:?}"
    );
    fs::create_dir_all(path.parent().unwrap())?;
    ensure!(!path.exists(), "Duplicate package file: {path:?}");
    fs::write(path, bytes)?;
    Ok(())
}

// Reuse the verified runtime's compressed bytes across project builds. Copy
// only these four entries; application assets, DEX and signatures are per APK.
fn copy_runtime(source: &Path, destination: &Path, append: bool) -> Result<()> {
    let mut input = zip::ZipArchive::new(fs::File::open(source)?)?;
    let path = if append {
        ensure!(input.len() == 4, "Unexpected runtime archive contents");
        destination.with_extension("runtime.tmp")
    } else {
        destination.to_owned()
    };
    let mut output = zip::ZipWriter::new(fs::File::create_new(&path)?);
    if append {
        // new_append rewrites central flags and required versions while
        // keeping aapt/libzip's local headers. libzip CHECKCONS rejects that
        // mismatch. Write both headers together, reusing compressed data.
        let mut project = zip::ZipArchive::new(fs::File::open(destination)?)?;
        for index in 0..project.len() {
            output.raw_copy_file(project.by_index(index)?)?;
        }
    }
    for abi in ["arm64-v8a", "x86_64"] {
        for name in ["libnsh.so", "libphp.so"] {
            let path = format!("lib/{abi}/{name}");
            let file = input.by_name(&path).with_context(|| path.clone())?;
            ensure!(
                file.is_file() && file.size() > 0 && file.name_raw() == path.as_bytes(),
                "Invalid runtime entry {path}"
            );
            output.raw_copy_file(file)?;
        }
    }
    output.finish()?;
    if append {
        fs::rename(path, destination)?;
    }
    Ok(())
}

fn main() -> Result<()> {
    let mut args = env::args_os().skip(1);
    let root = PathBuf::from(args.next().context("Missing Android SDK")?);
    if root == Path::new("--export-runtime") || root == Path::new("--append-runtime") {
        let input = PathBuf::from(args.next().context("Missing runtime source")?);
        let output = PathBuf::from(args.next().context("Missing output path")?);
        ensure!(args.next().is_none(), "Unexpected runtime copy arguments");
        return copy_runtime(&input, &output, root == Path::new("--append-runtime"));
    }
    let sdk = Sdk {
        build_tools: root.join("build-tools/36.0.0"),
        root,
    };
    let cache = PathBuf::from(args.next().context("Missing library cache")?);
    let libraries: Vec<_> = args
        .map(|p| libraries::Library::from(PathBuf::from(p)))
        .collect();
    let package = fs::read_to_string("application-id")?;
    let apk = Apk {
        libraries: &libraries,
        library_cache: &cache,
        package: &package,
        min_sdk: MIN_SDK,
        target_sdk: 36,
        dev: false,
        manifest_placeholders: Some(&BTreeMap::new()),
        // prepare-app.php already writes Surface's uses-feature declarations.
        features: &[],
        queries: &[],
        application: &[],
    };
    let work = Path::new("nsh-work");
    fs::create_dir_all(work)?;
    fs::create_dir_all(&cache)?;
    let mut contents = libraries::prepare(&apk, work)?;
    let manifest = fs::read_to_string("AndroidManifest.xml")?;
    let mut merged = manifest;
    for (close, extra) in [
        ("</queries>", &contents.manifest.queries),
        ("</application>", &contents.manifest.application),
        ("</manifest>", &contents.manifest.top),
    ] {
        let at = merged
            .rfind(close)
            .with_context(|| format!("Missing {close}"))?;
        merged.insert_str(at, extra);
    }
    fs::write("AndroidManifest.xml", merged)?;
    fs::create_dir_all("res")?;
    libraries::compile_res(&sdk, &apk, &mut contents, Path::new("res"))?;
    let mut own = vec![];
    if fs::read_dir("res")?.next().is_some() {
        ensure!(
            Command::new(sdk.tool("aapt2"))
                .args(["compile", "--dir", "res", "-o", "own.zip"])
                .status()?
                .success(),
            "Resource compilation failed"
        );
        own.push(PathBuf::from("own.zip"));
    }
    let symbols = Path::new("R.txt");
    let status = Command::new(sdk.tool("aapt2"))
        .args(["link", "--manifest", "AndroidManifest.xml", "-I"])
        .arg(sdk.android_jar(apk.target_sdk)?)
        .args(["-o", "unaligned.apk", "--output-text-symbols"])
        .arg(symbols)
        .args(library_resources::link_inputs(&own, &contents.res))
        .status()?;
    ensure!(status.success(), "aapt2 link failed");
    libraries::dex(&sdk, &apk, work, &mut contents, Some(symbols))?;
    for (i, dex) in contents.dex.iter().enumerate() {
        let suffix = if i == 0 {
            String::new()
        } else {
            (i + 1).to_string()
        };
        fs::copy(dex, format!("dex/classes{suffix}.dex"))?;
    }
    let mut stored = Vec::new();
    for (path, bytes) in contents.assets {
        if libraries::stored_asset(&path) {
            ensure!(!path.contains(['\r', '\n']), "Invalid asset name");
            stored.push(format!("assets/{path}"));
        }
        write_unique(&Path::new("assets").join(path), &bytes)?;
    }
    fs::write("stored-assets.txt", stored.join("\n"))?;
    for (path, bytes) in contents.resources {
        write_unique(&Path::new("java-resources").join(path), &bytes)?;
    }
    for dir in fs::read_dir("lib")? {
        let dir = dir?;
        for (name, bytes) in
            libraries::native_for(&contents.native, &dir.file_name().to_string_lossy())?
        {
            write_unique(&dir.path().join(name), bytes)?;
        }
    }
    Ok(())
}
