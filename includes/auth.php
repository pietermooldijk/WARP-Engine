<?php
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Forbidden');
}

/**
 * Startet die PHP-Session bedarfsgesteuert (DSGVO / § 25 TDDDG):
 * Öffentliche Seitenbesucher ohne bestehendes Login-Cookie erhalten KEIN unnötiges PHPSESSID-Cookie.
 */
function gs_ensure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    if (headers_sent()) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443)
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

    $sName = session_name();
    if (!empty($_COOKIE[$sName]) && !preg_match('/^[a-zA-Z0-9,-]{22,128}$/', (string) $_COOKIE[$sName])) {
        unset($_COOKIE[$sName]);
    }

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Bestehende Session nur dann automatisch fortsetzen, wenn der Client bereits ein Session-Cookie mitsendet
if (session_status() === PHP_SESSION_NONE && !empty($_COOKIE[session_name()])) {
    gs_ensure_session();
}

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
}

define('GS_INTEGRITY_SEAL', '622c7bf770962fd0facc71c566beabb2f20cd43e41ddb17b03490fe295503fa5');

/**
 * Anonymisiert IPv4/IPv6-Adressen datenschutzkonform (letztes Oktett / letzte 80 Bit genullt).
 */
function gs_mask_ip(string $ip): string
{
    $ip = trim($ip);
    if ($ip === '') {
        return '';
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $parts = explode('.', $ip);
        $parts[3] = '0';
        return implode('.', $parts);
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16) {
            $masked = substr($packed, 0, 6) . str_repeat("\0", 10);
            return (string) (@inet_ntop($masked) ?: '::');
        }
    }
    return 'anonymized';
}

/**
 * Ermittelt eine vertrauenswürdige Basis-URL (schützt gegen Host-Header-Poisoning bei Passwort-Reset & OIDC).
 */
function gs_trusted_base_url(): string
{
    $configured = '';
    if (function_exists('get_setting')) {
        try {
            $configured = rtrim(trim(get_setting('site_url', defined('SITE_URL') ? (string) SITE_URL : '')), '/');
        } catch (Throwable) {
            $configured = defined('SITE_URL') ? rtrim(trim((string) SITE_URL), '/') : '';
        }
    } elseif (defined('SITE_URL')) {
        $configured = rtrim(trim((string) SITE_URL), '/');
    }
    if ($configured !== '' && preg_match('#^https?://[a-z0-9.-]+(?::\d{1,5})?$#i', $configured)) {
        return $configured;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443);
    $scheme = $isHttps ? 'https' : 'http';

    $serverName = strtolower(trim((string) ($_SERVER['SERVER_NAME'] ?? '')));
    $httpHost = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    $candidate = ($serverName !== '' && !in_array($serverName, ['_', '0.0.0.0', '*'], true)) ? $serverName : $httpHost;
    if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?::\d{1,5})?$/', $candidate)) {
        $candidate = 'localhost';
    }
    $port = (int) ($_SERVER['SERVER_PORT'] ?? 0);
    if (!str_contains($candidate, ':') && $port > 0 && !in_array($port, [80, 443], true) && in_array($candidate, ['localhost', '127.0.0.1'], true)) {
        $candidate .= ':' . $port;
    }
    return $scheme . '://' . $candidate;
}

/**
 * Bevorzugter Passwort-Hashing-Algorithmus (Argon2id mit Fallback auf Bcrypt).
 */
function gs_password_algo(): string|int
{
    return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
}

/**
 * Erzwingt starke Passwörter für alle lokalen Konten (mind. 10 Zeichen, Buchstabe + Zahl/Sonderzeichen, max. 256 Bytes).
 */
function gs_validate_password_strength(string $password): ?string
{
    if (strlen($password) > 256) {
        return 'Das Passwort darf maximal 256 Zeichen lang sein.';
    }
    if (mb_strlen($password, 'UTF-8') < 10) {
        return 'Das Passwort muss mindestens 10 Zeichen lang sein.';
    }
    if (!preg_match('/[A-Za-zÄÖÜäöüß]/u', $password) || !preg_match('/[0-9\W_]/u', $password)) {
        return 'Das Passwort muss mindestens einen Buchstaben sowie eine Zahl oder ein Sonderzeichen enthalten.';
    }
    return null;
}

