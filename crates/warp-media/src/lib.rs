//! `warp-media`: Zentrale Medien-Engine der WARP Engine.
//!
//! - Sichere Dateitypvalidierung per Magic Bytes (niemals Vertrauen in Client-Dateiendung/MIME)
//! - Reine Rust-Bildverarbeitung: Skalierung, Thumbnail-Generierung, WebP/PNG/JPEG-Ausgabe,
//!   Erhalt von Transparenz & automatisches Entfernen sensibler EXIF-Metadaten beim Re-Encode
//! - Optionale FFmpeg-Erkennung für Videoverarbeitung mit ehrlichem Hosting-Fallback
//! - Upload-Registry in `app_uploads`

use image::imageops::FilterType;
use image::ImageFormat;
use rusqlite::params;
use serde::Serialize;
use std::io::Cursor;
use std::path::{Path, PathBuf};
use thiserror::Error;
use warp_crypto::random_hex;
use warp_db::{DbError, WarpDb};

#[derive(Debug, Error)]
pub enum MediaError {
    #[error("Datenbankfehler: {0}")]
    Db(#[from] DbError),
    #[error("SQLite-Fehler: {0}")]
    Sqlite(#[from] rusqlite::Error),
    #[error("E/A-Fehler: {0}")]
    Io(#[from] std::io::Error),
    #[error("Nicht unterstützter oder manipulierter Dateityp")]
    UnsupportedMediaType,
    #[error("Datei überschreitet die maximal zulässige Größe")]
    FileTooLarge,
    #[error("Bildverarbeitung fehlgeschlagen: {0}")]
    Image(#[from] image::ImageError),
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum DetectedImageKind {
    Png,
    Jpeg,
    Gif,
    WebP,
}

impl DetectedImageKind {
    pub fn mime(self) -> &'static str {
        match self {
            Self::Png => "image/png",
            Self::Jpeg => "image/jpeg",
            Self::Gif => "image/gif",
            Self::WebP => "image/webp",
        }
    }

    pub fn ext(self) -> &'static str {
        match self {
            Self::Png => "png",
            Self::Jpeg => "jpg",
            Self::Gif => "gif",
            Self::WebP => "webp",
        }
    }
}

#[derive(Debug, Clone)]
pub struct ImageProcessOpts {
    pub max_width: u32,
    pub max_bytes: usize,
    pub generate_thumbnail: bool,
    pub thumb_width: u32,
    pub prefer_webp: bool,
}

impl Default for ImageProcessOpts {
    fn default() -> Self {
        Self {
            max_width: 1920,
            max_bytes: 15 * 1024 * 1024,
            generate_thumbnail: true,
            thumb_width: 480,
            prefer_webp: true,
        }
    }
}

#[derive(Debug, Clone, Serialize)]
pub struct ProcessedUpload {
    pub id: i64,
    pub namespace: String,
    pub filename: String,
    pub rel_path: String,
    pub thumb_rel_path: Option<String>,
    pub mime: String,
    pub width: u32,
    pub height: u32,
    pub size_bytes: usize,
    pub exif_stripped: bool,
}

#[derive(Debug, Clone, Serialize)]
pub struct MediaCapabilities {
    pub image_resize: bool,
    pub image_webp: bool,
    pub exif_stripping: bool,
    pub video_ffmpeg_available: bool,
}

/// Erkennt den echten Bildtyp strikt über Magic Bytes.
pub fn detect_image_magic(bytes: &[u8]) -> Option<DetectedImageKind> {
    if bytes.len() >= 8 && &bytes[0..8] == b"\x89PNG\r\n\x1a\n" {
        return Some(DetectedImageKind::Png);
    }
    if bytes.len() >= 3 && bytes[0] == 0xFF && bytes[1] == 0xD8 && bytes[2] == 0xFF {
        return Some(DetectedImageKind::Jpeg);
    }
    if bytes.len() >= 6 && (&bytes[0..6] == b"GIF87a" || &bytes[0..6] == b"GIF89a") {
        return Some(DetectedImageKind::Gif);
    }
    if bytes.len() >= 12 && &bytes[0..4] == b"RIFF" && &bytes[8..12] == b"WEBP" {
        return Some(DetectedImageKind::WebP);
    }
    None
}

/// Prüft ehrlich, welche Medienfunktionen in der aktuellen Hosting-Umgebung lokal verfügbar sind.
pub fn detect_capabilities() -> MediaCapabilities {
    let ffmpeg_ok = std::process::Command::new("ffmpeg")
        .arg("-version")
        .stdout(std::process::Stdio::null())
        .stderr(std::process::Stdio::null())
        .status()
        .map(|s| s.success())
        .unwrap_or(false);

    MediaCapabilities {
        image_resize: true,
        image_webp: true,
        exif_stripping: true,
        video_ffmpeg_available: ffmpeg_ok,
    }
}

#[derive(Clone)]
pub struct MediaService {
    db: WarpDb,
    uploads_root: PathBuf,
}

impl MediaService {
    pub fn new(db: WarpDb, uploads_root: impl AsRef<Path>) -> Self {
        Self {
            db,
            uploads_root: uploads_root.as_ref().to_path_buf(),
        }
    }

    /// Validiert, verarbeitet (Resize + EXIF-Strip + WebP/PNG + optional Thumbnail) und registriert einen Bild-Upload.
    pub fn store_image_upload(
        &self,
        namespace: &str,
        raw_bytes: &[u8],
        owner_id: Option<i64>,
        opts: &ImageProcessOpts,
    ) -> Result<ProcessedUpload, MediaError> {
        if raw_bytes.len() > opts.max_bytes {
            return Err(MediaError::FileTooLarge);
        }
        let detected = detect_image_magic(raw_bytes).ok_or(MediaError::UnsupportedMediaType)?;
        let ns = WarpDb::sanitize_ns(namespace)?;

        let mut img = image::load_from_memory(raw_bytes)?;
        if img.width() > opts.max_width {
            let new_h = ((img.height() as f64) * (opts.max_width as f64 / img.width() as f64))
                .round()
                .max(1.0) as u32;
            img = img.resize(opts.max_width, new_h, FilterType::Lanczos3);
        }

        let (out_fmt, out_ext, out_mime) = if opts.prefer_webp {
            (ImageFormat::WebP, "webp", "image/webp")
        } else {
            match detected {
                DetectedImageKind::Png => (ImageFormat::Png, "png", "image/png"),
                DetectedImageKind::Jpeg => (ImageFormat::Jpeg, "jpg", "image/jpeg"),
                DetectedImageKind::Gif => (ImageFormat::Gif, "gif", "image/gif"),
                DetectedImageKind::WebP => (ImageFormat::WebP, "webp", "image/webp"),
            }
        };

        let mut encoded = Cursor::new(Vec::new());
        img.write_to(&mut encoded, out_fmt)?;
        let final_bytes = encoded.into_inner();

        let ns_dir = self.uploads_root.join(&ns);
        std::fs::create_dir_all(&ns_dir)?;

        let id_stem = random_hex(12);
        let filename = format!("{id_stem}.{out_ext}");
        let abs_path = ns_dir.join(&filename);
        std::fs::write(&abs_path, &final_bytes)?;
        let rel_path = format!("{ns}/{filename}");

        let mut thumb_rel_path = None;
        if opts.generate_thumbnail && img.width() > opts.thumb_width {
            let th_h = ((img.height() as f64) * (opts.thumb_width as f64 / img.width() as f64))
                .round()
                .max(1.0) as u32;
            let thumb = img.resize(opts.thumb_width, th_h, FilterType::Triangle);
            let mut t_buf = Cursor::new(Vec::new());
            thumb.write_to(&mut t_buf, out_fmt)?;
            let thumb_name = format!("{id_stem}_thumb.{out_ext}");
            std::fs::write(ns_dir.join(&thumb_name), t_buf.into_inner())?;
            thumb_rel_path = Some(format!("{ns}/{thumb_name}"));
        }

        let conn = self.db.conn()?;
        conn.execute(
            "INSERT INTO app_uploads (namespace, filename, rel_path, mime, size_bytes, owner_id, created_at)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7)",
            params![
                ns,
                filename,
                rel_path,
                out_mime,
                final_bytes.len() as i64,
                owner_id,
                chrono::Utc::now().to_rfc3339()
            ],
        )?;
        let id = conn.last_insert_rowid();

        Ok(ProcessedUpload {
            id,
            namespace: ns,
            filename,
            rel_path,
            thumb_rel_path,
            mime: out_mime.to_string(),
            width: img.width(),
            height: img.height(),
            size_bytes: final_bytes.len(),
            exif_stripped: true,
        })
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use image::{Rgba, RgbaImage};
    use warp_crypto::MasterKey;

    #[test]
    fn magic_byte_rejects_fake_file_and_processes_transparent_png_to_webp() {
        assert!(detect_image_magic(b"<?php echo 'evil'; ?>").is_none());

        let dir = tempfile::tempdir().unwrap();
        let db = WarpDb::open(dir.path().join("media.sqlite"), MasterKey::generate()).unwrap();
        let media = MediaService::new(db, dir.path().join("uploads"));

        // Erzeuge ein 800x400 PNG mit Transparenz im Speicher
        let mut img = RgbaImage::new(800, 400);
        for p in img.pixels_mut() {
            *p = Rgba([30, 120, 240, 180]);
        }
        let mut png_bytes = Cursor::new(Vec::new());
        image::DynamicImage::ImageRgba8(img)
            .write_to(&mut png_bytes, ImageFormat::Png)
            .unwrap();
        let raw = png_bytes.into_inner();
        assert_eq!(detect_image_magic(&raw), Some(DetectedImageKind::Png));

        let res = media
            .store_image_upload(
                "gallery",
                &raw,
                Some(1),
                &ImageProcessOpts {
                    max_width: 600,
                    generate_thumbnail: true,
                    thumb_width: 200,
                    prefer_webp: true,
                    ..Default::default()
                },
            )
            .unwrap();

        assert_eq!(res.mime, "image/webp");
        assert_eq!(res.width, 600);
        assert!(res.thumb_rel_path.is_some());
        assert!(res.exif_stripped);
        assert!(dir.path().join("uploads").join(&res.rel_path).is_file());
    }
}
