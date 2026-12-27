//! `warp`: Einheitliches Binary der Gamet Studios WARP Engine v3.
//!
//! Modi:
//! - `warp serve`       Eigenständiger HTTP-Server (VPS / Docker / Plesk Reverse Proxy)
//! - `warp bridge`      Zustandsloser JSON-Bridge-Runner (Shared Hosting / PHP-Bridge)
//! - `warp migrate`     Versioniertes Datenmigrationstool mit Backup & Rollback
//! - `warp health`      Anonymisierter System- & Datenbank-Healthcheck
//! - `warp backup`      Konsistentes `VACUUM INTO`-Backup
//! - `warp user:create` Lokales Administrations-/Redaktionskonto anlegen

use std::io::{self, Read};
use std::net::SocketAddr;
use std::path::PathBuf;
use warp_auth::AuthService;
use warp_core::{ENGINE_NAME, ENGINE_VERSION};
use warp_crypto::MasterKey;
use warp_db::WarpDb;
use warp_http::{build_router, dispatch_bridge_request, BridgeRequest, HttpState};

fn arg(args: &[String], flag: &str) -> Option<String> {
    args.windows(2).find(|w| w[0] == flag).map(|w| w[1].clone())
}

#[tokio::main]
async fn main() {
    let args: Vec<String> = std::env::args().collect();
    let cmd = args.get(1).map(String::as_str).unwrap_or("help");

    let db_path = arg(&args, "--db")
        .map(PathBuf::from)
        .unwrap_or_else(|| PathBuf::from("storage/.ht_warp_vault.sqlite"));
    let key_path = arg(&args, "--key")
        .map(PathBuf::from)
        .unwrap_or_else(|| PathBuf::from("storage/.ht_master.key"));
    let apps_dir = arg(&args, "--apps")
        .map(PathBuf::from)
        .unwrap_or_else(|| PathBuf::from("apps"));
    let uploads_dir = arg(&args, "--uploads")
        .map(PathBuf::from)
        .unwrap_or_else(|| PathBuf::from("storage/uploads"));

    match cmd {
        "serve" => {
            tracing_subscriber::fmt()
                .with_env_filter(
                    tracing_subscriber::EnvFilter::try_from_default_env()
                        .unwrap_or_else(|_| "warp=info,tower_http=info".into()),
                )
                .init();

            let bind_addr: SocketAddr = arg(&args, "--bind")
                .unwrap_or_else(|| "127.0.0.1:8080".into())
                .parse()
                .expect("Ungültige --bind Adresse");
            let static_root = arg(&args, "--static").map(PathBuf::from);

            let mk = MasterKey::load_or_create(&key_path).expect("Master-Key-Fehler");
            let db = WarpDb::open(&db_path, mk).expect("SQLite-Vault-Fehler");
            let state = HttpState::new(db, &apps_dir, &uploads_dir);
            let router = build_router(state, static_root.as_deref());

            tracing::info!("{ENGINE_NAME} v{ENGINE_VERSION} gestartet auf http://{bind_addr}");
            let listener = tokio::net::TcpListener::bind(bind_addr)
                .await
                .expect("Port-Bind fehlgeschlagen");
            axum::serve(listener, router).await.expect("Server beendet");
        }
        "bridge" => {
            let mut input = String::new();
            if io::stdin().read_to_string(&mut input).is_err() {
                println!(r#"{{"status":400,"headers":{{}},"body":"{{\"ok\":false,\"error\":\"stdin Lesefehler\"}}"}}"#);
                return;
            }
            let Ok(req) = serde_json::from_str::<BridgeRequest>(&input) else {
                println!(r#"{{"status":400,"headers":{{}},"body":"{{\"ok\":false,\"error\":\"Ungültiges Bridge-JSON\"}}"}}"#);
                return;
            };
            let Ok(mk) = MasterKey::load_or_create(&key_path) else {
                println!(r#"{{"status":500,"headers":{{}},"body":"{{\"ok\":false,\"error\":\"Key-Management-Fehler\"}}"}}"#);
                return;
            };
            let Ok(db) = WarpDb::open(&db_path, mk) else {
                println!(r#"{{"status":500,"headers":{{}},"body":"{{\"ok\":false,\"error\":\"Datenbankfehler\"}}"}}"#);
                return;
            };
            let state = HttpState::new(db, &apps_dir, &uploads_dir);
            let router = build_router(state, None);
            let resp = dispatch_bridge_request(router, req).await;
            println!(
                "{}",
                serde_json::to_string(&resp)
                    .unwrap_or_else(|_| r#"{"status":500,"headers":{},"body":""}"#.into())
            );
        }
        "migrate" => {
            let source = arg(&args, "--source")
                .map(PathBuf::from)
                .unwrap_or(db_path);
            let backup_dir = arg(&args, "--backup-dir")
                .map(PathBuf::from)
                .unwrap_or_else(|| PathBuf::from("storage/backups"));
            let mk = MasterKey::load_or_create(&key_path).expect("Master-Key-Fehler");
            let report = warp_migrate::migrate_vault(&source, &backup_dir, mk)
                .expect("Migration fehlgeschlagen (Rollback ausgeführt)");
            println!("{}", serde_json::to_string_pretty(&report).unwrap());
        }
        "backup" => {
            let out = arg(&args, "--out")
                .map(PathBuf::from)
                .expect("--out <zielpfad> erforderlich");
            let mk = MasterKey::load_or_create(&key_path).expect("Master-Key-Fehler");
            let db = WarpDb::open(&db_path, mk).expect("SQLite-Vault-Fehler");
            db.backup_to(&out).expect("Backup fehlgeschlagen");
            println!("Backup erfolgreich erstellt: {}", out.display());
        }
        "health" => {
            let mk = MasterKey::load_or_create(&key_path).expect("Master-Key-Fehler");
            let db = WarpDb::open(&db_path, mk).expect("SQLite-Vault-Fehler");
            let ok = db.integrity_check().unwrap_or(false);
            let ver = db.schema_version().unwrap_or(0);
            println!(
                "{}",
                serde_json::to_string_pretty(&serde_json::json!({
                    "ok": ok,
                    "engine": ENGINE_NAME,
                    "version": ENGINE_VERSION,
                    "schema_version": ver,
                }))
                .unwrap()
            );
        }
        "user:create" => {
            let name = arg(&args, "--name").expect("--name erforderlich");
            let email = arg(&args, "--email").expect("--email erforderlich");
            let password = arg(&args, "--password").expect("--password erforderlich");
            let role = arg(&args, "--role").unwrap_or_else(|| "admin".into());
            let mk = MasterKey::load_or_create(&key_path).expect("Master-Key-Fehler");
            let db = WarpDb::open(&db_path, mk).expect("SQLite-Vault-Fehler");
            let auth = AuthService::new(db);
            let id = auth
                .create_user(&name, &email, &password, &role)
                .expect("Benutzer konnte nicht angelegt werden");
            println!("Benutzer #{id} ({email}, Rolle: {role}) angelegt.");
        }
        "jobs:run" => {
            let queue = arg(&args, "--queue").unwrap_or_else(|| "default".into());
            let limit = arg(&args, "--limit")
                .and_then(|s| s.parse::<usize>().ok())
                .unwrap_or(20);
            let mk = MasterKey::load_or_create(&key_path).expect("Master-Key-Fehler");
            let db = WarpDb::open(&db_path, mk).expect("SQLite-Vault-Fehler");
            let jobs = warp_jobs::JobsService::new(db);
            let report = jobs
                .run_pending_jobs(&queue, limit)
                .await
                .expect("Job-Worker fehlgeschlagen");
            println!("{}", serde_json::to_string_pretty(&report).unwrap());
        }
        "maintenance:run" => {
            let backup_dir = arg(&args, "--backup-dir").map(PathBuf::from);
            let mk = MasterKey::load_or_create(&key_path).expect("Master-Key-Fehler");
            let db = WarpDb::open(&db_path, mk).expect("SQLite-Vault-Fehler");
            let report = warp_jobs::worker::run_maintenance_hygiene(&db, backup_dir.as_deref(), 14)
                .expect("Hygiene-Lauf fehlgeschlagen");
            println!("{}", serde_json::to_string_pretty(&report).unwrap());
        }
        _ => {
            println!("{ENGINE_NAME} v{ENGINE_VERSION}");
            println!();
            println!("Befehle:");
            println!("  warp serve [--bind 127.0.0.1:8080] [--db <pfad>] [--key <key>] [--apps <dir>] [--static <dir>]");
            println!("  warp bridge [--db <pfad>] [--key <key>] [--apps <dir>]");
            println!("  warp migrate --source <vault.sqlite> --backup-dir <dir> --key <key>");
            println!("  warp backup --db <pfad> --key <key> --out <backup.sqlite>");
            println!("  warp health --db <pfad> --key <key>");
            println!("  warp user:create --db <pfad> --key <key> --name <n> --email <e> --password <p> [--role admin|editor]");
        }
    }
}