/**
 * Prüft zentral, ob lokale Benutzer-Anmeldungen, lokale Sessions, Passwort-Resets und lokale API-Tokens erlaubt sind.
 * Sobald Authentik SSO aktiviert ist (oidc_enabled = 1) und der lokale Notfall-Fallback deaktiviert wurde
 * (oidc_allow_local_fallback != 1), sind sämtliche lokalen Login-Pfade und lokalen Sessions gesperrt.
 */
function gs_is_local_auth_allowed(): bool
{
    if (!function_exists('get_setting')) {
        return true;
    }
    try {
        $oidcReady = function_exists('oidc_is_ready') && oidc_is_ready();
        $oidcConfiguredAndEnabled = get_setting('oidc_enabled', '0') === '1'
            && trim(get_setting('oidc_issuer', '')) !== '';
        if ($oidcReady || $oidcConfiguredAndEnabled) {
            return get_setting('oidc_allow_local_fallback', '0') === '1';
        }
    } catch (Throwable) {
        return false;
    }
    return true;
}

/**
 * Einweg-Schutz für das Erst-Onboarding (Bootstrap des allerersten Admin-Kontos):
 * Erlaubt die unauthentifizierte Konto-Erstanlage AUSSCHLIESSLICH auf einer fabrikneuen Blanko-Instanz
 * (0 Benutzer, 0 Audit-Log-Einträge, kein OIDC konfiguriert/aktiv, kein Master-Consent, kein Bootstrap-Lock).
 * Sobald jemals ein Account existierte oder Authentik eingerichtet wurde, bleibt Bootstrap dauerhaft gesperrt.
 */
