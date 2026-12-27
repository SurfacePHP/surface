//! Packs a built SurfacePHP application into a single Windows setup program.
pub mod folder;
pub mod package;
#[cfg(windows)]
pub mod system;
