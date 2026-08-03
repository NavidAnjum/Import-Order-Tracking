<?php
/**
 * Token-protected dashboard export view for headless PDF generation.
 * This avoids interactive login while keeping the normal dashboard protected.
 */

function loadLocalEnv(string $path): array
{
    if (!is_file($path)) {
        return [];
    }

    $values = [];
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return [];
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }

        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) {
            continue;
        }

        $values[trim($parts[0])] = trim($parts[1]);
    }

    return $values;
}

$env = loadLocalEnv(__DIR__ . '/.env.local');
$expectedToken = $env['DASHBOARD_EXPORT_TOKEN'] ?? '';
$providedToken = isset($_GET['token']) ? trim((string) $_GET['token']) : '';

if ($expectedToken === '' || $providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Forbidden');
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Seed an internal admin session so dashboard.php can run without interactive login.
$_SESSION['user_id'] = 1;
$_SESSION['role_id'] = 1;
$_SESSION['username'] = 'system-export';
$_SESSION['email'] = 'system-export@localhost';
$_SESSION['full_name'] = 'System Export';
$_SESSION['department_id'] = 0;
$_SESSION['last_activity'] = time();

$_GET['download_pdf'] = '1';
$_GET['page'] = '1';

require __DIR__ . '/dashboard.php';
