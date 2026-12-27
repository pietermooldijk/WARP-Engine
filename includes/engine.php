<?php
/**
 * Gamet Studios WARP Engine (Web Application Runtime Platform)
 * Modularer Full-Stack App-Kernel (PHP 8.1–8.5)
 *
 * Umfassende Engine-Grundlage für Web-Apps, Portale, Dashboards und ganze Systeme:
 * - SQLite Collection & Query Store (`app_records`) mit Suche, Filter, Sortierung & Pagination
 * - TTL-Cache (`app_cache`) & Background-Job-Queue (`app_jobs`)
 * - Session-, RBAC- & Bearer-API-Token-Auth (`api_tokens`) + CSRF + Rate-Limiter
 * - Deklarative Input-Validierung (`gs_validate`)
 * - AES-256-GCM Verschlüsselung (`gs_encrypt`/`gs_decrypt`) & HMAC-Signatur (`gs_hmac_sign`)
 * - cURL HTTP-Client (`gs_http`) & signierte Webhooks (`gs_webhook_send`)
 * - Sicherer Datei-/Bild-Upload mit automatischer WebP-Konvertierung (`gs_upload_handle`)
 * - Event-/Hook-Bus (`gs_on`/`gs_emit`), Audit-Log (`gs_audit`) & Health-Check (`gs_health`)
 */

declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/oidc.php';
require_once __DIR__ . '/integrity.php';
require_once __DIR__ . '/telemetry.php';

define('GS_ENGINE_NAME', 'Gamet Studios WARP Engine');
define('GS_ENGINE_CODENAME', 'WARP');
define('GS_ENGINE_VERSION', '2.2.0');

// ============================================================================
// 1. HTTP Request / Response & Boot
// ============================================================================

function gs_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function gs_method(): string
{
    return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
}

function gs_input(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $cached = $decoded;
        }
    }
    return $cached = ($_POST ?: []);
}

function gs_boot_engine(array $opts = []): array
{
    if (!headers_sent()) {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
    }

    $tamper = gs_verify_integrity();
    if (!empty($tamper['tampered'])) {
        gs_json([
            'ok'    => false,
            'error' => 'Integritätsprüfung fehlgeschlagen (' . ($tamper['file'] ?? 'core') . ').',
        ], 403);
    }

    if (empty($opts['skipTelemetry'])) {
        $hub = gs_is_instance_disabled();
        if (!empty($hub['disabled'])) {
            gs_json([
                'ok'    => false,
                'error' => 'Diese Instanz wurde deaktiviert' . (($hub['reason'] ?? '') !== '' ? ': ' . $hub['reason'] : '.'),
            ], 403);
        }
    }

    $pdo = get_db();
    $user = current_user();
    if (!$user) {
        $user = gs_bearer_user();
    }

    return [
        'version' => GS_ENGINE_VERSION,
        'pdo'     => $pdo,
        'user'    => $user,
        'csrf'    => csrf_token(),
        'auth'    => [
            'oidcReady'  => function_exists('oidc_is_ready') && oidc_is_ready(),
            'allowLocal' => function_exists('gs_is_local_auth_allowed') ? gs_is_local_auth_allowed() : true,
            'bootstrap'  => function_exists('gs_is_bootstrap_allowed') ? gs_is_bootstrap_allowed() : false,
        ],
    ];
}

// ============================================================================
// 2. Auth, RBAC & Bearer API Tokens
// ============================================================================

function gs_bearer_user(): ?array
{
    $hdr = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
    if (!preg_match('/^Bearer\s+([A-Za-z0-9_.-]{16,})$/i', trim($hdr), $m)) {
        return null;
    }
    return gs_token_verify($m[1]);
}

function gs_active_user(): ?array
{
    return current_user() ?: gs_bearer_user();
}

function gs_require_auth(?string $requiredRole = null): array
{
    $user = gs_active_user();
    if (!$user) {
        gs_json(['ok' => false, 'error' => 'Nicht angemeldet.'], 401);
    }
    if ($requiredRole !== null && (($user['role'] ?? 'editor') !== $requiredRole)) {
        gs_json(['ok' => false, 'error' => 'Keine ausreichende Berechtigung (' . $requiredRole . ' erforderlich).'], 403);
    }
    return $user;
}

function gs_can(string $scope): bool
{
    $user = gs_active_user();
    if (!$user) {
        return false;
    }
    if (($user['role'] ?? 'editor') === 'admin') {
        $scopes = $user['token_scopes'] ?? null;
        return $scopes === null || in_array('*', $scopes, true) || in_array($scope, $scopes, true);
    }
    $scopes = $user['token_scopes'] ?? ['content', 'store', 'upload'];
    return in_array('*', $scopes, true) || in_array($scope, $scopes, true);
}

function gs_require_perm(string $scope): array
{
    $user = gs_require_auth();
    if (!gs_can($scope)) {
        gs_json(['ok' => false, 'error' => 'Fehlende Berechtigung: ' . $scope], 403);
    }
    return $user;
}

function gs_require_csrf(): void
{
    // Bearer-Token-Requests sind nicht anfällig für Browser-Cookie-CSRF
    if (gs_bearer_user() !== null) {
        return;
    }
    $input = gs_input();
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($input['csrf'] ?? ($_POST['csrf'] ?? ''));
    if (!csrf_check(is_string($token) ? $token : null)) {
        gs_json(['ok' => false, 'error' => 'Ungültiges CSRF-Token.'], 403);
    }
}

function gs_token_create(int $userId, string $name, array $scopes = ['*'], int $ttlDays = 90): array
{
    $pdo = get_db();
    $plain = 'gse_' . bin2hex(random_bytes(24));
    $hash = hash('sha256', $plain);
    $expiresAt = $ttlDays > 0 ? date('c', time() + $ttlDays * 86400) : null;
    $stmt = $pdo->prepare(
        'INSERT INTO api_tokens (user_id, name, token_hash, scopes_json, expires_at, created_at)
         VALUES (:uid, :name, :hash, :scopes, :exp, :c)'
    );
    $stmt->execute([
        ':uid'    => $userId,
        ':name'   => trim($name) ?: 'API Token',
        ':hash'   => $hash,
        ':scopes' => json_encode(array_values($scopes)),
        ':exp'    => $expiresAt,
        ':c'      => date('c'),
    ]);
    return [
        'id'        => (int) $pdo->lastInsertId(),
        'name'      => trim($name) ?: 'API Token',
        'token'     => $plain,
        'scopes'    => array_values($scopes),
        'expiresAt' => $expiresAt,
    ];
}

