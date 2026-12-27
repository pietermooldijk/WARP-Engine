# ADR-0001: Rust Cargo Workspace & Vier-Modi-Hosting-Architektur

- **Status:** Accepted
- **Datum:** 2026-12-27

## Kontext
Die bestehende WARP Engine (v2.2.0) und Nordik CMS (v1.8) sind eng in PHP gekoppelt (`includes/engine.php`, `api/cms.php`), speichern sensible Konfigurationen im Klartext in SQLite und müssen langfristig in ein eigenständiges Rust-Backend (WARP Engine) sowie ein darauf aufbauendes CMS (Nordik) getrennt werden — bei gleichzeitiger Berücksichtigung klassischer Plesk-/Shared-Hosting-Umgebungen ohne Terminalzugriff.

## Entscheidung
1. **Strikte Trennung über Cargo Workspace:** Die WARP Engine wird in 9 klar abgegrenzte Crates (`warp-crypto`, `warp-db`, `warp-auth`, `warp-core`, `warp-jobs`, `warp-media`, `warp-migrate`, `warp-http`, `warp-cli`) ohne jede Nordik-Abhängigkeit gegliedert.
2. **Gebündeltes SQLite & Pure-Rust-Krypto (`rustls`):** Verhindert dynamische OpenSSL-/SQLite-Versionskonflikte auf älteren Hosting-Linux-Distributionen.
3. **Vier ehrliche Betriebsmodi:**
   - **Modus A:** Standalone Rust-Daemon (`warp serve`) hinter nginx/Apache/Plesk Reverse Proxy oder in Docker.
   - **Modus B:** Rust CGI/FastCGI-Binary.
   - **Modus C:** Schlanke PHP-8.1–8.5-Bridge, die Requests per `proc_open` an `warp bridge` übergibt.
   - **Modus D:** Klar abgegrenzte Legacy-PHP-Option ausschließlich für restriktives Shared Hosting (`noexec` / `proc_open` gesperrt).
4. **Abwärtskompatibilität:** `/api/app.php` wird als Legacy Compatibility Layer neben der neuen `/api/v1/*`-API beibehalten; bestehende `$2y$`-bcrypt-Hashes werden beim Login transparent auf Argon2id aktualisiert; sensible `settings` werden durch `warp-migrate` auf `enc:v2:` (HKDF-SHA256 + AES-256-GCM + AAD) mit externem Master-Key migriert.

## Konsequenzen
- **Positiv:** Vollständige Testbarkeit, hohe Performance, Ende der Klartext-Secrets, saubere Basis für beliebige Gamet-Studios-Apps ohne Nordik.
- **Trade-off:** Auf extrem restriktivem PHP-Only-Shared-Hosting ohne Binary-Ausführung ist weiterhin Modus D notwendig; der webbasierte Installer erkennt und kommuniziert dies transparent.
