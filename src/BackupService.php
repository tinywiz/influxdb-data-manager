<?php
declare(strict_types=1);

/**
 * Portable, passphrase-encrypted configuration backups and SQLite snapshots.
 *
 * The portable backup protects all credentials (including Influx tokens) with
 * Argon2id + secretbox. The SQLite snapshot keeps tokens encrypted with the
 * instance APP_KEY and must be stored as sensitive data.
 */
final class BackupService
{
    public const FORMAT = 'influxdb-data-manager-backup';
    public const PAYLOAD_FORMAT = 'influxdb-data-manager-settings';

    public static function exportEncrypted(string $passphrase): string
    {
        $pdo = Database::pdo();
        $users = $pdo->query('SELECT id, username, password_hash, role, created_at, updated_at, last_login_at FROM users ORDER BY id')->fetchAll();
        $connections = [];
        foreach ($pdo->query('SELECT * FROM connections ORDER BY id')->fetchAll() as $c) {
            $connections[] = [
                'id' => (int)$c['id'],
                'name' => (string)$c['name'],
                'url' => (string)$c['url'],
                'org' => (string)$c['org'],
                'token' => ConnectionService::tokenFor($c),
                'created_at' => (int)$c['created_at'],
                'updated_at' => (int)$c['updated_at'],
            ];
        }
        $settings = $pdo->query('SELECT user_id, key, value FROM user_settings ORDER BY user_id, key')->fetchAll();
        $payload = [
            'format' => self::PAYLOAD_FORMAT,
            'version' => 1,
            'schema_version' => Database::SCHEMA_VERSION,
            'app_version' => APP_VERSION,
            'exported_at' => iso_utc(time()),
            'users' => $users,
            'connections' => $connections,
            'user_settings' => $settings,
        ];
        $plain = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $encrypted = Crypto::encryptWithPassword($plain, $passphrase);
        $envelope = [
            'format' => self::FORMAT,
            'version' => 1,
            'created_at' => iso_utc(time()),
            'app_version' => APP_VERSION,
            'encrypted_payload' => $encrypted,
        ];
        return json_encode($envelope, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Replace users, connections and per-user settings with a backup.
     * All current sessions are invalidated; the admin logs in again afterwards.
     */
    public static function restore(string $backupJson, string $passphrase): array
    {
        $envelope = json_decode($backupJson, true);
        if (!is_array($envelope) || ($envelope['format'] ?? '') !== self::FORMAT || (int)($envelope['version'] ?? 0) !== 1) {
            throw new InvalidArgumentException(t('Filen är inte en giltig InfluxDB Data Manager-backup.'));
        }
        $encrypted = $envelope['encrypted_payload'] ?? null;
        if (!is_array($encrypted)) {
            throw new InvalidArgumentException(t('Backupen saknar krypterad data.'));
        }
        $plain = Crypto::decryptWithPassword($encrypted, $passphrase);
        try {
            $payload = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException(t('Backupen är skadad.'));
        }
        if (!is_array($payload) || ($payload['format'] ?? '') !== self::PAYLOAD_FORMAT) {
            throw new InvalidArgumentException(t('Backupens innehåll har ett okänt format.'));
        }
        $backupSchema = (int)($payload['schema_version'] ?? 0);
        if (!in_array($backupSchema, [1, Database::SCHEMA_VERSION], true)) {
            throw new InvalidArgumentException(t('Backupen skapades av en annan schema-version och kan inte återställas av den här versionen.'));
        }
        $users = $payload['users'] ?? null;
        $connections = $payload['connections'] ?? null;
        $settings = $payload['user_settings'] ?? null;
        if (!is_array($users) || !is_array($connections) || !is_array($settings) || count($users) === 0) {
            throw new InvalidArgumentException(t('Backupen saknar användare, anslutningar eller inställningar.'));
        }
        $cleanUsers = [];
        $userIds = [];
        foreach ($users as $u) {
            if (!is_array($u)) {
                throw new InvalidArgumentException(t('Backupen innehåller en ogiltig användare.'));
            }
            $id = (int)($u['id'] ?? 0);
            $username = (string)($u['username'] ?? '');
            $role = (string)($u['role'] ?? '');
            $hash = (string)($u['password_hash'] ?? '');
            if ($id <= 0 || $username === '' || !isset(Auth::ROLES[$role]) || $hash === '' || isset($userIds[$id])) {
                throw new InvalidArgumentException(t('Backupen innehåller en ogiltig eller dubblerad användare.'));
            }
            $userIds[$id] = true;
            $cleanUsers[] = [$id, $username, $hash, $role, (int)($u['created_at'] ?? time()), (int)($u['updated_at'] ?? time()), isset($u['last_login_at']) && $u['last_login_at'] !== null ? (int)$u['last_login_at'] : null];
        }
        $cleanConnections = [];
        $connectionIds = [];
        foreach ($connections as $c) {
            if (!is_array($c)) {
                throw new InvalidArgumentException(t('Backupen innehåller en ogiltig anslutning.'));
            }
            $id = (int)($c['id'] ?? 0);
            $name = trim((string)($c['name'] ?? ''));
            $token = (string)($c['token'] ?? '');
            if ($id <= 0 || $name === '' || $name === '' || $token === '' || isset($connectionIds[$id])) {
                throw new InvalidArgumentException(t('Backupen innehåller en ogiltig eller dubblerad anslutning.'));
            }
            try {
                $url = ConnectionService::validateUrl((string)($c['url'] ?? ''));
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException(t('Ogiltig URL i backupen: ') . $e->getMessage());
            }
            $connectionIds[$id] = true;
            $cleanConnections[] = [
                $id, $name, $url, (string)($c['org'] ?? ''), Crypto::encrypt($token),
                (int)($c['created_at'] ?? time()), (int)($c['updated_at'] ?? time()),
            ];
        }
        $cleanSettings = [];
        $seen = [];
        foreach ($settings as $s) {
            if (!is_array($s)) {
                continue;
            }
            $uid = (int)($s['user_id'] ?? 0);
            $key = (string)($s['key'] ?? '');
            $value = (string)($s['value'] ?? '');
            if (!isset($userIds[$uid]) || $key === '' || strlen($key) > 100 || strlen($value) > 1000) {
                continue;
            }
            if ($key === 'active_connection_id' && !isset($connectionIds[(int)$value])) {
                continue;
            }
            if (isset($seen[$uid . "\x1f" . $key])) {
                continue;
            }
            $seen[$uid . "\x1f" . $key] = true;
            $cleanSettings[] = [$uid, $key, $value];
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM previews');
            $pdo->exec('DELETE FROM rebuild_jobs');
            $pdo->exec('DELETE FROM sessions');
            $pdo->exec('DELETE FROM user_settings');
            $pdo->exec('DELETE FROM connections');
            $pdo->exec('DELETE FROM users');
            $insUser = $pdo->prepare('INSERT INTO users (id, username, password_hash, role, created_at, updated_at, last_login_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($cleanUsers as $u) {
                $insUser->execute($u);
            }
            $insConn = $pdo->prepare('INSERT INTO connections (id, name, url, org, token_enc, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($cleanConnections as $c) {
                $insConn->execute($c);
            }
            $insSet = $pdo->prepare('INSERT INTO user_settings (user_id, key, value) VALUES (?, ?, ?)');
            foreach ($cleanSettings as $s) {
                $insSet->execute($s);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Audit::log('backup.restore', ['users' => count($cleanUsers), 'connections' => count($cleanConnections)]);
        return ['users' => count($cleanUsers), 'connections' => count($cleanConnections), 'logout_required' => true];
    }

    /** Create a consistent SQLite snapshot file; caller must unlink it. */
    public static function sqliteSnapshot(): string
    {
        $path = app_data_dir() . '/backup-' . bin2hex(random_bytes(8)) . '.sqlite';
        $pdo = Database::pdo();
        $quoted = $pdo->quote($path);
        $pdo->exec('VACUUM INTO ' . $quoted);
        if (!is_file($path)) {
            throw new RuntimeException(t('Kunde inte skapa SQLite-backup.'));
        }
        @chmod($path, 0600);
        return $path;
    }
}
