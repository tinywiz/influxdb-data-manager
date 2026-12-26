<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

security_headers();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

Legacy::importIfNeeded();
Auth::boot();

$user = Auth::userOrNull();
$setupRequired = Auth::setupRequired();
$csrf = Auth::csrfToken();
$version = APP_VERSION;

if ($user === null || $setupRequired) {
    $mode = $setupRequired ? 'setup' : 'login';
    require __DIR__ . '/../templates/auth.php';
    exit;
}

$canEdit = role_level((string)$user['role']) >= 2;
$isAdmin = $user['role'] === 'admin';
require __DIR__ . '/../templates/app.php';
