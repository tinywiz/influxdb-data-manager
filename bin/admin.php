#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../src/bootstrap.php';
Legacy::importIfNeeded();
Auth::boot();

function cli_out(string $line = ''): void
{
    fwrite(STDOUT, $line . PHP_EOL);
}

function cli_password(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $out = '';
    for ($i = 0; $i < 24; $i++) {
        $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $out;
}

function cli_find_user(string $username): ?array
{
    $stmt = Database::pdo()->prepare('SELECT id, username, role FROM users WHERE username = ?');
    $stmt->execute([$username]);
    return $stmt->fetch() ?: null;
}

$command = $argv[1] ?? 'help';

try {
    switch ($command) {
        case 'list-users':
            $users = Auth::listUsers();
            if ($users === []) {
                cli_out('Inga användare finns. Öppna webbgränssnittet för att skapa administratören eller kör create-admin.');
                break;
            }
            foreach ($users as $u) {
                cli_out(sprintf('%3d  %-32s %-7s skapad %s', $u['id'], $u['username'], $u['role'], $u['created_at']));
            }
            break;

        case 'create-admin':
        case 'create-user':
            $username = $argv[2] ?? '';
            $role = $command === 'create-admin' ? 'admin' : ($argv[3] ?? 'viewer');
            $password = $argv[4] ?? ($command === 'create-admin' ? ($argv[3] ?? '') : '');
            if ($username === '') {
                throw new InvalidArgumentException('Användning: php bin/admin.php create-admin <användarnamn> [lösenord]');
            }
            if ($password === '') {
                $password = cli_password();
                cli_out('Genererat lösenord: ' . $password);
            }
            $id = Auth::createUser($username, $password, $role);
            Audit::log('cli.user.create', ['username' => $username, 'role' => $role, 'id' => $id]);
            cli_out("Användaren $username (id $id) skapades med rollen $role.");
            break;

        case 'reset-password':
            $username = $argv[2] ?? '';
            $user = $username !== '' ? cli_find_user($username) : null;
            if ($user === null) {
                throw new InvalidArgumentException('Användning: php bin/admin.php reset-password <användarnamn> [nytt lösenord]');
            }
            $password = $argv[3] ?? '';
            if ($password === '') {
                $password = cli_password();
                cli_out('Genererat nytt lösenord: ' . $password);
            }
            Auth::updateUser((int)$user['id'], null, $password);
            Audit::log('cli.password.reset', ['id' => (int)$user['id'], 'username' => $user['username']]);
            cli_out('Lösenordet uppdaterades och alla sessioner för användaren avslutades.');
            break;

        case 'make-admin':
            $username = $argv[2] ?? '';
            $user = $username !== '' ? cli_find_user($username) : null;
            if ($user === null) {
                throw new InvalidArgumentException('Användning: php bin/admin.php make-admin <användarnamn>');
            }
            Auth::updateUser((int)$user['id'], 'admin', null);
            Audit::log('cli.user.role', ['id' => (int)$user['id'], 'username' => $user['username'], 'role' => 'admin']);
            cli_out("$username är nu administratör.");
            break;

        case 'clear-throttle':
            $username = normalize_email_or_username($argv[2] ?? '');
            if ($username === '') {
                throw new InvalidArgumentException('Användning: php bin/admin.php clear-throttle <användarnamn>');
            }
            $stmt = Database::pdo()->prepare('DELETE FROM login_attempts WHERE username = ?');
            $stmt->execute([$username]);
            cli_out('Rensade ' . $stmt->rowCount() . ' inloggningsförsök för ' . $username . '.');
            break;

        case 'version':
        case '--version':
            cli_out(APP_VERSION);
            break;

        default:
            cli_out('InfluxDB Data Manager ' . APP_VERSION . ' – CLI-verktyg');
            cli_out('Datakatalog: ' . app_data_dir() . ' (databas: ' . Database::path() . ')');
            cli_out('');
            cli_out('Kommandon:');
            cli_out('  list-users');
            cli_out('  create-admin <användarnamn> [lösenord]');
            cli_out('  create-user <användarnamn> <viewer|editor|admin> [lösenord]');
            cli_out('  reset-password <användarnamn> [nytt lösenord]');
            cli_out('  make-admin <användarnamn>');
            cli_out('  clear-throttle <användarnamn>');
            cli_out('  version');
            cli_out('');
            cli_out('I Docker: docker exec -it influxdb-data-manager php bin/admin.php list-users');
            break;
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Fel: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