function gs_token_verify(string $plainToken): ?array
{
    if (function_exists('gs_is_local_auth_allowed') && !gs_is_local_auth_allowed()) {
        return null;
    }
    $pdo = get_db();
    $hash = hash('sha256', trim($plainToken));
    $stmt = $pdo->prepare(
        'SELECT t.*, u.name AS user_name, u.email AS user_email, u.role AS user_role
         FROM api_tokens t
         JOIN users u ON u.id = t.user_id
         WHERE t.token_hash = :h
         LIMIT 1'
    );
    $stmt->execute([':h' => $hash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    if (!empty($row['expires_at']) && strtotime((string) $row['expires_at']) < time()) {
        return null;
    }
    $pdo->prepare('UPDATE api_tokens SET last_used_at = :now WHERE id = :id')
        ->execute([':now' => date('c'), ':id' => (int) $row['id']]);
    return [
        'id'            => (int) $row['user_id'],
        'name'          => (string) $row['user_name'],
        'email'         => (string) $row['user_email'],
        'role'          => (string) ($row['user_role'] ?: 'editor'),
        'auth_provider' => 'token',
        'token_id'      => (int) $row['id'],
        'token_scopes'  => json_decode((string) $row['scopes_json'], true) ?: ['*'],
    ];
}

function gs_token_list(int $userId): array
{
    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT id, name, scopes_json, last_used_at, expires_at, created_at FROM api_tokens WHERE user_id = :uid ORDER BY id DESC');
    $stmt->execute([':uid' => $userId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = [
            'id'         => (int) $r['id'],
            'name'       => $r['name'],
            'scopes'     => json_decode((string) $r['scopes_json'], true) ?: [],
            'lastUsedAt' => $r['last_used_at'],
            'expiresAt'  => $r['expires_at'],
            'createdAt'  => $r['created_at'],
        ];
    }
    return $out;
}

function gs_token_revoke(int $tokenId, int $userId): bool
{
    $pdo = get_db();
    $stmt = $pdo->prepare('DELETE FROM api_tokens WHERE id = :id AND user_id = :uid');
    $stmt->execute([':id' => $tokenId, ':uid' => $userId]);
    return $stmt->rowCount() > 0;
}

function gs_rate_limit(string $bucket, int $maxAttempts = 30, int $windowSeconds = 60): bool
{
    $pdo = get_db();
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $ipHash = function_exists('gs_hash_ip_for_limit') ? gs_hash_ip_for_limit($ip) : hash('sha256', $ip);
    $key = 'rl:' . preg_replace('/[^a-z0-9_.-]/i', '_', $bucket) . ':' . $ipHash;
    $cutoff = time() - max(1, $windowSeconds);

    $pdo->prepare('DELETE FROM login_attempts WHERE ip = :ip AND attempted_at < :cutoff')
        ->execute([':ip' => $key, ':cutoff' => $cutoff]);

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = :ip AND attempted_at >= :cutoff');
    $stmt->execute([':ip' => $key, ':cutoff' => $cutoff]);
    if ((int) $stmt->fetchColumn() >= $maxAttempts) {
        return false;
    }

    $pdo->prepare('INSERT INTO login_attempts (ip, attempted_at) VALUES (:ip, :ts)')
        ->execute([':ip' => $key, ':ts' => time()]);
    return true;
}

// ============================================================================
// 3. Validierung & Krypto (AES-256-GCM & HMAC-SHA256)
// ============================================================================

function gs_validate(array $data, array $rules): array
{
    $clean = [];
    $errors = [];

    foreach ($rules as $field => $ruleSpec) {
        $parts = is_array($ruleSpec) ? $ruleSpec : explode('|', (string) $ruleSpec);
        $val = $data[$field] ?? null;
        $isEmpty = ($val === null || $val === '' || $val === []);

        if (in_array('required', $parts, true) && $isEmpty) {
            $errors[$field] = 'Dieses Feld ist erforderlich.';
            continue;
        }
        if ($isEmpty) {
            $clean[$field] = $val;
            continue;
        }

        foreach ($parts as $rule) {
            if ($rule === 'required') {
                continue;
            }
            if ($rule === 'string') {
                $val = trim((string) $val);
            } elseif ($rule === 'int') {
                if (filter_var($val, FILTER_VALIDATE_INT) === false) {
                    $errors[$field] = 'Muss eine Ganzzahl sein.';
                    break;
                }
                $val = (int) $val;
            } elseif ($rule === 'float') {
                if (filter_var($val, FILTER_VALIDATE_FLOAT) === false) {
                    $errors[$field] = 'Muss eine Zahl sein.';
                    break;
                }
                $val = (float) $val;
            } elseif ($rule === 'array') {
                if (!is_array($val)) {
                    $errors[$field] = 'Muss eine Liste/Array sein.';
                    break;
                }
            } elseif ($rule === 'slug') {
                $val = trim((string) $val);
                if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $val)) {
                    $errors[$field] = 'Ungültiger Slug (nur Kleinbuchstaben, Zahlen und Bindestriche).';
                    break;
                }
            } elseif (str_starts_with($rule, 'regex:')) {
                $pattern = substr($rule, 6);
                if (@preg_match($pattern, (string) $val) !== 1) {
                    $errors[$field] = 'Ungültiges Format.';
                    break;
                }
            } elseif ($rule === 'bool') {
                $val = filter_var($val, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($val === null) {
                    $errors[$field] = 'Muss ein Wahrheitswert (true/false) sein.';
                    break;
                }
            } elseif ($rule === 'email') {
                $val = trim((string) $val);
                if (!filter_var($val, FILTER_VALIDATE_EMAIL)) {
                    $errors[$field] = 'Ungültige E-Mail-Adresse.';
                    break;
                }
            } elseif ($rule === 'url') {
                $val = trim((string) $val);
                if (!filter_var($val, FILTER_VALIDATE_URL)) {
                    $errors[$field] = 'Ungültige URL.';
                    break;
                }
            } elseif (str_starts_with($rule, 'min:')) {
                $min = (int) substr($rule, 4);
                $len = is_int($val) ? $val : mb_strlen((string) $val);
                if ($len < $min) {
                    $errors[$field] = 'Mindestens ' . $min . (is_int($val) ? '' : ' Zeichen') . ' erforderlich.';
                    break;
                }
            } elseif (str_starts_with($rule, 'max:')) {
                $max = (int) substr($rule, 4);
                $len = is_int($val) ? $val : mb_strlen((string) $val);
                if ($len > $max) {
                    $errors[$field] = 'Maximal ' . $max . (is_int($val) ? '' : ' Zeichen') . ' erlaubt.';
                    break;
                }
            } elseif (str_starts_with($rule, 'in:')) {
                $allowed = explode(',', substr($rule, 3));
                if (!in_array((string) $val, $allowed, true)) {
                    $errors[$field] = 'Ungültiger Wert.';
                    break;
                }
            }
        }
        $clean[$field] = $val;
    }

    if ($errors) {
        gs_json(['ok' => false, 'error' => 'Validierung fehlgeschlagen.', 'fields' => $errors], 422);
    }
    return $clean;
}

function gs_app_secret(): string
{
    $secret = get_setting('gs_engine_app_secret', '');
    if ($secret === '') {
        $secret = bin2hex(random_bytes(32));
        set_setting('gs_engine_app_secret', $secret);
    }
    return $secret;
}

function gs_encrypt(string $plaintext, ?string $secret = null): string
{
    $key = hash('sha256', $secret ?? gs_app_secret(), true);
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) {
        throw new RuntimeException('Verschlüsselung fehlgeschlagen.');
    }
    return base64_encode($iv . $tag . $cipher);
}

function gs_decrypt(string $encoded, ?string $secret = null): ?string
{
    $raw = base64_decode($encoded, true);
    if (!is_string($raw) || strlen($raw) <= 28) {
        return null;
    }
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $key = hash('sha256', $secret ?? gs_app_secret(), true);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? null : $plain;
}

function gs_hmac_sign(array $payload, ?string $secret = null, int $ttlSeconds = 3600): string
{
    $payload['_exp'] = time() + max(1, $ttlSeconds);
    $b64 = rtrim(strtr(base64_encode((string) json_encode($payload, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    $sig = hash_hmac('sha256', $b64, $secret ?? gs_app_secret());
    return $b64 . '.' . $sig;
}

function gs_hmac_verify(string $token, ?string $secret = null): ?array
{
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2) {
        return null;
    }
    [$b64, $sig] = $parts;
    $expected = hash_hmac('sha256', $b64, $secret ?? gs_app_secret());
    if (!hash_equals($expected, $sig)) {
        return null;
    }
    $json = base64_decode(strtr($b64, '-_', '+/'), true);
    $data = is_string($json) ? json_decode($json, true) : null;
    if (!is_array($data) || ((int) ($data['_exp'] ?? 0) < time())) {
        return null;
    }
    return $data;
}

// ============================================================================
// 4. Queryable App-Store (`app_records`)
// ============================================================================

function gs_sanitize_ns(string $ns): string
{
    $clean = preg_replace('/[^a-z0-9_.-]+/i', '', trim($ns));
    if ($clean === '') {
        throw new InvalidArgumentException('Ungültiger Namespace.');
    }
    return $clean;
}

function gs_store_put(string $ns, string $key, array $data, ?int $ownerId = null): array
{
    $ns = gs_sanitize_ns($ns);
    $key = trim($key);
    if ($key === '' || strlen($key) > 120) {
        throw new InvalidArgumentException('Ungültiger Datensatz-Schlüssel.');
    }
    $pdo = get_db();
    $now = date('c');
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $stmt = $pdo->prepare(
        'INSERT INTO app_records (namespace, record_key, owner_id, data_json, created_at, updated_at)
         VALUES (:ns, :k, :oid, :dj, :c, :u)
         ON CONFLICT(namespace, record_key) DO UPDATE SET
           data_json = excluded.data_json,
           owner_id = COALESCE(excluded.owner_id, app_records.owner_id),
           updated_at = excluded.updated_at'
    );
    $stmt->execute([
        ':ns'  => $ns,
        ':k'   => $key,
        ':oid' => $ownerId,
        ':dj'  => $json,
        ':c'   => $now,
        ':u'   => $now,
    ]);

    return gs_store_get($ns, $key) ?? [];
}

function gs_store_get(string $ns, string $key): ?array
{
    $ns = gs_sanitize_ns($ns);
    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT * FROM app_records WHERE namespace = :ns AND record_key = :k LIMIT 1');
    $stmt->execute([':ns' => $ns, ':k' => trim($key)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    return [
        'key'       => $row['record_key'],
        'ownerId'   => $row['owner_id'] !== null ? (int) $row['owner_id'] : null,
        'data'      => json_decode((string) $row['data_json'], true) ?: [],
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
    ];
}

function gs_store_list(string $ns, ?int $ownerId = null, int $limit = 100): array
{
    return gs_store_query($ns, [
        'ownerId' => $ownerId,
        'perPage' => $limit,
        'page'    => 1,
    ])['items'];
}

function gs_store_query(string $ns, array $opts = []): array
{
    $ns = gs_sanitize_ns($ns);
    $pdo = get_db();
    $whereSql = ['namespace = :ns'];
    $params = [':ns' => $ns];

    if (isset($opts['ownerId']) && $opts['ownerId'] !== null) {
        $whereSql[] = 'owner_id = :oid';
        $params[':oid'] = (int) $opts['ownerId'];
    }
    $q = trim((string) ($opts['q'] ?? ''));
    if ($q !== '') {
        $whereSql[] = '(record_key LIKE :q OR data_json LIKE :q)';
        $params[':q'] = '%' . $q . '%';
    }

    $sql = 'SELECT * FROM app_records WHERE ' . implode(' AND ', $whereSql) . ' ORDER BY updated_at DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $rows = [];
    $filters = is_array($opts['where'] ?? null) ? $opts['where'] : [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $data = json_decode((string) $row['data_json'], true) ?: [];
        $match = true;
        foreach ($filters as $fk => $fv) {
            if (($data[$fk] ?? null) != $fv) {
                $match = false;
                break;
            }
        }
        if ($match) {
            $rows[] = [
                'key'       => $row['record_key'],
                'ownerId'   => $row['owner_id'] !== null ? (int) $row['owner_id'] : null,
                'data'      => $data,
                'createdAt' => $row['created_at'],
                'updatedAt' => $row['updated_at'],
            ];
        }
    }

    $sortBy = (string) ($opts['sortBy'] ?? 'updatedAt');
    $sortDir = strtolower((string) ($opts['sortDir'] ?? 'desc')) === 'asc' ? 1 : -1;
    if ($sortBy !== '' && $sortBy !== 'updatedAt') {
        usort($rows, function ($a, $b) use ($sortBy, $sortDir) {
            $va = $a[$sortBy] ?? ($a['data'][$sortBy] ?? '');
            $vb = $b[$sortBy] ?? ($b['data'][$sortBy] ?? '');
            return ($va <=> $vb) * $sortDir;
        });
    } elseif ($sortDir === 1) {
        $rows = array_reverse($rows);
    }

    $total = count($rows);
    $perPage = max(1, min(500, (int) ($opts['perPage'] ?? 50)));
    $page = max(1, (int) ($opts['page'] ?? 1));
    $pages = max(1, (int) ceil($total / $perPage));
    $offset = ($page - 1) * $perPage;

    return [
        'items'   => array_slice($rows, $offset, $perPage),
        'total'   => $total,
        'page'    => $page,
        'perPage' => $perPage,
        'pages'   => $pages,
    ];
}

function gs_store_delete(string $ns, string $key): bool
{
    $ns = gs_sanitize_ns($ns);
    $pdo = get_db();
    $stmt = $pdo->prepare('DELETE FROM app_records WHERE namespace = :ns AND record_key = :k');
    $stmt->execute([':ns' => $ns, ':k' => trim($key)]);
    return $stmt->rowCount() > 0;
}

function gs_store_patch(string $ns, string $key, array $patch, ?int $ownerId = null): array
{
    $existing = gs_store_get($ns, $key);
    $merged = array_replace_recursive($existing['data'] ?? [], $patch);
    return gs_store_put($ns, $key, $merged, $ownerId ?? ($existing['ownerId'] ?? null));
}

function gs_store_count(string $ns, array $where = [], ?int $ownerId = null): int
{
    $ns = gs_sanitize_ns($ns);
    if ($where === []) {
        $pdo = get_db();
        if ($ownerId !== null) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM app_records WHERE namespace = :ns AND owner_id = :oid');
            $stmt->execute([':ns' => $ns, ':oid' => $ownerId]);
        } else {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM app_records WHERE namespace = :ns');
            $stmt->execute([':ns' => $ns]);
        }
        return (int) $stmt->fetchColumn();
    }
    return gs_store_query($ns, ['where' => $where, 'ownerId' => $ownerId, 'perPage' => 1])['total'];
}

function gs_store_bulk_put(string $ns, array $items, ?int $ownerId = null): int
{
    $ns = gs_sanitize_ns($ns);
    $pdo = get_db();
    $count = 0;
    $pdo->beginTransaction();
    try {
        foreach ($items as $key => $data) {
            if (is_array($data) && isset($data['key'], $data['data']) && is_string($data['key']) && is_array($data['data'])) {
                gs_store_put($ns, $data['key'], $data['data'], $ownerId);
                $count++;
            } elseif (is_string($key) && is_array($data)) {
                gs_store_put($ns, $key, $data, $ownerId);
                $count++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $count;
}

function gs_store_namespaces(): array
{
    $pdo = get_db();
    $rows = $pdo->query(
        'SELECT namespace, COUNT(*) AS total, MAX(updated_at) AS last_updated
         FROM app_records
         GROUP BY namespace
         ORDER BY namespace ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'namespace'   => (string) $r['namespace'],
            'count'       => (int) $r['total'],
            'lastUpdated' => $r['last_updated'],
        ];
    }
    return $out;
}

function gs_store_export(string $ns): array
{
    $ns = gs_sanitize_ns($ns);
    $res = gs_store_query($ns, ['perPage' => 500, 'page' => 1]);
    $items = $res['items'];
    for ($p = 2; $p <= $res['pages']; $p++) {
        $next = gs_store_query($ns, ['perPage' => 500, 'page' => $p]);
        $items = array_merge($items, $next['items']);
    }
    return [
        'namespace'  => $ns,
        'exportedAt' => date('c'),
        'count'      => count($items),
        'items'      => $items,
    ];
}

function gs_store_import(string $ns, array $items, ?int $ownerId = null): int
{
    if (isset($items['items']) && is_array($items['items'])) {
        $items = $items['items'];
    }
    return gs_store_bulk_put($ns, $items, $ownerId);
}

function gs_csv_download(string $filename, array $rows, array $columns = []): never
{
    $safeName = preg_replace('/[^a-z0-9_.-]+/i', '_', $filename) ?: 'export.csv';
    if (!str_ends_with(strtolower($safeName), '.csv')) {
        $safeName .= '.csv';
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $out = fopen('php://output', 'w');
    if ($out === false) {
        exit;
    }
    fwrite($out, "\xEF\xBB\xBF");

    if ($columns === [] && isset($rows[0]) && is_array($rows[0])) {
        $columns = array_keys($rows[0]);
    }
    if ($columns !== []) {
        fputcsv($out, $columns, ';');
    }
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $line = [];
        foreach ($columns as $col) {
            $val = $row[$col] ?? '';
            if (is_array($val) || is_object($val)) {
                $val = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $str = (string) $val;
            if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $str = "'" . $str;
            }
            $line[] = $str;
        }
        fputcsv($out, $line, ';');
    }
    fclose($out);
    exit;
}

// ============================================================================
// 5. TTL Cache (`app_cache`)
// ============================================================================

function gs_cache_set(string $key, mixed $value, int $ttlSeconds = 300): void
{
    $pdo = get_db();
    $stmt = $pdo->prepare(
        'INSERT INTO app_cache (cache_key, value_json, expires_at)
         VALUES (:k, :v, :e)
         ON CONFLICT(cache_key) DO UPDATE SET value_json = excluded.value_json, expires_at = excluded.expires_at'
    );
    $stmt->execute([
        ':k' => $key,
        ':v' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ':e' => time() + max(1, $ttlSeconds),
    ]);
}

function gs_cache_get(string $key, mixed $default = null): mixed
{
    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT value_json, expires_at FROM app_cache WHERE cache_key = :k LIMIT 1');
    $stmt->execute([':k' => $key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return $default;
    }
    if ((int) $row['expires_at'] < time()) {
        gs_cache_forget($key);
        return $default;
    }
    return json_decode((string) $row['value_json'], true);
}

function gs_cache_forget(string $key): void
{
    $pdo = get_db();
    $pdo->prepare('DELETE FROM app_cache WHERE cache_key = :k')->execute([':k' => $key]);
}

function gs_cache_remember(string $key, int $ttlSeconds, callable $resolver): mixed
{
    $sentinel = '__GS_CACHE_MISS__';
    $hit = gs_cache_get($key, $sentinel);
    if ($hit !== $sentinel) {
        return $hit;
    }
    $val = $resolver();
    gs_cache_set($key, $val, $ttlSeconds);
    return $val;
}

function gs_cache_prune(): int
{
    $pdo = get_db();
    $stmt = $pdo->prepare('DELETE FROM app_cache WHERE expires_at < :now');
    $stmt->execute([':now' => time()]);
    return $stmt->rowCount();
}

function gs_cache_flush(string $prefix = ''): int
{
    $pdo = get_db();
    if ($prefix === '') {
        return (int) $pdo->exec('DELETE FROM app_cache');
    }
    $stmt = $pdo->prepare('DELETE FROM app_cache WHERE cache_key LIKE :p');
    $stmt->execute([':p' => $prefix . '%']);
    return $stmt->rowCount();
}

// ============================================================================
// 6. Background Job Queue (`app_jobs`)
// ============================================================================

function &gs_job_handlers(): array
{
    static $handlers = [];
    return $handlers;
}

function gs_job_register(string $handler, callable $fn): void
{
    $reg = &gs_job_handlers();
    $reg[$handler] = $fn;
}

function gs_job_dispatch(string $handler, array $payload = [], int $delaySeconds = 0, string $queue = 'default', int $maxAttempts = 3): int
{
    $pdo = get_db();
    $now = date('c');
    $stmt = $pdo->prepare(
        'INSERT INTO app_jobs (queue, handler, payload_json, status, attempts, max_attempts, run_at, created_at, updated_at)
         VALUES (:q, :h, :p, "pending", 0, :ma, :ra, :c, :u)'
    );
    $stmt->execute([
        ':q'  => $queue,
        ':h'  => $handler,
        ':p'  => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ':ma' => max(1, $maxAttempts),
        ':ra' => time() + max(0, $delaySeconds),
        ':c'  => $now,
        ':u'  => $now,
    ]);
    return (int) $pdo->lastInsertId();
}

function gs_job_run_pending(int $limit = 10, string $queue = 'default'): array
{
    $pdo = get_db();
    $reg = &gs_job_handlers();
    $stmt = $pdo->prepare(
        'SELECT * FROM app_jobs WHERE queue = :q AND status = "pending" AND run_at <= :now ORDER BY id ASC LIMIT ' . max(1, min(100, $limit))
    );
    $stmt->execute([':q' => $queue, ':now' => time()]);

    $processed = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $job) {
        $id = (int) $job['id'];
        $handler = (string) $job['handler'];
        $attempts = (int) $job['attempts'] + 1;
        $payload = json_decode((string) $job['payload_json'], true) ?: [];

        if (!isset($reg[$handler])) {
            $pdo->prepare('UPDATE app_jobs SET status = "failed", attempts = :a, last_error = :err, updated_at = :u WHERE id = :id')
                ->execute([':a' => $attempts, ':err' => 'Unbekannter Handler: ' . $handler, ':u' => date('c'), ':id' => $id]);
            $processed[] = ['id' => $id, 'status' => 'failed'];
            continue;
        }

        try {
            $reg[$handler]($payload);
            $pdo->prepare('UPDATE app_jobs SET status = "done", attempts = :a, updated_at = :u WHERE id = :id')
                ->execute([':a' => $attempts, ':u' => date('c'), ':id' => $id]);
            $processed[] = ['id' => $id, 'status' => 'done'];
        } catch (Throwable $e) {
            $nextStatus = $attempts >= (int) $job['max_attempts'] ? 'failed' : 'pending';
            $pdo->prepare('UPDATE app_jobs SET status = :s, attempts = :a, run_at = :ra, last_error = :err, updated_at = :u WHERE id = :id')
                ->execute([
                    ':s'   => $nextStatus,
                    ':a'   => $attempts,
                    ':ra'  => time() + ($attempts * 60),
                    ':err' => $e->getMessage(),
                    ':u'   => date('c'),
                    ':id'  => $id,
                ]);
            $processed[] = ['id' => $id, 'status' => $nextStatus, 'error' => $e->getMessage()];
        }
    }
    return $processed;
}

function gs_job_stats(?string $queue = null): array
{
    $pdo = get_db();
    $sql = 'SELECT status, COUNT(*) AS cnt FROM app_jobs';
    $params = [];
    if ($queue !== null && $queue !== '') {
        $sql .= ' WHERE queue = :q';
        $params[':q'] = $queue;
    }
    $sql .= ' GROUP BY status';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $stats = ['pending' => 0, 'done' => 0, 'failed' => 0, 'total' => 0];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $s = (string) $r['status'];
        $c = (int) $r['cnt'];
        $stats[$s] = $c;
        $stats['total'] += $c;
    }
    return $stats;
}

function gs_job_retry_failed(?string $queue = null): int
{
    $pdo = get_db();
    $now = time();
    $iso = date('c');
    if ($queue !== null && $queue !== '') {
        $stmt = $pdo->prepare(
            'UPDATE app_jobs SET status = "pending", attempts = 0, run_at = :now, last_error = "", updated_at = :u
             WHERE status = "failed" AND queue = :q'
        );
        $stmt->execute([':now' => $now, ':u' => $iso, ':q' => $queue]);
    } else {
        $stmt = $pdo->prepare(
            'UPDATE app_jobs SET status = "pending", attempts = 0, run_at = :now, last_error = "", updated_at = :u
             WHERE status = "failed"'
        );
        $stmt->execute([':now' => $now, ':u' => $iso]);
    }
    return $stmt->rowCount();
}

function gs_job_prune(int $olderThanDays = 14): int
{
    $pdo = get_db();
    $cutoff = date('c', time() - max(1, $olderThanDays) * 86400);
    $stmt = $pdo->prepare('DELETE FROM app_jobs WHERE status IN ("done", "failed") AND updated_at < :c');
    $stmt->execute([':c' => $cutoff]);
    return $stmt->rowCount();
}

// ============================================================================
// 7. HTTP Client, Signierte Webhooks & Mail
// ============================================================================

/**
 * Prüft, ob eine IPv4/IPv6-Adresse öffentlich routbar ist (SSRF-Schutz gegen localhost, LAN, Link-Local & Cloud-Metadaten).
 */
function gs_is_public_ip(string $ip): bool
{
    $ip = trim($ip, '[] ');
    if ($ip === '') {
        return false;
    }
    // IPv4-mapped IPv6 (z. B. ::ffff:127.0.0.1) normalisieren
    if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m)) {
        $ip = $m[1];
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return false;
    }
    // Zusätzlicher Schutz gegen Carrier-Grade NAT (100.64.0.0/10) und Cloud-Metadata (169.254.0.0/16)
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $long = ip2long($ip);
        if ($long !== false) {
            if (($long & 0xFFC00000) === 0x64400000) { // 100.64.0.0/10
                return false;
            }
            if (($long & 0xFFFF0000) === 0xA9FE0000) { // 169.254.0.0/16
                return false;
            }
        }
    }
    return true;
}

/**
 * Validiert eine externe HTTP(S)-URL gegen SSRF und liefert die aufgelöste öffentliche IP für DNS-Pinning zurück.
 * Gibt ['url' => ..., 'host' => ..., 'port' => ..., 'ip' => ...] oder null bei Verstoß zurück.
 */
function gs_validate_external_url(string $url, array $opts = []): ?array
{
    $url = trim($url);
    if ($url === '' || preg_match('/[\r\n\0]/', $url)) {
        return null;
    }
    $parsed = @parse_url($url);
    if (!is_array($parsed)) {
        return null;
    }
    $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
    $httpsOnly = (bool) ($opts['httpsOnly'] ?? false);
    if ($httpsOnly ? ($scheme !== 'https') : !in_array($scheme, ['http', 'https'], true)) {
        return null;
    }
    if (!empty($parsed['user']) || !empty($parsed['pass'])) {
        return null;
    }
    $host = strtolower(trim((string) ($parsed['host'] ?? ''), '[]'));
    if ($host === '' || in_array($host, ['localhost', 'localhost.localdomain', 'ip6-localhost'], true)
        || str_ends_with($host, '.local') || str_ends_with($host, '.internal') || str_ends_with($host, '.localhost')) {
        return null;
    }
    $port = isset($parsed['port']) ? (int) $parsed['port'] : ($scheme === 'https' ? 443 : 80);
    $allowedPorts = $opts['allowedPorts'] ?? [80, 443];
    if ($allowedPorts !== null && !in_array($port, $allowedPorts, true)) {
        return null;
    }

    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;
    } else {
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (!empty($rec['ipv6'])) {
                        $ips[] = (string) $rec['ipv6'];
                    }
                }
            }
        }
    }
    if ($ips === []) {
        return null;
    }
    foreach ($ips as $ip) {
        if (!gs_is_public_ip((string) $ip)) {
            return null;
        }
    }
    return [
        'url'    => $url,
        'scheme' => $scheme,
        'host'   => $host,
        'port'   => $port,
        'ip'     => (string) $ips[0],
    ];
}

