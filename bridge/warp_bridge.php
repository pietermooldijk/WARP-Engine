<?php
/**
 * Gamet Studios WARP Engine v3 — Produktions-PHP-Bridge (PHP 8.1–8.5)
 *
 * Reine Transport-Brücke ohne Geschäftslogik:
 *  - Modus A: Proxy-Forward an lokalen Rust-Daemon (`WARP_DAEMON_URL`)
 *  - Modus C: Zustandsloser Aufruf des vorkompilierten `warp`-Binaries via `proc_open`
 */

declare(strict_types=1);

$cfgFile = dirname(__DIR__) . '/storage/.ht_warp_runtime.json';
$cfg = is_file($cfgFile) ? (json_decode((string) @file_get_contents($cfgFile), true) ?: []) : [];

$daemonUrl  = getenv('WARP_DAEMON_URL') ?: (string) ($cfg['daemon_url'] ?? '');
$binaryPath = getenv('WARP_BINARY_PATH') ?: (string) ($cfg['binary_path'] ?? (dirname(__DIR__) . '/bin/warp'));
$dbPath     = getenv('WARP_DB_PATH') ?: (string) ($cfg['db_path'] ?? (dirname(__DIR__) . '/storage/.ht_warp_vault.sqlite'));
$keyPath    = getenv('WARP_KEY_PATH') ?: (string) ($cfg['key_path'] ?? (dirname(__DIR__) . '/storage/.ht_master.key'));
$appsDir    = getenv('WARP_APPS_DIR') ?: (string) ($cfg['apps_dir'] ?? (dirname(__DIR__) . '/apps'));

$method  = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uri     = (string) ($_SERVER['REQUEST_URI'] ?? '/api/v1/health');
$rawBody = (string) file_get_contents('php://input');

$reqHeaders = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, 'HTTP_')) {
        $reqHeaders[strtolower(str_replace('_', '-', substr($k, 5)))] = (string) $v;
    }
}
if (!empty($_SERVER['CONTENT_TYPE'])) {
    $reqHeaders['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
}

if ($daemonUrl !== '' && function_exists('curl_init')) {
    $ch = curl_init(rtrim($daemonUrl, '/') . $uri);
    $hdrs = [];
    foreach ($reqHeaders as $hk => $hv) {
        if ($hk === 'host' || $hk === 'content-length') continue;
        $hdrs[] = $hk . ': ' . $hv;
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_HTTPHEADER     => $hdrs,
        CURLOPT_POSTFIELDS     => $rawBody !== '' ? $rawBody : null,
        CURLOPT_TIMEOUT        => 20,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    unset($ch);

    if (is_string($raw) && $status > 0) {
        $respHeaders = substr($raw, 0, $hdrSize);
        $respBody = substr($raw, $hdrSize);
        http_response_code($status);
        foreach (explode("\r\n", $respHeaders) as $line) {
            if (str_contains($line, ':') && !preg_match('/^(transfer-encoding|connection|content-length):/i', $line)) {
                header($line, false);
            }
        }
        echo $respBody;
        exit;
    }
}

if (function_exists('proc_open') && is_file($binaryPath) && is_executable($binaryPath)) {
    $payload = json_encode([
        'method'  => $method,
        'uri'     => $uri,
        'headers' => $reqHeaders,
        'body'    => $rawBody,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $cmd = [$binaryPath, 'bridge', '--db', $dbPath, '--key', $keyPath, '--apps', $appsDir];
    $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (is_resource($proc)) {
        fwrite($pipes[0], (string) $payload);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        $decoded = json_decode($stdout, true);
        if (is_array($decoded) && isset($decoded['status'])) {
            http_response_code((int) $decoded['status']);
            foreach (($decoded['headers'] ?? []) as $hk => $hv) {
                header($hk . ': ' . $hv, false);
            }
            echo (string) ($decoded['body'] ?? '');
            exit;
        }
    }
}

http_response_code(503);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => false, 'error' => 'WARP Engine nicht erreichbar.'], JSON_UNESCAPED_UNICODE);
