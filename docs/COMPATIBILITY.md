# MIGRATION, INSTALLATION, COMPATIBILITY & DEVELOPMENT

## Installation (ohne Terminal-Zwang)
1. Paket aus `scripts/build-dist.sh` hochladen (`bin/warp`, `bridge/`, `sdk/`).
2. `bridge/install.php` im Browser öffnen: erkennt Hosting-Modus (A/C/D), sichert `storage/`, erzeugt `0600`-Master-Key und legt das erste Admin-Konto an.
3. VPS/Docker-Betrieb: `warp serve --bind 127.0.0.1:8080 --db storage/.ht_warp_vault.sqlite --key storage/.ht_master.key --static .` hinter nginx/Apache/Plesk Reverse Proxy.

## Datenmigration bestehender WARP v2.2 / Nordik v1.8 Instanzen
```bash
warp migrate --source /pfad/zur/kopie.sqlite --backup-dir ./backups --key ./storage/.ht_master.key
```
- Erstellt konsistentes `VACUUM INTO`-Backup + SHA-256-Prüfsumme.
- Führt versionierte Schema-Migrationen aus und re-verschlüsselt alle Klartext-Secrets nach `enc:v2:`.
- Führt bei Fehlern automatisch ein atomares Rollback auf das Backup aus.

## Hosting-Kompatibilitätsmatrix
- **Modus A (Empfohlen — VPS, Docker, Plesk mit Proxy):** `warp serve` + Reverse Proxy.
- **Modus B/C (Plesk/cPanel Shared mit `proc_open`/CGI):** `bridge/warp_bridge.php` → `warp bridge`.
- **Modus D (Restriktives PHP-Only Shared Hosting ohne Binary-Ausführung):** Klar abgegrenzte Legacy-PHP-Edition (PHP 8.1–8.5; PHP < 8.1 nicht unterstützt).

## Entwicklung & Tests
```bash
cd warp-engine && cargo test --workspace --offline
cd nordik-cms && cargo test --offline
```