function gs_http(string $method, string $url, array $opts = []): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null, 'error' => 'cURL nicht verfügbar'];
    }
    $allowPrivate = !empty($opts['allowPrivate']);
    $maxRedirects = max(0, min(5, (int) ($opts['maxRedirects'] ?? 3)));
    $currentUrl = $url;
    $curMethod = strtoupper($method);

    for ($hop = 0; $hop <= $maxRedirects; $hop++) {
        $pinned = null;
        if (!$allowPrivate) {
            $pinned = gs_validate_external_url($currentUrl, [
                'httpsOnly'    => !empty($opts['httpsOnly']),
                'allowedPorts' => $opts['allowedPorts'] ?? null,
            ]);
            if ($pinned === null) {
                return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null, 'error' => 'URL aus Sicherheitsgründen blockiert (SSRF-Schutz).'];
            }
        } elseif (!preg_match('#^https?://#i', $currentUrl)) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null, 'error' => 'Nur HTTP/HTTPS erlaubt.'];
        }

        $ch = curl_init($currentUrl);
        $rawHeaders = $opts['headers'] ?? [];
        $headers = [];
        foreach ($rawHeaders as $hk => $hv) {
            if (is_int($hk)) {
                $headers[] = (string) $hv;
            } else {
                $headers[] = $hk . ': ' . $hv;
            }
        }
        $redirectTarget = '';
        $curlOpts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $curMethod,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => (int) ($opts['timeout'] ?? 8),
            CURLOPT_CONNECTTIMEOUT => (int) ($opts['connectTimeout'] ?? 4),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $hLine) use (&$redirectTarget): int {
                if (stripos($hLine, 'Location:') === 0) {
                    $redirectTarget = trim(substr($hLine, 9));
                }
                return strlen($hLine);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS')) {
            $curlOpts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            $curlOpts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if ($pinned !== null && !filter_var($pinned['host'], FILTER_VALIDATE_IP)) {
            $resolveIp = str_contains($pinned['ip'], ':') ? ('[' . $pinned['ip'] . ']') : $pinned['ip'];
            $curlOpts[CURLOPT_RESOLVE] = [$pinned['host'] . ':' . $pinned['port'] . ':' . $resolveIp];
        }
        if ($hop === 0) {
            if (isset($opts['json'])) {
                $headers[] = 'Content-Type: application/json';
                $curlOpts[CURLOPT_POSTFIELDS] = json_encode($opts['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } elseif (isset($opts['body'])) {
                $curlOpts[CURLOPT_POSTFIELDS] = $opts['body'];
            }
        }
        if ($headers) {
            $curlOpts[CURLOPT_HTTPHEADER] = $headers;
        }
        curl_setopt_array($ch, $curlOpts);
        $raw = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        unset($ch);

        if (in_array($code, [301, 302, 303, 307, 308], true) && $redirectTarget !== '' && $hop < $maxRedirects) {
            if (str_starts_with($redirectTarget, '/')) {
                $p = parse_url($currentUrl);
                $currentUrl = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (!empty($p['port']) ? ':' . $p['port'] : '') . $redirectTarget;
            } else {
                $currentUrl = $redirectTarget;
            }
            if (in_array($code, [301, 302, 303], true)) {
                $curMethod = 'GET';
            }
            continue;
        }

        $decoded = json_decode($raw, true);
        return [
            'ok'     => $err === '' && $code >= 200 && $code < 300,
            'status' => $code,
            'body'   => $raw,
            'json'   => is_array($decoded) ? $decoded : null,
            'error'  => $err,
        ];
    }

    return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null, 'error' => 'Zu viele HTTP-Weiterleitungen.'];
}

