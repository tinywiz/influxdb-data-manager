<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', trim((string)@file_get_contents(APP_ROOT . '/VERSION')) ?: '0.0.0');

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$tz = getenv('APP_TIMEZONE') ?: 'UTC';
if (!@date_default_timezone_set($tz)) {
    date_default_timezone_set('UTC');
}

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/I18n.php';

spl_autoload_register(static function (string $class): void {
    $file = __DIR__ . '/' . $class . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

/** Directory containing SQLite, app.key and all other persistent state. */
function app_data_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $configured = getenv('APP_DATA_DIR');
    $candidate = (is_string($configured) && trim($configured) !== '') ? trim($configured) : APP_ROOT . '/storage';
    if (!is_dir($candidate) && !@mkdir($candidate, 0770, true) && !is_dir($candidate)) {
        throw new RuntimeException(t('Kunde inte skapa datakatalogen. Kontrollera behörigheter för storage/ eller APP_DATA_DIR.'));
    }
    $real = realpath($candidate);
    if ($real === false || !is_writable($real)) {
        throw new RuntimeException(t('Datakatalogen är inte skrivbar. Kontrollera behörigheter för storage/ eller APP_DATA_DIR.'));
    }
    @chmod($real, 0770);
    return $dir = $real;
}

function app_log(string $message): void
{
    error_log('[' . gmdate('Y-m-d\TH:i:s\Z') . '] ' . $message);
}

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    if (request_is_https()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

/** Read and decode a JSON request body, bounded in size. */
function body_json(int $maxBytes = 8_000_000): array
{
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > $maxBytes) {
        throw new ApiException(t('Förfrågan är för stor.'), 413);
    }
    $raw = file_get_contents('php://input');
    if ($raw === false) {
        throw new ApiException(t('Kunde inte läsa förfrågan.'), 400);
    }
    if (strlen($raw) > $maxBytes) {
        throw new ApiException(t('Förfrågan är för stor.'), 413);
    }
    if (trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new ApiException(t('Ogiltig JSON i förfrågan.'), 400);
    }
    return $decoded;
}

/** Parse the `tags` JSON query parameter used by read endpoints. */
function parse_tag_filters(mixed $input, int $max = 10): array
{
    if ($input === null || $input === '') {
        return [];
    }
    if (is_string($input)) {
        $decoded = json_decode($input, true);
    } else {
        $decoded = $input;
    }
    if (!is_array($decoded)) {
        throw new InvalidArgumentException(t('Tag-filter måste vara en lista av [nyckel, värde]-par.'));
    }
    $out = [];
    foreach ($decoded as $pair) {
        if (!is_array($pair) || count($pair) !== 2 || !array_key_exists(0, $pair) || !array_key_exists(1, $pair)) {
            throw new InvalidArgumentException(t('Tag-filter måste vara en lista av [nyckel, värde]-par.'));
        }
        $key = validate_tag_key((string)$pair[0]);
        $value = (string)$pair[1];
        if (strlen($value) > 500 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentException(t('Ogiltigt taggvärde.'));
        }
        $out[$key] = $value;
        if (count($out) > $max) {
            throw new InvalidArgumentException(t('För många tag-filter.'));
        }
    }
    return $out;
}

function role_level(string $role): int
{
    return match ($role) {
        'admin' => 3,
        'editor' => 2,
        'viewer' => 1,
        default => 0,
    };
}
