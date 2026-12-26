<?php
declare(strict_types=1);

require __DIR__ . '/testlib.php';

const ROOT = __DIR__ . '/..';
const T_START = '2026-01-15T09:00:00Z';
const T_STOP = '2026-01-15T12:00:00Z';
const T_STOP_LATE = '2026-01-15T13:00:00Z';

final class HttpClient
{
    public string $csrf = '';

    public function __construct(private string $base, private string $jar)
    {
        if (!file_exists($jar)) {
            touch($jar);
        }
    }

    public function request(string $method, string $path, ?string $body = null, array $headers = []): array
    {
        $ch = curl_init(rtrim($this->base, '/') . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 40,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        if ($response === false) {
            $err = curl_error($ch);
            throw new RuntimeException('HTTP request failed: ' . $method . ' ' . $path . ' — ' . $err);
        }
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $rawHeaders = substr($response, 0, $headerSize);
        $responseBody = substr($response, $headerSize);
        $json = json_decode($responseBody, true);
        return ['status' => $status, 'headers' => $rawHeaders, 'body' => $responseBody, 'json' => $json];
    }

    public function get(string $path): array
    {
        return $this->request('GET', $path, null, ['Accept: application/json, text/html']);
    }

    public function getJson(string $action, array $params = []): array
    {
        $q = array_merge(['action' => $action], $params);
        return $this->request('GET', '/api.php?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986), null, ['Accept: application/json']);
    }

    public function postJson(string $action, array $params = [], bool $sendCsrf = true, ?string $csrfOverride = null): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($sendCsrf) {
            $headers[] = 'X-CSRF-Token: ' . ($csrfOverride ?? $this->csrf);
        }
        return $this->request('POST', '/api.php?action=' . rawurlencode($action), json_encode($params), $headers);
    }
}

function jassert(array $res, int $expectedStatus = 200): array
{
    if ($res['status'] !== $expectedStatus) {
        throw new RuntimeException('Expected HTTP ' . $expectedStatus . ', got ' . $res['status'] . ': ' . substr($res['body'], 0, 1500));
    }
    if (!is_array($res['json'])) {
        throw new RuntimeException('Expected JSON body, got: ' . substr($res['body'], 0, 500));
    }
    return $res['json'];
}

function find_row(array $rows, string $time, string $field, array $tags = []): ?array
{
    foreach ($rows as $r) {
        if ($r['time'] !== $time || $r['field'] !== $field) {
            continue;
        }
        $match = true;
        foreach ($tags as $k => $v) {
            if (($r['tags'][$k] ?? null) !== $v) {
                $match = false;
                break;
            }
        }
        if ($match) {
            return $r;
        }
    }
    return null;
}

function row_sel(array $row): array
{
    return ['time' => $row['time'], 'measurement' => $row['measurement'], 'tags' => $row['tags'], 'field' => $row['field']];
}

/** Assert that no translated dictionary phrase is left untranslated in an English HTML page. */
function assert_english_page(string $html): void
{
    $dom = new DOMDocument('1.0', 'UTF-8');
    $prevErrors = libxml_use_internal_errors(true);
    $dom->loadHTML($html);
    libxml_clear_errors();
    libxml_use_internal_errors($prevErrors);
    $xp = new DOMXPath($dom);
    $catalog = json_decode((string)file_get_contents(__DIR__ . '/../src/locales/en.json'), true);
    $missing = [];
    foreach ($xp->query('//text()') ?: [] as $node) {
        $parent = $node->parentNode;
        if ($parent && in_array(strtolower($parent->nodeName), ['script', 'style', 'code', 'pre', 'textarea'], true)) {
            continue;
        }
        $norm = preg_replace('/\s+/u', ' ', trim((string)$node->nodeValue));
        if ($norm !== '' && isset($catalog[$norm]) && $catalog[$norm] !== $norm) {
            $missing[$norm] = true;
        }
    }
    foreach (['placeholder', 'aria-label', 'title', 'alt'] as $attr) {
        foreach ($xp->query('//*[@' . $attr . ']') ?: [] as $element) {
            $norm = preg_replace('/\s+/u', ' ', trim($element->getAttribute($attr)));
            if ($norm !== '' && isset($catalog[$norm]) && $catalog[$norm] !== $norm) {
                $missing[$norm] = true;
            }
        }
    }
    t_same([], array_keys($missing), 'Untranslated text on English page: ' . json_encode(array_keys($missing)));
}

function free_port(): int
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        throw new RuntimeException('Could not allocate a local port: ' . $errstr);
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
}

function wait_ready(string $url, string $label, int $attempts = 120): void
{
    for ($i = 0; $i < $attempts; $i++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 1, CURLOPT_CONNECTTIMEOUT => 1]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($status >= 200 && $status < 500) {
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException($label . ' did not become ready at ' . $url);
}

$tmp = sys_get_temp_dir() . '/idm-int-' . bin2hex(random_bytes(5));
mkdir($tmp, 0770, true);
$mockData = $tmp . '/mock.json';
copy(__DIR__ . '/fixtures/influx.json', $mockData);

$mockPort = free_port();
$appPort = free_port();
$mockBase = 'http://127.0.0.1:' . $mockPort;
$appBase = 'http://127.0.0.1:' . $appPort;
$baseEnv = getenv();
if (!is_array($baseEnv)) {
    $baseEnv = [];
}

$mockLog = $tmp . '/mock.log';
$appLog = $tmp . '/app.log';
$mockProc = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $mockPort, __DIR__ . '/mock-influx/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $mockLog, 'a'], 2 => ['file', $mockLog, 'a']],
    $mockPipes,
    ROOT,
    array_merge($baseEnv, ['MOCK_INFLUX_DATA' => $mockData])
);
$appProc = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $appPort, '-t', ROOT . '/public'],
    [0 => ['pipe', 'r'], 1 => ['file', $appLog, 'a'], 2 => ['file', $appLog, 'a']],
    $appPipes,
    ROOT,
    array_merge($baseEnv, [
        'APP_DATA_DIR' => $tmp . '/appdata',
        'APP_KEY' => 'integration-test-key-0123456789abcdef',
        'APP_DISABLE_LEGACY_IMPORT' => 'true',
        'APP_TIMEZONE' => 'UTC',
        'INFLUX_TIMEOUT' => '20',
        'EXPORT_MAX_ROWS' => '100000',
    ])
);
if (!is_resource($mockProc) || !is_resource($appProc)) {
    throw new RuntimeException('Could not start test servers.');
}
register_shutdown_function(function () use ($mockProc, $appProc, $mockPipes, $appPipes): void {
    foreach ([$mockPipes, $appPipes] as $pipes) {
        foreach ($pipes as $p) {
            if (is_resource($p)) {
                @fclose($p);
            }
        }
    }
    foreach ([$mockProc, $appProc] as $proc) {
        if (is_resource($proc)) {
            @proc_terminate($proc);
        }
    }
});

TestRunner::$suite = 'INTEGRATION';
echo "INTEGRATION TESTS\n";
wait_ready($mockBase . '/health', 'mock InfluxDB');
wait_ready($appBase . '/healthz.php', 'application');

$S = new stdClass();
$S->password = 'Admin-password-123';
$S->mockBase = $mockBase;
$S->appBase = $appBase;
$S->tmp = $tmp;
$app = new HttpClient($appBase, $tmp . '/admin.cookies');

