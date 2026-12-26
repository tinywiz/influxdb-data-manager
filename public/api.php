<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

security_headers();
header('Cache-Control: no-store');

Legacy::importIfNeeded();
Auth::boot();
I18n::boot();
header('Content-Language: ' . I18n::current());

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = (string)($_GET['action'] ?? '');

/** @return never */
function api_fail(string $message, int $status = 400): never
{
    json_out(['error' => $message], $status);
}

function api_method(string $expected): void
{
    global $method;
    if ($method !== $expected) {
        throw new ApiException(t('Metoden ') . $method . t(' stöds inte för den här åtgärden.'), 405);
    }
}

/** @return array{0:array<string,mixed>,1:InfluxClient,2:string,3:QueryService} */
function api_active(): array
{
    $user = Auth::requireUser();
    $connection = ConnectionService::requireActive((int)$user['id']);
    $client = new InfluxClient((string)$connection['url'], (string)$connection['org'], ConnectionService::tokenFor($connection));
    return [$connection, $client, (string)$connection['org'], new QueryService($client)];
}

function api_org(array $connection, mixed $input): string
{
    if ($input !== null && trim((string)$input) !== '') {
        return validate_org((string)$input);
    }
    return (string)$connection['org'];
}

function api_bool(string $value): bool
{
    return filter_var($value, FILTER_VALIDATE_BOOLEAN);
}

/** Parse common data-query parameters from $_GET. */
function api_data_filters(array $connection): array
{
    $bucket = validate_bucket((string)($_GET['bucket'] ?? ''));
    $measurement = validate_measurement((string)($_GET['measurement'] ?? ''));
    $field = trim((string)($_GET['field'] ?? ''));
    if ($field !== '') {
        $field = validate_field_key($field);
    }
    $tags = parse_tag_filters($_GET['tags'] ?? null);
    $value = (string)($_GET['value'] ?? '');
    if (strlen($value) > 500 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
        throw new InvalidArgumentException(t('Ogiltigt värdefilter.'));
    }
    $now = time();
    $startRaw = trim((string)($_GET['start'] ?? iso_utc($now - 86400)));
    $stopRaw = trim((string)($_GET['stop'] ?? iso_utc($now)));
    [$start, $stop] = validate_time_range($startRaw, $stopRaw);
    $org = api_org($connection, $_GET['org'] ?? null);
    return [
        'bucket' => $bucket,
        'measurement' => $measurement,
        'field' => $field,
        'tags' => $tags,
        'value' => $value,
        'start' => $start,
        'stop' => $stop,
        'org' => $org,
    ];
}

