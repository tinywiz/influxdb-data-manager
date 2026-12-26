<?php
declare(strict_types=1);

/**
 * One-time import of the pre-1.0 storage/config.json or INFLUX_* environment
 * variables into an encrypted connection row. Runs at most once per database.
 */
final class Legacy
{
    public static function importIfNeeded(): void
    {
        if (filter_var(getenv('APP_DISABLE_LEGACY_IMPORT') ?: 'false', FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        if (Database::metaGet('legacy_import_done') === '1') {
            return;
        }
        try {
            self::import();
            Database::metaSet('legacy_import_done', '1');
        } catch (Throwable $e) {
            app_log('Legacy-import misslyckades: ' . $e->getMessage());
        }
    }

    private static function import(): void
    {
        $file = app_data_dir() . '/config.json';
        $fileConfig = [];
        if (is_file($file)) {
            $decoded = json_decode((string)file_get_contents($file), true);
            if (is_array($decoded)) {
                $fileConfig = $decoded;
            }
        }
        $url = trim((string)(getenv('INFLUX_URL') ?: ($fileConfig['url'] ?? '')));
        $org = trim((string)(getenv('INFLUX_ORG') ?: ($fileConfig['org'] ?? '')));
        $token = trim((string)(getenv('INFLUX_TOKEN') ?: ($fileConfig['token'] ?? '')));
        $existing = (int)Database::pdo()->query('SELECT COUNT(*) FROM connections')->fetchColumn();
        if ($existing === 0 && $url !== '' && $token !== '') {
            try {
                $url = ConnectionService::validateUrl($url);
            } catch (Throwable) {
                return;
            }
            $now = time();
            Database::pdo()->prepare(
                'INSERT INTO connections (name, url, org, token_enc, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute(['Importerad anslutning', $url, $org, Crypto::encrypt($token), $now, $now]);
            app_log('Importerade äldre InfluxDB-anslutning till krypterad lagring.');
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
