# AI_CONTEXT & CHANGELOG — WARP Engine v3.0 / Nordik CMS v2.0

## Kontext für Entwickler & KI-Assistenten
- **WARP Engine** (`warp-engine/`): Eigenständiger Rust-Cargo-Workspace (9 Crates). Darf niemals von `nordik-cms` abhängen.
- **Nordik CMS** (`nordik-cms/`): Baut einseitig auf `warp-*` auf; editierbare Inhalte strikt auf `data/` (`.json`/`.md`) begrenzt.
- **Staging-Referenz** (`staging-gametstudios/`): Isolierte, bereinigte Kopie von `gametstudios.media` (127 MB, 0 Konfliktkopien, 0 private `control/`-Dateien, alle 6 Secrets `enc:v2:`-verschlüsselt).
- **Wichtige Regeln:** Keine Klartext-Secrets in SQLite, keine privaten Hub-Dateien in öffentlichen Paketen, keine ungetesteten Features als fertig markieren.

## Changelog
### v3.0.0-alpha.1 (2026-12-27)
- Vollständige Rust-Neuentwicklung der WARP Engine in 9 modularen Crates (`warp-crypto`, `warp-db`, `warp-auth`, `warp-core`, `warp-jobs`, `warp-media`, `warp-migrate`, `warp-http`, `warp-cli`).
- Envelope Encryption (`enc:v2:`), Argon2id + PHP-`$2y$`-Kompatibilität, RFC 6238 TOTP, OIDC/PKCE, nativer SMTP-Client (`lettre`), Discord-/HMAC-Webhooks, SSE, Redirect-Engine mit Loop-Erkennung, signierte Ed25519-Updates.
- Legacy Compatibility Layer (`/api/app.php`, `/api/submit.php`, `/api/oidc.php`, Clean-URLs, 403-Security-Guard), PHP 8.1–8.5 Bridge & Web-Installer.
- Eigenständiges `nordik-cms` v2.0 Crate (Content-Schutz, Markdown-Journal, Snapshots/Restore, Legacy `/api/cms.php`).
- Isolierte Staging-Migration von `gametstudios.media` inkl. 14/14 bestandener Live-E2E-Checks.