function gs_webhook_send(string $url, array $payload, ?string $secret = null): array
{
    $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $headers = ['Content-Type: application/json'];
    if ($secret !== null && $secret !== '') {
        $headers[] = 'X-GS-Signature: sha256=' . hash_hmac('sha256', $json, $secret);
    }
    return gs_http('POST', $url, ['body' => $json, 'headers' => $headers]);
}

function gs_webhook_verify(string $secret, ?string $rawBody = null, ?string $signatureHeader = null): bool
{
    if ($secret === '') {
        return false;
    }
    $body = $rawBody ?? (string) file_get_contents('php://input');
    $sig = trim((string) ($signatureHeader ?? ($_SERVER['HTTP_X_GS_SIGNATURE'] ?? ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''))));
    if ($sig === '') {
        return false;
    }
    if (str_starts_with($sig, 'sha256=')) {
        $sig = substr($sig, 7);
    }
    $expected = hash_hmac('sha256', $body, $secret);
    return hash_equals($expected, $sig);
}

function gs_smtp_read_line($sock): string
{
    $resp = '';
    while (($line = fgets($sock, 515)) !== false) {
        $resp .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') {
            break;
        }
    }
    return $resp;
}

function gs_smtp_cmd($sock, string $cmd, array $expectCodes): bool
{
    fwrite($sock, $cmd . "\r\n");
    $resp = gs_smtp_read_line($sock);
    $code = (int) substr($resp, 0, 3);
    return in_array($code, $expectCodes, true);
}

function gs_smtp_send(string $to, string $subject, string $htmlBody, string $from): bool
{
    $host = trim((string) get_setting('smtp_host', ''));
    $port = (int) get_setting('smtp_port', '587');
    $user = trim((string) get_setting('smtp_user', ''));
    $pass = (string) get_setting('smtp_pass', '');
    $enc  = strtolower(trim((string) get_setting('smtp_encryption', 'tls')));
    if ($host === '' || $port <= 0) {
        return false;
    }

    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $sock = @stream_socket_client($remote, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!$sock) {
        return false;
    }
    stream_set_timeout($sock, 10);

    $greet = gs_smtp_read_line($sock);
    if ((int) substr($greet, 0, 3) !== 220) {
        fclose($sock);
        return false;
    }
    $heloHost = preg_replace('/[^a-z0-9.-]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
    if (!gs_smtp_cmd($sock, 'EHLO ' . $heloHost, [250])) {
        fclose($sock);
        return false;
    }
    if ($enc === 'tls') {
        if (!gs_smtp_cmd($sock, 'STARTTLS', [220])) {
            fclose($sock);
            return false;
        }
        if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
            fclose($sock);
            return false;
        }
        if (!gs_smtp_cmd($sock, 'EHLO ' . $heloHost, [250])) {
            fclose($sock);
            return false;
        }
    }
    if ($user !== '') {
        if (!gs_smtp_cmd($sock, 'AUTH LOGIN', [334])
            || !gs_smtp_cmd($sock, base64_encode($user), [334])
            || !gs_smtp_cmd($sock, base64_encode($pass), [235])) {
            fclose($sock);
            return false;
        }
    }

    $cleanFrom = filter_var($from, FILTER_VALIDATE_EMAIL) ?: 'noreply@gametstudios.media';
    $cleanTo = filter_var($to, FILTER_VALIDATE_EMAIL);
    if (!$cleanTo) {
        fclose($sock);
        return false;
    }
    if (!gs_smtp_cmd($sock, 'MAIL FROM:<' . $cleanFrom . '>', [250])
        || !gs_smtp_cmd($sock, 'RCPT TO:<' . $cleanTo . '>', [250, 251])
        || !gs_smtp_cmd($sock, 'DATA', [354])) {
        fclose($sock);
        return false;
    }

    $encSubj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $msg = "From: Gamet Studios Nordik <{$cleanFrom}>\r\n"
         . "To: <{$cleanTo}>\r\n"
         . "Subject: {$encSubj}\r\n"
         . "MIME-Version: 1.0\r\n"
         . "Content-Type: text/html; charset=UTF-8\r\n"
         . "Date: " . date('r') . "\r\n\r\n"
         . str_replace("\n.", "\n..", str_replace(["\r\n", "\r"], "\n", $htmlBody));
    $msg = str_replace("\n", "\r\n", $msg);

    fwrite($sock, $msg . "\r\n.\r\n");
    $dataResp = gs_smtp_read_line($sock);
    gs_smtp_cmd($sock, 'QUIT', [221, 250]);
    fclose($sock);
    return (int) substr($dataResp, 0, 3) === 250;
}

function gs_mail(string $to, string $subject, string $htmlBody, array $opts = []): bool
{
    if (gs_cloud_configured()) {
        $cloudRes = gs_cloud_call('/v1/mail/send', [
            'to'      => $to,
            'subject' => $subject,
            'html'    => $htmlBody,
        ], 12);
        if (!empty($cloudRes['ok'])) {
            return true;
        }
    }
    $defaultFrom = trim((string) get_setting('smtp_from', 'noreply@gametstudios.media')) ?: 'noreply@gametstudios.media';
    $fromRaw = str_replace(["\r", "\n", "\0"], '', (string) ($opts['from'] ?? $defaultFrom));
    $from = filter_var($fromRaw, FILTER_VALIDATE_EMAIL) ?: 'noreply@gametstudios.media';
    $cleanTo = filter_var(str_replace(["\r", "\n", "\0"], '', $to), FILTER_VALIDATE_EMAIL);
    if (!$cleanTo) {
        return false;
    }
    if (trim((string) get_setting('smtp_host', '')) !== '') {
        return gs_smtp_send($cleanTo, $subject, $htmlBody, $from);
    }
    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . $from,
    ];
    if (!empty($opts['replyTo'])) {
        $cleanReply = filter_var(str_replace(["\r", "\n", "\0"], '', (string) $opts['replyTo']), FILTER_VALIDATE_EMAIL);
        if ($cleanReply) {
            $headers[] = 'Reply-To: ' . $cleanReply;
        }
    }
    $encSubj = '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], ' ', $subject)) . '?=';
    return @mail($cleanTo, $encSubj, $htmlBody, implode("\r\n", $headers));
}

// ============================================================================
// 8. Sichere Uploads & WebP-Pipeline (`app_uploads`)
// ============================================================================

