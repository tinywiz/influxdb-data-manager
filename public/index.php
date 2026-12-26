<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

security_headers();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

Legacy::importIfNeeded();
Auth::boot();
I18n::boot();
header('Content-Language: ' . I18n::current());

$user = Auth::userOrNull();
$setupRequired = Auth::setupRequired();
$csrf = Auth::csrfToken();
$version = APP_VERSION;

if ($user === null || $setupRequired) {
    $mode = $setupRequired ? 'setup' : 'login';
    ob_start();
    require __DIR__ . '/../templates/auth.php';
    echo I18n::localizeHtml((string)ob_get_clean());
    exit;
}

$canEdit = role_level((string)$user['role']) >= 2;
$isAdmin = $user['role'] === 'admin';
ob_start();
require __DIR__ . '/../templates/app.php';
echo I18n::localizeHtml((string)ob_get_clean());
