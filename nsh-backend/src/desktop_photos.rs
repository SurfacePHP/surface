//! NSH's Linux and Windows pickers normally return the original bytes. For
//! compatible photos, use its native path dialog and apply the NSH image
//! policy on a worker before passing any base64 data to PHP.
use image::{
    codecs::{jpeg::JpegEncoder, png::PngEncoder},
    imageops::FilterType,
    DynamicImage, ImageDecoder, ImageFormat, ImageReader, Limits,
};
use nsh_core::{
    element as e,
    file_dialog::FileFilter,
    geometry::{DevicePixels, Size},
    picker::{self, Encoding, PickRequest, PickedFile},
    ImageData,
};
use serde_json::Value;
use std::{
    fs::OpenOptions,
    io::{Cursor, Read},
    path::{Path, PathBuf},
};

const PHOTO_BYTES: u64 = 16 * 1024 * 1024;
const READ_BUDGET: u64 = 64 * 1024 * 1024;
const PIXEL_BUDGET: u64 = 24_000_000;

pub(super) async fn select(request: PickRequest) -> Result<Value, String> {
    let dialog = e::file_dialog().filter(FileFilter::new(
        "Images",
        picker::dialog_extensions(&request).iter().copied(),
    ));
    let paths = if request.multiple() {
        dialog.open_files().await?
    } else {
        dialog.open_file().await?.into_iter().collect()
    };
    e::blocking(move || prepare(paths, request))
        .await
        .map_err(|_| "Image processing was interrupted".to_owned())?
}

fn prepare(paths: Vec<PathBuf>, request: PickRequest) -> Result<Value, String> {
    let mut remaining = READ_BUDGET;
    let mut output = PHOTO_BYTES;
    let mut values = Vec::new();
    for path in paths.iter().take(request.limit as usize) {
        let mut item = read(path, &request, &mut remaining).map_err(|reason| reason.to_string())?;
        let len = item.data.bytes().len() as u64;
        if len > output {
            let modified = item.last_modified;
            item = PickedFile::too_large(item.name, item.mime, len);
            item.last_modified = modified;
        } else {
            output -= len;
        }
        values.push(super::picked(item));
    }
    Ok(Value::Array(values))
}

fn read(
    path: &Path,
    request: &PickRequest,
    remaining: &mut u64,
) -> Result<PickedFile, &'static str> {
    const UNREADABLE: &str = "Cannot read the selected image";
    let mut options = OpenOptions::new();
    options.read(true);
    #[cfg(target_os = "linux")]
    {
        use std::os::unix::fs::OpenOptionsExt;
        options.custom_flags(libc::O_NONBLOCK);
    }
    let file = options.open(path).map_err(|_| UNREADABLE)?;
    let metadata = file.metadata().map_err(|_| UNREADABLE)?;
    if !metadata.is_file() {
        return Err(UNREADABLE);
    }
    let name = path.file_name().ok_or(UNREADABLE)?.to_string_lossy();
    let limit = PHOTO_BYTES.min(*remaining);
    let mut item = if metadata.len() > limit {
        PickedFile::too_large(name, "", metadata.len())
    } else {
        let mut bytes = Vec::with_capacity(metadata.len() as usize);
        file.take(limit + 1)
            .read_to_end(&mut bytes)
            .map_err(|_| UNREADABLE)?;
        if bytes.len() as u64 != metadata.len() {
            return Err("Image changed during selection");
        }
        *remaining -= metadata.len();
        decode(&name, bytes, request)?
    };
    item.last_modified = metadata.modified().ok();
    Ok(item)
}

fn decode(name: &str, bytes: Vec<u8>, request: &PickRequest) -> Result<PickedFile, &'static str> {
    const BAD: &str = "Invalid or unsupported image";
    let format = image::guess_format(&bytes).map_err(|_| BAD)?;
    if !matches!(
        format,
        ImageFormat::Png | ImageFormat::Jpeg | ImageFormat::Gif | ImageFormat::WebP
    ) {
        return Err(BAD);
    }
    let mut reader = ImageReader::with_format(Cursor::new(&bytes), format);
    let mut limits = Limits::default();
    limits.max_image_width = Some(16384);
    limits.max_image_height = Some(16384);
    limits.max_alloc = Some(128 * 1024 * 1024);
    reader.limits(limits);
    let mut decoder = reader.into_decoder().map_err(|_| BAD)?;
    let (width, height) = decoder.dimensions();
    if width == 0 || height == 0 || u64::from(width) * u64::from(height) > PIXEL_BUDGET {
        return Err("Invalid or oversized image dimensions");
    }
    let orientation = decoder.orientation().map_err(|_| BAD)?;
    let mut photo = DynamicImage::from_decoder(decoder).map_err(|_| BAD)?;
    photo.apply_orientation(orientation);
    let size = Size::new(
        DevicePixels(photo.width() as i32),
        DevicePixels(photo.height() as i32),
    );
    let desired = request.scaled_size(size);
    if desired != size {
        photo = photo.resize_exact(
            desired.width.0 as u32,
            desired.height.0 as u32,
            FilterType::Triangle,
        );
    }
    let mime = format.to_mime_type();
    let mut encoded = Vec::new();
    let (mime, data) = match request.needs_encoding(mime, size) {
        Encoding::Keep => (mime, bytes),
        Encoding::Png => {
            photo
                .write_with_encoder(PngEncoder::new(&mut encoded))
                .map_err(|_| "Cannot encode PNG")?;
            ("image/png", encoded)
        }
        Encoding::Jpeg => {
            let quality = (request.jpeg_quality().0 * 100.).round().max(1.) as u8;
            photo
                .write_with_encoder(JpegEncoder::new_with_quality(&mut encoded, quality))
                .map_err(|_| "Cannot encode JPEG")?;
            ("image/jpeg", encoded)
        }
    };
    let mut file = PickedFile::new(name, mime, ImageData::new(data));
    file.size = desired;
    Ok(file)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn validates_bytes_and_respects_the_requested_size() {
        let mut request = PickRequest::new(false, 1);
        assert!(decode("photo.png", b"wrong".to_vec(), &request).is_err());
        let mut original = Vec::new();
        DynamicImage::new_rgba8(80, 40)
            .write_with_encoder(PngEncoder::new(&mut original))
            .unwrap();
        let file = decode("photo.jpg", original.clone(), &request).unwrap();
        assert_eq!(file.data.bytes(), original.as_slice());
        assert_eq!(
            (file.name.as_str(), file.mime.as_str()),
            ("photo.png", "image/png")
        );
        request.max_dimension = Some(DevicePixels(25));
        let file = decode("photo.png", original, &request).unwrap();
        let result = image::load_from_memory(file.data.bytes()).unwrap();
        assert_eq!((result.width(), result.height()), (25, 13));
        assert_eq!((file.size.width.0, file.size.height.0), (25, 13));
        assert!(result.color().has_alpha());
    }

    #[test]
    fn cancellation_and_unreadable_paths_are_distinct() {
        let request = PickRequest::new(false, 1);
        assert_eq!(prepare(Vec::new(), request).unwrap(), serde_json::json!([]));
        assert!(prepare(vec![std::env::temp_dir()], request).is_err());
    }
}