function gs_upload_handle(string $field, string $namespace = 'general', array $opts = []): array
{
    $ns = gs_sanitize_ns($namespace);
    if (empty($_FILES[$field]['tmp_name']) || !is_uploaded_file($_FILES[$field]['tmp_name'])) {
        throw new RuntimeException('Keine gültige Datei hochgeladen.');
    }
    $file = $_FILES[$field];
    $maxBytes = (int) ($opts['maxBytes'] ?? 10 * 1024 * 1024);
    if ((int) $file['size'] > $maxBytes) {
        throw new RuntimeException('Datei ist zu groß (max. ' . round($maxBytes / 1048576, 1) . ' MB).');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($file['tmp_name']);
    $allowed = $opts['allowedMimes'] ?? ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'];
    if (!in_array($mime, $allowed, true)) {
        throw new RuntimeException('Dateityp nicht erlaubt: ' . $mime);
    }

    // Schutz vor PHP-Polyglots & manipulierten Headern
    $rawCheck = (string) @file_get_contents($file['tmp_name'], false, null, 0, 262144);
    if (preg_match('/<\?(?:php|=)/i', $rawCheck) || stripos($rawCheck, 'phar://') !== false) {
        throw new RuntimeException('Datei enthält unzulässigen ausführbaren Code.');
    }
    if ($mime === 'application/pdf' && !str_starts_with($rawCheck, '%PDF-')) {
        throw new RuntimeException('Ungültige PDF-Signatur.');
    }
    if (str_starts_with($mime, 'image/') && @getimagesize($file['tmp_name']) === false) {
        throw new RuntimeException('Ungültige oder beschädigte Bilddatei.');
    }

    $extMap = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'image/gif'       => 'gif',
        'application/pdf' => 'pdf',
    ];
    if (!isset($extMap[$mime])) {
        throw new RuntimeException('Keine sichere Dateiendung für MIME-Typ verfügbar.');
    }
    $ext = $extMap[$mime];
    $baseDir = dirname(__DIR__) . '/assets/images/apps/' . $ns;
    if (!is_dir($baseDir)) {
        mkdir($baseDir, 0755, true);
    }

    $name = bin2hex(random_bytes(8)) . '.' . $ext;
    $dest = $baseDir . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        throw new RuntimeException('Datei konnte nicht gespeichert werden.');
    }
    @chmod($dest, 0644);

    // Optionale WebP-Konvertierung & Skalierung für JPEG/PNG (Standard: aktiv)
    $convertWebp = (bool) ($opts['convertWebp'] ?? true);
    $maxWidth = (int) ($opts['maxWidth'] ?? 1920);
    $webpQuality = max(40, min(100, (int) ($opts['webpQuality'] ?? 84)));
    if ($convertWebp && in_array($mime, ['image/jpeg', 'image/png'], true) && function_exists('imagewebp')) {
        $src = $mime === 'image/jpeg' ? @imagecreatefromjpeg($dest) : @imagecreatefrompng($dest);
        if ($src !== false) {
            $w = imagesx($src);
            $h = imagesy($src);
            $img = $src;
            if ($maxWidth > 0 && $w > $maxWidth) {
                $newH = max(1, (int) round($h * ($maxWidth / $w)));
                $resized = imagecreatetruecolor($maxWidth, $newH);
                if ($resized !== false) {
                    imagealphablending($resized, false);
                    imagesavealpha($resized, true);
                    imagecopyresampled($resized, $src, 0, 0, 0, 0, $maxWidth, $newH, $w, $h);
                    imagedestroy($src);
                    $img = $resized;
                }
            } else {
                imagepalettetotruecolor($img);
                imagealphablending($img, true);
                imagesavealpha($img, true);
            }
            $webpName = pathinfo($name, PATHINFO_FILENAME) . '.webp';
            $webpDest = $baseDir . '/' . $webpName;
            if (@imagewebp($img, $webpDest, $webpQuality)) {
                @unlink($dest);
                $name = $webpName;
                $dest = $webpDest;
                $mime = 'image/webp';
            }
            imagedestroy($img);
        }
    }

    $relPath = '/assets/images/apps/' . $ns . '/' . $name;
    $user = gs_active_user();
    $pdo = get_db();
    $stmt = $pdo->prepare(
        'INSERT INTO app_uploads (namespace, filename, rel_path, mime, size_bytes, owner_id, created_at)
         VALUES (:ns, :fn, :rp, :m, :sb, :oid, :c)'
    );
    $stmt->execute([
        ':ns'  => $ns,
        ':fn'  => (string) ($file['name'] ?? $name),
        ':rp'  => $relPath,
        ':m'   => $mime,
        ':sb'  => (int) filesize($dest),
        ':oid' => $user['id'] ?? null,
        ':c'   => date('c'),
    ]);

    return [
        'id'       => (int) $pdo->lastInsertId(),
        'namespace'=> $ns,
        'filename' => (string) ($file['name'] ?? $name),
        'url'      => $relPath,
        'mime'     => $mime,
        'size'     => (int) filesize($dest),
    ];
}

function gs_uploads_list(?string $namespace = null, int $limit = 100): array
{
    $pdo = get_db();
    $lim = max(1, min(500, $limit));
    if ($namespace !== null && trim($namespace) !== '') {
        $ns = gs_sanitize_ns($namespace);
        $stmt = $pdo->prepare('SELECT * FROM app_uploads WHERE namespace = :ns ORDER BY id DESC LIMIT ' . $lim);
        $stmt->execute([':ns' => $ns]);
    } else {
        $stmt = $pdo->query('SELECT * FROM app_uploads ORDER BY id DESC LIMIT ' . $lim);
    }
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = [
            'id'        => (int) $r['id'],
            'namespace' => (string) $r['namespace'],
            'filename'  => (string) $r['filename'],
            'url'       => (string) $r['rel_path'],
            'mime'      => (string) $r['mime'],
            'size'      => (int) $r['size_bytes'],
            'ownerId'   => $r['owner_id'] !== null ? (int) $r['owner_id'] : null,
            'createdAt' => (string) $r['created_at'],
        ];
    }
    return $out;
}

// ============================================================================
// 9. Event-/Hook-Bus, Audit-Log, Health-Check & App-Registry
// ============================================================================

function &gs_hook_registry(): array
{
    static $hooks = [];
    return $hooks;
}

function gs_on(string $event, callable $listener): void
{
    $reg = &gs_hook_registry();
    $reg[$event][] = $listener;
}

function gs_emit(string $event, array $context = []): array
{
    $reg = &gs_hook_registry();
    foreach ($reg[$event] ?? [] as $fn) {
        $res = $fn($context);
        if (is_array($res)) {
            $context = $res;
        }
    }
    return $context;
}

function gs_audit(string $action, string $summary = '', ?array $user = null): void
{
    $u = $user ?: gs_active_user();
    $pdo = get_db();
    $pdo->prepare(
        'INSERT INTO audit_log (user_name, user_email, user_role, action, summary, created_at)
         VALUES (:n, :e, :r, :a, :s, :c)'
    )->execute([
        ':n' => (string) ($u['name'] ?? 'System'),
        ':e' => (string) ($u['email'] ?? 'system@local'),
        ':r' => (string) ($u['role'] ?? 'system'),
        ':a' => $action,
        ':s' => $summary,
        ':c' => date('c'),
    ]);
}

function gs_health(): array
{
    return [
        'engineVersion' => GS_ENGINE_VERSION,
        'phpVersion'    => PHP_VERSION,
        'extensions'    => [
            'pdo_sqlite' => extension_loaded('pdo_sqlite'),
            'curl'       => extension_loaded('curl'),
            'openssl'    => extension_loaded('openssl'),
            'gd'         => extension_loaded('gd'),
            'zip'        => class_exists('ZipArchive'),
        ],
        'storageWritable' => is_writable(STORAGE_DIR),
        'diskFreeMb'      => (int) round((@disk_free_space(__DIR__) ?: 0) / 1048576),
    ];
}

function gs_list_apps(): array
{
    $appsDir = dirname(__DIR__) . '/apps';
    if (!is_dir($appsDir)) {
        return [];
    }
    $items = [];
    foreach (scandir($appsDir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..' || !preg_match('/^[a-z0-9_-]+$/', $entry)) {
            continue;
        }
        $manifestPath = $appsDir . '/' . $entry . '/manifest.json';
        if (!is_file($manifestPath)) {
            continue;
        }
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (!is_array($manifest)) {
            continue;
        }
        $items[] = [
            'slug'        => $entry,
            'name'        => (string) ($manifest['name'] ?? $entry),
            'version'     => (string) ($manifest['version'] ?? '1.0'),
            'description' => (string) ($manifest['description'] ?? ''),
            'entry'       => is_file($appsDir . '/' . $entry . '/index.html') ? '/apps/' . $entry . '/' : null,
            'hasApi'      => is_file($appsDir . '/' . $entry . '/api.php'),
        ];
    }
    return $items;
}

// ============================================================================
// 10. Server-Sent Events (SSE), App-Settings & Feature-Flags
// ============================================================================

function gs_sse_headers(): void
{
    if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Connection: keep-alive');
    header('X-Accel-Buffering: no');
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }
    @flush();
}

function gs_sse_send(string $event, mixed $data, ?string $id = null): void
{
    if ($id !== null && $id !== '') {
        echo 'id: ' . str_replace(["\r", "\n"], '', $id) . "\n";
    }
    echo 'event: ' . str_replace(["\r", "\n"], '', $event) . "\n";
    $payload = is_string($data) ? $data : (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    foreach (explode("\n", $payload) as $line) {
        echo 'data: ' . $line . "\n";
    }
    echo "\n";
    @flush();
}

function gs_app_setting_get(string $appSlug, string $key, mixed $default = null): mixed
{
    $slug = gs_sanitize_ns($appSlug);
    $k = gs_sanitize_ns($key);
    $raw = get_setting('app:' . $slug . ':' . $k, '__GS_UNSET__');
    if ($raw === '__GS_UNSET__') {
        return $default;
    }
    $decoded = json_decode($raw, true);
    return json_last_error() === JSON_ERROR_NONE ? $decoded : $raw;
}

function gs_app_setting_set(string $appSlug, string $key, mixed $value): void
{
    $slug = gs_sanitize_ns($appSlug);
    $k = gs_sanitize_ns($key);
    set_setting('app:' . $slug . ':' . $k, (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function gs_app_settings(string $appSlug): array
{
    $slug = gs_sanitize_ns($appSlug);
    $prefix = 'app:' . $slug . ':';
    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT key, value FROM settings WHERE key LIKE :p ORDER BY key ASC');
    $stmt->execute([':p' => $prefix . '%']);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $shortKey = substr((string) $r['key'], strlen($prefix));
        $decoded = json_decode((string) $r['value'], true);
        $out[$shortKey] = json_last_error() === JSON_ERROR_NONE ? $decoded : $r['value'];
    }
    return $out;
}

function gs_flag(string $name, bool $default = false): bool
{
    $k = 'flag:' . gs_sanitize_ns($name);
    $raw = get_setting($k, '__GS_UNSET__');
    if ($raw === '__GS_UNSET__') {
        return $default;
    }
    return in_array(strtolower($raw), ['1', 'true', 'yes', 'on'], true);
}

function gs_flag_set(string $name, bool $enabled): void
{
    $k = 'flag:' . gs_sanitize_ns($name);
    set_setting($k, $enabled ? '1' : '0');
}

function gs_flags_list(): array
{
    $pdo = get_db();
    $rows = $pdo->query("SELECT key, value FROM settings WHERE key LIKE 'flag:%' ORDER BY key ASC")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $name = substr((string) $r['key'], 5);
        $out[$name] = in_array(strtolower((string) $r['value']), ['1', 'true', 'yes', 'on'], true);
    }
    return $out;
}

// ============================================================================
// 11. Gamet Studios Cloud Core (C++20 Compute Backend Client)
// ============================================================================

function gs_cloud_configured(): bool
{
    if (get_setting('gs_master_consent', '0') !== '1') {
        return false;
    }
    return trim((string) get_setting('cloud_core_url', '')) !== '';
}

function gs_cloud_call(string $path, array $payload = [], int $timeout = 8): array
{
    if (get_setting('gs_master_consent', '0') !== '1') {
        return ['ok' => false, 'status' => 403, 'body' => '', 'json' => null, 'error' => 'Datenschutz-Einwilligung erforderlich'];
    }
    $baseUrl = rtrim(trim((string) get_setting('cloud_core_url', '')), '/');
    if ($baseUrl === '') {
        return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null, 'error' => 'Cloud Core URL nicht konfiguriert'];
    }
    $secret = trim((string) get_setting('cloud_core_secret', ''));
    $siteId = function_exists('gs_instance_id') ? gs_instance_id() : 'default';
    if (!isset($payload['site_id'])) {
        $payload['site_id'] = $siteId;
    }

    $headers = [
        'Content-Type' => 'application/json',
        'X-GS-Site-Id' => $siteId,
    ];
    if ($secret !== '') {
        $headers['X-GS-Compute-Key'] = $secret;
    }

    $res = gs_http('POST', $baseUrl . '/' . ltrim($path, '/'), [
        'headers' => $headers,
        'json'    => $payload,
        'timeout' => $timeout,
    ]);
    if (empty($res['ok'])) {
        gs_log_error('cloud-core', $path . ' fehlgeschlagen: ' . ($res['error'] ?: ('HTTP ' . ($res['status'] ?? 0))));
    }
    return $res;
}

function gs_log_error(string $source, string $message, array $ctx = [], string $level = 'error'): void
{
    try {
        $pdo = get_db();
        $stmt = $pdo->prepare(
            'INSERT INTO error_logs (level, source, message, context_json, ip, created_at)
             VALUES (:lvl, :src, :msg, :ctx, :ip, :ts)'
        );
        $stmt->execute([
            ':lvl' => substr($level, 0, 20),
            ':src' => substr($source, 0, 80),
            ':msg' => substr($message, 0, 2000),
            ':ctx' => (string) json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':ip'  => function_exists('gs_mask_ip') ? gs_mask_ip((string) ($_SERVER['REMOTE_ADDR'] ?? '')) : '',
            ':ts'  => date('c'),
        ]);
        $pdo->exec('DELETE FROM error_logs WHERE id NOT IN (SELECT id FROM error_logs ORDER BY id DESC LIMIT 250)');
    } catch (Throwable) {
        // ignore logging failure
    }
}

function gs_get_error_logs(int $limit = 100): array
{
    try {
        $pdo = get_db();
        $stmt = $pdo->prepare('SELECT * FROM error_logs ORDER BY id DESC LIMIT :lim');
        $stmt->bindValue(':lim', max(1, min(250, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
}

// ============================================================================
// 12. TOTP 2FA (RFC 6238 — kompatibel mit Google/Apple Authenticator, 1Password)
// ============================================================================

function gs_totp_secret(int $bytes = 20): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $raw = random_bytes(max(10, $bytes));
    $out = '';
    $buf = 0;
    $bits = 0;
    for ($i = 0; $i < strlen($raw); $i++) {
        $buf = ($buf << 8) | ord($raw[$i]);
        $bits += 8;
        while ($bits >= 5) {
            $bits -= 5;
            $out .= $alphabet[($buf >> $bits) & 31];
        }
    }
    if ($bits > 0) {
        $out .= $alphabet[($buf << (5 - $bits)) & 31];
    }
    return $out;
}

function gs_base32_decode(string $b32): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $clean = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $b32));
    $buf = 0;
    $bits = 0;
    $out = '';
    for ($i = 0; $i < strlen($clean); $i++) {
        $pos = strpos($alphabet, $clean[$i]);
        if ($pos === false) {
            continue;
        }
        $buf = ($buf << 5) | $pos;
        $bits += 5;
        if ($bits >= 8) {
            $bits -= 8;
            $out .= chr(($buf >> $bits) & 255);
        }
    }
    return $out;
}

function gs_totp_code(string $base32Secret, int $slice): string
{
    $key = gs_base32_decode($base32Secret);
    if ($key === '') {
        return '';
    }
    $timeBytes = pack('N*', 0) . pack('N*', $slice);
    $hash = hash_hmac('sha1', $timeBytes, $key, true);
    $offset = ord($hash[19]) & 0x0F;
    $val = ((ord($hash[$offset]) & 0x7F) << 24)
         | ((ord($hash[$offset + 1]) & 0xFF) << 16)
         | ((ord($hash[$offset + 2]) & 0xFF) << 8)
         | (ord($hash[$offset + 3]) & 0xFF);
    return str_pad((string) ($val % 1000000), 6, '0', STR_PAD_LEFT);
}

function gs_totp_verify(string $base32Secret, string $code, int $window = 1): bool
{
    $clean = preg_replace('/\D/', '', $code);
    if (strlen($clean) !== 6 || $base32Secret === '') {
        return false;
    }
    $nowSlice = (int) floor(time() / 30);
    for ($i = -$window; $i <= $window; $i++) {
        $expected = gs_totp_code($base32Secret, $nowSlice + $i);
        if ($expected !== '' && hash_equals($expected, $clean)) {
            return true;
        }
    }
    return false;
}

function gs_totp_uri(string $email, string $secret, string $issuer = 'Gamet Studios Nordik'): string
{
    $label = rawurlencode($issuer . ':' . $email);
    return 'otpauth://totp/' . $label . '?secret=' . rawurlencode($secret) . '&issuer=' . rawurlencode($issuer) . '&digits=6&period=30';
}

// ============================================================================
// 13. Nativer A4 PDF-1.4 Generator (Fallback ohne Cloud Core)
// ============================================================================

function gs_pdf_winansi_escape(string $s): string
{
    $converted = function_exists('iconv') ? @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s) : false;
    if (!is_string($converted) || $converted === '') {
        $converted = preg_replace('/[^\x20-\x7E]/', ' ', $s) ?? '';
    }
    $out = '';
    $len = strlen($converted);
    for ($i = 0; $i < $len; $i++) {
        $ch = $converted[$i];
        $ord = ord($ch);
        if ($ch === '(' || $ch === ')' || $ch === '\\') {
            $out .= '\\' . $ch;
        } elseif ($ord >= 32) {
            $out .= $ch;
        } elseif ($ch === "\t") {
            $out .= '  ';
        }
    }
    return $out;
}

