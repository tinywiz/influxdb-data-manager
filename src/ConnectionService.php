<?php
declare(strict_types=1);

final class ConnectionService
{
    public static function validateUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 500) {
            throw new InvalidArgumentException(t('Ange en giltig InfluxDB-URL.'));
        }
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException(t('Ange en giltig InfluxDB-URL, till exempel http://influxdb:8086.'));
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
            throw new InvalidArgumentException(t('Endast http:// och https:// stöds för InfluxDB-URL:en.'));
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException(t('URL:en får inte innehålla användarnamn eller lösenord.'));
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException(t('InfluxDB-URL:en får inte innehålla query- eller fragmentdelar.'));
        }
        return rtrim($url, '/');
    }

    /** @return list<array{id:int,name:string,url:string,org:string,is_active:bool}> */
    public static function listForUser(int $userId): array
    {
        $rows = Database::pdo()->query('SELECT id, name, url, org FROM connections ORDER BY name COLLATE NOCASE, id')->fetchAll();
        $activeId = self::activeId($userId);
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'url' => (string)$row['url'],
                'org' => (string)$row['org'],
                'is_active' => $activeId === (int)$row['id'],
            ];
        }
        return $out;
    }

    public static function activeId(int $userId): ?int
    {
        $stmt = Database::pdo()->prepare('SELECT value FROM user_settings WHERE user_id = ? AND key = ?');
        $stmt->execute([$userId, 'active_connection_id']);
        $value = $stmt->fetchColumn();
        if ($value !== false) {
            $id = (int)$value;
            $check = Database::pdo()->prepare('SELECT 1 FROM connections WHERE id = ?');
            $check->execute([$id]);
            if ($check->fetchColumn()) {
                return $id;
            }
        }
        $first = Database::pdo()->query('SELECT id FROM connections ORDER BY id LIMIT 1')->fetchColumn();
        if ($first === false) {
            return null;
        }
        self::setActive($userId, (int)$first);
        return (int)$first;
    }

    public static function setActive(int $userId, int $connectionId): void
    {
        self::get($connectionId);
        Database::pdo()->prepare(
            'INSERT INTO user_settings (user_id, key, value) VALUES (?, ?, ?) ON CONFLICT(user_id,key) DO UPDATE SET value = excluded.value'
        )->execute([$userId, 'active_connection_id', (string)$connectionId]);
    }

    /** @return array<string,mixed> full row including encrypted token */
    public static function get(int $id): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM connections WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiException(t('InfluxDB-anslutningen hittades inte.'), 404);
        }
        return $row;
    }

    /** @return array<string,mixed>|null */
    public static function activeForUser(int $userId): ?array
    {
        $id = self::activeId($userId);
        return $id === null ? null : self::get($id);
    }

    public static function requireActive(int $userId): array
    {
        $c = self::activeForUser($userId);
        if ($c === null) {
            throw new ApiException(t('Ingen InfluxDB-anslutning är konfigurerad. En administratör måste lägga till en anslutning först.'), 422);
        }
        return $c;
    }

    public static function tokenFor(array $connection): string
    {
        try {
            return Crypto::decrypt((string)$connection['token_enc']);
        } catch (Throwable $e) {
            throw new ApiException($e->getMessage(), 500);
        }
    }

    public static function save(array $input): int
    {
        $id = isset($input['id']) && $input['id'] !== '' ? (int)$input['id'] : null;
        $name = trim((string)($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException(t('Anslutningsnamnet måste vara 1–100 tecken.'));
        }
        $url = self::validateUrl((string)($input['url'] ?? ''));
        $org = validate_org((string)($input['org'] ?? ''));
        $token = trim((string)($input['token'] ?? ''));
        $now = time();
        if ($id !== null) {
            $existing = self::get($id);
            if ($token === '') {
                $tokenEnc = (string)$existing['token_enc'];
            } else {
                $tokenEnc = Crypto::encrypt($token);
            }
            Database::pdo()->prepare('UPDATE connections SET name = ?, url = ?, org = ?, token_enc = ?, updated_at = ? WHERE id = ?')
                ->execute([$name, $url, $org, $tokenEnc, $now, $id]);
            return $id;
        }
        if ($token === '') {
            throw new InvalidArgumentException(t('API-token krävs när en ny anslutning skapas.'));
        }
        $stmt = Database::pdo()->prepare(
            'INSERT INTO connections (name, url, org, token_enc, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$name, $url, $org, Crypto::encrypt($token), $now, $now]);
        return (int)Database::pdo()->lastInsertId();
    }

    public static function delete(int $id): void
    {
        self::get($id);
        Database::pdo()->prepare('DELETE FROM connections WHERE id = ?')->execute([$id]);
        Database::pdo()->prepare('DELETE FROM user_settings WHERE key = ? AND value = ?')->execute(['active_connection_id', (string)$id]);
    }

    /**
     * Try the supplied settings (token blank = keep stored token for an existing ID).
     * @return array{ok:bool,version:string,message:string}
     */
    public static function test(array $input): array
    {
        $id = isset($input['id']) && $input['id'] !== '' ? (int)$input['id'] : null;
        $token = trim((string)($input['token'] ?? ''));
        $existing = null;
        if ($id !== null) {
            $existing = self::get($id);
            if ($token === '') {
                $token = self::tokenFor($existing);
            }
        }
        $urlInput = trim((string)($input['url'] ?? ''));
        $orgInput = trim((string)($input['org'] ?? ''));
        $url = self::validateUrl($urlInput !== '' ? $urlInput : (string)($existing['url'] ?? ''));
        $org = validate_org($orgInput !== '' ? $orgInput : (string)($existing['org'] ?? ''));
        if ($token === '') {
            throw new InvalidArgumentException(t('API-token krävs för att testa anslutningen.'));
        }
        $client = new InfluxClient($url, $org, $token);
        $health = $client->health();
        $client->verifyAccess($org); // verifies token and that the organization is reachable
        $version = (string)($health['version'] ?? '');
        return [
            'ok' => true,
            'version' => $version,
            'message' => t('Anslutningen fungerar') . ($version !== '' ? t(' (InfluxDB ') . $version . ')' : '') . '.',
        ];
    }
}
