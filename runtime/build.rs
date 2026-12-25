use std::{env, fs, path::PathBuf, process::Command};

fn main() {
    println!("cargo:rerun-if-env-changed=SURFACE_PACK_RELR");
    if env::var("CARGO_CFG_TARGET_OS").as_deref() == Ok("linux")
        && env::var("SURFACE_PACK_RELR").as_deref() == Ok("1")
    {
        // Opt in only for a Linux SDK already requiring a RELR-capable loader.
        println!("cargo:rustc-link-arg-bins=-Wl,-z,pack-relative-relocs");
    }
    if env::var("CARGO_CFG_TARGET_OS").as_deref() == Ok("android") {
        assert!(
            env::var_os("PHP_CONFIG").is_some() && env::var_os("PHP_LIB_DIR").is_some(),
            "Android builds require ABI-specific PHP_CONFIG and PHP_LIB_DIR"
        );
        println!("cargo:rustc-link-lib=dylib=log");
    }
    let mut build = cc::Build::new();
    if env::var("CARGO_CFG_TARGET_OS").as_deref() == Ok("ios") {
        println!("cargo:rerun-if-changed=runtime/ios_screen.m");
        cc::Build::new().file("runtime/ios_screen.m").flag("-fobjc-arc").flag("-fblocks").compile("surface_ios_screen");
    }
    build.file("runtime/php_bridge.c");
    if env::var("CARGO_CFG_TARGET_OS").as_deref() == Ok("android") {
        build.file("runtime/android_plugins.c");
    }
    if matches!(env::var("CARGO_CFG_TARGET_OS").as_deref(), Ok("ios" | "tvos")) {
        println!("cargo:rerun-if-env-changed=SURFACE_APPLE_PLUGIN_REGISTRY");
        let registry = if let Some(path) = env::var_os("SURFACE_APPLE_PLUGIN_REGISTRY") {
            let path = PathBuf::from(path);
            println!("cargo:rerun-if-changed={}", path.display());
            path
        } else {
            let generator = "platform/apple/plugins/generate-registry.php";
            println!("cargo:rerun-if-changed={generator}");
            let generated = Command::new("php")
                .arg(generator)
                .output()
                .expect("PHP is required to generate the empty Apple plugin registry");
            assert!(generated.status.success(), "Apple plugin registry generation failed");
            let path = PathBuf::from(env::var_os("OUT_DIR").unwrap()).join("apple_plugin_registry.c");
            fs::write(&path, generated.stdout).expect("Could not write Apple plugin registry");
            path
        };
        build.file(registry);
        println!("cargo:rerun-if-env-changed=SURFACE_APPLE_PLUGIN_LIB_DIR");
        if let Some(directory) = env::var_os("SURFACE_APPLE_PLUGIN_LIB_DIR") {
            let directory = PathBuf::from(directory);
            println!("cargo:rerun-if-changed={}", directory.join("libsurface_apple_plugins.a").display());
            println!("cargo:rustc-link-search=native={}", directory.display());
        }
    }
    if let Some(includes) = env::var_os("PHP_INCLUDE_DIRS") {
        for path in env::split_paths(&includes) {
            build.include(path);
        }
    } else {
        let config = env::var("PHP_CONFIG").unwrap_or_else(|_| "php-config".into());
        let includes = Command::new(&config)
            .arg("--includes")
            .output()
            .expect("php-config or PHP_INCLUDE_DIRS is required to build SurfacePHP");
        assert!(includes.status.success(), "php-config --includes failed");
        for flag in String::from_utf8(includes.stdout)
            .unwrap()
            .split_whitespace()
        {
            if let Some(path) = flag.strip_prefix("-I") {
                build.include(path);
            }
        }
    }
    build.compile("surface_php_bridge");

    if let Ok(path) = env::var("PHP_LIB_DIR") {
        println!("cargo:rustc-link-search=native={path}");
    }
    let kind = env::var("PHP_LINK_KIND").unwrap_or_else(|_| "dylib".into());
    assert!(
        matches!(kind.as_str(), "static" | "dylib"),
        "Invalid PHP_LINK_KIND"
    );
    let name = env::var("PHP_LINK_NAME").unwrap_or_else(|_| "php".into());
    println!("cargo:rustc-link-lib={kind}={name}");
    println!("cargo:rerun-if-env-changed=SURFACE_APPLE_WEAK_FRAMEWORKS");
    if let Ok(names) = env::var("SURFACE_APPLE_WEAK_FRAMEWORKS") {
        for name in names.split_whitespace() {
            println!("cargo:rustc-link-arg=-Wl,-weak_framework,{name}");
        }
    }
    println!("cargo:rerun-if-env-changed=SURFACE_APPLE_FRAMEWORKS");
    if let Ok(path) = env::var("SURFACE_APPLE_FRAMEWORKS") {
        println!("cargo:rerun-if-env-changed=SURFACE_APPLE_SWIFT_LIBS");
        let swift = env::var("SURFACE_APPLE_SWIFT_LIBS").expect("Missing Swift library path");
        let sdk = env::var("SDKROOT").expect("Missing Apple SDK");
        println!("cargo:rustc-link-search=native={swift}");
        println!("cargo:rustc-link-search=native={sdk}/usr/lib/swift");
        println!("cargo:rustc-link-search=framework={path}");
        println!("cargo:rustc-link-arg=-ObjC");
    }
    if let Ok(libs) = env::var("PHP_LINK_LIBS") {
        for library in libs.split_whitespace() {
            println!("cargo:rustc-link-lib={library}");
        }
    }
    println!("cargo:rerun-if-env-changed=PHP_CONFIG");
    println!("cargo:rerun-if-env-changed=PHP_LIB_DIR");
    println!("cargo:rerun-if-env-changed=PHP_INCLUDE_DIRS");
    println!("cargo:rerun-if-env-changed=PHP_LINK_KIND");
    println!("cargo:rerun-if-env-changed=PHP_LINK_NAME");
    println!("cargo:rerun-if-env-changed=PHP_LINK_LIBS");
    println!("cargo:rerun-if-changed=runtime/php_bridge.c");
    println!("cargo:rerun-if-changed=runtime/android_plugins.c");
}
