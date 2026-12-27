<?php
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/config.php';

/**
 * Liefert eine gemeinsame PDO-SQLite-Verbindung und legt die Tabellen beim
 * ersten Aufruf an, falls sie noch nicht existieren.
 */
function get_db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    if (function_exists('gs_verify_integrity')) {
        $tamper = gs_verify_integrity();
        if (!empty($tamper['tampered'])) {
            throw new RuntimeException('Integritätsprüfung fehlgeschlagen (' . (string) ($tamper['file'] ?? 'core') . ').');
        }
    }

    if (!is_dir(STORAGE_DIR)) {
        mkdir(STORAGE_DIR, 0700, true);
    } else {
        @chmod(STORAGE_DIR, 0700);
    }

    $pdo = new PDO('sqlite:' . DB_PATH);
    foreach ([DB_PATH, DB_PATH . '-wal', DB_PATH . '-shm'] as $dbf) {
        if (is_file($dbf)) {
            @chmod($dbf, 0600);
        }
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS submissions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            form_key TEXT NOT NULL,
            name TEXT,
            email TEXT,
            subject TEXT,
            data_json TEXT NOT NULL,
            created_at TEXT NOT NULL,
            read_at TEXT
        )
    ');

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            role TEXT NOT NULL DEFAULT "admin",
            created_at TEXT NOT NULL
        )
    ');

    // Migration: Rollen (admin / editor) für bestehende Datenbanken nachrüsten.
    $userColumns = $pdo->query("PRAGMA table_info(users)")->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('role', $userColumns, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN role TEXT NOT NULL DEFAULT 'admin'");
    }
    if (!in_array('totp_secret', $userColumns, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN totp_secret TEXT NOT NULL DEFAULT ''");
    }
    if (!in_array('totp_enabled', $userColumns, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN totp_enabled INTEGER NOT NULL DEFAULT 0");
    }

    // Migration: "beantwortet"-Status wurde nachträglich ergänzt.
    $columns = $pdo->query("PRAGMA table_info(submissions)")->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('answered_at', $columns, true)) {
        $pdo->exec('ALTER TABLE submissions ADD COLUMN answered_at TEXT');
    }

    // Systemeinstellungen (z. B. Discord-Webhook für Formular-Benachrichtigungen),
    // direkt über die Gamet Studios CMSS UI pro Webseite konfigurierbar.
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL
        )
    ');

    // Brute-Force-Schutz für Login-Versuche
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS login_attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ip TEXT NOT NULL,
            attempted_at INTEGER NOT NULL
        )
    ');

    // Audit-Log für Änderungen im CMSS
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_name TEXT NOT NULL,
            user_email TEXT NOT NULL,
            user_role TEXT NOT NULL,
            action TEXT NOT NULL,
            summary TEXT NOT NULL DEFAULT "",
            created_at TEXT NOT NULL
        )
    ');

    // Generischer Key-Value-/Collection-Store für eigene Apps auf der Gamet Studios WARP Engine
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS app_records (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            namespace TEXT NOT NULL,
            record_key TEXT NOT NULL,
            owner_id INTEGER,
            data_json TEXT NOT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            UNIQUE(namespace, record_key)
        )
    ');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_app_records_ns ON app_records(namespace)');

    // Error-Log für CMSS- & Client-Fehlermeldungen
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS error_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            level TEXT NOT NULL DEFAULT "error",
            source TEXT NOT NULL DEFAULT "cms",
            message TEXT NOT NULL,
            context_json TEXT NOT NULL DEFAULT "{}",
            ip TEXT NOT NULL DEFAULT "",
            created_at TEXT NOT NULL
        )
    ');

    // Passwort-Reset-Tokens (Team-Login)
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS password_resets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            token_hash TEXT NOT NULL,
            expires_at INTEGER NOT NULL,
            used_at TEXT,
            created_at TEXT NOT NULL
        )
    ');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_pw_reset_hash ON password_resets(token_hash)');

    // Aktive CMSS-Sessions (Geräte-Übersicht & Remote-Abmeldung)
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS user_sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id TEXT NOT NULL UNIQUE,
            user_id INTEGER NOT NULL,
            user_email TEXT NOT NULL DEFAULT "",
            user_name TEXT NOT NULL DEFAULT "",
            ip TEXT NOT NULL DEFAULT "",
            user_agent TEXT NOT NULL DEFAULT "",
            created_at TEXT NOT NULL,
            last_seen TEXT NOT NULL,
            revoked_at TEXT
        )
    ');

    // TTL Cache für Engine & Apps
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS app_cache (
            cache_key TEXT PRIMARY KEY,
            value_json TEXT NOT NULL,
            expires_at INTEGER NOT NULL
        )
    ');

    // Deferred / Background Job Queue
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS app_jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            queue TEXT NOT NULL DEFAULT "default",
            handler TEXT NOT NULL,
            payload_json TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT "pending",
            attempts INTEGER NOT NULL DEFAULT 0,
            max_attempts INTEGER NOT NULL DEFAULT 3,
            run_at INTEGER NOT NULL,
            last_error TEXT NOT NULL DEFAULT "",
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )
    ');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_app_jobs_pending ON app_jobs(queue, status, run_at)');

    // App-Uploads Registry
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS app_uploads (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            namespace TEXT NOT NULL,
            filename TEXT NOT NULL,
            rel_path TEXT NOT NULL,
            mime TEXT NOT NULL,
            size_bytes INTEGER NOT NULL,
            owner_id INTEGER,
            created_at TEXT NOT NULL
        )
    ');

    // Bearer API Tokens für Headless / App-Integrationen
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS api_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            scopes_json TEXT NOT NULL DEFAULT "[]",
            last_used_at TEXT,
            expires_at TEXT,
            created_at TEXT NOT NULL
        )
    ');

    $settingsCount = (int) $pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn();
    if ($settingsCount === 0) {
        $seed = $pdo->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (:k, :v)');
        $seed->execute([':k' => 'discord_webhook_url', ':v' => defined('DISCORD_WEBHOOK_URL') ? DISCORD_WEBHOOK_URL : '']);
        $seed->execute([':k' => 'discord_role_id', ':v' => defined('DISCORD_ROLE_ID') ? DISCORD_ROLE_ID : '']);
        $seed->execute([':k' => 'site_url', ':v' => defined('SITE_URL') ? SITE_URL : '']);
    }

    return $pdo;
}

