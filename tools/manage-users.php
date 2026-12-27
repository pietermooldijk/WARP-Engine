<?php
/**
 * CLI-Helfer für lokale Benutzerverwaltung & Passwort-Reset auf team.gametstudios.media
 *
 * Beispiele:
 *   php tools/manage-users.php create --name="Pieter Mooldijk" --email="pieter@gametstudios.media" --password="..." --role="admin"
 *   php tools/manage-users.php reset-password --email="pieter@gametstudios.media" --password="..."
 *   php tools/manage-users.php list
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/includes/db.php';

$cmd = (string) ($argv[1] ?? '');
$opts = getopt('', ['name::', 'email::', 'password::', 'role::']);
$algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
$pdo = get_db();

if ($cmd === 'list') {
    $rows = $pdo->query('SELECT id, name, email, role, created_at FROM users ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if (!$rows) {
        echo "Keine Benutzer vorhanden.\n";
        exit(0);
    }
    foreach ($rows as $r) {
        echo sprintf("#%d  %-10s  %-30s  %s\n", $r['id'], $r['role'], $r['email'], $r['name']);
    }
    exit(0);
}

if ($cmd === 'create') {
    $name = trim((string) ($opts['name'] ?? ''));
    $email = strtolower(trim((string) ($opts['email'] ?? '')));
    $password = (string) ($opts['password'] ?? '');
    $role = in_array((string) ($opts['role'] ?? 'admin'), ['admin', 'editor'], true) ? (string) ($opts['role'] ?? 'admin') : 'admin';

    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($password, 'UTF-8') < 10) {
        fwrite(STDERR, "Verwendung: php tools/manage-users.php create --name=\"...\" --email=\"...\" --password=\"(mind. 10 Zeichen)\" [--role=admin|editor]\n");
        exit(1);
    }

    $stmt = $pdo->prepare('INSERT INTO users (name, email, password_hash, role, created_at) VALUES (:n, :e, :h, :r, :c)');
    $stmt->execute([
        ':n' => $name,
        ':e' => $email,
        ':h' => password_hash($password, $algo),
        ':r' => $role,
        ':c' => date('c'),
    ]);
    echo "Benutzer {$email} ({$role}) erstellt.\n";
    exit(0);
}

if ($cmd === 'reset-password') {
    $email = strtolower(trim((string) ($opts['email'] ?? '')));
    $password = (string) ($opts['password'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($password, 'UTF-8') < 10) {
        fwrite(STDERR, "Verwendung: php tools/manage-users.php reset-password --email=\"...\" --password=\"(mind. 10 Zeichen)\"\n");
        exit(1);
    }

    $stmt = $pdo->prepare('UPDATE users SET password_hash = :h WHERE LOWER(email) = LOWER(:e)');
    $stmt->execute([
        ':h' => password_hash($password, $algo),
        ':e' => $email,
    ]);
    if ($stmt->rowCount() === 0) {
        fwrite(STDERR, "Benutzer {$email} nicht gefunden.\n");
        exit(1);
    }
    echo "Passwort für {$email} aktualisiert.\n";
    exit(0);
}

fwrite(STDERR, "Befehle:\n  list\n  create --name=... --email=... --password=... [--role=admin|editor]\n  reset-password --email=... --password=...\n");
exit(1);
