<?php
/**
 * Leichtgewichtige OpenID Connect (OIDC) / Authentik SSO-Anbindung
 * ohne externe Composer-Abhängigkeiten (PHP cURL + PKCE + Sessions).
 */

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';

function oidc_config(): array
{
    $adminGroup = trim(get_setting('oidc_admin_group', ''));
    if ($adminGroup === '') {
        $adminGroup = trim(get_setting('oidc_allowed_group', ''));
    }
    return [
        'enabled'              => get_setting('oidc_enabled', '0') === '1',
        'issuer'               => rtrim(trim(get_setting('oidc_issuer', '')), '/'),
        'client_id'            => trim(get_setting('oidc_client_id', '')),
        'client_secret'        => trim(get_setting('oidc_client_secret', '')),
        'admin_group'          => $adminGroup,
        'editor_group'         => trim(get_setting('oidc_editor_group', '')),
        'allow_local_fallback' => get_setting('oidc_allow_local_fallback', '0') === '1',
    ];
}

function oidc_is_ready(): bool
{
    $cfg = oidc_config();
    return $cfg['enabled']
        && $cfg['issuer'] !== ''
        && $cfg['client_id'] !== ''
        && $cfg['client_secret'] !== ''
        && function_exists('curl_init');
}

function oidc_base_url(): string
{
    if (function_exists('gs_trusted_base_url')) {
        return gs_trusted_base_url();
    }
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443);
    $scheme = $isHttps ? 'https' : 'http';
    $host = preg_replace('/[^a-zA-Z0-9.:-]/', '', (string) ($_SERVER['SERVER_NAME'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost'))) ?: 'localhost';
    return $scheme . '://' . $host;
}

function oidc_redirect_uri(): string
{
    return oidc_base_url() . '/api/oidc.php?action=callback';
}

function oidc_b64url(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function oidc_http_json(string $url, ?array $postFields = null, array $headers = []): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL-Erweiterung ist auf diesem Server nicht aktiv.');
    }
    // SSRF-Schutz für alle OIDC-Endpunkte
    if (function_exists('gs_validate_external_url')) {
        $isLocalDev = in_array(parse_url($url, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)
            && in_array(parse_url(oidc_base_url(), PHP_URL_HOST), ['localhost', '127.0.0.1'], true);
        if (!$isLocalDev && gs_validate_external_url($url, ['httpsOnly' => true, 'allowedPorts' => [443, 8443]]) === null) {
            throw new RuntimeException('OIDC-Endpunkt wurde aus Sicherheitsgründen abgelehnt (HTTPS auf öffentlicher Domain erforderlich).');
        }
    } elseif (!preg_match('#^https://#i', $url)) {
        throw new RuntimeException('OIDC erfordert zwingend HTTPS.');
    }

    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    if (defined('CURLOPT_PROTOCOLS')) {
        $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS | CURLPROTO_HTTP;
    }
    if ($postFields !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($postFields, '', '&', PHP_QUERY_RFC3986);
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    if (!empty($headers)) {
        $opts[CURLOPT_HTTPHEADER] = $headers;
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);

    if ($errno !== 0 || $body === false) {
        throw new RuntimeException('Authentik-Verbindung fehlgeschlagen: ' . ($err ?: 'Unbekannter Fehler'));
    }
    $data = json_decode((string) $body, true);
    if (!is_array($data)) {
        throw new RuntimeException('Ungültige Antwort von Authentik (HTTP ' . $status . ').');
    }
    if ($status >= 400) {
        $msg = $data['error_description'] ?? $data['error'] ?? ('HTTP ' . $status);
        throw new RuntimeException('Authentik-Fehler: ' . $msg);
    }
    return $data;
}

function oidc_discover(string $issuer): array
{
    gs_ensure_session();
    $issuer = rtrim($issuer, '/');
    if (str_ends_with($issuer, '/.well-known/openid-configuration')) {
        $discoveryUrl = $issuer;
    } else {
        $discoveryUrl = $issuer . '/.well-known/openid-configuration';
    }

    if (
        !empty($_SESSION['oidc_discovery'])
        && ($_SESSION['oidc_discovery']['url'] ?? '') === $discoveryUrl
        && (time() - (int) ($_SESSION['oidc_discovery']['at'] ?? 0)) < 300
    ) {
        return $_SESSION['oidc_discovery']['data'];
    }

    $data = oidc_http_json($discoveryUrl);
    if (empty($data['authorization_endpoint']) || empty($data['token_endpoint'])) {
        throw new RuntimeException('OIDC-Discovery unvollständig (authorization_endpoint / token_endpoint fehlen).');
    }
    $_SESSION['oidc_discovery'] = [
        'url'  => $discoveryUrl,
        'at'   => time(),
        'data' => $data,
    ];
    return $data;
}

function oidc_sanitize_return(string $returnTo): string
{
    $returnTo = trim($returnTo);
    if ($returnTo === '' || $returnTo[0] !== '/' || str_starts_with($returnTo, '//') || preg_match('/[\r\n\0\\\\]/', $returnTo)) {
        return '/cms/';
    }
    return $returnTo;
}

function oidc_build_auth_url(string $returnTo = '/cms/'): string
{
    gs_ensure_session();
    $cfg = oidc_config();
    if (!oidc_is_ready()) {
        throw new RuntimeException('Authentik SSO ist noch nicht vollständig konfiguriert.');
    }
    $disc = oidc_discover($cfg['issuer']);

    $state = oidc_b64url(random_bytes(24));
    $nonce = oidc_b64url(random_bytes(24));
    $verifier = oidc_b64url(random_bytes(32));
    $challenge = oidc_b64url(hash('sha256', $verifier, true));

    $_SESSION['oidc_flow'] = [
        'state'     => $state,
        'nonce'     => $nonce,
        'verifier'  => $verifier,
        'return_to' => oidc_sanitize_return($returnTo),
        'created'   => time(),
    ];

    $params = [
        'response_type'         => 'code',
        'client_id'             => $cfg['client_id'],
        'redirect_uri'          => oidc_redirect_uri(),
        'scope'                 => 'openid profile email',
        'state'                 => $state,
        'nonce'                 => $nonce,
        'code_challenge'        => $challenge,
        'code_challenge_method' => 'S256',
    ];
    $sep = str_contains($disc['authorization_endpoint'], '?') ? '&' : '?';
    return $disc['authorization_endpoint'] . $sep . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function oidc_b64url_decode(string $b64u): string
{
    $b64 = strtr($b64u, '-_', '+/');
    $pad = strlen($b64) % 4;
    if ($pad > 0) {
        $b64 .= str_repeat('=', 4 - $pad);
    }
    $raw = base64_decode($b64, true);
    if ($raw === false) {
        throw new RuntimeException('Ungültige Base64URL-Kodierung im OIDC-Token.');
    }
    return $raw;
}

function oidc_asn1_len(int $len): string
{
    if ($len < 0x80) {
        return chr($len);
    }
    $bytes = '';
    $tmp = $len;
    while ($tmp > 0) {
        $bytes = chr($tmp & 0xFF) . $bytes;
        $tmp >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function oidc_asn1_uint(string $bin): string
{
    $bin = ltrim($bin, "\x00");
    if ($bin === '') {
        $bin = "\x00";
    }
    if ((ord($bin[0]) & 0x80) !== 0) {
        $bin = "\x00" . $bin;
    }
    return "\x02" . oidc_asn1_len(strlen($bin)) . $bin;
}

function oidc_jwk_rsa_to_pem(array $jwk): string
{
    if (!empty($jwk['x5c'][0]) && is_string($jwk['x5c'][0])) {
        $certClean = preg_replace('/\s+/', '', $jwk['x5c'][0]) ?? '';
        if ($certClean !== '') {
            return "-----BEGIN CERTIFICATE-----\n" . chunk_split($certClean, 64, "\n") . "-----END CERTIFICATE-----\n";
        }
    }
    if (($jwk['kty'] ?? '') !== 'RSA' || empty($jwk['n']) || empty($jwk['e'])) {
        throw new RuntimeException('Ungültiger OIDC-JWKS-Schlüssel (RSA erwartet).');
    }
    $n = oidc_b64url_decode((string) $jwk['n']);
    $e = oidc_b64url_decode((string) $jwk['e']);
    $rsaPubKey = oidc_asn1_uint($n) . oidc_asn1_uint($e);
    $rsaPubKeySeq = "\x30" . oidc_asn1_len(strlen($rsaPubKey)) . $rsaPubKey;
    $bitString = "\x03" . oidc_asn1_len(strlen($rsaPubKeySeq) + 1) . "\x00" . $rsaPubKeySeq;
    $rsaOidSeq = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
    $spki = "\x30" . oidc_asn1_len(strlen($rsaOidSeq . $bitString)) . $rsaOidSeq . $bitString;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function oidc_fetch_jwks(string $jwksUri, bool $forceRefresh = false): array
{
    gs_ensure_session();
    if (
        !$forceRefresh
        && !empty($_SESSION['oidc_jwks'])
        && ($_SESSION['oidc_jwks']['url'] ?? '') === $jwksUri
        && (time() - (int) ($_SESSION['oidc_jwks']['at'] ?? 0)) < 300
        && is_array($_SESSION['oidc_jwks']['keys'] ?? null)
    ) {
        return $_SESSION['oidc_jwks']['keys'];
    }
    $data = oidc_http_json($jwksUri);
    $keys = $data['keys'] ?? null;
    if (!is_array($keys) || empty($keys)) {
        throw new RuntimeException('OIDC-JWKS enthält keine gültigen Signaturschlüssel.');
    }
    $_SESSION['oidc_jwks'] = [
        'url'  => $jwksUri,
        'at'   => time(),
        'keys' => $keys,
    ];
    return $keys;
}

/**
 * Verifiziert die kryptografische RSA-Signatur (RS256/RS384/RS512) des OIDC ID-Tokens gegen die JWKS des Issuers
 * und gibt die geprüften Payload-Claims zurück.
 */
function oidc_verify_and_decode_id_token(string $jwt, array $disc): array
{
    if (!function_exists('openssl_verify')) {
        throw new RuntimeException('PHP OpenSSL ist erforderlich, um OIDC-Token-Signaturen zu prüfen.');
    }
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        throw new RuntimeException('Ungültiges OIDC ID-Token-Format.');
    }
    $header = json_decode(oidc_b64url_decode($parts[0]), true);
    $payload = json_decode(oidc_b64url_decode($parts[1]), true);
    $sig = oidc_b64url_decode($parts[2]);
    if (!is_array($header) || !is_array($payload) || $sig === '') {
        throw new RuntimeException('OIDC ID-Token konnte nicht dekodiert werden.');
    }

    $alg = (string) ($header['alg'] ?? '');
    $algoMap = [
        'RS256' => OPENSSL_ALGO_SHA256,
        'RS384' => OPENSSL_ALGO_SHA384,
        'RS512' => OPENSSL_ALGO_SHA512,
    ];
    if (!isset($algoMap[$alg])) {
        throw new RuntimeException('Nicht unterstützter OIDC-Signaturalgorithmus (' . ($alg ?: 'none') . '). Erforderlich: RS256/RS384/RS512.');
    }

    $jwksUri = trim((string) ($disc['jwks_uri'] ?? ''));
    if ($jwksUri === '') {
        throw new RuntimeException('OIDC-Discovery enthält keine jwks_uri zur Signaturprüfung.');
    }

    $kid = (string) ($header['kid'] ?? '');
    $signingInput = $parts[0] . '.' . $parts[1];

    foreach ([false, true] as $refresh) {
        $keys = oidc_fetch_jwks($jwksUri, $refresh);
        $matchedKid = false;
        foreach ($keys as $jwk) {
            if (!is_array($jwk)) {
                continue;
            }
            if (($jwk['use'] ?? 'sig') === 'enc') {
                continue;
            }
            if (($jwk['kty'] ?? '') !== 'RSA' && empty($jwk['x5c'][0])) {
                continue;
            }
            if ($kid !== '' && isset($jwk['kid']) && (string) $jwk['kid'] !== $kid) {
                continue;
            }
            $matchedKid = true;
            $pem = oidc_jwk_rsa_to_pem($jwk);
            $pubKey = @openssl_pkey_get_public($pem);
            if ($pubKey === false) {
                continue;
            }
            if (@openssl_verify($signingInput, $sig, $pubKey, $algoMap[$alg]) === 1) {
                return $payload;
            }
        }
        if ($matchedKid || $refresh) {
            break;
        }
    }

    throw new RuntimeException('Kryptografische Signaturprüfung des OIDC ID-Tokens fehlgeschlagen.');
}

function oidc_decode_jwt_payload(string $jwt): array
{
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        return [];
    }
    try {
        $data = json_decode(oidc_b64url_decode($parts[1]), true);
        return is_array($data) ? $data : [];
    } catch (Throwable) {
        return [];
    }
}

function oidc_handle_callback(array $query): string
{
    gs_ensure_session();
    $cfg = oidc_config();
    if (!oidc_is_ready()) {
        throw new RuntimeException('Authentik SSO ist nicht konfiguriert.');
    }

    if (!empty($query['error'])) {
        $desc = (string) ($query['error_description'] ?? $query['error']);
        throw new RuntimeException('Anmeldung abgebrochen: ' . $desc);
    }

    $flow = $_SESSION['oidc_flow'] ?? null;
    unset($_SESSION['oidc_flow']);

    $state = (string) ($query['state'] ?? '');
    $code = (string) ($query['code'] ?? '');
    if (!is_array($flow) || $state === '' || $code === '' || !hash_equals((string) ($flow['state'] ?? ''), $state)) {
        throw new RuntimeException('Ungültiger oder abgelaufener OIDC-Status. Bitte erneut anmelden.');
    }
    if ((time() - (int) ($flow['created'] ?? 0)) > 600) {
        throw new RuntimeException('Die Anmelde-Session ist abgelaufen. Bitte erneut versuchen.');
    }

    $disc = oidc_discover($cfg['issuer']);
    $tokens = oidc_http_json($disc['token_endpoint'], [
        'grant_type'    => 'authorization_code',
        'code'          => $code,
        'redirect_uri'  => oidc_redirect_uri(),
        'client_id'     => $cfg['client_id'],
        'client_secret' => $cfg['client_secret'],
        'code_verifier' => (string) ($flow['verifier'] ?? ''),
    ]);

    if (empty($tokens['id_token'])) {
        throw new RuntimeException('OIDC-Token-Antwort enthält kein id_token.');
    }
    $idClaims = oidc_verify_and_decode_id_token((string) $tokens['id_token'], $disc);
    if (empty($idClaims['nonce']) || !hash_equals((string) $flow['nonce'], (string) $idClaims['nonce'])) {
        throw new RuntimeException('Ungültige oder fehlende OIDC-Nonce.');
    }
    if (empty($idClaims['exp']) || (int) $idClaims['exp'] < (time() - 30)) {
        throw new RuntimeException('OIDC ID-Token ist abgelaufen.');
    }
    if (!empty($idClaims['nbf']) && (int) $idClaims['nbf'] > (time() + 60)) {
        throw new RuntimeException('OIDC ID-Token ist noch nicht gültig (nbf).');
    }
    $aud = $idClaims['aud'] ?? '';
    $audMatch = is_array($aud) ? in_array($cfg['client_id'], $aud, true) : ((string) $aud === $cfg['client_id']);
    if (!$audMatch) {
        throw new RuntimeException('OIDC Audience stimmt nicht mit der Client-ID überein.');
    }
    $expectedIss = rtrim((string) ($disc['issuer'] ?? $cfg['issuer']), '/');
    $actualIss = rtrim((string) ($idClaims['iss'] ?? ''), '/');
    if ($expectedIss !== '' && $actualIss !== $expectedIss) {
        throw new RuntimeException('OIDC Issuer stimmt nicht überein.');
    }

    $claims = $idClaims;
    $idGroups = is_array($idClaims['groups'] ?? null) ? $idClaims['groups'] : [];
    $uiGroups = [];
    if (!empty($disc['userinfo_endpoint']) && !empty($tokens['access_token'])) {
        $userInfo = oidc_http_json($disc['userinfo_endpoint'], null, [
            'Authorization: Bearer ' . $tokens['access_token'],
        ]);
        if (!empty($idClaims['sub']) && !empty($userInfo['sub']) && (string) $userInfo['sub'] !== (string) $idClaims['sub']) {
            throw new RuntimeException('OIDC Subject-Mismatch zwischen ID-Token und Userinfo.');
        }
        $uiGroups = is_array($userInfo['groups'] ?? null) ? $userInfo['groups'] : [];
        $claims = array_merge($claims, $userInfo);
    }

    $emailVerified = !array_key_exists('email_verified', $claims) || ($claims['email_verified'] !== false && $claims['email_verified'] !== 'false' && $claims['email_verified'] !== 0);

    $email = trim((string) ($claims['email'] ?? ''));
    $name = trim((string) ($claims['name'] ?? $claims['preferred_username'] ?? $email ?: 'Authentik User'));

    // Rollen-Mapping über Authentik-Gruppen (ID-Token + Userinfo zusammenführen)
    $groups = array_values(array_unique(array_merge($idGroups, $uiGroups)));
    if (empty($groups) && is_array($claims['groups'] ?? null)) {
        $groups = $claims['groups'];
    }
    $role = oidc_map_groups_to_role($groups, $cfg, $email, $emailVerified);

    set_setting('gs_bootstrap_locked', '1');

    login([
        'id'            => 0,
        'name'          => $name,
        'email'         => $email !== '' ? $email : (string) ($claims['sub'] ?? 'authentik-user'),
        'role'          => $role,
        'auth_provider' => 'authentik',
    ]);

    if (!empty($tokens['id_token'])) {
        $_SESSION['oidc_id_token'] = (string) $tokens['id_token'];
    }
    if (!empty($tokens['access_token'])) {
        $_SESSION['oidc_access_token'] = (string) $tokens['access_token'];
        $_SESSION['oidc_role_checked_at'] = time();
    }

    return oidc_sanitize_return((string) ($flow['return_to'] ?? '/cms/'));
}

function oidc_map_groups_to_role(array $groups, array $cfg, string $email = '', bool $emailVerified = true): string
{
    $normalizedGroups = array_map(fn($g) => strtolower(trim((string) $g)), $groups);
    $hasAdminGroup = ($cfg['admin_group'] ?? '') !== '';
    $hasEditorGroup = ($cfg['editor_group'] ?? '') !== '';

    if ($hasAdminGroup || $hasEditorGroup) {
        if ($hasAdminGroup && in_array(strtolower((string) $cfg['admin_group']), $normalizedGroups, true)) {
            return 'admin';
        }
        if ($hasEditorGroup && in_array(strtolower((string) $cfg['editor_group']), $normalizedGroups, true)) {
            return 'editor';
        }
        throw new RuntimeException('Dein Authentik-Account besitzt keine berechtigte Nordik-Rolle (Admin/Editor).');
    }

    // Zero-Trust Fallback: Wenn keine Authentik-Gruppen eingetragen sind, erhalten NUR explizit in `users` hinterlegte Team-E-Mails (mit verifizierter E-Mail) ihre zugewiesene Rolle
    if (!$emailVerified) {
        throw new RuntimeException('Zugriff verweigert: Ohne Authentik-Gruppen-Mapping muss deine E-Mail-Adresse in Authentik verifiziert sein.');
    }
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && function_exists('get_db')) {
        $st = get_db()->prepare('SELECT role FROM users WHERE LOWER(email) = LOWER(:em) LIMIT 1');
        $st->execute([':em' => $email]);
        $dbRole = $st->fetchColumn();
        if ($dbRole === 'admin') {
            return 'admin';
        }
        if ($dbRole === 'editor') {
            return 'editor';
        }
    }

    throw new RuntimeException('Zugriff verweigert: Keine berechtigte Authentik-Gruppe konfiguriert und Konto nicht freigeschaltet.');
}

/**
 * Aktualisiert die Authentik-Rolle einer laufenden Session live über den Userinfo-Endpunkt.
 */
function oidc_refresh_session_role(int $minIntervalSec = 15): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $user = $_SESSION['user'] ?? null;
    if (!is_array($user) || ($user['auth_provider'] ?? '') !== 'authentik') {
        return;
    }
    $last = (int) ($_SESSION['oidc_role_checked_at'] ?? 0);
    if ((time() - $last) < $minIntervalSec) {
        return;
    }
    $accessToken = (string) ($_SESSION['oidc_access_token'] ?? '');
    if ($accessToken === '' || !oidc_is_ready()) {
        return;
    }
    $_SESSION['oidc_role_checked_at'] = time();
    try {
        $cfg = oidc_config();
        $disc = oidc_discover($cfg['issuer']);
        if (empty($disc['userinfo_endpoint'])) {
            return;
        }
        $userInfo = oidc_http_json($disc['userinfo_endpoint'], null, [
            'Authorization: Bearer ' . $accessToken,
        ]);
        $groups = is_array($userInfo['groups'] ?? null) ? $userInfo['groups'] : [];
        if (!empty($groups) || ($cfg['admin_group'] ?? '') !== '' || ($cfg['editor_group'] ?? '') !== '') {
            $_SESSION['user']['role'] = oidc_map_groups_to_role($groups, $cfg, (string) ($user['email'] ?? ''));
        }
    } catch (Throwable $e) {
        if (str_contains($e->getMessage(), 'keine berechtigte Nordik-Rolle')) {
            logout();
        }
    }
}

function oidc_logout_url(string $postLogoutReturn = '/cms/'): ?string
{
    $cfg = oidc_config();
    logout();

    if (!$cfg['enabled'] || $cfg['issuer'] === '') {
        return null;
    }
    try {
        $disc = oidc_discover($cfg['issuer']);
        if (empty($disc['end_session_endpoint'])) {
            return null;
        }
        $endUrl = (string) $disc['end_session_endpoint'];
        if (!preg_match('#^https://#i', $endUrl)) {
            return null;
        }
        return $endUrl;
    } catch (Throwable $e) {
        return null;
    }
}
