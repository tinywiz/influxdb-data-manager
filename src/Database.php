<?php
declare(strict_types=1);

final class Database
{
    public const SCHEMA_VERSION = 3;
    private static ?PDO $pdo = null;
    private static ?string $path = null;

    public static function path(): string
    {
        return app_data_dir() . '/app.sqlite';
    }

    public static function pdo(): PDO
    {
        $path = self::path();
        if (self::$pdo !== null && self::$path === $path) {
            return self::$pdo;
        }
        $isNew = !file_exists($path);
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 8000');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        if ($isNew) {
            @chmod($path, 0600);
        }
        self::$pdo = $pdo;
        self::$path = $path;
        self::migrate($pdo);
        return $pdo;
    }

    private static function migrate(PDO $pdo): void
    {
        $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
        if ($version > self::SCHEMA_VERSION) {
            throw new RuntimeException(t('Databasen har en nyare schema-version än applikationen. Uppgradera applikationen först.'));
        }
        if ($version === self::SCHEMA_VERSION) {
            return;
        }
        $pdo->beginTransaction();
        try {
            if ($version < 1) {
                $pdo->exec(<<<'SQL'
CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE COLLATE NOCASE,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('viewer','editor','admin')),
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    last_login_at INTEGER NULL
);
CREATE TABLE connections (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    url TEXT NOT NULL,
    org TEXT NOT NULL,
    token_enc TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL
);
CREATE TABLE user_settings (
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    key TEXT NOT NULL,
    value TEXT NOT NULL,
    PRIMARY KEY (user_id, key)
);
CREATE TABLE sessions (
    id TEXT PRIMARY KEY,
    user_id INTEGER NULL REFERENCES users(id) ON DELETE CASCADE,
    csrf TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    last_seen INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,
    ip TEXT NOT NULL DEFAULT '',
    user_agent TEXT NOT NULL DEFAULT ''
);
CREATE INDEX sessions_user_idx ON sessions(user_id);
CREATE INDEX sessions_expires_idx ON sessions(expires_at);
CREATE TABLE login_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL,
    ip TEXT NOT NULL,
    attempted_at INTEGER NOT NULL,
    success INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX login_attempts_idx ON login_attempts(username, ip, attempted_at);
CREATE TABLE audit_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NULL,
    username TEXT NOT NULL DEFAULT '',
    action TEXT NOT NULL,
    details TEXT NOT NULL DEFAULT '{}',
    ip TEXT NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL
);
CREATE INDEX audit_log_created_idx ON audit_log(created_at);
CREATE TABLE previews (
    id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    kind TEXT NOT NULL,
    connection_id INTEGER NOT NULL,
    bucket TEXT NOT NULL,
    payload TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL
);
CREATE INDEX previews_expires_idx ON previews(expires_at);
CREATE TABLE app_meta (
    key TEXT PRIMARY KEY,
    value TEXT NOT NULL
);
SQL);
            }
            if ($version < 2) {
                $pdo->exec(<<<'SQL'
CREATE TABLE rebuild_jobs (
    id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    connection_id INTEGER NOT NULL,
    org TEXT NOT NULL,
    bucket TEXT NOT NULL,
    source_measurement TEXT NOT NULL,
    staging_measurement TEXT NOT NULL,
    field TEXT NOT NULL,
    target_type TEXT NOT NULL,
    window_seconds INTEGER NOT NULL,
    range_start_ns INTEGER NOT NULL,
    range_end_ns INTEGER NOT NULL,
    phase TEXT NOT NULL DEFAULT 'copy',
    window_index INTEGER NOT NULL DEFAULT 0,
    total_windows INTEGER NOT NULL,
    state TEXT NOT NULL DEFAULT '{}',
    status TEXT NOT NULL DEFAULT 'running',
    error TEXT NULL,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    activated_at INTEGER NULL,
    completed_at INTEGER NULL,
    locked_until INTEGER NULL
);
CREATE INDEX rebuild_jobs_user_idx ON rebuild_jobs(user_id, created_at);
CREATE INDEX rebuild_jobs_status_idx ON rebuild_jobs(status);
SQL);
            }
            if ($version < 3) {
                $pdo->exec("ALTER TABLE rebuild_jobs ADD COLUMN field_map TEXT NOT NULL DEFAULT '{}'");
                // Existing v2 jobs converted exactly one field. Preserve that
                // conversion as a one-entry map for the multi-field format.
                $rows = $pdo->query('SELECT id, field, target_type FROM rebuild_jobs')->fetchAll();
                $update = $pdo->prepare('UPDATE rebuild_jobs SET field_map = ? WHERE id = ?');
                foreach ($rows as $row) {
                    $field = (string)$row['field'];
                    $map = $field === '' ? [] : [$field => (string)$row['target_type']];
                    $update->execute([json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $row['id']]);
                }
            }
            $pdo->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** @template T @param callable(PDO):T $callback @return T */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $callback($pdo);
        }
        $pdo->beginTransaction();
        try {
            $result = $callback($pdo);
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function metaGet(string $key): ?string
    {
        $stmt = self::pdo()->prepare('SELECT value FROM app_meta WHERE key = ?');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (string)$v;
    }

    public static function metaSet(string $key, string $value): void
    {
        $stmt = self::pdo()->prepare('INSERT INTO app_meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
        $stmt->execute([$key, $value]);
    }

    /** Only used by the test suite to simulate a fresh application. */
    public static function reset(): void
    {
        self::$pdo = null;
        self::$path = null;
    }
}