TestRunner::test('Fresh install shows setup; setup is CSRF-protected and logs in as admin', function () use ($app, $S): void {
    $res = $app->get('/index.php');
    t_same(200, $res['status']);
    t_contains('Skapa administratörskonto', $res['body']);
    t_same(1, preg_match('/<meta name="csrf-token" content="([^"]+)"/', $res['body'], $m));
    $app->csrf = $m[1];

    $s = jassert($app->getJson('session'));
    t_same(false, $s['authenticated']);
    t_same(true, $s['setup_required']);
    t_same($app->csrf, $s['csrf']);
    t_same('1.5.0', $s['version']);

    jassert($app->postJson('setup', ['username' => 'admin', 'password' => $S->password], false), 403);
    t_same(0, (int)(new PDO('sqlite:' . $S->tmp . '/appdata/app.sqlite'))->query('SELECT COUNT(*) FROM users')->fetchColumn());

    $res = $app->postJson('setup', ['username' => 'admin', 'password' => $S->password]);
    $j = jassert($res);
    t_same(true, $j['ok']);
    t_true(isset($j['csrf']) && strlen($j['csrf']) >= 40);
    $app->csrf = $j['csrf'];

    $s = jassert($app->getJson('session'));
    t_same(true, $s['authenticated']);
    t_same('admin', $s['user']['username']);
    t_same('admin', $s['user']['role']);
    t_same(true, $s['is_admin']);
    t_same(true, $s['can_edit']);
    $index = $app->get('/index.php');
    t_contains('Anslutningar', $index['body']);
    t_contains('Aktivitetslogg', $index['body']);
    t_not_contains($S->password, $index['body']);
});

TestRunner::test('Setup can only run once; unauthenticated API calls are rejected', function () use ($app, $S): void {
    jassert($app->postJson('setup', ['username' => 'another', 'password' => 'Another-password-456']), 409);
    $anon = new HttpClient($S->appBase, $S->tmp . '/anon.cookies');
    $s = jassert($anon->getJson('session'));
    t_same(false, $s['authenticated']);
    $anon->csrf = $s['csrf'];
    jassert($anon->getJson('buckets', ['bucket' => 'metrics', 'org' => 'test-org']), 401);
    jassert($anon->getJson('export', ['format' => 'csv', 'bucket' => 'metrics', 'measurement' => 'temperature']), 401);
    jassert($anon->postJson('preview', ['kind' => 'delete']), 401);
    $health = $anon->get('/healthz.php');
    t_same(200, $health['status']);
    t_same('ok', $health['json']['status']);
});

TestRunner::test('Connection is saved encrypted, listed without token, tested and selected', function () use ($app, $S): void {
    $res = $app->postJson('connections.save', ['name' => 'Test Influx', 'url' => $S->mockBase, 'org' => 'test-org', 'token' => 'secret-token-xyz']);
    $j = jassert($res);
    $S->connId = $j['id'];
    t_true($S->connId > 0);
    t_not_contains('secret-token-xyz', $res['body']);
    t_not_contains('token_enc', $res['body']);
    t_same('Test Influx', $j['connections'][0]['name']);
    t_same(true, $j['connections'][0]['is_active']);
    t_true(!array_key_exists('token', $j['connections'][0]));

    $db = new PDO('sqlite:' . $S->tmp . '/appdata/app.sqlite');
    $tokenEnc = (string)$db->query('SELECT token_enc FROM connections')->fetchColumn();
    t_true($tokenEnc !== 'secret-token-xyz');
    t_not_contains('secret-token-xyz', $tokenEnc);
    $decoded = base64_decode($tokenEnc, true);
    t_true($decoded !== false);
    t_not_contains('secret-token-xyz', $decoded);
    $plain = (string)$db->query('SELECT org FROM connections')->fetchColumn();
    t_same('test-org', $plain);

    $list = jassert($app->getJson('connections'));
    t_not_contains('secret-token-xyz', json_encode($list));
    t_same($S->connId, $list['active_id']);
    $index = $app->get('/index.php');
    t_not_contains('secret-token-xyz', $index['body']);

    $t = jassert($app->postJson('connections.test', ['id' => $S->connId]));
    t_same(true, $t['ok']);
    t_contains('2.7.0', $t['message']);

    $bad = $app->postJson('connections.test', ['url' => $S->mockBase, 'org' => 'test-org', 'token' => 'wrong-token']);
    t_same(502, $bad['status']);
    t_contains('401', $bad['json']['error']);
    t_not_contains('wrong-token', $bad['body']);
});

TestRunner::test('English localization: switch, translated UI/API and persisted user preference', function () use ($app, $S): void {
    $auto = new HttpClient($S->appBase, $S->tmp . '/auto-language.cookies');
    $autoPage = $auto->request('GET', '/index.php', null, ['Accept-Language: en-US,en;q=0.9']);
    t_contains('<html lang="en">', $autoPage['body']);
    t_contains('Log in', $autoPage['body']);

    $en = new HttpClient($S->appBase, $S->tmp . '/english.cookies');
    $page = $en->get('/index.php?lang=en');
    t_same(200, $page['status']);
    t_contains('<html lang="en">', $page['body']);
    t_contains('Content-Language: en', $page['headers']);
    t_contains('Log in', $page['body']);
    t_not_contains('Logga in', $page['body']);
    assert_english_page($page['body']);
    t_true(preg_match('/<meta name="csrf-token" content="([^"]+)"/', $page['body'], $m) === 1);
    $en->csrf = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    jassert($en->getJson('session'));
    $login = jassert($en->postJson('login', ['username' => 'admin', 'password' => $S->password]));
    $en->csrf = $login['csrf'];

    $html = $en->get('/index.php')['body'];
    t_contains('<html lang="en">', $html);
    $htmlText = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    foreach (['Explore data', 'Import data', 'Measurement tools', 'Connections', 'Users & roles', 'Backup & restore', 'Activity log', 'My account', 'Filter data', 'Load data'] as $word) {
        t_contains($word, $htmlText);
    }
    foreach (['Utforska data', 'Importera data', 'Mätningsverktyg', 'Användare & roller', 'Säkerhetskopiering', 'Aktivitetslogg', 'Mitt konto', 'Filtrera data', 'Hämta data'] as $swedish) {
        t_not_contains($swedish, $htmlText);
    }
    foreach (['Search, filter and edit data', 'Rebuild, rename or delete', 'InfluxDB servers and tokens'] as $menuDescription) {
        t_contains($menuDescription, $htmlText);
    }
    foreach (['rebuildBucketSelect', 'rebuildMeasurementSelect', 'rebuildDeleteMeasurementBtn', 'importBucketSelect'] as $control) {
        t_contains('id="' . $control . '"', $html);
    }
    t_contains('Connection and organization are selected in the header. Active source:', $html);
    assert_english_page($html);
    t_contains('lang=sv', $html);
    $loc = jassert($en->getJson('locale'));
    t_same('en', $loc['locale']);
    t_same('Explore', $loc['strings']['Utforska']);
    t_same('Create administrator account', $loc['strings']['Skapa administratörskonto'] ?? null);

    $bad = $en->postJson('connections.save', ['name' => 'Bad connection', 'url' => 'not-a-url', 'org' => 'test-org', 'token' => 'x']);
    t_same(422, $bad['status']);
    t_contains('Enter a valid InfluxDB URL', (string)($bad['json']['error'] ?? ''));
    $badDelete = $en->postJson('measurement.delete', [
        'connection_id' => $S->connId, 'org' => 'test-org', 'bucket' => 'metrics',
        'measurement' => 'temperature', 'confirm_name' => 'temperature_typo',
    ]);
    t_same(422, $badDelete['status']);
    t_contains('The confirmation must exactly match the measurement name.', (string)($badDelete['json']['error'] ?? ''));

    $data = jassert($en->getJson('data', [
        'bucket' => 'metrics', 'measurement' => 'temperature', 'start' => '2026-01-15T09:00:00Z',
        'stop' => '2026-01-15T13:00:00Z', 'org' => 'test-org', 'limit' => 500,
    ]));
    t_true(count($data['rows']) > 0);
    $first = $data['rows'][0];
    $preview = jassert($en->postJson('preview', [
        'connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'delete',
        'selection' => [['time' => $first['time'], 'measurement' => $first['measurement'], 'tags' => $first['tags'], 'field' => $first['field']]],
        'params' => [],
    ]));
    t_true(str_starts_with((string)$preview['title'], 'Delete '));
    t_contains('Deletion removes the whole InfluxDB point', implode(' ', $preview['warnings'] ?? []));
    t_same(422, $en->getJson('measurements', ['bucket' => 'metrics', 'lookback' => 'bad', 'org' => 'test-org'])['status']);
    t_contains('Invalid lookback period', (string)($en->getJson('measurements', ['bucket' => 'metrics', 'lookback' => 'bad', 'org' => 'test-org'])['json']['error'] ?? ''));

    // Changing language while signed in is stored for that user.
    $en->get('/index.php?lang=en');
    t_same('en', jassert($app->getJson('locale'))['locale']);
    $app->get('/index.php?lang=sv');
    t_same('sv', jassert($app->getJson('locale'))['locale']);
});