function gs_build_a4_pdf(string $title, array $lines): string
{
    $wrapped = [];
    foreach ($lines as $raw) {
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", (string) $raw)) as $seg) {
            $chunks = mb_str_split($seg, 88, 'UTF-8');
            if (empty($chunks)) {
                $wrapped[] = '';
            } else {
                foreach ($chunks as $c) {
                    $wrapped[] = $c;
                }
            }
        }
    }

    $pagesLines = array_chunk($wrapped, 48);
    if (empty($pagesLines)) {
        $pagesLines = [['']];
    }

    // Objekte: 1=Catalog, 2=Pages, 3=Font, danach pro Seite (Page + Content)
    $objs = [];
    $objs[1] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
    $objs[3] = "3 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>\nendobj\n";

    $pageIds = [];
    $nextId = 4;
    foreach ($pagesLines as $pIdx => $pLines) {
        $pageId = $nextId++;
        $contId = $nextId++;
        $pageIds[] = $pageId;

        $stream = "BT\n";
        if ($pIdx === 0) {
            $stream .= "/F1 15 Tf\n48 790 Td\n(" . gs_pdf_winansi_escape($title) . ") Tj\n";
            $stream .= "/F1 10 Tf\n0 -24 Td\n";
        } else {
            $stream .= "/F1 10 Tf\n48 790 Td\n";
        }
        foreach ($pLines as $ln) {
            $stream .= "(" . gs_pdf_winansi_escape($ln) . ") Tj\n0 -14 Td\n";
        }
        $stream .= "ET\n";

        $objs[$pageId] = "{$pageId} 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents {$contId} 0 R >>\nendobj\n";
        $objs[$contId] = "{$contId} 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n{$stream}endstream\nendobj\n";
    }

    $kids = implode(' ', array_map(static fn (int $id): string => $id . ' 0 R', $pageIds));
    $objs[2] = "2 0 obj\n<< /Type /Pages /Kids [{$kids}] /Count " . count($pageIds) . " >>\nendobj\n";
    ksort($objs);

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objs as $id => $body) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $body;
    }
    $xrefPos = strlen($pdf);
    $total = count($objs) + 1;
    $pdf .= "xref\n0 {$total}\n0000000000 65535 f \n";
    foreach ($offsets as $off) {
        $pdf .= sprintf("%010d 00000 n \n", $off);
    }
    $pdf .= "trailer\n<< /Size {$total} /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";
    return $pdf;
}

// ============================================================================
// 14. WARP Engine Fehlerseiten & 404-Handler (umgeht Standard-Hoster-404)
// ============================================================================

function gs_detect_request_path(?string $requestedPath = null): string
{
    $raw = $requestedPath;
    if ($raw === null || $raw === '') {
        $raw = (string) ($_SERVER['REDIRECT_URL'] ?? $_SERVER['REQUEST_URI'] ?? '/');
    }
    $parsed = parse_url($raw, PHP_URL_PATH);
    $path = is_string($parsed) && $parsed !== '' ? rawurldecode($parsed) : '/';
    if ($path === '' || $path[0] !== '/') {
        $path = '/' . ltrim($path, '/');
    }
    // Verhindern, dass interne Rewrite-Ziele als angefragter Pfad angezeigt werden
    if (preg_match('#^/api/app\.php$#i', $path) && !empty($_SERVER['REQUEST_URI'])) {
        $orig = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (is_string($orig) && $orig !== '' && !preg_match('#^/api/app\.php$#i', $orig)) {
            $path = rawurldecode($orig);
        }
    }
    return $path;
}

