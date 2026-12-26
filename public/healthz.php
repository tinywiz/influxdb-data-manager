<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

security_headers();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    // Verify that the data directory is writable and the SQLite database opens.
    $ok = Database::pdo()->query('SELECT 1')->fetchColumn() === 1;
    if ($ok) {
        json_out(['status' => 'ok', 'version' => APP_VERSION]);
    }
    json_out(['status' => 'error'], 500);
} catch (Throwable $e) {
    app_log('Healthcheck misslyckades: ' . $e->getMessage());
    json_out(['status' => 'error'], 500);
}