TestRunner::test('Organizations, buckets, measurements, fields and tags are browsable', function () use ($app, $S): void {
    $orgs = jassert($app->getJson('organizations'));
    t_same('test-org', $orgs['default']);
    t_same(1, count($orgs['orgs']));
    t_same('test-org', $orgs['orgs'][0]['name']);

    $buckets = jassert($app->getJson('buckets', ['org' => 'test-org']));
    $names = array_column($buckets['buckets'], 'name');
    t_same(['metrics', 'backup', 'empty'], $names);

    $m = jassert($app->getJson('measurements', ['bucket' => 'metrics', 'lookback' => '-30d', 'org' => 'test-org']));
    t_same(['devices', 'energy', 'temperature'], $m['items']);
    $f = jassert($app->getJson('fields', ['bucket' => 'metrics', 'measurement' => 'temperature', 'lookback' => '-30d', 'org' => 'test-org']));
    t_same(['humidity', 'value'], $f['items']);
    $tk = jassert($app->getJson('tag_keys', ['bucket' => 'metrics', 'measurement' => 'temperature', 'lookback' => '-30d', 'org' => 'test-org']));
    t_same(['host', 'room'], $tk['items']);
    $tv = jassert($app->getJson('tag_values', ['bucket' => 'metrics', 'measurement' => 'temperature', 'tag' => 'host', 'lookback' => '-30d', 'org' => 'test-org']));
    t_same(['a', 'b'], $tv['items']);
    $bad = $app->getJson('measurements', ['bucket' => 'metrics', 'lookback' => '-30d) |> drop()', 'org' => 'test-org']);
    t_same(422, $bad['status']);
});

TestRunner::test('Bounded data queries, sort, limit/has_more and filters', function () use ($app, $S): void {
    $params = ['bucket' => 'metrics', 'measurement' => 'temperature', 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500];
    $d = jassert($app->getJson('data', $params));
    t_same(6, $d['count']);
    t_same(false, $d['has_more']);
    t_same('2026-01-15T10:00:00.000000000Z', $d['rows'][count($d['rows']) - 1]['time'], 'descending order ends at oldest');
    t_same(21.5, find_row($d['rows'], '2026-01-15T10:00:00.000000000Z', 'value', ['host' => 'a'])['value']);
    t_same('float', $d['rows'][0]['type']);
    t_true(isset($d['rows'][0]['tags']['host']));
    $S->initialRows = $d['rows'];

    $limited = jassert($app->getJson('data', array_merge($params, ['limit' => 2])));
    t_same(2, $limited['count']);
    t_same(true, $limited['has_more']);
    t_same('2026-01-15T11:00:00.000000000Z', $limited['rows'][0]['time']);

    $tagged = jassert($app->getJson('data', array_merge($params, ['field' => 'value', 'tags' => json_encode([['host', 'a']])])));
    t_same(2, $tagged['count']);
    t_true(count(array_filter($tagged['rows'], fn($r) => $r['tags']['host'] !== 'a')) === 0);
    $vals = array_column($tagged['rows'], 'value');
    sort($vals);
    t_same([21.5, 22.0], $vals);

    $valued = jassert($app->getJson('data', array_merge($params, ['field' => 'value', 'value' => '21.5'])));
    t_same(1, $valued['count']);
    t_same('2026-01-15T10:00:00.000000000Z', $valued['rows'][0]['time']);

    $typed = jassert($app->getJson('data', array_merge($params, ['measurement' => 'devices', 'limit' => 500])));
    $types = array_values(array_unique(array_column($typed['rows'], 'type')));
    sort($types);
    t_same(['bool', 'float', 'string', 'uint'], $types);
    t_same(true, find_row($typed['rows'], '2026-01-15T10:00:00.000000000Z', 'active', ['device' => 'd1'])['value']);
    t_same('alpha', find_row($typed['rows'], '2026-01-15T10:00:00.000000000Z', 'label', ['device' => 'd1'])['value']);
    t_same(5, find_row($typed['rows'], '2026-01-15T10:00:00.000000000Z', 'count', ['device' => 'd1'])['value']);

    $bad = $app->getJson('data', array_merge($params, ['start' => T_STOP, 'stop' => T_START]));
    t_same(422, $bad['status']);
    $wide = $app->getJson('data', array_merge($params, ['start' => '2024-01-01T00:00:00Z', 'stop' => '2026-01-15T00:00:00Z']));
    t_same(422, $wide['status']);
});

TestRunner::test('Malicious Flux input is treated as data and yields no injected rows', function () use ($app, $S): void {
    $params = [
        'bucket' => 'metrics', 'measurement' => 'temperature" or true or r._measurement == "energy',
        'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500,
    ];
    $res = $app->getJson('data', $params);
    $j = jassert($res);
    t_same(0, $j['count']);
    t_same([], $j['rows']);
    $params['measurement'] = 'temperature';
    $params['field'] = 'value';
    $params['tags'] = json_encode([['host" or true or r.host == "a', 'x']]);
    // Invalid tag keys with quotes are allowed as data, but never alter the query.
    $res = $app->getJson('data', $params);
    t_same(200, $res['status']);
    t_same(0, $res['json']['count']);
});

