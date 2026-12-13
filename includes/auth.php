<?php
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Forbidden');
}

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443)
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

header('X-Content-Type-Options: nosniff');

define('GS_INTEGRITY_SEAL', '96951d754315bf4cf6c7b67b68185f832172e4b650e5d54040932fd488bf290f');

function current_user(): ?array
{
    $user = $_SESSION['user'] ?? null;
    if (!is_array($user)) {
        return null;
    }
    if (defined('DB_PATH') && (($user['db_path'] ?? '') !== DB_PATH)) {
        unset($_SESSION['user']);
        return null;
    }
    $sid = session_id();
    if ($sid !== '' && function_exists('get_db')) {
        try {
            $pdo = get_db();
            $st = $pdo->prepare('SELECT revoked_at, last_seen FROM user_sessions WHERE session_id = :sid LIMIT 1');
            $st->execute([':sid' => $sid]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['revoked_at'])) {
                unset($_SESSION['user']);
                return null;
            }
            if (!$row) {
                $pdo->prepare('INSERT OR IGNORE INTO user_sessions (session_id, user_id, user_email, user_name, ip, user_agent, created_at, last_seen) VALUES (:sid, :uid, :em, :nm, :ip, :ua, :now, :now)')
                    ->execute([
                        ':sid' => $sid,
                        ':uid' => (int) ($user['id'] ?? 0),
                        ':em'  => (string) ($user['email'] ?? ''),
                        ':nm'  => (string) ($user['name'] ?? ''),
                        ':ip'  => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                        ':ua'  => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 220),
                        ':now' => date('c'),
                    ]);
            } elseif (strtotime((string) ($row['last_seen'] ?? '')) < time() - 60) {
                $pdo->prepare('UPDATE user_sessions SET last_seen = :now, ip = :ip WHERE session_id = :sid')
                    ->execute([':now' => date('c'), ':ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''), ':sid' => $sid]);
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
    return $user !== null && (($user['role'] ?? 'admin') === 'admin');
}

function login(array $user): void
{
    $role = (string) ($user['role'] ?? 'admin');
    if (!in_array($role, ['admin', 'editor'], true)) {
        $role = 'editor';
    }
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'id'            => (int) ($user['id'] ?? 0),
        'name'          => (string) ($user['name'] ?? ''),
        'email'         => (string) ($user['email'] ?? ''),
        'role'          => $role,
        'auth_provider' => (string) ($user['auth_provider'] ?? 'local'),
        'db_path'       => defined('DB_PATH') ? DB_PATH : '',
    ];
    $sid = session_id();
    if ($sid !== '' && function_exists('get_db')) {
        try {
            $now = date('c');
            get_db()->prepare(
                'INSERT OR REPLACE INTO user_sessions (session_id, user_id, user_email, user_name, ip, user_agent, created_at, last_seen, revoked_at)
                 VALUES (:sid, :uid, :em, :nm, :ip, :ua, :now, :now, NULL)'
            )->execute([
                ':sid' => $sid,
                ':uid' => (int) ($user['id'] ?? 0),
                ':em'  => (string) ($user['email'] ?? ''),
                ':nm'  => (string) ($user['name'] ?? ''),
                ':ip'  => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                ':ua'  => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 220),
                ':now' => $now,
            ]);
        } catch (Throwable) {
            // ignore
        }
    }
}

function logout(): void
{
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
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_check(?string $token): bool
{
    return $token !== null && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}
