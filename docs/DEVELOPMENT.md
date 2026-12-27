# DEVELOPMENT — Lokale Entwicklung & Qualitätssicherung

## Voraussetzungen
- Rust Stable Toolchain (`rustup`, `rustc`, `cargo`)
- Keine Datenbank-Installation (SQLite 3 ist über `rusqlite` `bundled` eingebettet)
- Kein npm/Webpack/Vite-Build-Step für das Frontend

## Lokaler Start
```bash
# WARP Engine Standalone
cd warp-engine
cargo run --bin warp -- serve --bind 127.0.0.1:8080 --db /tmp/warp.sqlite --key /tmp/warp.key --apps examples

# Nordik CMS v2 (WARP + Nordik APIs)
cd nordik-cms
cargo run --bin nordik -- serve --bind 127.0.0.1:8080 --db ../staging-gametstudios/storage/.ht_warp_vault.sqlite --key ../staging-gametstudios/storage/.ht_master.key --data ../staging-gametstudios/data --snapshots ../staging-gametstudios/storage/snapshots --apps ../staging-gametstudios/apps --static ../staging-gametstudios
```

## Automatisierte Tests
```bash
(cd warp-engine && cargo test --workspace --offline)
(cd nordik-cms && cargo test --offline)
```