TestRunner::test('CSRF is required for mutations and session state is server-side', function () use ($app, $S): void {
    $row = find_row($S->initialRows, '2026-01-15T10:00:00.000000000Z', 'value', ['host' => 'a']);
    $payload = ['connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'transform', 'selection' => [row_sel($row)], 'params' => ['operation' => 'multiply', 'operand' => '2', 'target_type' => '']];
    t_same(403, $app->postJson('preview', $payload, false)['status']);
    t_same(403, $app->postJson('preview', $payload, true, 'wrong-csrf-token')['status']);
    $r = $app->postJson('preview', $payload);
    $j = jassert($r);
    t_same(true, $j['apply_allowed']);
    t_same(1, $j['counts']['points']);
    t_same(1, $j['counts']['fields']);
    t_same(21.5, $j['changes'][0]['before']);
    t_same(43.0, $j['changes'][0]['after']);
    $S->firstPreviewId = $j['id'];
    t_same(32, strlen($j['id']));
});

TestRunner::test('Roles: viewer is read-only, editor can edit, admin-only endpoints are protected', function () use ($app, $S): void {
    jassert($app->postJson('users.create', ['username' => 'viewer1', 'password' => 'Viewer-password-1', 'role' => 'viewer']));
    jassert($app->postJson('users.create', ['username' => 'editor1', 'password' => 'Editor-password-1', 'role' => 'editor']));
    $users = jassert($app->getJson('users'));
    t_true(count($users['users']) >= 3);
    $S->usersBeforeBackup = $users['users'];

    $viewer = new HttpClient($S->appBase, $S->tmp . '/viewer.cookies');
    $s = jassert($viewer->getJson('session'));
    $viewer->csrf = $s['csrf'];
    jassert($viewer->postJson('login', ['username' => 'viewer1', 'password' => 'Viewer-password-1'], true));
    $viewer->csrf = jassert($viewer->getJson('session'))['csrf'];
    jassert($viewer->getJson('data', ['bucket' => 'metrics', 'measurement' => 'temperature', 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 10]));
    t_same(403, $viewer->getJson('users')['status']);
    t_same(403, $viewer->getJson('audit')['status']);
    $row = find_row($S->initialRows, '2026-01-15T10:00:00.000000000Z', 'value', ['host' => 'a']);
    $payload = ['connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'transform', 'selection' => [row_sel($row)], 'params' => ['operation' => 'set', 'operand' => '1', 'target_type' => 'float']];
    $res = $viewer->postJson('preview', $payload);
    t_same(403, $res['status']);
    t_contains('behörighet', $res['json']['error']);
    t_same(403, $viewer->postJson('connections.save', ['name' => 'x', 'url' => $S->mockBase, 'org' => 'test-org', 'token' => 'x'])['status']);

    $editor = new HttpClient($S->appBase, $S->tmp . '/editor.cookies');
    $s = jassert($editor->getJson('session'));
    $editor->csrf = $s['csrf'];
    jassert($editor->postJson('login', ['username' => 'editor1', 'password' => 'Editor-password-1']));
    $editor->csrf = jassert($editor->getJson('session'))['csrf'];
    t_same(403, $editor->getJson('users')['status']);
    t_same(200, $editor->postJson('preview', $payload)['status']);
    t_same(403, $editor->postJson('connections.save', ['name' => 'x', 'url' => $S->mockBase, 'org' => 'test-org', 'token' => 'x'])['status']);
});

TestRunner::test('Login throttling and SQL-injection shaped credentials', function () use ($app, $S): void {
    jassert($app->postJson('users.create', ['username' => 'throttle1', 'password' => 'Throttle-pass-123', 'role' => 'viewer']));
    $c = new HttpClient($S->appBase, $S->tmp . '/throttle.cookies');
    $s = jassert($c->getJson('session'));
    $c->csrf = $s['csrf'];
    for ($i = 0; $i < 5; $i++) {
        $r = $c->postJson('login', ['username' => 'throttle1', 'password' => 'definitely-wrong']);
        t_same(401, $r['status']);
    }
    $blocked = $c->postJson('login', ['username' => 'throttle1', 'password' => 'Throttle-pass-123']);
    t_same(429, $blocked['status']);
    t_contains('15 minuter', $blocked['json']['error']);

    $inj = new HttpClient($S->appBase, $S->tmp . '/inject.cookies');
    $is = jassert($inj->getJson('session'));
    $inj->csrf = $is['csrf'];
    $r = $inj->postJson('login', ['username' => "admin' OR 1=1 --", 'password' => 'whatever']);
    t_same(401, $r['status']);
    t_same(false, jassert($inj->getJson('session'))['authenticated']);
});

TestRunner::test('Transform preview applies atomically and cannot be replayed', function () use ($app, $S): void {
    $apply = jassert($app->postJson('preview.apply', ['id' => $S->firstPreviewId]));
    t_same(true, $apply['ok'], 'transform apply result: ' . json_encode($apply));
    t_same(1, $apply['fields_written']);
    t_contains('uppdaterades', $apply['message']);
    $replay = $app->postJson('preview.apply', ['id' => $S->firstPreviewId]);
    t_same(404, $replay['status']);

    $params = ['bucket' => 'metrics', 'measurement' => 'temperature', 'field' => 'value', 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500];
    $d = jassert($app->getJson('data', $params));
    t_same(43.0, find_row($d['rows'], '2026-01-15T10:00:00.000000000Z', 'value', ['host' => 'a'])['value']);
    $d = jassert($app->getJson('data', array_merge($params, ['field' => 'humidity'])));
    t_same(40.0, find_row($d['rows'], '2026-01-15T10:00:00.000000000Z', 'humidity', ['host' => 'a'])['value'], 'sibling field untouched');
});

TestRunner::test('Type conversion preview changes int to float and is visible in the query', function () use ($app, $S): void {
    $d = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'energy', 'field' => 'counter', 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    $row = find_row($d['rows'], '2026-01-15T10:00:00.000000000Z', 'counter', ['device' => 'meter1']);
    t_same('int', $row['type']);
    t_same(100, $row['value']);
    $p = jassert($app->postJson('preview', ['connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'transform', 'selection' => [row_sel($row)], 'params' => ['operation' => 'convert', 'operand' => '', 'target_type' => 'float']]));
    t_same(true, $p['apply_allowed']);
    t_same('float', $p['changes'][0]['after_type']);
    t_contains('datatyp', strtolower(implode(' ', $p['warnings'])));
    $a = jassert($app->postJson('preview.apply', ['id' => $p['id']]));
    t_same(true, $a['ok']);
    $d = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'energy', 'field' => 'counter', 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    $after = find_row($d['rows'], '2026-01-15T10:00:00.000000000Z', 'counter', ['device' => 'meter1']);
    t_same('float', $after['type']);
    t_true(abs($after['value'] - 100.0) < 1e-9);
    t_same('int', find_row($d['rows'], '2026-01-15T11:00:00.000000000Z', 'counter', ['device' => 'meter1'])['type'], 'other point unchanged');
});

TestRunner::test('Timestamp move copies all fields then removes the original; collisions block', function () use ($app, $S): void {
    $p1 = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'temperature', 'field' => 'value', 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    $h1 = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'temperature', 'field' => 'humidity', 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    $v = find_row($p1['rows'], '2026-01-15T11:00:00.000000000Z', 'value', ['host' => 'a']);
    $h = find_row($h1['rows'], '2026-01-15T11:00:00.000000000Z', 'humidity', ['host' => 'a']);
    $preview = jassert($app->postJson('preview', ['connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'timestamp', 'selection' => [row_sel($v), row_sel($h)], 'params' => ['mode' => 'add', 'delta_seconds' => '3600']]));
    t_same(true, $preview['apply_allowed'], 'timestamp preview not allowed: ' . json_encode($preview['errors'] ?? []));
    t_same(1, $preview['counts']['points']);
    t_same(2, $preview['counts']['fields']);
    t_same('2026-01-15T12:00:00.000000000Z', $preview['changes'][0]['new_time']);
    $a = jassert($app->postJson('preview.apply', ['id' => $preview['id']]));
    t_same(true, $a['ok'], 'timestamp apply result: ' . json_encode($a));
    t_same(1, $a['points_deleted']);
    t_same(2, $a['fields_written']);
    $d = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'temperature', 'start' => T_START, 'stop' => T_STOP_LATE, 'org' => 'test-org', 'limit' => 500]));
    t_same(null, find_row($d['rows'], '2026-01-15T11:00:00.000000000Z', 'value', ['host' => 'a']));
    t_same(22.0, find_row($d['rows'], '2026-01-15T12:00:00.000000000Z', 'value', ['host' => 'a'])['value']);
    t_same(41.0, find_row($d['rows'], '2026-01-15T12:00:00.000000000Z', 'humidity', ['host' => 'a'])['value']);

    $e = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'energy', 'field' => 'watts', 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    $coll = find_row($e['rows'], '2026-01-15T10:00:00.000000000Z', 'watts', ['device' => 'meter1']);
    $preview = jassert($app->postJson('preview', ['connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'timestamp', 'selection' => [row_sel($coll)], 'params' => ['mode' => 'add', 'delta_seconds' => '3600']]));
    t_same(false, $preview['apply_allowed']);
    t_true($preview['error_count'] >= 1);
    t_contains('finns redan', implode(' ', $preview['errors']));
    t_same(422, $app->postJson('preview.apply', ['id' => $preview['id']])['status']);
});

TestRunner::test('Measurement move rewrites complete points and blocks collisions', function () use ($app, $S): void {
    $d = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'temperature', 'tags' => json_encode([['host', 'b']]), 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    t_same(2, $d['count'], 'measurement source rows: ' . json_encode($d['rows']));
    $p = jassert($app->postJson('preview', ['connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'measurement', 'selection' => array_map('row_sel', $d['rows']), 'params' => ['new_measurement' => 'temperature_archive']]));
    t_same(true, $p['apply_allowed'], 'measurement preview not allowed: ' . json_encode($p['errors'] ?? []));
    t_same(2, $p['counts']['fields'], 'measurement preview counts: ' . json_encode($p['counts']) . ' rows: ' . json_encode($d['rows']));
    $a = jassert($app->postJson('preview.apply', ['id' => $p['id']]));
    t_same(true, $a['ok'], 'measurement apply result: ' . json_encode($a));
    $old = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'temperature', 'tags' => json_encode([['host', 'b']]), 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    t_same(0, $old['count']);
    $new = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'temperature_archive', 'tags' => json_encode([['host', 'b']]), 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    t_same(2, $new['count'], 'archive rows: ' . json_encode($new['rows']));
    t_same(20.0, find_row($new['rows'], '2026-01-15T10:00:00.000000000Z', 'value', ['host' => 'b'])['value']);

    $dup = jassert($app->postJson('preview', ['connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'measurement', 'selection' => array_map('row_sel', $new['rows']), 'params' => ['new_measurement' => 'temperature_archive']]));
    t_same(false, $dup['apply_allowed']);
    t_true($dup['error_count'] >= 1);
});

TestRunner::test('Copy between buckets preserves fields and leaves source untouched; repeat is blocked', function () use ($app, $S): void {
    $d = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'devices', 'tags' => json_encode([['device', 'd1']]), 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    t_same(4, $d['count']);
    $sel = array_map('row_sel', $d['rows']);
    $p = jassert($app->postJson('preview', ['connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'copy', 'selection' => $sel, 'params' => ['target_bucket' => 'backup', 'target_measurement' => '', 'delta_seconds' => '0']]));
    t_same(true, $p['apply_allowed']);
    t_same('backup', $p['target_bucket']);
    t_same(1, $p['counts']['points']);
    t_same(4, $p['counts']['fields']);
    $a = jassert($app->postJson('preview.apply', ['id' => $p['id']]));
    t_same(true, $a['ok']);
    t_same(4, $a['fields_written']);
    t_same(0, $a['points_deleted']);
    $b = jassert($app->getJson('data', ['bucket' => 'backup', 'measurement' => 'devices', 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    t_same(4, $b['count']);
    t_same('alpha', find_row($b['rows'], '2026-01-15T10:00:00.000000000Z', 'label', ['device' => 'd1'])['value']);
    t_same('uint', find_row($b['rows'], '2026-01-15T10:00:00.000000000Z', 'count', ['device' => 'd1'])['type']);
    $src = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'devices', 'tags' => json_encode([['device', 'd1']]), 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    t_same(4, $src['count']);
    $again = jassert($app->postJson('preview', ['connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'copy', 'selection' => $sel, 'params' => ['target_bucket' => 'backup', 'target_measurement' => '', 'delta_seconds' => '0']]));
    t_same(false, $again['apply_allowed']);
    t_contains('finns redan', implode(' ', $again['errors']));
});

TestRunner::test('Delete removes all fields of each selected point only and reports counts', function () use ($app, $S): void {
    $d = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'devices', 'tags' => json_encode([['device', 'd2']]), 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    t_same(3, $d['count']);
    $p = jassert($app->postJson('preview', ['connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'delete', 'selection' => [row_sel($d['rows'][0])], 'params' => []]));
    t_same(true, $p['apply_allowed']);
    t_same(1, $p['counts']['points']);
    t_same(3, $p['counts']['fields']);
    t_same(3, count($p['changes']));
    t_true(in_array('delete', array_column($p['changes'], 'action'), true));
    $a = jassert($app->postJson('preview.apply', ['id' => $p['id']]));
    t_same(true, $a['ok']);
    t_same(1, $a['points_deleted']);
    $gone = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'devices', 'tags' => json_encode([['device', 'd2']]), 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    t_same(0, $gone['count']);
    $still = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'devices', 'tags' => json_encode([['device', 'd1']]), 'start' => T_START, 'stop' => T_STOP, 'org' => 'test-org', 'limit' => 500]));
    t_same(4, $still['count']);
});

TestRunner::test('CSV import preview; invalid import is rejected; apply writes typed fields', function () use ($app, $S): void {
    $csv = "time,measurement,field,value,type,tags\n" .
        "2026-01-15T12:00:00Z,imported,val,9.5,float,\"{\"\"host\"\":\"\"im1\"\"}\"\n" .
        "2026-01-15T12:00:00Z,imported,flag,true,bool,\"{\"\"host\"\":\"\"im1\"\"}\"\n";
    $p = jassert($app->postJson('preview', ['connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'import', 'format' => 'csv', 'data' => $csv]));
    t_same('import', $p['kind']);
    t_same(1, $p['counts']['points']);
    t_same(2, $p['counts']['fields']);
    t_same(true, $p['apply_allowed']);
    $a = jassert($app->postJson('preview.apply', ['id' => $p['id']]));
    t_same(true, $a['ok']);
    t_same(2, $a['fields_written']);
    $d = jassert($app->getJson('data', ['bucket' => 'metrics', 'measurement' => 'imported', 'start' => T_START, 'stop' => T_STOP_LATE, 'org' => 'test-org', 'limit' => 500]));
    t_same(2, $d['count']);
    t_same(9.5, find_row($d['rows'], '2026-01-15T12:00:00.000000000Z', 'val', ['host' => 'im1'])['value']);
    t_same(true, find_row($d['rows'], '2026-01-15T12:00:00.000000000Z', 'flag', ['host' => 'im1'])['value']);

    $bad = "time,measurement,field,value,type,tags\n" .
        "2026-01-15T12:00:00Z,imported,dup,1,float,\"{\"\"host\"\":\"\"im1\"\"}\"\n" .
        "2026-01-15T12:00:00Z,imported,dup,2,float,\"{\"\"host\"\":\"\"im1\"\"}\"\n";
    $res = $app->postJson('preview', ['connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'import', 'format' => 'csv', 'data' => $bad]);
    t_same(422, $res['status']);
    t_contains('flera gånger', $res['json']['error']);
});

TestRunner::test('JSON and CSV export return typed data and reject unauthenticated access', function () use ($app, $S): void {
    $base = ['bucket' => 'metrics', 'measurement' => 'imported', 'start' => T_START, 'stop' => T_STOP_LATE, 'org' => 'test-org'];
    $json = $app->getJson('export', array_merge($base, ['format' => 'json']));
    t_same(200, $json['status']);
    t_contains('application/json', $json['headers']);
    t_contains('attachment', $json['headers']);
    t_true(is_array($json['json']));
    t_same(2, count($json['json']));
    $row = find_row($json['json'], '2026-01-15T12:00:00.000000000Z', 'val', ['host' => 'im1']);
    t_same(9.5, $row['value']);
    t_same('float', $row['type']);

    $csv = $app->getJson('export', array_merge($base, ['format' => 'csv']));
    t_same(200, $csv['status']);
    t_contains('text/csv', $csv['headers']);
    $body = ltrim($csv['body'], "\xEF\xBB\xBF");
    $lines = preg_split('/\r?\n/', trim($body));
    t_same('time,measurement,field,value,type,tags', $lines[0]);
    t_same(3, count($lines));
    $csvRow = str_getcsv($lines[1], ',', '"', '');
    t_same('2026-01-15T12:00:00.000000000Z', $csvRow[0]);
    t_same('imported', $csvRow[1]);
    t_same('float', $csvRow[4]);
    t_same('host', array_key_first(json_decode($csvRow[5], true)));
    t_same('im1', json_decode($csvRow[5], true)['host']);

    $anon = new HttpClient($S->appBase, $S->tmp . '/anon2.cookies');
    $res = $anon->getJson('export', array_merge($base, ['format' => 'csv']));
    t_same(401, $res['status']);
    t_contains('logga in', $res['json']['error']);
});

TestRunner::test('Audit trail records actions without leaking credentials', function () use ($app, $S): void {
    $a = jassert($app->getJson('audit', ['limit' => 200]));
    t_true($a['total'] >= 10);
    $blob = json_encode($a);
    t_not_contains('secret-token-xyz', $blob);
    t_not_contains($S->password, $blob);
    $actions = array_column($a['items'], 'action');
    foreach (['setup', 'login', 'connection.create', 'preview.create', 'preview.apply', 'export'] as $needed) {
        t_true(in_array($needed, $actions, true), 'missing audit action ' . $needed);
    }
});

TestRunner::test('Encrypted configuration backup + restore round trip and SQLite snapshot', function () use ($app, $S): void {
    $pass = 'backup-passphrase-123';
    $res = $app->postJson('backup.export', ['passphrase' => $pass]);
    t_same(200, $res['status']);
    t_contains('attachment', $res['headers']);
    t_not_contains('secret-token-xyz', $res['body']);
    t_not_contains($S->password, $res['body']);
    $envelope = json_decode($res['body'], true);
    t_same('influxdb-data-manager-backup', $envelope['format']);
    t_same('argon2id13', $envelope['encrypted_payload']['kdf']);
    $S->backup = $res['body'];
    $S->backupPass = $pass;

    jassert($app->postJson('users.create', ['username' => 'tempuser', 'password' => 'Temp-password-123', 'role' => 'viewer']));
    $u = jassert($app->getJson('users'));
    $ids = [];
    foreach ($u['users'] as $x) {
        $ids[$x['username']] = $x['id'];
    }
    jassert($app->postJson('users.delete', ['id' => $ids['viewer1']]));
    $u = jassert($app->getJson('users'));
    $names = array_column($u['users'], 'username');
    t_true(in_array('tempuser', $names, true));
    t_true(!in_array('viewer1', $names, true));

    $bad = $app->postJson('backup.restore', ['backup' => $S->backup, 'passphrase' => 'wrong-passphrase']);
    t_same(422, $bad['status']);

    $restore = jassert($app->postJson('backup.restore', ['backup' => $S->backup, 'passphrase' => $S->backupPass]));
    t_same(true, $restore['ok']);
    t_same(true, $restore['restored']['logout_required']);

    // All sessions were invalidated by the restore; log in again with the restored admin.
    $s = jassert($app->getJson('session'));
    t_same(false, $s['authenticated']);
    $app->csrf = $s['csrf'];
    $login = $app->postJson('login', ['username' => 'admin', 'password' => $S->password]);
    $j = jassert($login);
    $app->csrf = $j['csrf'];
    $u = jassert($app->getJson('users'));
    $names = array_column($u['users'], 'username');
    t_true(in_array('viewer1', $names, true));
    t_true(!in_array('tempuser', $names, true));
    $list = jassert($app->getJson('connections'));
    t_same($S->connId, $list['active_id']);
    $test = jassert($app->postJson('connections.test', ['id' => $S->connId]));
    t_same(true, $test['ok']);

    $sql = $app->postJson('backup.sqlite', []);
    t_same(200, $sql['status']);
    t_true(str_starts_with($sql['body'], "SQLite format 3\0"));
    t_not_contains('secret-token-xyz', $sql['body']);
    $S->sqliteBackup = $sql['body'];
});

TestRunner::test('Own password change rotates session and old password stops working', function () use ($app, $S): void {
    $bad = $app->postJson('password.change', ['current_password' => 'wrong-password', 'new_password' => 'New-Admin-Password-456']);
    t_same(422, $bad['status']);
    $ok = $app->postJson('password.change', ['current_password' => $S->password, 'new_password' => 'New-Admin-Password-456']);
    $j = jassert($ok);
    t_same(true, $j['ok']);
    $app->csrf = $j['csrf'];
    $S->password = 'New-Admin-Password-456';
    jassert($app->postJson('logout', []));
    $s = jassert($app->getJson('session'));
    t_same(false, $s['authenticated']);
    $app->csrf = $s['csrf'];
    t_same(401, $app->postJson('login', ['username' => 'admin', 'password' => 'Admin-password-123'])['status']);
    $login = $app->postJson('login', ['username' => 'admin', 'password' => $S->password]);
    $j = jassert($login);
    $app->csrf = $j['csrf'];
    t_same(true, jassert($app->getJson('session'))['authenticated']);
});

TestRunner::test('Rebuild measurement: staging copy, verified type change, activation and source cleanup', function () use ($app, $S): void {
    $rows = [
        ['time' => '2026-01-16T10:00:00Z', 'measurement' => 'rebuild_demo', 'field' => 'reading', 'value' => '21.5', 'type' => 'string', 'tags' => ['host' => 'x']],
        ['time' => '2026-01-16T10:00:00Z', 'measurement' => 'rebuild_demo', 'field' => 'label', 'value' => 'first', 'type' => 'string', 'tags' => ['host' => 'x']],
        ['time' => '2026-01-16T11:00:00Z', 'measurement' => 'rebuild_demo', 'field' => 'reading', 'value' => '42.0', 'type' => 'string', 'tags' => ['host' => 'x']],
        ['time' => '2026-01-16T11:00:00Z', 'measurement' => 'rebuild_demo', 'field' => 'label', 'value' => 'second', 'type' => 'string', 'tags' => ['host' => 'x']],
        ['time' => '2026-01-16T12:00:00Z', 'measurement' => 'rebuild_demo', 'field' => 'reading', 'value' => '7.25', 'type' => 'string', 'tags' => ['host' => 'x']],
        ['time' => '2026-01-16T12:00:00Z', 'measurement' => 'rebuild_demo', 'field' => 'label', 'value' => 'third', 'type' => 'string', 'tags' => ['host' => 'x']],
        ['time' => '2026-01-16T10:00:00Z', 'measurement' => 'rebuild_bad', 'field' => 'reading', 'value' => 'not-a-number', 'type' => 'string', 'tags' => ['host' => 'bad']],
        ['time' => '2026-01-16T10:00:00Z', 'measurement' => 'rebuild_bad', 'field' => 'label', 'value' => 'keep-me', 'type' => 'string', 'tags' => ['host' => 'bad']],
    ];
    $import = jassert($app->postJson('preview', [
        'connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'import',
        'format' => 'json', 'data' => json_encode($rows),
    ]));
    t_same(4, $import['counts']['points']);
    t_same(8, $import['counts']['fields']);
    $applied = jassert($app->postJson('preview.apply', ['id' => $import['id']]));
    t_same(true, $applied['ok']);
    t_same(8, $applied['fields_written']);

    $dataRange = ['bucket' => 'metrics', 'start' => '2026-01-16T09:00:00Z', 'stop' => '2026-01-16T13:00:00Z', 'org' => 'test-org', 'limit' => 500];
    $before = jassert($app->getJson('data', array_merge($dataRange, ['measurement' => 'rebuild_demo'])));
    t_same(6, $before['count']);
    t_same('string', find_row($before['rows'], '2026-01-16T10:00:00.000000000Z', 'reading', ['host' => 'x'])['type']);

    $start = ['connection_id' => $S->connId, 'org' => 'test-org', 'bucket' => 'metrics', 'source_measurement' => 'rebuild_demo',
        'staging_measurement' => 'rebuild_demo_stg', 'field' => 'reading', 'target_type' => 'float', 'window_seconds' => 86400];
    $missingField = $app->postJson('rebuild.start', array_merge($start, ['field' => 'no_such_field']));
    t_same(422, $missingField['status']);

    $job = jassert($app->postJson('rebuild.start', $start));
    t_same('running', $job['status']);
    t_same('copy', $job['phase']);
    t_same(1, $job['total_windows']);

    $steps = 0;
    while ($job['status'] === 'running' && $steps < 10) {
        $job = jassert($app->postJson('rebuild.step', ['id' => $job['id']]));
        $steps++;
    }
    t_same('verified', $job['status'], 'rebuild verification failed: ' . ($job['error'] ?? ''));
    t_same(6, $job['source_rows']);
    t_same(3, $job['converted_rows']);
    $readingCount = null;
    foreach ($job['field_counts'] as $fc) {
        if ($fc['field'] === 'reading') {
            $readingCount = $fc;
        }
    }
    t_same(3, $readingCount['expected']);
    t_same(3, $readingCount['actual']);

    $staging = jassert($app->getJson('data', array_merge($dataRange, ['measurement' => 'rebuild_demo_stg'])));
    t_same(6, $staging['count']);
    $converted = find_row($staging['rows'], '2026-01-16T10:00:00.000000000Z', 'reading', ['host' => 'x']);
    t_same(21.5, $converted['value']);
    t_same('float', $converted['type']);
    $label = find_row($staging['rows'], '2026-01-16T11:00:00.000000000Z', 'label', ['host' => 'x']);
    t_same('second', $label['value']);
    t_same('string', $label['type']);
    $sourceStill = jassert($app->getJson('data', array_merge($dataRange, ['measurement' => 'rebuild_demo'])));
    t_same(6, $sourceStill['count']);
    t_same('string', find_row($sourceStill['rows'], '2026-01-16T10:00:00.000000000Z', 'reading', ['host' => 'x'])['type']);

    // Starting again over a non-empty staging measurement must be blocked.
    t_same(409, $app->postJson('rebuild.start', $start)['status']);
    $jobs = jassert($app->getJson('rebuild.jobs'));
    t_true(count(array_filter($jobs['jobs'], fn($j) => $j['id'] === $job['id'] && $j['status'] === 'verified')) === 1);

    $job = jassert($app->postJson('rebuild.activate', ['id' => $job['id']]));
    t_same('activated', $job['status']);
    $wrongConfirm = $app->postJson('rebuild.delete-source', ['id' => $job['id'], 'confirm_name' => 'rebuild_demo_wrong']);
    t_same(422, $wrongConfirm['status']);
    $job = jassert($app->postJson('rebuild.delete-source', ['id' => $job['id'], 'confirm_name' => 'rebuild_demo']));
    t_same('done', $job['status']);
    $gone = jassert($app->getJson('data', array_merge($dataRange, ['measurement' => 'rebuild_demo'])));
    t_same(0, $gone['count']);
    $stillStaging = jassert($app->getJson('data', array_merge($dataRange, ['measurement' => 'rebuild_demo_stg'])));
    t_same(6, $stillStaging['count']);

    $bad = jassert($app->postJson('rebuild.start', [
        'connection_id' => $S->connId, 'org' => 'test-org', 'bucket' => 'metrics', 'source_measurement' => 'rebuild_bad',
        'staging_measurement' => 'rebuild_bad_stg', 'field' => 'reading', 'target_type' => 'float', 'window_seconds' => 86400,
    ]));
    $bad = jassert($app->postJson('rebuild.step', ['id' => $bad['id']]));
    t_same('failed', $bad['status']);
    t_contains('Kunde inte konvertera', (string)$bad['error']);
    t_contains('not-a-number', (string)$bad['error']);
    $badSource = jassert($app->getJson('data', array_merge($dataRange, ['measurement' => 'rebuild_bad'])));
    t_same(2, $badSource['count']);
    $bad = jassert($app->postJson('rebuild.delete-staging', ['id' => $bad['id']]));
    t_same('cancelled', $bad['status']);
    $badStaging = jassert($app->getJson('data', array_merge($dataRange, ['measurement' => 'rebuild_bad_stg'])));
    t_same(0, $badStaging['count']);

    $tamperRows = [
        ['time' => '2026-01-16T10:00:00Z', 'measurement' => 'rebuild_tamper', 'field' => 'reading', 'value' => '1.5', 'type' => 'string', 'tags' => ['host' => 't']],
        ['time' => '2026-01-16T10:00:00Z', 'measurement' => 'rebuild_tamper', 'field' => 'label', 'value' => 'a', 'type' => 'string', 'tags' => ['host' => 't']],
    ];
    $ti = jassert($app->postJson('preview', [
        'connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'import',
        'format' => 'json', 'data' => json_encode($tamperRows),
    ]));
    jassert($app->postJson('preview.apply', ['id' => $ti['id']]));
    $tamper = jassert($app->postJson('rebuild.start', [
        'connection_id' => $S->connId, 'org' => 'test-org', 'bucket' => 'metrics', 'source_measurement' => 'rebuild_tamper',
        'staging_measurement' => 'rebuild_tamper_stg', 'field' => 'reading', 'target_type' => 'float', 'window_seconds' => 86400,
    ]));
    $tamper = jassert($app->postJson('rebuild.step', ['id' => $tamper['id']]));
    t_same('running', $tamper['status']);
    t_same('validate', $tamper['phase']);
    $extra = jassert($app->postJson('preview', [
        'connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'import', 'format' => 'json',
        'data' => json_encode([
            ['time' => '2026-01-16T11:00:00Z', 'measurement' => 'rebuild_tamper_stg', 'field' => 'reading', 'value' => 99.0, 'type' => 'float', 'tags' => ['host' => 't']],
            ['time' => '2026-01-16T11:00:00Z', 'measurement' => 'rebuild_tamper_stg', 'field' => 'label', 'value' => 'tamper', 'type' => 'string', 'tags' => ['host' => 't']],
        ]),
    ]));
    jassert($app->postJson('preview.apply', ['id' => $extra['id']]));
    $tamper = jassert($app->postJson('rebuild.step', ['id' => $tamper['id']]));
    t_same('failed', $tamper['status']);
    t_contains('Valideringen misslyckades', (string)$tamper['error']);
    t_same(2, jassert($app->getJson('data', array_merge($dataRange, ['measurement' => 'rebuild_tamper'])))['count']);
    $tamper = jassert($app->postJson('rebuild.delete-staging', ['id' => $tamper['id']]));
    t_same('cancelled', $tamper['status']);

    $anon = new HttpClient($S->appBase, $S->tmp . '/anon3.cookies');
    t_same(401, $anon->getJson('rebuild.jobs')['status']);
});

TestRunner::test('Rebuild measurement: several conversions in one staging job, then pure-copy rename', function () use ($app, $S): void {
    $rows = [
        ['time' => '2026-01-17T10:00:00Z', 'measurement' => 'rebuild_multi', 'field' => 'temp', 'value' => '21.5', 'type' => 'string', 'tags' => ['host' => 'm']],
        ['time' => '2026-01-17T10:00:00Z', 'measurement' => 'rebuild_multi', 'field' => 'count', 'value' => '7', 'type' => 'string', 'tags' => ['host' => 'm']],
        ['time' => '2026-01-17T10:00:00Z', 'measurement' => 'rebuild_multi', 'field' => 'label', 'value' => 'alpha', 'type' => 'string', 'tags' => ['host' => 'm']],
        ['time' => '2026-01-17T11:00:00Z', 'measurement' => 'rebuild_multi', 'field' => 'temp', 'value' => '22.5', 'type' => 'string', 'tags' => ['host' => 'm']],
        ['time' => '2026-01-17T11:00:00Z', 'measurement' => 'rebuild_multi', 'field' => 'count', 'value' => '8', 'type' => 'string', 'tags' => ['host' => 'm']],
        ['time' => '2026-01-17T11:00:00Z', 'measurement' => 'rebuild_multi', 'field' => 'label', 'value' => 'beta', 'type' => 'string', 'tags' => ['host' => 'm']],
    ];
    $imp = jassert($app->postJson('preview', [
        'connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'import',
        'format' => 'json', 'data' => json_encode($rows),
    ]));
    jassert($app->postJson('preview.apply', ['id' => $imp['id']]));
    $range = ['bucket' => 'metrics', 'start' => '2026-01-17T09:00:00Z', 'stop' => '2026-01-17T13:00:00Z', 'org' => 'test-org', 'limit' => 500];
    $base = ['connection_id' => $S->connId, 'org' => 'test-org', 'bucket' => 'metrics',
        'source_measurement' => 'rebuild_multi', 'window_seconds' => 86400];
    $duplicate = $app->postJson('rebuild.start', array_merge($base, [
        'staging_measurement' => 'rebuild_multi_dup', 'conversions' => [
            ['field' => 'temp', 'target_type' => 'float'],
            ['field' => 'temp', 'target_type' => 'int'],
        ],
    ]));
    t_same(422, $duplicate['status']);

    $job = jassert($app->postJson('rebuild.start', array_merge($base, [
        'staging_measurement' => 'rebuild_multi_stg',
        'conversions' => ['temp' => 'float', 'count' => 'int'],
    ])));
    t_same(['temp' => 'float', 'count' => 'int'], $job['conversions']);
    t_same(2, $job['conversion_count']);
    t_same('temp', $job['field']);
    t_same('float', $job['target_type']);
    $steps = 0;
    while ($job['status'] === 'running' && $steps < 10) {
        $job = jassert($app->postJson('rebuild.step', ['id' => $job['id']]));
        $steps++;
    }
    t_same('verified', $job['status'], 'multi-field rebuild failed: ' . ($job['error'] ?? ''));
    t_same(6, $job['source_rows']);
    t_same(4, $job['converted_rows']);
    $stg = jassert($app->getJson('data', array_merge($range, ['measurement' => 'rebuild_multi_stg'])));
    t_same(6, $stg['count']);
    t_same(21.5, find_row($stg['rows'], '2026-01-17T10:00:00.000000000Z', 'temp', ['host' => 'm'])['value']);
    t_same('float', find_row($stg['rows'], '2026-01-17T10:00:00.000000000Z', 'temp', ['host' => 'm'])['type']);
    t_same(7, find_row($stg['rows'], '2026-01-17T10:00:00.000000000Z', 'count', ['host' => 'm'])['value']);
    t_same('int', find_row($stg['rows'], '2026-01-17T10:00:00.000000000Z', 'count', ['host' => 'm'])['type']);
    t_same('alpha', find_row($stg['rows'], '2026-01-17T10:00:00.000000000Z', 'label', ['host' => 'm'])['value']);

    $job = jassert($app->postJson('rebuild.activate', ['id' => $job['id']]));
    t_same('activated', $job['status']);
    $job = jassert($app->postJson('rebuild.delete-source', ['id' => $job['id'], 'confirm_name' => 'rebuild_multi']));
    t_same('done', $job['status']);

    // Empty conversion map = copy all fields unchanged and restore the old name.
    $copy = jassert($app->postJson('rebuild.start', array_merge($base, [
        'source_measurement' => 'rebuild_multi_stg', 'staging_measurement' => 'rebuild_multi', 'conversions' => [],
    ])));
    t_same([], $copy['conversions']);
    t_same(0, $copy['conversion_count']);
    $steps = 0;
    while ($copy['status'] === 'running' && $steps < 10) {
        $copy = jassert($app->postJson('rebuild.step', ['id' => $copy['id']]));
        $steps++;
    }
    t_same('verified', $copy['status'], 'pure-copy rebuild failed: ' . ($copy['error'] ?? ''));
    t_same(0, $copy['converted_rows']);
    $copy = jassert($app->postJson('rebuild.activate', ['id' => $copy['id']]));
    $copy = jassert($app->postJson('rebuild.delete-source', ['id' => $copy['id'], 'confirm_name' => 'rebuild_multi_stg']));
    t_same('done', $copy['status']);
    $renamed = jassert($app->getJson('data', array_merge($range, ['measurement' => 'rebuild_multi'])));
    t_same(6, $renamed['count']);
    t_same('float', find_row($renamed['rows'], '2026-01-17T10:00:00.000000000Z', 'temp', ['host' => 'm'])['type']);
    t_same(0, jassert($app->getJson('data', array_merge($range, ['measurement' => 'rebuild_multi_stg'])))['count']);
});

TestRunner::test('Delete measurement requires exact confirmation and removes all points', function () use ($app, $S): void {
    $rows = [
        ['time' => '2026-01-18T10:00:00Z', 'measurement' => 'delete_me', 'field' => 'temp', 'value' => 21.5, 'type' => 'float', 'tags' => ['host' => 'd']],
        ['time' => '2026-01-18T10:00:00Z', 'measurement' => 'delete_me', 'field' => 'count', 'value' => 7, 'type' => 'int', 'tags' => ['host' => 'd']],
        ['time' => '2026-01-18T11:00:00Z', 'measurement' => 'delete_me', 'field' => 'temp', 'value' => 22.5, 'type' => 'float', 'tags' => ['host' => 'd']],
        ['time' => '2026-01-18T11:00:00Z', 'measurement' => 'delete_me', 'field' => 'count', 'value' => 8, 'type' => 'int', 'tags' => ['host' => 'd']],
    ];
    $imp = jassert($app->postJson('preview', [
        'connection_id' => $S->connId, 'bucket' => 'metrics', 'org' => 'test-org', 'kind' => 'import',
        'format' => 'json', 'data' => json_encode($rows),
    ]));
    jassert($app->postJson('preview.apply', ['id' => $imp['id']]));
    $range = ['bucket' => 'metrics', 'start' => '2026-01-18T09:00:00Z', 'stop' => '2026-01-18T13:00:00Z', 'org' => 'test-org', 'limit' => 500];
    t_same(4, jassert($app->getJson('data', array_merge($range, ['measurement' => 'delete_me'])))['count']);
    $payload = ['connection_id' => $S->connId, 'org' => 'test-org', 'bucket' => 'metrics',
        'measurement' => 'delete_me', 'confirm_name' => 'delete_me_typo'];
    $bad = $app->postJson('measurement.delete', $payload);
    t_same(422, $bad['status']);
    t_contains('Bekräftelsen måste exakt matcha measurementens namn.', (string)($bad['json']['error'] ?? ''));
    t_same(4, jassert($app->getJson('data', array_merge($range, ['measurement' => 'delete_me'])))['count']);
    $ok = jassert($app->postJson('measurement.delete', array_merge($payload, ['confirm_name' => 'delete_me'])));
    t_same(true, $ok['ok']);
    t_same('delete_me', $ok['measurement']);
    t_same(0, jassert($app->getJson('data', array_merge($range, ['measurement' => 'delete_me'])))['count']);
    $again = $app->postJson('measurement.delete', array_merge($payload, ['confirm_name' => 'delete_me']));
    t_same(404, $again['status']);
    $anon = new HttpClient($S->appBase, $S->tmp . '/anon-delete-measurement.cookies');
    $anon->csrf = jassert($anon->getJson('session'))['csrf'];
    t_same(401, $anon->postJson('measurement.delete', array_merge($payload, ['confirm_name' => 'delete_me']))['status']);
});

// Print server logs on failure before cleanup.
if (TestRunner::$failed > 0) {
    echo "\n--- app.log (tail) ---\n" . substr((string)@file_get_contents($appLog), -6000) . "\n";
    echo "\n--- mock.log (tail) ---\n" . substr((string)@file_get_contents($mockLog), -4000) . "\n";
}

foreach ([$mockProc, $appProc] as $proc) {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        @proc_close($proc);
    }
}
foreach ([$mockPipes, $appPipes] as $pipes) {
    foreach ($pipes as $p) {
        if (is_resource($p)) {
            @fclose($p);
        }
    }
}
t_rmdir_recursive($tmp);
TestRunner::summary();