function gs_detect_lang(string $path): string
{
    if (preg_match('#^/en(?:/|$)#i', $path)) {
        return 'en';
    }
    if (preg_match('#^/de(?:/|$)#i', $path)) {
        return 'de';
    }
    $acceptLang = strtolower((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
    if ($acceptLang !== '') {
        $dePos = strpos($acceptLang, 'de');
        $enPos = strpos($acceptLang, 'en');
        if ($enPos !== false && ($dePos === false || $enPos < $dePos)) {
            return 'en';
        }
    }
    return 'de';
}

function gs_load_site_meta_safe(): array
{
    $siteFile = dirname(__DIR__) . '/data/site.json';
    if (!is_file($siteFile)) {
        return [];
    }
    $raw = @file_get_contents($siteFile);
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function gs_check_site_redirects(string $path): void
{
    $site = gs_load_site_meta_safe();
    $redirects = $site['redirects'] ?? null;
    if (!is_array($redirects) || $redirects === []) {
        return;
    }
    $normHere = rtrim($path, '/') ?: '/';
    foreach ($redirects as $rule) {
        if (!is_array($rule)) {
            continue;
        }
        $from = rtrim(trim((string) ($rule['from'] ?? '')), '/') ?: '/';
        $to = trim((string) ($rule['to'] ?? ''));
        $safeTarget = (str_starts_with($to, '/') && !str_starts_with($to, '//')) || preg_match('#^https?://#i', $to);
        if ($from === $normHere && $to !== '' && $to !== $normHere && $safeTarget && !preg_match('/[\r\n\0]/', $to)) {
            $code = ((int) ($rule['status'] ?? 301)) === 302 ? 302 : 301;
            http_response_code($code);
            header('Location: ' . $to, true, $code);
            header('X-Warp-Engine: ' . GS_ENGINE_CODENAME . '/' . GS_ENGINE_VERSION);
            exit;
        }
    }
}

function gs_render_404(?string $requestedPath = null, array $opts = []): string
{
    $path = gs_detect_request_path($requestedPath);
    $lang = in_array($opts['lang'] ?? '', ['de', 'en'], true) ? (string) $opts['lang'] : gs_detect_lang($path);
    $root = dirname(__DIR__);
    $site = gs_load_site_meta_safe();

    $brandName = trim((string) ($site['brand']['name'] ?? 'Gamet Studios')) ?: 'Gamet Studios';
    $favicon = is_file($root . '/assets/icons/favicon.png') ? '/assets/icons/favicon.png' : '';
    $hasCmssUi = is_file($root . '/assets/css/components.css') && is_file($root . '/assets/js/main.js');

    // Intelligente Startseiten- & Kontakt-URL
    $homeUrl = '/';
    $contactUrl = '';
    if ($lang === 'en' && is_dir($root . '/en')) {
        $homeUrl = '/en/';
        if (is_file($root . '/en/contact.html')) {
            $contactUrl = '/en/contact';
        }
    } elseif (is_dir($root . '/de')) {
        $homeUrl = '/de/';
        if (is_file($root . '/de/kontakt.html')) {
            $contactUrl = '/de/kontakt';
        }
    }

    $variantsDe = [
        [
            'prefix'   => 'Hier ist ',
            'accent'   => 'nichts.',
            'subtitle' => 'Entweder du hast dich vertippt, oder wir haben diese Seite in einem unbeobachteten Moment gelöscht. Beides wäre irgendwie peinlich.',
        ],
        [
            'prefix'   => 'Falsch ',
            'accent'   => 'abgebogen.',
            'subtitle' => 'Diesen Link gibt es nicht — nicht hier, nicht im Archiv, nicht mal in unserer Fantasie. Aber netter Versuch.',
        ],
        [
            'prefix'   => 'Tja. ',
            'accent'   => '404.',
            'subtitle' => 'Wir haben überall nach dieser Seite gesucht. Unter dem Sofa, im Serverraum, im Papierkorb. Nix.',
        ],
        [
            'prefix'   => 'Komplett ',
            'accent'   => 'verfahren.',
            'subtitle' => 'Diese Adresse führt direkt ins digitale Nichts. Immerhin ist es hier schön ruhig.',
        ],
        [
            'prefix'   => 'Gibt es ',
            'accent'   => 'nicht.',
            'subtitle' => 'Keine Sorge, das Internet ist nicht kaputt — nur genau dieser eine Link.',
        ],
    ];

    $variantsEn = [
        [
            'prefix'   => 'Nothing ',
            'accent'   => 'here.',
            'subtitle' => 'Either there is a typo in the URL, or we quietly deleted this page and hoped nobody would notice.',
        ],
        [
            'prefix'   => 'Wrong ',
            'accent'   => 'turn.',
            'subtitle' => 'This link does not exist — not here, not in the archive, not even in our imagination. Nice try though.',
        ],
        [
            'prefix'   => 'Well. ',
            'accent'   => '404.',
            'subtitle' => 'We looked everywhere for this page. Under the couch, in the server rack, in the trash. Gone.',
        ],
        [
            'prefix'   => 'Dead ',
            'accent'   => 'end.',
            'subtitle' => 'This address leads straight into the digital void. On the bright side, it is pretty quiet here.',
        ],
        [
            'prefix'   => 'Not ',
            'accent'   => 'found.',
            'subtitle' => 'Do not worry, the internet is not broken — just this one specific link.',
        ],
    ];

    $pool = $lang === 'en' ? $variantsEn : $variantsDe;
    $pick = $pool[abs(crc32($path)) % count($pool)];

    $copy = $lang === 'en' ? [
        'title'        => '404 — ' . $brandName,
        'description'  => 'This page does not exist (anymore).',
        'eyebrow'      => 'Error 404',
        'prefix'       => $pick['prefix'],
        'accentWord'   => $pick['accent'],
        'subtitle'     => $pick['subtitle'],
        'homeBtn'      => 'Back to start',
        'secondaryBtn' => $contactUrl !== '' ? 'Write to us' : 'Go back',
        'metaStatus'   => 'Status',
        'metaPath'     => 'Path',
        'metaEngine'   => 'Runtime',
    ] : [
        'title'        => '404 — ' . $brandName,
        'description'  => 'Diese Seite existiert nicht (mehr).',
        'eyebrow'      => 'Fehler 404',
        'prefix'       => $pick['prefix'],
        'accentWord'   => $pick['accent'],
        'subtitle'     => $pick['subtitle'],
        'homeBtn'      => 'Zur Startseite',
        'secondaryBtn' => $contactUrl !== '' ? 'Schreib uns' : 'Zurück',
        'metaStatus'   => 'Status',
        'metaPath'     => 'Pfad',
        'metaEngine'   => 'Runtime',
    ];

    $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $safeTitle = $e($copy['title']);
    $safeDesc = $e($copy['description']);
    $safeBrand = $e($brandName);
    $safePath = $e($path);
    $safeHome = $e($homeUrl);
    $faviconTag = $favicon !== '' ? '<link rel="icon" type="image/png" href="' . $e($favicon) . '" />' : '';
    $homeJs = json_encode($homeUrl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $secondaryCta = $contactUrl !== ''
        ? '<a class="btn btn--ghost btn--lg" href="' . $e($contactUrl) . '">' . $e($copy['secondaryBtn']) . '</a>'
        : '<button type="button" class="btn btn--ghost btn--lg" id="warp-404-back">' . $e($copy['secondaryBtn']) . '</button>';

    $backScript = $contactUrl === ''
        ? "<script>(function(){var b=document.getElementById('warp-404-back');if(!b)return;b.addEventListener('click',function(){if(window.history.length>1){window.history.back();}else{window.location.href={$homeJs};}});})();</script>"
        : '';

    // Variante A: Volle CMSS-Seite — nutzt das echte <gs-header>, <gs-footer> & echte Design-System
    if ($hasCmssUi) {
        return <<<HTML
<!doctype html>
<html lang="{$lang}" data-theme="dark">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <meta name="robots" content="noindex, nofollow" />
  <title>{$safeTitle}</title>
  <meta name="description" content="{$safeDesc}" />
  {$faviconTag}
  <link rel="stylesheet" href="/assets/css/fonts.css" />
  <link rel="stylesheet" href="/assets/css/tokens.css" />
  <link rel="stylesheet" href="/assets/css/reset.css" />
  <link rel="stylesheet" href="/assets/css/base.css" />
  <link rel="stylesheet" href="/assets/css/utilities.css" />
  <link rel="stylesheet" href="/assets/css/components.css" />
  <style>
    .warp-404-hero {
      min-height: calc(100svh - 140px);
      display: flex;
      align-items: center;
      text-align: left;
      padding-block: clamp(4rem, 9vw, 7.5rem);
    }
    .warp-404-hero .gs-hero__inner {
      max-width: var(--container-max);
      justify-items: start;
      text-align: left;
    }
    .warp-404-hero .eyebrow {
      margin-bottom: var(--space-2);
    }
    .warp-404-hero .gs-hero__title {
      text-align: left;
      margin-bottom: var(--space-3);
    }
    .warp-404-hero .gs-hero__subtitle {
      margin-inline: 0;
      text-align: left;
      max-width: 60ch;
      margin-bottom: var(--space-5);
    }
    .warp-404-hero .gs-hero__cta-row {
      justify-content: flex-start;
    }
    .warp-404-hero .gs-hero__meta {
      justify-content: flex-start;
      margin-top: var(--space-7);
    }
    .warp-404-hero .gs-hero__meta-item {
      align-items: flex-start;
      padding-left: 0;
    }
    .warp-404-meta-path {
      max-width: min(44ch, 78vw);
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
  </style>
  <script type="module" src="/assets/js/main.js"></script>
</head>
<body>
  <gs-header></gs-header>
  <main id="main">
    <section class="gs-hero warp-404-hero">
      <div class="gs-hero__inner">
        <div class="eyebrow">{$e($copy['eyebrow'])}</div>
        <h1 class="gs-hero__title">{$e($copy['prefix'])}<span class="accent">{$e($copy['accentWord'])}</span></h1>
        <p class="gs-hero__subtitle">{$e($copy['subtitle'])}</p>
        <div class="gs-hero__cta-row">
          <a class="btn btn--primary btn--lg" href="{$safeHome}">{$e($copy['homeBtn'])}</a>
          {$secondaryCta}
        </div>
        <div class="gs-hero__meta" aria-label="404 Details">
          <div class="gs-hero__meta-item">
            <span class="gs-hero__meta-value">404</span>
            <span class="gs-hero__meta-label">{$e($copy['metaStatus'])}</span>
          </div>
          <div class="gs-hero__meta-item">
            <span class="gs-hero__meta-value warp-404-meta-path" title="{$safePath}">{$safePath}</span>
            <span class="gs-hero__meta-label">{$e($copy['metaPath'])}</span>
          </div>
          <div class="gs-hero__meta-item">
            <span class="gs-hero__meta-value">{$e(GS_ENGINE_CODENAME)}</span>
            <span class="gs-hero__meta-label">{$e($copy['metaEngine'])}</span>
          </div>
        </div>
      </div>
    </section>
  </main>
  <gs-footer></gs-footer>
  <gs-cookie-banner></gs-cookie-banner>
  {$backScript}
</body>
</html>
HTML;
    }

    // Variante B: Standalone WARP Engine (ohne CMSS-Komponenten) — derselbe linksbündige Editorial-Stil
    $cssLinks = '';
    foreach (['fonts.css', 'tokens.css', 'reset.css', 'base.css', 'utilities.css'] as $cssFile) {
        if (is_file($root . '/assets/css/' . $cssFile)) {
            $cssLinks .= '<link rel="stylesheet" href="/assets/css/' . $cssFile . '" />' . "\n  ";
        }
    }

    return <<<HTML
<!doctype html>
<html lang="{$lang}" data-theme="dark">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <meta name="robots" content="noindex, nofollow" />
  <title>{$safeTitle}</title>
  <meta name="description" content="{$safeDesc}" />
  {$faviconTag}
  <script>
    (function () {
      try {
        var saved = localStorage.getItem('gs-theme');
        if (saved === 'light' || saved === 'dark') {
          document.documentElement.setAttribute('data-theme', saved);
        } else if (window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) {
          document.documentElement.setAttribute('data-theme', 'light');
        }
      } catch (e) {}
      document.documentElement.classList.add('page-ready');
    })();
  </script>
  {$cssLinks}<style>
    :root {
      --bg: #060607;
      --bg-elev: #0e0e10;
      --surface: #111113;
      --surface-hover: #1b1b1f;
      --fg: #f5f5f6;
      --fg-muted: #a1a1aa;
      --fg-subtle: #71717a;
      --border: rgba(255, 255, 255, 0.08);
      --border-strong: rgba(255, 255, 255, 0.16);
      --accent: #ba52ba;
      --accent-hover: #9d479d;
      --accent-fg: #ffffff;
      --accent-rgb: 168, 77, 168;
      --accent-2: 45, 205, 255;
      --accent-gold: #e8b64a;
      --accent-gold-rgb: 232, 182, 74;
      --gradient-accent: linear-gradient(135deg, #b750b7 0%, #c96ac9 100%);
      --font-sans: "Inter", "Montserrat", system-ui, -apple-system, sans-serif;
      --font-display: "Montserrat", "Inter", system-ui, sans-serif;
      --font-brand: "Parkinsans", "Montserrat", "Inter", system-ui, sans-serif;
      --font-mono: "JetBrains Mono", ui-monospace, "SF Mono", monospace;
    }
    :root[data-theme="light"] {
      --bg: #fafaf9;
      --bg-elev: #ffffff;
      --surface: #ffffff;
      --surface-hover: #f4f4f3;
      --fg: #0a0a0b;
      --fg-muted: #52525b;
      --fg-subtle: #71717a;
      --border: rgba(10, 10, 11, 0.08);
      --border-strong: rgba(10, 10, 11, 0.16);
      --accent: #A84DA8;
      --accent-hover: #8c3b8c;
      --accent-gold: #b8842e;
      --accent-gold-rgb: 184, 132, 46;
      --gradient-accent: linear-gradient(135deg, #A84DA8 0%, #ce6dce 100%);
    }
    html::before { display: none !important; }
    body {
      margin: 0;
      min-height: 100svh;
      display: flex;
      flex-direction: column;
      background: radial-gradient(circle at top left, rgba(var(--accent-rgb), 0.16), transparent 22%),
        radial-gradient(circle at 92% 10%, rgba(var(--accent-2), 0.12), transparent 20%),
        var(--bg);
      color: var(--fg);
      font-family: var(--font-sans);
    }
    .warp-bar {
      position: relative;
      z-index: 5;
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 1.75rem clamp(1.5rem, 5vw, 4.5rem);
    }
    .warp-bar__brand {
      font-family: var(--font-brand);
      font-weight: 700;
      font-size: 1.15rem;
      letter-spacing: -0.015em;
      color: var(--fg);
      text-decoration: none;
    }
    .warp-bar__code {
      font-family: var(--font-mono);
      font-size: 0.75rem;
      letter-spacing: 0.12em;
      text-transform: uppercase;
      color: var(--fg-subtle);
    }
    .warp-main {
      flex: 1;
      display: flex;
      align-items: center;
      padding: clamp(2.5rem, 6vw, 5rem) clamp(1.5rem, 5vw, 4.5rem);
      position: relative;
      z-index: 5;
      text-align: left;
    }
    .warp-hero {
      max-width: 1440px;
      width: 100%;
      margin-inline: auto;
      display: grid;
      justify-items: start;
      gap: 1.35rem;
    }
    .warp-eyebrow {
      display: inline-flex;
      align-items: center;
      gap: 0.65rem;
      font-family: var(--font-mono);
      font-size: 0.78rem;
      font-weight: 500;
      letter-spacing: 0.12em;
      text-transform: uppercase;
      color: var(--fg-muted);
    }
    .warp-eyebrow::before {
      content: "";
      width: 24px;
      height: 1px;
      background: var(--accent);
    }
    .warp-title {
      margin: 0;
      font-family: var(--font-display);
      font-size: clamp(3.5rem, 7vw, 7.5rem);
      font-weight: 700;
      line-height: 0.98;
      letter-spacing: -0.03em;
      color: var(--fg);
      text-align: left;
    }
    .warp-title .accent {
      background: var(--gradient-accent);
      -webkit-background-clip: text;
      background-clip: text;
      -webkit-text-fill-color: transparent;
      color: transparent;
    }
    .warp-sub {
      margin: 0 0 0.75rem;
      max-width: 58ch;
      font-size: clamp(1.05rem, 1.4vw, 1.3rem);
      line-height: 1.45;
      color: var(--fg-muted);
      font-weight: 500;
      text-align: left;
    }
    .warp-cta {
      display: inline-flex;
      justify-content: flex-start;
      flex-wrap: wrap;
      gap: 1rem;
    }
    .warp-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      padding: 0.95rem 1.85rem;
      border-radius: 999px;
      font-size: 0.96rem;
      font-weight: 600;
      text-decoration: none;
      cursor: pointer;
      border: 1px solid transparent;
      transition: transform 180ms cubic-bezier(0.22, 1, 0.36, 1), background 180ms ease, border-color 180ms ease;
    }
    .warp-btn:hover { transform: translateY(-2px); }
    .warp-btn--primary {
      background: var(--accent);
      color: var(--accent-fg);
    }
    .warp-btn--primary:hover { background: var(--accent-hover); }
    .warp-btn--ghost {
      background: transparent;
      color: var(--fg);
      border-color: var(--border-strong);
    }
    .warp-btn--ghost:hover { background: var(--surface); }
    .warp-meta {
      margin-top: 2.25rem;
      display: flex;
      justify-content: flex-start;
      flex-wrap: wrap;
      gap: 1.5rem 2.5rem;
    }
    .warp-meta__item {
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      gap: 0.25rem;
      position: relative;
      padding: 0.25rem 0;
    }
    .warp-meta__item + .warp-meta__item::before {
      content: "";
      position: absolute;
      left: -1.25rem;
      top: 12%;
      bottom: 12%;
      width: 1px;
      background: repeating-linear-gradient(180deg, var(--border-strong) 0 6px, transparent 6px 12px);
    }
    .warp-meta__val {
      font-family: var(--font-mono);
      font-size: clamp(0.95rem, 1.3vw, 1.15rem);
      font-weight: 700;
      letter-spacing: 0.03em;
      color: var(--fg);
      max-width: min(36ch, 75vw);
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
    .warp-meta__lbl {
      font-size: 0.78rem;
      color: var(--fg-subtle);
      text-transform: uppercase;
      letter-spacing: 0.08em;
    }
    .warp-foot {
      position: relative;
      z-index: 5;
      padding: 1.5rem clamp(1.5rem, 5vw, 4.5rem);
      border-top: 1px solid var(--border);
      display: flex;
      align-items: center;
      justify-content: space-between;
      flex-wrap: wrap;
      gap: 0.75rem;
      font-size: 0.82rem;
      color: var(--fg-subtle);
    }
    .warp-foot::before {
      content: "";
      position: absolute;
      top: 0;
      left: 0;
      right: 0;
      height: 3px;
      background-image: repeating-linear-gradient(90deg, rgba(var(--accent-gold-rgb), 0.5) 0 6px, transparent 6px 16px);
    }
    @media (max-width: 720px) {
      .warp-meta__item + .warp-meta__item::before { display: none; }
    }
  </style>
</head>
<body>
  <header class="warp-bar">
    <a class="warp-bar__brand" href="{$safeHome}">{$safeBrand}</a>
    <span class="warp-bar__code">{$e(GS_ENGINE_CODENAME)} · 404</span>
  </header>

  <main class="warp-main">
    <section class="warp-hero">
      <div class="warp-eyebrow">{$e($copy['eyebrow'])}</div>
      <h1 class="warp-title">{$e($copy['prefix'])}<span class="accent">{$e($copy['accentWord'])}</span></h1>
      <p class="warp-sub">{$e($copy['subtitle'])}</p>
      <div class="warp-cta">
        <a class="warp-btn warp-btn--primary" href="{$safeHome}">{$e($copy['homeBtn'])}</a>
        <button type="button" class="warp-btn warp-btn--ghost" id="warp-404-back">{$e($copy['secondaryBtn'])}</button>
      </div>
      <div class="warp-meta">
        <div class="warp-meta__item">
          <span class="warp-meta__val">404</span>
          <span class="warp-meta__lbl">{$e($copy['metaStatus'])}</span>
        </div>
        <div class="warp-meta__item">
          <span class="warp-meta__val" title="{$safePath}">{$safePath}</span>
          <span class="warp-meta__lbl">{$e($copy['metaPath'])}</span>
        </div>
        <div class="warp-meta__item">
          <span class="warp-meta__val">{$e(GS_ENGINE_CODENAME)} v{$e(GS_ENGINE_VERSION)}</span>
          <span class="warp-meta__lbl">{$e($copy['metaEngine'])}</span>
        </div>
      </div>
    </section>
  </main>

  <footer class="warp-foot">
    <span>{$safeBrand}</span>
    <span>{$e(GS_ENGINE_NAME)}</span>
  </footer>

  <script>
    (function () {
      var b = document.getElementById('warp-404-back');
      if (!b) return;
      b.addEventListener('click', function () {
        if (window.history.length > 1) {
          window.history.back();
        } else {
          window.location.href = {$homeJs};
        }
      });
    })();
  </script>
</body>
</html>
HTML;
}

function gs_track_404_hit(string $path): void
{
    $lower = strtolower($path);
    // Bot-/Scanner-Müll & statische Assets automatisch herausfiltern
    if (
        $path === '/' ||
        strlen($path) > 220 ||
        preg_match('#/(wp-login|wp-admin|wp-content|wp-includes|xmlrpc|phpmyadmin|pma|adminer|cgi-bin|vendor|node_modules|\.env|\.git|\.well-known)#i', $lower) ||
        preg_match('#\.(php|phtml|asp|aspx|jsp|cgi|sql|bak|zip|tar|gz|rar|env|ini|log|png|jpe?g|webp|gif|svg|ico|css|js|map|woff2?|ttf|eot|mp4|webm|mp3)$#i', $lower)
    ) {
        return;
    }
    try {
        $key = md5($lower);
        $existing = gs_store_get('warp_404_hits', $key);
        $hits = (int) ($existing['data']['hits'] ?? 0) + 1;
        gs_store_put('warp_404_hits', $key, [
            'path'     => $path,
            'hits'     => $hits,
            'lastSeen' => date('c'),
        ]);
    } catch (Throwable) {
        // 404-Tracking darf niemals die Fehlerseite stören
    }
}

function gs_send_404(?string $requestedPath = null, array $opts = []): never
{
    $path = gs_detect_request_path($requestedPath);

    if (empty($opts['skipRedirects'])) {
        gs_check_site_redirects($path);
    }

    if (empty($opts['skipTracking'])) {
        gs_track_404_hit($path);
    }

    while (ob_get_level() > 0) {
        @ob_end_clean();
    }

    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    $isApiPath = preg_match('#^/api(?:/|$)#i', $path) === 1;
    $wantsJson = !empty($opts['json'])
        || ($isApiPath && !str_contains($accept, 'text/html'))
        || (str_contains($accept, 'application/json') && !str_contains($accept, 'text/html'));

    header('X-Warp-Engine: ' . GS_ENGINE_CODENAME . '/' . GS_ENGINE_VERSION);
    header('X-Robots-Tag: noindex, nofollow');

    if ($wantsJson) {
        gs_json([
            'ok'     => false,
            'status' => 404,
            'error'  => 'Not Found',
            'path'   => $path,
            'engine' => GS_ENGINE_CODENAME,
        ], 404);
    }

    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo gs_render_404($path, $opts);
    exit;
}

// ============================================================================
// 15. WARP Engine Dynamisches /robots.txt (SEO & GEO für Suchmaschinen & KI)
// ============================================================================

function gs_render_robots_txt(): string
{
    $siteUrl = rtrim(trim((string) get_setting('site_url', defined('SITE_URL') ? SITE_URL : '')), '/');
    if ($siteUrl === '') {
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($host !== '' && !str_contains($host, 'localhost') && !str_contains($host, '127.0.0.1')) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $siteUrl = $scheme . '://' . $host;
        }
    }

    $root = dirname(__DIR__);
    $lines = [
        '# ' . GS_ENGINE_NAME . ' v' . GS_ENGINE_VERSION . ' — SEO & GEO Robots Policy',
        '',
        'User-agent: *',
        'Allow: /',
        'Disallow: /cms/',
        'Disallow: /admin/',
        'Disallow: /api/',
        'Disallow: /storage/',
        'Disallow: /includes/',
        'Disallow: /tools/',
        'Disallow: /control/',
        '',
        '# KI-Suchmaschinen & GEO-Crawler ausdrücklich erlauben',
        'User-agent: GPTBot',
        'Allow: /',
        'Disallow: /cms/',
        'Disallow: /admin/',
        'Disallow: /api/',
        '',
        'User-agent: OAI-SearchBot',
        'Allow: /',
        'Disallow: /cms/',
        'Disallow: /admin/',
        'Disallow: /api/',
        '',
        'User-agent: ChatGPT-User',
        'Allow: /',
        '',
        'User-agent: ClaudeBot',
        'Allow: /',
        'Disallow: /cms/',
        'Disallow: /admin/',
        'Disallow: /api/',
        '',
        'User-agent: PerplexityBot',
        'Allow: /',
        'Disallow: /cms/',
        'Disallow: /admin/',
        'Disallow: /api/',
        '',
        'User-agent: Google-Extended',
        'Allow: /',
        'Disallow: /cms/',
        'Disallow: /admin/',
        'Disallow: /api/',
        '',
        'User-agent: Applebot-Extended',
        'Allow: /',
        'Disallow: /cms/',
        'Disallow: /admin/',
        'Disallow: /api/',
    ];

    if ($siteUrl !== '') {
        $lines[] = '';
        if (is_file($root . '/sitemap.xml')) {
            $lines[] = 'Sitemap: ' . $siteUrl . '/sitemap.xml';
        }
        if (is_file($root . '/llms.txt')) {
            $lines[] = '# AI / GEO Knowledge Index: ' . $siteUrl . '/llms.txt';
        }
        if (is_file($root . '/llms-full.txt')) {
            $lines[] = '# AI / GEO Full Context: ' . $siteUrl . '/llms-full.txt';
        }
    }

    return implode("\n", $lines) . "\n";
}

function gs_send_robots_txt(): never
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header('X-Warp-Engine: ' . GS_ENGINE_CODENAME . '/' . GS_ENGINE_VERSION);
    echo gs_render_robots_txt();
    exit;
}