function get_setting(string $key, string $default = ''): string
{
    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT value FROM settings WHERE key = :k LIMIT 1');
    $stmt->execute([':k' => $key]);
    $val = $stmt->fetchColumn();
    return $val !== false ? (string) $val : $default;
}

function set_setting(string $key, string $value): void
{
    $pdo = get_db();
    $stmt = $pdo->prepare('
        INSERT INTO settings (key, value) VALUES (:k, :v)
        ON CONFLICT(key) DO UPDATE SET value = excluded.value
    ');
    $stmt->execute([':k' => $key, ':v' => trim($value)]);
}

/**
 * Pseudonymisiert eine IP-Adresse per HMAC-SHA256 für Rate-Limits (DSGVO: keine Klartext-IPs in SQLite).
 */
function gs_hash_ip_for_limit(string $ip): string
{
    $salt = get_setting('gs_rate_limit_salt', '');
    if ($salt === '') {
        $salt = bin2hex(random_bytes(32));
        set_setting('gs_rate_limit_salt', $salt);
    }
    return substr(hash_hmac('sha256', trim($ip), $salt), 0, 32);
}

/**
 * Prüft, ob für diesen Schlüssel (IP oder Ziel-Account) in den letzten 15 Minuten weniger als $maxAttempts Fehlversuche kamen.
 */
function check_login_rate_limit(string $ip, int $maxAttempts = 5): bool
{
    $pdo = get_db();
    $hashedIp = 'login:' . gs_hash_ip_for_limit($ip);
    $cutoff = time() - 900; // 15 Minuten
    $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < :cutoff')->execute([':cutoff' => $cutoff]);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = :ip AND attempted_at >= :cutoff');
    $stmt->execute([':ip' => $hashedIp, ':cutoff' => $cutoff]);
    return ((int) $stmt->fetchColumn()) < max(1, $maxAttempts);
}

function record_failed_login(string $ip): void
{
    $pdo = get_db();
    $hashedIp = 'login:' . gs_hash_ip_for_limit($ip);
    $stmt = $pdo->prepare('INSERT INTO login_attempts (ip, attempted_at) VALUES (:ip, :now)');
    $stmt->execute([':ip' => $hashedIp, ':now' => time()]);
}

function clear_failed_logins(string $ip): void
{
    $pdo = get_db();
    $hashedIp = 'login:' . gs_hash_ip_for_limit($ip);
    $stmt = $pdo->prepare('DELETE FROM login_attempts WHERE ip = :ip');
    $stmt->execute([':ip' => $hashedIp]);
}

function log_audit(?array $user, string $action, string $summary = ''): void
{
    if (!$user) {
        return;
    }
    try {
        $pdo = get_db();
        $stmt = $pdo->prepare('
            INSERT INTO audit_log (user_name, user_email, user_role, action, summary, created_at)
            VALUES (:name, :email, :role, :action, :summary, :created_at)
        ');
        $stmt->execute([
            ':name'       => (string) ($user['name'] ?? 'Unbekannt'),
            ':email'      => (string) ($user['email'] ?? ''),
            ':role'       => (string) ($user['role'] ?? 'admin'),
            ':action'     => $action,
            ':summary'    => $summary,
            ':created_at' => date('c'),
        ]);
        // Alte Einträge (> 250) automatisch aufräumen
        $pdo->exec('DELETE FROM audit_log WHERE id NOT IN (SELECT id FROM audit_log ORDER BY id DESC LIMIT 250)');
    } catch (Throwable $e) {
        // Audit-Log darf den Haupt-Workflow nicht blockieren
    }
}

function get_audit_log(int $limit = 60): array
{
    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT id, user_name, user_email, user_role, action, summary, created_at FROM audit_log ORDER BY id DESC LIMIT :lim');
    $stmt->bindValue(':lim', max(1, min(250, $limit)), PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}