function gs_is_bootstrap_allowed(): bool
{
    if (!function_exists('get_db') || !function_exists('get_setting')) {
        return false;
    }
    try {
        if (get_setting('gs_bootstrap_locked', '0') === '1') {
            return false;
        }
        if (get_setting('oidc_enabled', '0') === '1' || trim(get_setting('oidc_issuer', '')) !== '') {
            return false;
        }
        if (function_exists('oidc_is_ready') && oidc_is_ready()) {
            return false;
        }
        if (get_setting('gs_master_consent', '0') === '1') {
            return false;
        }
        $pdo = get_db();
        $userCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($userCount > 0) {
            return false;
        }
        $auditCount = (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
        if ($auditCount > 0) {
            return false;
        }
        return true;
    } catch (Throwable) {
        return false;
    }
}

function current_user(): ?array
{
    static $validating = false;

    if (session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }
    $user = $_SESSION['user'] ?? null;
    if (!is_array($user)) {
        return null;
    }
    if (defined('DB_PATH') && (($user['db_path'] ?? '') !== DB_PATH)) {
        unset($_SESSION['user']);
        return null;
    }

    if (!$validating && function_exists('get_db')) {
        $validating = true;
        try {
            $provider = (string) ($user['auth_provider'] ?? 'local');
            $pdo = get_db();

            if ($provider === 'local') {
                if (!gs_is_local_auth_allowed()) {
                    $curSid = session_id();
                    if ($curSid !== '') {
                        $pdo->prepare('UPDATE user_sessions SET revoked_at = :now WHERE session_id = :sid AND revoked_at IS NULL')
                            ->execute([':now' => date('c'), ':sid' => $curSid]);
                    }
                    unset($_SESSION['user']);
                    return null;
                }
                $chk = $pdo->prepare('SELECT id, name, email, role FROM users WHERE id = :id AND LOWER(email) = LOWER(:em) LIMIT 1');
                $chk->execute([
                    ':id' => (int) ($user['id'] ?? 0),
                    ':em' => (string) ($user['email'] ?? ''),
                ]);
                $dbUser = $chk->fetch(PDO::FETCH_ASSOC);
                if (!$dbUser) {
                    unset($_SESSION['user']);
                    return null;
                }
                $liveRole = in_array(($dbUser['role'] ?? ''), ['admin', 'editor'], true) ? (string) $dbUser['role'] : 'editor';
                $_SESSION['user']['role'] = $liveRole;
                $_SESSION['user']['name'] = (string) ($dbUser['name'] ?? $user['name'] ?? '');
                $user = $_SESSION['user'];
            } elseif ($provider === 'authentik') {
                if (function_exists('get_setting') && get_setting('oidc_enabled', '0') !== '1') {
                    unset($_SESSION['user']);
                    return null;
                }
                if (function_exists('oidc_refresh_session_role')) {
                    oidc_refresh_session_role(15);
                    $user = $_SESSION['user'] ?? null;
                    if (!is_array($user)) {
                        return null;
                    }
                }
            } else {
                unset($_SESSION['user']);
                return null;
            }
        } catch (Throwable) {
            unset($_SESSION['user']);
            return null;
        } finally {
            $validating = false;
        }
    }

    $sid = session_id();
    if ($sid !== '' && function_exists('get_db')) {
        try {
            $pdo = get_db();
            $st = $pdo->prepare('SELECT revoked_at, last_seen FROM user_sessions WHERE session_id = :sid LIMIT 1');
            $st->execute([':sid' => $sid]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row && (!empty($row['revoked_at']) || (!empty($row['last_seen']) && strtotime((string) $row['last_seen']) < time() - 86400))) {
                if (empty($row['revoked_at'])) {
                    $pdo->prepare('UPDATE user_sessions SET revoked_at = :now WHERE session_id = :sid')
                        ->execute([':now' => date('c'), ':sid' => $sid]);
                }
                unset($_SESSION['user']);
                return null;
            }
            $maskedIp = gs_mask_ip((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
            if (!$row) {
                $pdo->prepare('INSERT OR IGNORE INTO user_sessions (session_id, user_id, user_email, user_name, ip, user_agent, created_at, last_seen) VALUES (:sid, :uid, :em, :nm, :ip, :ua, :now, :now)')
                    ->execute([
                        ':sid' => $sid,
                        ':uid' => (int) ($user['id'] ?? 0),
                        ':em'  => (string) ($user['email'] ?? ''),
                        ':nm'  => (string) ($user['name'] ?? ''),
                        ':ip'  => $maskedIp,
                        ':ua'  => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 220),
                        ':now' => date('c'),
                    ]);
            } elseif (strtotime((string) ($row['last_seen'] ?? '')) < time() - 60) {
                $pdo->prepare('UPDATE user_sessions SET last_seen = :now, ip = :ip WHERE session_id = :sid')
                    ->execute([':now' => date('c'), ':ip' => $maskedIp, ':sid' => $sid]);
            }
        } catch (Throwable) {
            // ignore session table check errors
        }
    }
    return $user;
}

/** Leitet zum Login um, falls niemand eingeloggt ist. Gibt sonst den User zurück. */
function require_login(): array
{
    $user = current_user();
    if (!$user) {
        header('Location: index.php');
        exit;
    }
    return $user;
}

function is_admin(): bool
{
    $user = current_user();
    return $user !== null && (($user['role'] ?? 'editor') === 'admin');
}

function login(array $user): void
{
    gs_ensure_session();
    $role = (string) ($user['role'] ?? 'editor');
    if (!in_array($role, ['admin', 'editor'], true)) {
        $role = 'editor';
    }
    $oldSid = session_id();
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'id'            => (int) ($user['id'] ?? 0),
        'name'          => (string) ($user['name'] ?? ''),
        'email'         => (string) ($user['email'] ?? ''),
        'role'          => $role,
        'auth_provider' => (string) ($user['auth_provider'] ?? 'local'),
        'db_path'       => defined('DB_PATH') ? DB_PATH : '',
    ];
    // Frisches CSRF-Token nach jedem Login rotieren
    $_SESSION['csrf'] = bin2hex(random_bytes(32));

    $sid = session_id();
    if ($sid !== '' && function_exists('get_db')) {
        try {
            $pdo = get_db();
            $now = date('c');
            $uid = (int) ($user['id'] ?? 0);
            $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 220);
            $maskedIp = gs_mask_ip((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

            if ($oldSid !== '' && $oldSid !== $sid) {
                $pdo->prepare('UPDATE user_sessions SET revoked_at = :now WHERE session_id = :sid AND revoked_at IS NULL')
                    ->execute([':now' => $now, ':sid' => $oldSid]);
            }
            if ($uid > 0 && $ua !== '') {
                $pdo->prepare('UPDATE user_sessions SET revoked_at = :now WHERE user_id = :uid AND user_agent = :ua AND session_id != :sid AND revoked_at IS NULL')
                    ->execute([':now' => $now, ':uid' => $uid, ':ua' => $ua, ':sid' => $sid]);
            }

            $pdo->prepare(
                'INSERT OR REPLACE INTO user_sessions (session_id, user_id, user_email, user_name, ip, user_agent, created_at, last_seen, revoked_at)
                 VALUES (:sid, :uid, :em, :nm, :ip, :ua, :now, :now, NULL)'
            )->execute([
                ':sid' => $sid,
                ':uid' => $uid,
                ':em'  => (string) ($user['email'] ?? ''),
                ':nm'  => (string) ($user['name'] ?? ''),
                ':ip'  => $maskedIp,
                ':ua'  => $ua,
                ':now' => $now,
            ]);
            gs_prune_dead_sessions($pdo);
        } catch (Throwable) {
            // ignore
        }
    }
}

function gs_session_is_alive_on_disk(string $sid): ?bool
{
    if ($sid === '' || !preg_match('/^[a-zA-Z0-9,-]{22,128}$/', $sid) || ini_get('session.save_handler') !== 'files') {
        return null;
    }
    $savePath = (string) session_save_path();
    if ($savePath === '') {
        $savePath = sys_get_temp_dir();
    } elseif (str_contains($savePath, ';')) {
        $parts = explode(';', $savePath);
        $savePath = (string) end($parts);
    }
    if ($savePath === '' || !is_dir($savePath) || !is_readable($savePath)) {
        return null;
    }
    return is_file(rtrim($savePath, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid);
}

function gs_prune_dead_sessions(PDO $pdo, int $idleMaxSec = 86400): void
{
    try {
        $now = time();
        $nowIso = date('c', $now);
        $curSid = session_status() === PHP_SESSION_ACTIVE ? session_id() : '';
        $rows = $pdo->query('SELECT id, session_id, last_seen FROM user_sessions WHERE revoked_at IS NULL')->fetchAll(PDO::FETCH_ASSOC);
        $deadIds = [];
        foreach ($rows as $r) {
            $sid = (string) ($r['session_id'] ?? '');
            if ($curSid !== '' && $sid === $curSid) {
                continue;
            }
            $lastSeenTs = strtotime((string) ($r['last_seen'] ?? ''));
            $age = ($lastSeenTs !== false) ? ($now - $lastSeenTs) : ($idleMaxSec + 1);
            $onDisk = gs_session_is_alive_on_disk($sid);
            if ($age > $idleMaxSec || ($onDisk === false && $age > 120)) {
                $deadIds[] = (int) $r['id'];
            }
        }
        if ($deadIds) {
            $placeholders = implode(',', array_fill(0, count($deadIds), '?'));
            $stmt = $pdo->prepare("UPDATE user_sessions SET revoked_at = ? WHERE id IN ({$placeholders}) AND revoked_at IS NULL");
            $stmt->execute(array_merge([$nowIso], $deadIds));
        }
        $cutoff = date('c', $now - 7 * 86400);
        $pdo->prepare('DELETE FROM user_sessions WHERE revoked_at IS NOT NULL AND revoked_at < :cutoff')
            ->execute([':cutoff' => $cutoff]);
    } catch (Throwable) {
        // ignore pruning errors
    }
}

function logout(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        if (empty($_COOKIE[session_name()])) {
            return;
        }
        gs_ensure_session();
    }
    $sid = session_id();
    if ($sid !== '' && function_exists('get_db')) {
        try {
            get_db()->prepare('UPDATE user_sessions SET revoked_at = :now WHERE session_id = :sid')
                ->execute([':now' => date('c'), ':sid' => $sid]);
        } catch (Throwable) {
            // ignore
        }
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires'  => time() - 42000,
                'path'     => $params['path'],
                'domain'   => $params['domain'],
                'secure'   => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]
        );
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function csrf_token(): string
{
    gs_ensure_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_check(?string $token): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return false;
    }
    return $token !== null && $token !== '' && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}