try {
    if ($method === 'POST') {
        Auth::verifyCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    }
    $setupRequired = Auth::setupRequired();
    if ($setupRequired && !in_array($action, ['session', 'setup', 'locale'], true)) {
        throw new ApiException(t('Applikationen är inte konfigurerad ännu. Skapa ett administratörskonto först.'), 403);
    }

    switch ($action) {
        case 'session':
            api_method('GET');
            $user = Auth::userOrNull();
            $payload = [
                'authenticated' => $user !== null,
                'setup_required' => $setupRequired,
                'csrf' => Auth::csrfToken(),
                'version' => APP_VERSION,
                'locale' => I18n::current(),
            ];
            if ($user !== null) {
                $payload['user'] = Auth::publicUser($user);
                $payload['can_edit'] = role_level((string)$user['role']) >= 2;
                $payload['is_admin'] = $user['role'] === 'admin';
            }
            json_out($payload);

        case 'locale':
            api_method('GET');
            json_out([
                'locale' => I18n::current(),
                'strings' => I18n::forClient(),
            ]);

        case 'setup':
            api_method('POST');
            if (!Auth::setupRequired()) {
                throw new ApiException(t('Applikationen är redan konfigurerad. Logga in istället.'), 409);
            }
            $b = body_json();
            $username = trim((string)($b['username'] ?? ''));
            $password = (string)($b['password'] ?? '');
            if (strlen($password) < 10) {
                throw new InvalidArgumentException(t('Lösenordet måste vara minst 10 tecken.'));
            }
            Auth::createUser($username, $password, 'admin');
            Auth::login($username, $password);
            Audit::log('setup', ['username' => $username]);
            json_out(['ok' => true, 'csrf' => Auth::csrfToken()]);

        case 'login':
            api_method('POST');
            $b = body_json();
            $user = Auth::login((string)($b['username'] ?? ''), (string)($b['password'] ?? ''));
            json_out(['ok' => true, 'user' => Auth::publicUser($user), 'csrf' => Auth::csrfToken()]);

        case 'logout':
            api_method('POST');
            Auth::requireUser();
            Auth::logout();
            json_out(['ok' => true]);

        case 'password.change':
            api_method('POST');
            Auth::requireUser();
            $b = body_json();
            Auth::changeOwnPassword((string)($b['current_password'] ?? ''), (string)($b['new_password'] ?? ''));
            json_out(['ok' => true, 'csrf' => Auth::csrfToken(), 'message' => t('Lösenordet har ändrats.')]);

        case 'connections':
            api_method('GET');
            $user = Auth::requireUser();
            json_out([
                'connections' => ConnectionService::listForUser((int)$user['id']),
                'active_id' => ConnectionService::activeId((int)$user['id']),
            ]);

        case 'connections.save':
            api_method('POST');
            Auth::requireRole('admin');
            $b = body_json();
            $id = ConnectionService::save($b);
            Audit::log(empty($b['id']) ? 'connection.create' : 'connection.update', [
                'id' => $id, 'name' => (string)($b['name'] ?? ''), 'url' => (string)($b['url'] ?? ''),
                'org' => (string)($b['org'] ?? ''),
            ]);
            $user = Auth::requireUser();
            json_out(['ok' => true, 'id' => $id, 'connections' => ConnectionService::listForUser((int)$user['id'])]);

        case 'connections.delete':
            api_method('POST');
            Auth::requireRole('admin');
            $b = body_json();
            $id = (int)($b['id'] ?? 0);
            $existing = ConnectionService::get($id);
            ConnectionService::delete($id);
            Audit::log('connection.delete', ['id' => $id, 'name' => (string)$existing['name']]);
            $user = Auth::requireUser();
            json_out(['ok' => true, 'connections' => ConnectionService::listForUser((int)$user['id'])]);

        case 'connections.test':
            api_method('POST');
            Auth::requireRole('admin');
            $b = body_json();
            json_out(ConnectionService::test($b));

        case 'connections.activate':
            api_method('POST');
            $user = Auth::requireUser();
            $b = body_json();
            $id = (int)($b['id'] ?? 0);
            ConnectionService::setActive((int)$user['id'], $id);
            $c = ConnectionService::get($id);
            Audit::log('connection.activate', ['id' => $id, 'name' => (string)$c['name']]);
            json_out(['ok' => true, 'active_id' => $id]);

        case 'organizations':
            api_method('GET');
            [$connection, $client, $defaultOrg] = api_active();
            $orgs = [];
            try {
                $orgs = $client->organizations();
            } catch (InfluxException $e) {
                // A scoped token may not be allowed to enumerate orgs; the
                // configured organization is still usable.
                $orgs = [];
            }
            if ($orgs === []) {
                $orgs[] = ['id' => '', 'name' => $defaultOrg, 'description' => t('Konfigurerad organisation')];
            }
            json_out(['orgs' => $orgs, 'default' => $defaultOrg]);

        case 'buckets':
            api_method('GET');
            [$connection, $client, $defaultOrg] = api_active();
            $org = api_org($connection, $_GET['org'] ?? null);
            json_out(['buckets' => $client->buckets($org), 'org' => $org]);

        case 'measurements':
            api_method('GET');
            [$connection, $client, $defaultOrg, $query] = api_active();
            $bucket = validate_bucket((string)($_GET['bucket'] ?? ''));
            $lookback = validate_lookback((string)($_GET['lookback'] ?? '-30d'));
            json_out(['items' => $query->measurements($bucket, $lookback, api_org($connection, $_GET['org'] ?? null)), 'lookback' => $lookback]);

        case 'fields':
            api_method('GET');
            [$connection, $client, $defaultOrg, $query] = api_active();
            $bucket = validate_bucket((string)($_GET['bucket'] ?? ''));
            $measurement = validate_measurement((string)($_GET['measurement'] ?? ''));
            $lookback = validate_lookback((string)($_GET['lookback'] ?? '-30d'));
            json_out(['items' => $query->fieldKeys($bucket, $measurement, $lookback, api_org($connection, $_GET['org'] ?? null))]);

        case 'tag_keys':
            api_method('GET');
            [$connection, $client, $defaultOrg, $query] = api_active();
            $bucket = validate_bucket((string)($_GET['bucket'] ?? ''));
            $measurement = validate_measurement((string)($_GET['measurement'] ?? ''));
            $lookback = validate_lookback((string)($_GET['lookback'] ?? '-30d'));
            json_out(['items' => $query->tagKeys($bucket, $measurement, $lookback, api_org($connection, $_GET['org'] ?? null))]);

        case 'tag_values':
            api_method('GET');
            [$connection, $client, $defaultOrg, $query] = api_active();
            $bucket = validate_bucket((string)($_GET['bucket'] ?? ''));
            $measurement = validate_measurement((string)($_GET['measurement'] ?? ''));
            $tag = validate_tag_key((string)($_GET['tag'] ?? ''));
            $lookback = validate_lookback((string)($_GET['lookback'] ?? '-30d'));
            json_out(['items' => $query->tagValues($bucket, $measurement, $tag, $lookback, api_org($connection, $_GET['org'] ?? null))]);

        case 'data':
            api_method('GET');
            [$connection, $client, $defaultOrg, $query] = api_active();
            $filters = api_data_filters($connection);
            $limit = (int)($_GET['limit'] ?? 500);
            $limit = max(1, min(5000, $limit));
            $result = $query->queryData($filters, $limit);
            json_out([
                'rows' => $result['rows'],
                'has_more' => $result['has_more'],
                'limit' => $limit,
                'count' => count($result['rows']),
                'range' => ['start' => $filters['start'], 'stop' => $filters['stop']],
            ]);

        case 'export':
            api_method('GET');
            [$connection, $client, $defaultOrg, $query] = api_active();
            $filters = api_data_filters($connection);
            $format = strtolower((string)($_GET['format'] ?? 'csv'));
            if (!in_array($format, ['csv', 'json'], true)) {
                throw new InvalidArgumentException(t('Exportformatet måste vara csv eller json.'));
            }
            $maxRows = max(1000, min(500000, (int)(getenv('EXPORT_MAX_ROWS') ?: 100000)));
            $temp = $query->exportToTemp($filters, $maxRows);
            Audit::log('export', [
                'format' => $format, 'bucket' => $filters['bucket'], 'measurement' => $filters['measurement'],
                'start' => $filters['start'], 'stop' => $filters['stop'], 'max_rows' => $maxRows,
            ]);
            $safeBucket = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filters['bucket']) ?: 'bucket';
            $filename = 'influxdb-' . $safeBucket . '-' . gmdate('Ymd-His') . '.' . $format;
            header('Content-Type: ' . ($format === 'csv' ? 'text/csv; charset=utf-8' : 'application/json; charset=utf-8'));
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('X-Export-Max-Rows: ' . $maxRows);
            if ($format === 'csv') {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    throw new RuntimeException(t('Kunde inte öppna utdataströmmen.'));
                }
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['time', 'measurement', 'field', 'value', 'type', 'tags'], ',', '"', '');
                $exported = 0;
                foreach (FluxCsv::streamRecords($temp) as $record) {
                    if ($exported >= $maxRows) {
                        break;
                    }
                    $exported++;
                    fputcsv($out, [
                        $record['time'], $record['measurement'], $record['field'],
                        export_value_for_csv($record['value'], $record['type']), $record['type'],
                        json_encode($record['tags'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ], ',', '"', '');
                }
                fclose($out);
            } else {
                echo '[';
                $first = true;
                $exported = 0;
                foreach (FluxCsv::streamRecords($temp) as $record) {
                    if ($exported >= $maxRows) {
                        break;
                    }
                    $exported++;
                    if (!$first) {
                        echo ',';
                    }
                    $first = false;
                    echo json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
                }
                echo ']';
            }
            fclose($temp);
            exit;

        case 'preview':
            api_method('POST');
            Auth::requireRole('editor');
            $b = body_json(12_000_000);
            $user = Auth::requireUser();
            json_out(OperationService::preview($b, (int)$user['id']));

        case 'preview.apply':
            api_method('POST');
            Auth::requireRole('editor');
            $b = body_json();
            $user = Auth::requireUser();
            $id = (string)($b['id'] ?? '');
            if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
                throw new InvalidArgumentException(t('Ogiltig förhandsgranskning.'));
            }
            json_out(OperationService::apply($id, (int)$user['id']));

        case 'rebuild.jobs':
            api_method('GET');
            $user = Auth::requireRole('admin');
            json_out(['jobs' => MeasurementRebuildService::listJobs((int)$user['id'])]);

        case 'rebuild.status':
            api_method('GET');
            $user = Auth::requireRole('admin');
            json_out(MeasurementRebuildService::get((string)($_GET['id'] ?? ''), (int)$user['id']));

        case 'rebuild.start':
            api_method('POST');
            $user = Auth::requireRole('admin');
            json_out(MeasurementRebuildService::start(body_json(), (int)$user['id']));

        case 'rebuild.step':
            api_method('POST');
            $user = Auth::requireRole('admin');
            $b = body_json();
            json_out(MeasurementRebuildService::step((string)($b['id'] ?? ''), (int)$user['id']));

        case 'rebuild.activate':
            api_method('POST');
            $user = Auth::requireRole('admin');
            $b = body_json();
            json_out(MeasurementRebuildService::activate((string)($b['id'] ?? ''), (int)$user['id']));

        case 'rebuild.delete-staging':
            api_method('POST');
            $user = Auth::requireRole('admin');
            $b = body_json();
            json_out(MeasurementRebuildService::deleteStaging((string)($b['id'] ?? ''), (int)$user['id']));

        case 'rebuild.delete-source':
            api_method('POST');
            $user = Auth::requireRole('admin');
            $b = body_json();
            json_out(MeasurementRebuildService::deleteSource(
                (string)($b['id'] ?? ''),
                (int)$user['id'],
                (string)($b['confirm_name'] ?? '')
            ));

        case 'measurement.delete':
            api_method('POST');
            $user = Auth::requireRole('admin');
            $b = body_json();
            json_out(MeasurementDeleteService::delete($b, (int)$user['id']));

        case 'users':
            api_method('GET');
            Auth::requireRole('admin');
            json_out(['users' => Auth::listUsers(), 'roles' => array_keys(Auth::ROLES)]);

        case 'users.create':
            api_method('POST');
            Auth::requireRole('admin');
            $b = body_json();
            $username = trim((string)($b['username'] ?? ''));
            $role = (string)($b['role'] ?? 'viewer');
            $password = (string)($b['password'] ?? '');
            $id = Auth::createUser($username, $password, $role);
            Audit::log('user.create', ['username' => $username, 'role' => $role, 'id' => $id]);
            json_out(['ok' => true, 'id' => $id, 'users' => Auth::listUsers()]);

        case 'users.update':
            api_method('POST');
            Auth::requireRole('admin');
            $b = body_json();
            $id = (int)($b['id'] ?? 0);
            $role = isset($b['role']) && $b['role'] !== '' ? (string)$b['role'] : null;
            $password = isset($b['password']) && $b['password'] !== '' ? (string)$b['password'] : null;
            Auth::updateUser($id, $role, $password);
            Audit::log('user.update', ['id' => $id, 'role' => $role, 'password_reset' => $password !== null]);
            json_out(['ok' => true, 'users' => Auth::listUsers()]);

        case 'users.delete':
            api_method('POST');
            Auth::requireRole('admin');
            $b = body_json();
            $id = (int)($b['id'] ?? 0);
            $target = Auth::findUser($id);
            if ($target === null) {
                throw new ApiException(t('Användaren hittades inte.'), 404);
            }
            Audit::log('user.delete', ['id' => $id, 'username' => (string)$target['username'], 'role' => (string)$target['role']]);
            Auth::deleteUser($id);
            json_out(['ok' => true, 'users' => Auth::listUsers()]);

        case 'audit':
            api_method('GET');
            Auth::requireRole('admin');
            $limit = max(1, min(200, (int)($_GET['limit'] ?? 150)));
            $offset = max(0, (int)($_GET['offset'] ?? 0));
            $total = (int)Database::pdo()->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
            json_out(['items' => Audit::recent($limit, $offset), 'total' => $total]);

        case 'backup.export':
            api_method('POST');
            Auth::requireRole('admin');
            $b = body_json(1_000_000);
            $passphrase = (string)($b['passphrase'] ?? '');
            $json = BackupService::exportEncrypted($passphrase);
            Audit::log('backup.export', ['type' => 'encrypted-settings']);
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="influxdb-manager-config-' . gmdate('Ymd-His') . '.backup.json"');
            echo $json;
            exit;

        case 'backup.restore':
            api_method('POST');
            Auth::requireRole('admin');
            $b = body_json(20_000_000);
            $backup = $b['backup'] ?? '';
            if (is_array($backup)) {
                $backup = json_encode($backup);
            }
            $backup = (string)$backup;
            $passphrase = (string)($b['passphrase'] ?? '');
            $result = BackupService::restore($backup, $passphrase);
            json_out([
                'ok' => true,
                'message' => t('Inställningarna återställdes. Logga in igen med ett konto från backupen.'),
                'restored' => $result,
            ]);

        case 'backup.sqlite':
            api_method('POST');
            Auth::requireRole('admin');
            $path = BackupService::sqliteSnapshot();
            try {
                Audit::log('backup.export', ['type' => 'sqlite']);
                $size = filesize($path);
                header('Content-Type: application/vnd.sqlite3');
                header('Content-Length: ' . $size);
                header('Content-Disposition: attachment; filename="influxdb-manager-' . gmdate('Ymd-His') . '.sqlite"');
                readfile($path);
            } finally {
                @unlink($path);
            }
            exit;
    }

    throw new ApiException(t('Okänd åtgärd.'), 404);
} catch (ApiException $e) {
    api_fail($e->getMessage(), $e->status);
} catch (InfluxException $e) {
    api_fail($e->getMessage(), 502);
} catch (InvalidArgumentException $e) {
    api_fail($e->getMessage(), 422);
} catch (Throwable $e) {
    app_log('API-fel: ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    api_fail(t('Ett oväntat serverfel inträffade. Se serverloggen för mer information.'), 500);
}
