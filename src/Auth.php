<?php
declare(strict_types=1);

/**
 * Database-backed sessions, password hashing, roles and CSRF tokens.
 *
 * The browser only receives an opaque random token; the database stores its
 * SHA-256 hash. Sessions slide on activity but have an absolute maximum age.
 */
final class Auth
{
    public const COOKIE = 'idm_session';
    public const ROLES = ['viewer' => 1, 'editor' => 2, 'admin' => 3];
    private const GUEST_TTL = 3600;
    private const LOGIN_WINDOW = 900;
    private const LOGIN_MAX_FAILURES = 5;
    private const ABSOLUTE_MAX = 604800;

    private static bool $booted = false;
    private static ?array $session = null;
    private static ?array $user = null;
    private static ?string $token = null;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        self::loadOrCreateSession();
    }

    public static function resetForTests(): void
    {
        self::$booted = false;
        self::$session = null;
        self::$user = null;
        self::$token = null;
    }

    private static function loadOrCreateSession(): void
    {
        $now = time();
        $raw = $_COOKIE[self::COOKIE] ?? null;
        if (is_string($raw) && preg_match('/^[a-f0-9]{64}$/', $raw)) {
            $id = hash('sha256', $raw);
            $stmt = Database::pdo()->prepare('SELECT * FROM sessions WHERE id = ? AND expires_at > ?');
            $stmt->execute([$id, $now]);
            $row = $stmt->fetch();
            if ($row) {
                $user = null;
                if ($row['user_id'] !== null) {
                    $u = Database::pdo()->prepare('SELECT id, username, role, created_at, updated_at, last_login_at FROM users WHERE id = ?');
                    $u->execute([(int)$row['user_id']]);
                    $user = $u->fetch() ?: null;
                    if ($user === null) {
                        Database::pdo()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
                        $row = null;
                    }
                }
                if ($row) {
                    self::$token = $raw;
                    self::$session = $row;
                    self::$user = $user;
                    $idle = self::sessionIdleTtl();
                    $expires = min((int)$row['created_at'] + self::ABSOLUTE_MAX, $now + $idle);
                    if ($expires !== (int)$row['expires_at']) {
                        Database::pdo()->prepare('UPDATE sessions SET last_seen = ?, expires_at = ? WHERE id = ?')
                            ->execute([$now, $expires, $id]);
                        self::$session['expires_at'] = $expires;
                        self::$session['last_seen'] = $now;
                    }
                    self::setCookie($raw, $expires);
                    return;
                }
            }
        }
        self::createGuestSession();
    }

    private static function sessionIdleTtl(): int
    {
        $ttl = (int)(getenv('SESSION_IDLE') ?: 43200);
        return max(300, min(self::ABSOLUTE_MAX, $ttl));
    }

    private static function createGuestSession(): void
    {
        $now = time();
        if (random_int(1, 20) === 1) {
            Database::pdo()->prepare('DELETE FROM sessions WHERE expires_at < ?')->execute([$now]);
            Database::pdo()->prepare('DELETE FROM login_attempts WHERE attempted_at < ?')->execute([$now - 86400]);
        }
        $token = bin2hex(random_bytes(32));
        $id = hash('sha256', $token);
        $csrf = bin2hex(random_bytes(32));
        $expires = $now + self::GUEST_TTL;
        Database::pdo()->prepare(
            'INSERT INTO sessions (id, user_id, csrf, created_at, last_seen, expires_at, ip, user_agent) VALUES (?, NULL, ?, ?, ?, ?, ?, ?)'
        )->execute([$id, $csrf, $now, $now, $expires, client_ip(), user_agent()]);
        self::$token = $token;
        self::$user = null;
        self::$session = [
            'id' => $id, 'user_id' => null, 'csrf' => $csrf, 'created_at' => $now,
            'last_seen' => $now, 'expires_at' => $expires,
        ];
        self::setCookie($token, $expires);
    }

    private static function setCookie(string $token, int $expires): void
    {
        if (headers_sent()) {
            return;
        }
        $path = getenv('COOKIE_PATH') ?: '/';
        setcookie(self::COOKIE, $token, [
            'expires' => $expires,
            'path' => $path,
            'secure' => request_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function clearCookie(): void
    {
        if (!headers_sent()) {
            setcookie(self::COOKIE, '', [
                'expires' => time() - 3600,
                'path' => getenv('COOKIE_PATH') ?: '/',
                'secure' => request_is_https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    /** Replace the current session (guest or authenticated) with a fresh authenticated one. */
    private static function establishUserSession(int $userId): void
    {
        $now = time();
        if (self::$session !== null) {
            Database::pdo()->prepare('DELETE FROM sessions WHERE id = ?')->execute([self::$session['id']]);
        }
        $token = bin2hex(random_bytes(32));
        $id = hash('sha256', $token);
        $csrf = bin2hex(random_bytes(32));
        $expires = min($now + self::sessionIdleTtl(), $now + self::ABSOLUTE_MAX);
        Database::pdo()->prepare(
            'INSERT INTO sessions (id, user_id, csrf, created_at, last_seen, expires_at, ip, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$id, $userId, $csrf, $now, $now, $expires, client_ip(), user_agent()]);
        self::$token = $token;
        self::$session = [
            'id' => $id, 'user_id' => $userId, 'csrf' => $csrf, 'created_at' => $now,
            'last_seen' => $now, 'expires_at' => $expires,
        ];
        $stmt = Database::pdo()->prepare('SELECT id, username, role, created_at, updated_at, last_login_at FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        self::$user = $stmt->fetch() ?: null;
        self::setCookie($token, $expires);
    }

    public static function csrfToken(): string
    {
        self::boot();
        return (string)self::$session['csrf'];
    }

    public static function verifyCsrf(?string $token): void
    {
        self::boot();
        if (!is_string($token) || $token === '' || !hash_equals((string)self::$session['csrf'], $token)) {
            throw new ApiException(t('Ogiltig CSRF-token. Ladda om sidan och försök igen.'), 403);
        }
    }

    public static function userOrNull(): ?array
    {
        self::boot();
        return self::$user;
    }

    public static function userId(): ?int
    {
        $u = self::userOrNull();
        return $u === null ? null : (int)$u['id'];
    }

    public static function publicUser(array $user): array
    {
        return [
            'id' => (int)$user['id'],
            'username' => (string)$user['username'],
            'role' => (string)$user['role'],
            'created_at' => iso_utc((int)$user['created_at']),
            'last_login_at' => $user['last_login_at'] === null ? null : iso_utc((int)$user['last_login_at']),
        ];
    }

    public static function requireUser(): array
    {
        $user = self::userOrNull();
        if ($user === null) {
            throw new ApiException(t('Du måste logga in.'), 401);
        }
        return $user;
    }

    public static function requireRole(string $minimum): array
    {
        $user = self::requireUser();
        if (role_level((string)$user['role']) < (self::ROLES[$minimum] ?? 99)) {
            throw new ApiException(t('Du saknar behörighet för den här åtgärden.'), 403);
        }
        return $user;
    }

    public static function setupRequired(): bool
    {
        return (int)Database::pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0;
    }

    private static function validateUsername(string $username): string
    {
        $username = trim($username);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$/', $username)) {
            throw new InvalidArgumentException(t('Användarnamnet måste vara 3–64 tecken och får bara innehålla A–Z, a–z, siffror, punkt, bindestreck och understreck.'));
        }
        return $username;
    }

    private static function validatePassword(string $password): void
    {
        if (strlen($password) < 10 || strlen($password) > 200) {
            throw new InvalidArgumentException(t('Lösenordet måste vara minst 10 tecken.'));
        }
    }

    private static function hashPassword(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        $hash = password_hash($password, $algo);
        if ($hash === false) {
            throw new RuntimeException(t('Kunde inte hasha lösenordet.'));
        }
        return $hash;
    }

    private static function validateRole(string $role): string
    {
        if (!isset(self::ROLES[$role])) {
            throw new InvalidArgumentException(t('Ogiltig roll.'));
        }
        return $role;
    }

    public static function createUser(string $username, string $password, string $role = 'viewer'): int
    {
        $username = self::validateUsername($username);
        self::validatePassword($password);
        $role = self::validateRole($role);
        $now = time();
        try {
            $stmt = Database::pdo()->prepare(
                'INSERT INTO users (username, password_hash, role, created_at, updated_at) VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$username, self::hashPassword($password), $role, $now, $now]);
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE')) {
                throw new ApiException(t('Användarnamnet är redan upptaget.'), 409);
            }
            throw $e;
        }
        return (int)Database::pdo()->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    public static function listUsers(): array
    {
        $rows = Database::pdo()->query('SELECT id, username, role, created_at, updated_at, last_login_at FROM users ORDER BY username')->fetchAll();
        return array_map([self::class, 'publicUser'], $rows);
    }

    public static function findUser(int $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT id, username, role, created_at, updated_at, last_login_at FROM users WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    private static function adminCount(): int
    {
        return (int)Database::pdo()->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
    }

    public static function updateUser(int $id, ?string $role = null, ?string $password = null): void
    {
        $user = self::findUser($id);
        if ($user === null) {
            throw new ApiException(t('Användaren hittades inte.'), 404);
        }
        if ($role !== null) {
            $role = self::validateRole($role);
            if ($user['role'] === 'admin' && $role !== 'admin' && self::adminCount() <= 1) {
                throw new ApiException(t('Minst en administratör måste finnas kvar.'), 422);
            }
            Database::pdo()->prepare('UPDATE users SET role = ?, updated_at = ? WHERE id = ?')->execute([$role, time(), $id]);
        }
        if ($password !== null && $password !== '') {
            if (self::userId() === $id) {
                throw new ApiException(t('Använd "Byt lösenord" för ditt eget konto.'), 422);
            }
            self::validatePassword($password);
            Database::pdo()->prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?')
                ->execute([self::hashPassword($password), time(), $id]);
            Database::pdo()->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$id]);
        }
    }

    public static function deleteUser(int $id): void
    {
        $user = self::findUser($id);
        if ($user === null) {
            throw new ApiException(t('Användaren hittades inte.'), 404);
        }
        if (self::userId() === $id) {
            throw new ApiException(t('Du kan inte ta bort ditt eget konto.'), 422);
        }
        if ($user['role'] === 'admin' && self::adminCount() <= 1) {
            throw new ApiException(t('Minst en administratör måste finnas kvar.'), 422);
        }
        Database::pdo()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    }

    public static function isThrottled(string $username, string $ip): bool
    {
        $stmt = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM login_attempts WHERE username = ? AND ip = ? AND success = 0 AND attempted_at > ?'
        );
        $stmt->execute([normalize_email_or_username($username), $ip, time() - self::LOGIN_WINDOW]);
        return (int)$stmt->fetchColumn() >= self::LOGIN_MAX_FAILURES;
    }

    public static function login(string $username, string $password): array
    {
        $username = trim($username);
        $ip = client_ip();
        if (self::isThrottled($username, $ip)) {
            throw new ApiException(t('För många misslyckade inloggningsförsök. Vänta 15 minuter och försök igen.'), 429);
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $user = $stmt->fetch() ?: null;
        $ok = $user !== null && password_verify($password, (string)$user['password_hash']);
        if (!$ok) {
            Database::pdo()->prepare('INSERT INTO login_attempts (username, ip, attempted_at, success) VALUES (?, ?, ?, 0)')
                ->execute([normalize_email_or_username($username), $ip, time()]);
            Audit::log('login_failed', ['username' => $username], $user ? (int)$user['id'] : null, $username);
            // Burn similar time for unknown users to reduce user enumeration.
            if ($user === null) {
                password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
            }
            throw new ApiException(t('Fel användarnamn eller lösenord.'), 401);
        }
        if (password_needs_rehash((string)$user['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
            Database::pdo()->prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?')
                ->execute([self::hashPassword($password), time(), (int)$user['id']]);
        }
        Database::pdo()->prepare('UPDATE users SET last_login_at = ? WHERE id = ?')->execute([time(), (int)$user['id']]);
        Database::pdo()->prepare('DELETE FROM login_attempts WHERE username = ? AND ip = ? AND success = 0')
            ->execute([normalize_email_or_username($username), $ip]);
        Database::pdo()->prepare('INSERT INTO login_attempts (username, ip, attempted_at, success) VALUES (?, ?, ?, 1)')
            ->execute([normalize_email_or_username($username), $ip, time()]);
        self::establishUserSession((int)$user['id']);
        Audit::log('login');
        return self::$user ?? [];
    }

    public static function tempPassword(string $password): string
    {
        self::validatePassword($password);
        return self::hashPassword($password);
    }

    public static function logout(): void
    {
        $user = self::$user;
        if ($user !== null) {
            Audit::log('logout', [], (int)$user['id'], (string)$user['username']);
        }
        if (self::$session !== null) {
            Database::pdo()->prepare('DELETE FROM sessions WHERE id = ?')->execute([self::$session['id']]);
        }
        self::$session = null;
        self::$user = null;
        self::$token = null;
        self::clearCookie();
    }

    public static function changeOwnPassword(string $current, string $new): void
    {
        $user = self::requireUser();
        $stmt = Database::pdo()->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([(int)$user['id']]);
        $hash = (string)$stmt->fetchColumn();
        if (!password_verify($current, $hash)) {
            throw new ApiException(t('Nuvarande lösenord är fel.'), 422);
        }
        self::validatePassword($new);
        Database::pdo()->prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?')
            ->execute([self::hashPassword($new), time(), (int)$user['id']]);
        Database::pdo()->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([(int)$user['id']]);
        self::establishUserSession((int)$user['id']);
        Audit::log('password.change');
    }
}
