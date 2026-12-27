<?php
require_once __DIR__ . '/../includes/engine.php';
require_once __DIR__ . '/../includes/discord.php';
if (is_file(__DIR__ . '/../includes/gemini_seo.php')) {
    require_once __DIR__ . '/../includes/gemini_seo.php';
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'config') {
    $siteKey = trim(get_setting('turnstile_site_key', ''));
    $secretKey = trim(get_setting('turnstile_secret_key', ''));
    echo json_encode([
        'ok'               => true,
        'turnstileSiteKey' => ($siteKey !== '' && $secretKey !== '') ? $siteKey : '',
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

if (((int) ($_SERVER['CONTENT_LENGTH'] ?? 0)) > 131072) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'payload_too_large']);
    exit;
}

if (!gs_rate_limit('submit_form', 6, 600)) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'rate_limited']);
    exit;
}

// Honeypot — für echte Nutzer:innen unsichtbares Feld (siehe gs-contact-form.js).
// Bots füllen es oft trotzdem aus. Stiller Erfolg, ohne etwas zu speichern.
if (!empty($_POST['_hp'])) {
    echo json_encode(['ok' => true]);
    exit;
}

$formKey = trim((string) ($_POST['_form'] ?? 'contact'));
if (!in_array($formKey, ['contact', 'careers'], true)) {
    $formKey = 'contact';
}

$fields = [];
$maxFields = 20;
foreach ($_POST as $key => $value) {
    if (in_array($key, ['_form', '_hp', 'consent', 'cf-turnstile-response'], true)) {
        continue;
    }
    if (count($fields) >= $maxFields) {
        break;
    }
    $cleanKey = substr(preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) $key), 0, 64);
    if ($cleanKey === '') {
        continue;
    }
    if (is_string($value)) {
        $fields[$cleanKey] = mb_substr(trim($value), 0, 8000);
    } elseif (is_scalar($value)) {
        $fields[$cleanKey] = mb_substr((string) $value, 0, 8000);
    }
}

if (empty($fields['name']) || empty($fields['email']) || !filter_var((string) $fields['email'], FILTER_VALIDATE_EMAIL)) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'missing_fields']);
    exit;
}

// Cloudflare Turnstile Serverseitige Prüfung (wenn Site-Key & Secret-Key im CMSS hinterlegt sind)
$tsSiteKey = trim(get_setting('turnstile_site_key', ''));
$tsSecretKey = trim(get_setting('turnstile_secret_key', ''));
if ($tsSiteKey !== '' && $tsSecretKey !== '') {
    $tsToken = trim((string) ($_POST['cf-turnstile-response'] ?? ''));
    if ($tsToken === '') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'captcha_failed']);
        exit;
    }
    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'secret'   => $tsSecretKey,
            'response' => $tsToken,
            'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '',
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    $verifyRaw = curl_exec($ch);
    $verifyData = json_decode(is_string($verifyRaw) ? $verifyRaw : '{}', true);
    if (empty($verifyData['success'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'captcha_failed']);
        exit;
    }
}

$subject = $fields['subject'] ?? $fields['project'] ?? null;

try {
    $pdo = get_db();
    $stmt = $pdo->prepare('
        INSERT INTO submissions (form_key, name, email, subject, data_json, created_at)
        VALUES (:form_key, :name, :email, :subject, :data_json, :created_at)
    ');
    $stmt->execute([
        ':form_key' => $formKey,
        ':name' => $fields['name'],
        ':email' => $fields['email'],
        ':subject' => $subject,
        ':data_json' => json_encode($fields, JSON_UNESCAPED_UNICODE),
        ':created_at' => date('c'),
    ]);
    $insertedId = (int) $pdo->lastInsertId();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'storage_failed']);
    exit;
}

// Stille Gemini-Triage (1 kurzes Stichwort-Label, best-effort, blockiert niemals das Formular)
try {
    if (function_exists('gs_gemini_triage_submission') && trim((string) get_setting('gemini_api_key', '')) !== '') {
        $aiTag = gs_gemini_triage_submission($formKey, $fields);
        if ($aiTag !== null && $aiTag !== '') {
            $fields['_ai_tag'] = $aiTag;
            $pdo->prepare('UPDATE submissions SET data_json = :dj WHERE id = :id')
                ->execute([':dj' => json_encode($fields, JSON_UNESCAPED_UNICODE), ':id' => $insertedId]);
        }
    }
} catch (Throwable $e) {
    // absichtlich ignoriert
}

// Benachrichtigung ist best-effort — ein Discord-Ausfall darf die bereits
// gespeicherte Einsendung nicht als Fehler an die Nutzer:in zurückmelden.
try {
    notify_discord($formKey, $fields);
} catch (Throwable $e) {
    // absichtlich ignoriert
}

echo json_encode(['ok' => true]);
