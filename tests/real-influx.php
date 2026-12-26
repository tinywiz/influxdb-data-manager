<?php
declare(strict_types=1);

/**
 * Opt-in end-to-end data test against a real InfluxDB 2.x instance.
 *
 * Required environment:
 *   INFLUX_TEST_URL, INFLUX_TEST_TOKEN, INFLUX_TEST_ORG
 *
 * The CI workflow starts an influxdb:2.7 service container for this test.
 * It creates uniquely named buckets and removes them afterwards.
 */

require __DIR__ . '/testlib.php';

$baseUrl = getenv('INFLUX_TEST_URL') ?: '';
$token = getenv('INFLUX_TEST_TOKEN') ?: '';
$org = getenv('INFLUX_TEST_ORG') ?: '';
if ($baseUrl === '' || $token === '' || $org === '') {
    fwrite(STDERR, "Set INFLUX_TEST_URL, INFLUX_TEST_TOKEN and INFLUX_TEST_ORG to run this test.\n");
    exit(2);
}

$tmp = sys_get_temp_dir() . '/idm-real-' . bin2hex(random_bytes(5));
mkdir($tmp, 0770, true);
putenv('APP_DATA_DIR=' . $tmp . '/appdata');
putenv('APP_KEY=real-influx-integration-key-0123456789');
putenv('APP_DISABLE_LEGACY_IMPORT=true');
putenv('APP_TIMEZONE=UTC');
require __DIR__ . '/../src/bootstrap.php';
Legacy::importIfNeeded();
Auth::boot();

function real_api(string $baseUrl, string $token, string $method, string $path, ?array $body = null): array
{
    $ch = curl_init(rtrim($baseUrl, '/') . $path);
    $headers = ['Authorization: Token ' . $token, 'Accept: application/json'];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $response = curl_exec($ch);
    if ($response === false) {
        $err = curl_error($ch);
        throw new RuntimeException('Influx API request failed: ' . $err);
    }
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$status, json_decode((string)$response, true), (string)$response];
}

function real_find_row(array $rows, string $time, string $field, array $tags = []): ?array
{
    foreach ($rows as $r) {
        if ($r['time'] !== $time || $r['field'] !== $field) {
            continue;
        }
        $ok = true;
        foreach ($tags as $k => $v) {
            if (($r['tags'][$k] ?? null) !== $v) {
                $ok = false;
                break;
            }
        }
        if ($ok) {
            return $r;
        }
    }
    return null;
}

function real_row_sel(array $row): array
{
    return ['time' => $row['time'], 'measurement' => $row['measurement'], 'tags' => $row['tags'], 'field' => $row['field']];
}

$createdBuckets = [];
register_shutdown_function(function () use (&$createdBuckets, $baseUrl, $token, $tmp): void {
    foreach ($createdBuckets as $id) {
        try {
            real_api($baseUrl, $token, 'DELETE', '/api/v2/buckets/' . rawurlencode($id));
        } catch (Throwable) {
            // best effort cleanup
        }
    }
    t_rmdir_recursive($tmp);
});

$client = new InfluxClient($baseUrl, $org, $token);
$orgs = $client->organizations();
$orgId = null;
foreach ($orgs as $o) {
    if ($o['name'] === $org) {
        $orgId = $o['id'];
    }
}
if ($orgId === null) {
    throw new RuntimeException('Test organization not found in InfluxDB: ' . $org);
}

$suffix = bin2hex(random_bytes(3));
$bucket = 'idm_test_' . $suffix;
$backupBucket = 'idm_test_' . $suffix . '_copy';
foreach ([$bucket, $backupBucket] as $name) {
    [$status, $j, $raw] = real_api($baseUrl, $token, 'POST', '/api/v2/buckets', [
        'orgID' => $orgId, 'name' => $name, 'description' => 'Automated InfluxDB Data Manager test', 'retentionRules' => [],
    ]);
    if ($status < 200 || $status >= 300 || !isset($j['id'])) {
        throw new RuntimeException('Could not create test bucket ' . $name . ': ' . $status . ' ' . $raw);
    }
    $createdBuckets[] = $j['id'];
}

// Dynamic relative timestamps keep the test date-independent.
$hour = intdiv(time(), 3600) * 3600;
$t10 = ns_to_rfc3339(($hour - 24 * 3600) * 1_000_000_000);
$t11 = ns_to_rfc3339(($hour - 23 * 3600) * 1_000_000_000);
$t12 = ns_to_rfc3339(($hour - 22 * 3600) * 1_000_000_000);
$timeMap = [
    '2026-01-15T10:00:00.000000000Z' => $t10,
    '2026-01-15T11:00:00.000000000Z' => $t11,
    '2026-01-15T12:00:00.000000000Z' => $t12,
];
$rangeStart = ns_to_rfc3339(($hour - 25 * 3600) * 1_000_000_000);
$rangeStop = ns_to_rfc3339(($hour - 21 * 3600) * 1_000_000_000);

$fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/influx.json'), true);
$points = [];
foreach ($fixture['records'] as $r) {
    if ($r['bucket'] !== 'metrics') {
        continue;
    }
    $time = $timeMap[$r['time']] ?? $r['time'];
    $key = $time . '|' . $r['measurement'] . '|' . json_encode($r['tags']);
    if (!isset($points[$key])) {
        $points[$key] = ['time' => $time, 'measurement' => $r['measurement'], 'tags' => $r['tags'], 'fields' => []];
    }
    $points[$key]['fields'][] = ['field' => $r['field'], 'value' => $r['value'], 'type' => $r['type']];
}
$lines = [];
foreach ($points as $p) {
    $lines[] = line_protocol_point($p['measurement'], $p['tags'], $p['fields'], rfc3339_to_ns($p['time']));
}
$client->write($bucket, $lines, $org);

Auth::createUser('realtest', 'Real-test-password-123', 'admin');
$userId = 1;
$connId = ConnectionService::save(['name' => 'Real Influx', 'url' => $baseUrl, 'org' => $org, 'token' => $token]);
$query = new QueryService($client);
$baseInput = ['connection_id' => $connId, 'bucket' => $bucket, 'org' => $org];
$dataFilters = ['bucket' => $bucket, 'measurement' => 'temperature', 'field' => '', 'tags' => [], 'value' => '', 'start' => $rangeStart, 'stop' => $rangeStop, 'org' => $org];

TestRunner::$suite = 'REAL INFLUX';
echo "REAL INFLUX TESTS\n";

TestRunner::test('Metadata queries against a real InfluxDB', function () use ($query, $bucket): void {
    $m = $query->measurements($bucket, '-365d');
    foreach (['devices', 'energy', 'temperature'] as $name) {
        t_true(in_array($name, $m, true), 'measurement ' . $name . ' missing: ' . json_encode($m));
    }
    $f = $query->fieldKeys($bucket, 'temperature', '-365d');
    t_true(in_array('value', $f, true) && in_array('humidity', $f, true), 'fields ' . json_encode($f));
    $tk = $query->tagKeys($bucket, 'temperature', '-365d');
    t_true(in_array('host', $tk, true) && in_array('room', $tk, true), 'tag keys ' . json_encode($tk));
    $tv = $query->tagValues($bucket, 'temperature', 'host', '-365d');
    t_true(in_array('a', $tv, true) && in_array('b', $tv, true), 'tag values ' . json_encode($tv));
});

TestRunner::test('Read queries cover mixed value types and global limit', function () use ($query, $dataFilters): void {
    $r = $query->queryData($dataFilters, 500);
    t_same(6, count($r['rows']));
    t_same(false, $r['has_more']);
    // Find by type/host rather than a fixed time: the fixture time is dynamic.
    $found = null;
    foreach ($r['rows'] as $x) {
        if ($x['field'] === 'value' && ($x['tags']['host'] ?? '') === 'a' && $x['value'] === 21.5) {
            $found = $x;
        }
    }
    t_true($found !== null);
    t_same('float', $found['type']);
    $devices = $query->queryData(array_merge($dataFilters, ['measurement' => 'devices']), 500);
    t_same(7, count($devices['rows']));
    $types = array_values(array_unique(array_column($devices['rows'], 'type')));
    sort($types);
    t_same(['bool', 'float', 'string', 'uint'], $types);
    $limited = $query->queryData($dataFilters, 2);
    t_same(2, count($limited['rows']));
    t_same(true, $limited['has_more']);
    $filtered = $query->queryData(array_merge($dataFilters, ['field' => 'value', 'tags' => ['host' => 'a']]), 500);
    t_same(2, count($filtered['rows']));
    $byValue = $query->queryData(array_merge($dataFilters, ['field' => 'value', 'value' => '21.5']), 500);
    t_same(1, count($byValue['rows']));
    t_same(21.5, $byValue['rows'][0]['value']);
});

TestRunner::test('Fetching all fields of a mixed-type point works', function () use ($query, $dataFilters): void {
    $d = $query->queryData(array_merge($dataFilters, ['measurement' => 'devices', 'field' => 'active', 'tags' => ['device' => 'd1']]), 500);
    t_same(1, count($d['rows']));
    $point = $d['rows'][0];
    $found = $query->fetchPoints($dataFilters['bucket'], [['time' => $point['time'], 'measurement' => $point['measurement'], 'tags' => $point['tags']]], true, $dataFilters['org']);
    t_same(1, count($found));
    $p = array_values($found)[0];
    t_same(4, count($p['fields']));
    t_same(true, $p['fields']['active']['value']);
    t_same('uint', $p['fields']['count']['type']);
    t_same('alpha', $p['fields']['label']['value']);
});

TestRunner::test('Real write: transform preview and apply preserve sibling fields', function () use ($query, $dataFilters, $baseInput, $userId): void {
    $d = $query->queryData(array_merge($dataFilters, ['field' => 'value', 'tags' => ['host' => 'a']]), 500);
    $target = null;
    foreach ($d['rows'] as $x) {
        if ($x['value'] === 21.5) {
            $target = $x;
        }
    }
    t_true($target !== null);
    $p = OperationService::preview(array_merge($baseInput, [
        'kind' => 'transform', 'selection' => [real_row_sel($target)],
        'params' => ['operation' => 'multiply', 'operand' => '2', 'target_type' => ''],
    ]), $userId);
    t_same(true, $p['apply_allowed']);
    t_same(21.5, $p['changes'][0]['before']);
    t_same(43.0, $p['changes'][0]['after']);
    $a = OperationService::apply($p['id'], $userId);
    t_same(true, $a['ok']);
    $after = $query->queryData(array_merge($dataFilters, ['field' => 'value']), 500);
    t_true(real_find_row($after['rows'], $target['time'], 'value', ['host' => 'a'])['value'] === 43.0);
    $hum = $query->queryData(array_merge($dataFilters, ['field' => 'humidity']), 500);
    t_true(real_find_row($hum['rows'], $target['time'], 'humidity', ['host' => 'a'])['value'] === 40.0);
});

TestRunner::test('Real write: convert type, move timestamp, move measurement', function () use ($query, $dataFilters, $baseInput, $userId): void {
    $energy = $query->queryData(array_merge($dataFilters, ['measurement' => 'energy', 'field' => 'counter']), 500);
    $row = real_find_row($energy['rows'], $energy['rows'][0]['time'], 'counter');
    $target = null;
    foreach ($energy['rows'] as $x) {
        if ($x['value'] === 100 && $x['tags']['device'] === 'meter1') {
            $target = $x;
        }
    }
    t_true($target !== null);
    $p = OperationService::preview(array_merge($baseInput, [
        'kind' => 'transform', 'selection' => [real_row_sel($target)],
        'params' => ['operation' => 'convert', 'operand' => '', 'target_type' => 'float'],
    ]), $userId);
    t_same(true, $p['apply_allowed']);
    t_same('float', $p['changes'][0]['after_type']);
    t_contains('datatyp', strtolower(implode(' ', $p['warnings'])));
    $convertApply = OperationService::apply($p['id'], $userId);
    $energy = $query->queryData(array_merge($dataFilters, ['measurement' => 'energy', 'field' => 'counter']), 500);
    $converted = real_find_row($energy['rows'], $target['time'], 'counter', ['device' => 'meter1']);
    if ($convertApply['ok']) {
        // Some InfluxDB/shard configurations permit a new type.
        t_same('float', $converted['type']);
        t_true(abs($converted['value'] - 100.0) < 1e-9);
    } else {
        // The common InfluxDB 2 behaviour: field type is established per shard
        // and the write is rejected. The app must report this cleanly.
        t_contains('Skrivningen', $convertApply['message']);
        t_true(count($convertApply['errors']) >= 1);
        t_same('int', $converted['type']);
        t_same(100, $converted['value']);
    }

    $temp = $query->queryData(array_merge($dataFilters, ['field' => '']), 500);
    // Use the later of the two a/kitchen timestamps (the 22.0 value point).
    $movedTime = null;
    foreach ($temp['rows'] as $r) {
        if (($r['tags']['host'] ?? '') === 'a' && $r['value'] === 22.0) {
            $movedTime = $r['time'];
        }
    }
    t_true($movedTime !== null);
    $pointRows = array_values(array_filter($temp['rows'], fn($r) => ($r['tags']['host'] ?? '') === 'a' && $r['time'] === $movedTime));
    t_same(2, count($pointRows));
    $p = OperationService::preview(array_merge($baseInput, [
        'kind' => 'timestamp', 'selection' => array_map('real_row_sel', $pointRows),
        'params' => ['mode' => 'add', 'delta_seconds' => '3600'],
    ]), $userId);
    t_same(true, $p['apply_allowed']);
    $expectedNewTime = ns_to_rfc3339(rfc3339_to_ns($movedTime) + 3600_000_000_000);
    t_same($expectedNewTime, $p['changes'][0]['new_time']);
    t_same(true, OperationService::apply($p['id'], $userId)['ok']);
    $temp = $query->queryData($dataFilters, 1000);
    t_same(null, real_find_row($temp['rows'], $movedTime, 'value', ['host' => 'a']));
    t_true(real_find_row($temp['rows'], $expectedNewTime, 'value', ['host' => 'a'])['value'] === 22.0);

    $hostB = array_values(array_filter($temp['rows'], fn($r) => ($r['tags']['host'] ?? '') === 'b' && ($r['tags']['room'] ?? '') === 'kitchen'));
    t_same(2, count($hostB));
    $p = OperationService::preview(array_merge($baseInput, [
        'kind' => 'measurement', 'selection' => array_map('real_row_sel', $hostB),
        'params' => ['new_measurement' => 'temperature_archive'],
    ]), $userId);
    t_same(true, $p['apply_allowed']);
    t_same(true, OperationService::apply($p['id'], $userId)['ok']);
    $old = $query->queryData(array_merge($dataFilters, ['tags' => ['host' => 'b']]), 500);
    t_same(0, count($old['rows']));
    $new = $query->queryData(array_merge($dataFilters, ['measurement' => 'temperature_archive']), 500);
    t_same(2, count($new['rows']));
});

TestRunner::test('Real write: collision blocks, copy to backup bucket, delete whole point', function () use ($query, $dataFilters, $baseInput, $userId, $bucket, $backupBucket): void {
    $energy = $query->queryData(array_merge($dataFilters, ['measurement' => 'energy', 'field' => 'watts', 'tags' => ['device' => 'meter1']]), 500);
    t_same(2, count($energy['rows']));
    $earlier = $energy['rows'][count($energy['rows']) - 1];
    $p = OperationService::preview(array_merge($baseInput, [
        'kind' => 'timestamp', 'selection' => [real_row_sel($earlier)],
        'params' => ['mode' => 'add', 'delta_seconds' => '3600'],
    ]), $userId);
    t_same(false, $p['apply_allowed']);
    t_contains('finns redan', implode(' ', $p['errors']));

    $devices = $query->queryData(array_merge($dataFilters, ['measurement' => 'devices', 'tags' => ['device' => 'd1']]), 500);
    t_same(4, count($devices['rows']));
    $p = OperationService::preview(array_merge($baseInput, [
        'kind' => 'copy', 'selection' => array_map('real_row_sel', $devices['rows']),
        'params' => ['target_bucket' => $backupBucket, 'target_measurement' => '', 'delta_seconds' => '0'],
    ]), $userId);
    t_same(true, $p['apply_allowed']);
    $a = OperationService::apply($p['id'], $userId);
    t_same(true, $a['ok']);
    t_same(4, $a['fields_written']);
    $backupData = $query->queryData(['bucket' => $backupBucket, 'measurement' => 'devices', 'field' => '', 'tags' => [], 'value' => '', 'start' => $dataFilters['start'], 'stop' => $dataFilters['stop'], 'org' => $dataFilters['org']], 500);
    t_same(4, count($backupData['rows']));
    t_same('alpha', real_find_row($backupData['rows'], $backupData['rows'][0]['time'], 'label')['value']);

    $d2 = $query->queryData(array_merge($dataFilters, ['measurement' => 'devices', 'tags' => ['device' => 'd2']]), 500);
    t_same(3, count($d2['rows']));
    $p = OperationService::preview(array_merge($baseInput, [
        'kind' => 'delete', 'selection' => [real_row_sel($d2['rows'][0])], 'params' => [],
    ]), $userId);
    t_same(1, $p['counts']['points']);
    t_same(3, $p['counts']['fields']);
    $a = OperationService::apply($p['id'], $userId);
    t_same(true, $a['ok']);
    t_same(1, $a['points_deleted']);
    $after = $query->queryData(array_merge($dataFilters, ['measurement' => 'devices', 'tags' => ['device' => 'd2']]), 500);
    t_same(0, count($after['rows']));
});

TestRunner::test('Real write: CSV import and export query round trip', function () use ($query, $dataFilters, $baseInput, $userId, $t12, $bucket): void {
    $csv = "time,measurement,field,value,type,tags\n" .
        $t12 . ",imported,val,9.5,float,\"{\"\"host\"\":\"\"im1\"\"}\"\n" .
        $t12 . ",imported,flag,true,bool,\"{\"\"host\"\":\"\"im1\"\"}\"\n";
    $p = OperationService::preview(array_merge($baseInput, ['kind' => 'import', 'format' => 'csv', 'data' => $csv]), $userId);
    t_same(1, $p['counts']['points']);
    t_same(2, $p['counts']['fields']);
    t_same(true, $p['apply_allowed']);
    $a = OperationService::apply($p['id'], $userId);
    t_same(true, $a['ok']);
    t_same(2, $a['fields_written']);
    $d = $query->queryData(array_merge($dataFilters, ['measurement' => 'imported']), 500);
    t_same(2, count($d['rows']));
    t_same(9.5, real_find_row($d['rows'], $t12, 'val', ['host' => 'im1'])['value']);
    t_same(true, real_find_row($d['rows'], $t12, 'flag', ['host' => 'im1'])['value']);

    $temp = $query->exportToTemp(array_merge($dataFilters, ['measurement' => 'imported']), 1000);
    $records = iterator_to_array(FluxCsv::streamRecords($temp), false);
    fclose($temp);
    t_same(2, count($records));
    t_same(9.5, real_find_row($records, $t12, 'val', ['host' => 'im1'])['value']);
});

TestRunner::test('Real rebuild: staging measurement changes a field type and validates all fields', function () use ($query, $dataFilters, $baseInput, $userId, $t10, $t11, $t12, $client, $org, $bucket): void {
    $lines = [
        line_protocol_point('retype_src', ['host' => 'r1'], [
            ['field' => 'reading', 'value' => '21.5', 'type' => 'string'],
            ['field' => 'note', 'value' => 'one', 'type' => 'string'],
        ], rfc3339_to_ns($t10)),
        line_protocol_point('retype_src', ['host' => 'r1'], [
            ['field' => 'reading', 'value' => '42.0', 'type' => 'string'],
            ['field' => 'note', 'value' => 'two', 'type' => 'string'],
        ], rfc3339_to_ns($t11)),
        line_protocol_point('retype_src', ['host' => 'r1'], [
            ['field' => 'reading', 'value' => '7.25', 'type' => 'string'],
            ['field' => 'note', 'value' => 'three', 'type' => 'string'],
        ], rfc3339_to_ns($t12)),
    ];
    $client->write($bucket, $lines, $org);
    $job = MeasurementRebuildService::start(array_merge($baseInput, [
        'source_measurement' => 'retype_src', 'staging_measurement' => 'retype_src_stg',
        'field' => 'reading', 'target_type' => 'float', 'window_seconds' => 3600,
    ]), $userId);
    t_same('running', $job['status']);
    t_same(3, $job['total_windows']);
    $steps = 0;
    while ($job['status'] === 'running' && $steps < 20) {
        $job = MeasurementRebuildService::step($job['id'], $userId);
        $steps++;
    }
    t_same('verified', $job['status'], 'real rebuild failed: ' . ($job['error'] ?? ''));
    t_same(6, $job['source_rows']);
    t_same(3, $job['converted_rows']);
    $staging = $query->queryData(array_merge($dataFilters, ['measurement' => 'retype_src_stg']), 500);
    t_same(6, count($staging['rows']));
    $reading = real_find_row($staging['rows'], $t11, 'reading', ['host' => 'r1']);
    t_same(42.0, $reading['value']);
    t_same('float', $reading['type']);
    t_same('two', real_find_row($staging['rows'], $t11, 'note', ['host' => 'r1'])['value']);
    $source = $query->queryData(array_merge($dataFilters, ['measurement' => 'retype_src']), 500);
    t_same(6, count($source['rows']));
    t_same('string', real_find_row($source['rows'], $t11, 'reading', ['host' => 'r1'])['type']);

    $job = MeasurementRebuildService::activate($job['id'], $userId);
    t_same('activated', $job['status']);
    $job = MeasurementRebuildService::deleteSource($job['id'], $userId, 'retype_src');
    t_same('done', $job['status']);
    t_same(0, count($query->queryData(array_merge($dataFilters, ['measurement' => 'retype_src']), 500)['rows']));
    t_same(6, count($query->queryData(array_merge($dataFilters, ['measurement' => 'retype_src_stg']), 500)['rows']));

    $client->write($bucket, [
        line_protocol_point('retype_bad', ['host' => 'r2'], [
            ['field' => 'reading', 'value' => 'oops', 'type' => 'string'],
            ['field' => 'note', 'value' => 'keep', 'type' => 'string'],
        ], rfc3339_to_ns($t12)),
    ], $org);
    $bad = MeasurementRebuildService::start(array_merge($baseInput, [
        'source_measurement' => 'retype_bad', 'staging_measurement' => 'retype_bad_stg',
        'field' => 'reading', 'target_type' => 'float', 'window_seconds' => 86400,
    ]), $userId);
    $bad = MeasurementRebuildService::step($bad['id'], $userId);
    t_same('failed', $bad['status']);
    t_contains('Kunde inte konvertera', (string)$bad['error']);
    t_same(2, count($query->queryData(array_merge($dataFilters, ['measurement' => 'retype_bad']), 500)['rows']));
    $bad = MeasurementRebuildService::deleteStaging($bad['id'], $userId);
    t_same('cancelled', $bad['status']);
    t_same(0, count($query->queryData(array_merge($dataFilters, ['measurement' => 'retype_bad_stg']), 500)['rows']));
});

TestRunner::test('Real rebuild: multiple field conversions, pure-copy rename and explicit measurement delete', function () use ($query, $dataFilters, $baseInput, $userId, $t10, $t11, $client, $org, $bucket): void {
    $client->write($bucket, [
        line_protocol_point('multi_src', ['host' => 'm1'], [
            ['field' => 'reading', 'value' => '21.5', 'type' => 'string'],
            ['field' => 'count', 'value' => '7', 'type' => 'string'],
            ['field' => 'label', 'value' => 'alpha', 'type' => 'string'],
        ], rfc3339_to_ns($t10)),
        line_protocol_point('multi_src', ['host' => 'm1'], [
            ['field' => 'reading', 'value' => '22.5', 'type' => 'string'],
            ['field' => 'count', 'value' => '8', 'type' => 'string'],
            ['field' => 'label', 'value' => 'beta', 'type' => 'string'],
        ], rfc3339_to_ns($t11)),
    ], $org);
    $job = MeasurementRebuildService::start(array_merge($baseInput, [
        'source_measurement' => 'multi_src', 'staging_measurement' => 'multi_src_stg',
        'conversions' => ['reading' => 'float', 'count' => 'int'], 'window_seconds' => 86400,
    ]), $userId);
    t_same(['reading' => 'float', 'count' => 'int'], $job['conversions']);
    $forSteps = 0;
    while ($job['status'] === 'running' && $forSteps < 20) {
        $job = MeasurementRebuildService::step($job['id'], $userId);
        $forSteps++;
    }
    t_same('verified', $job['status'], 'real multi rebuild failed: ' . ($job['error'] ?? ''));
    t_same(4, $job['converted_rows']);
    $stg = $query->queryData(array_merge($dataFilters, ['measurement' => 'multi_src_stg']), 500);
    t_same('float', real_find_row($stg['rows'], $t10, 'reading', ['host' => 'm1'])['type']);
    t_same(7, real_find_row($stg['rows'], $t10, 'count', ['host' => 'm1'])['value']);
    t_same('string', real_find_row($stg['rows'], $t10, 'label', ['host' => 'm1'])['type']);
    MeasurementRebuildService::activate($job['id'], $userId);
    MeasurementRebuildService::deleteSource($job['id'], $userId, 'multi_src');

    // An empty conversions map is a validated, unchanged pure copy.
    $copy = MeasurementRebuildService::start(array_merge($baseInput, [
        'source_measurement' => 'multi_src_stg', 'staging_measurement' => 'multi_src',
        'conversions' => [], 'window_seconds' => 86400,
    ]), $userId);
    t_same([], $copy['conversions']);
    $forSteps = 0;
    while ($copy['status'] === 'running' && $forSteps < 20) {
        $copy = MeasurementRebuildService::step($copy['id'], $userId);
        $forSteps++;
    }
    t_same('verified', $copy['status'], 'real pure copy failed: ' . ($copy['error'] ?? ''));
    t_same(0, $copy['converted_rows']);
    MeasurementRebuildService::activate($copy['id'], $userId);
    MeasurementRebuildService::deleteSource($copy['id'], $userId, 'multi_src_stg');
    $restored = $query->queryData(array_merge($dataFilters, ['measurement' => 'multi_src']), 500);
    t_same(6, count($restored['rows']));
    t_same('float', real_find_row($restored['rows'], $t11, 'reading', ['host' => 'm1'])['type']);
    t_same(8, real_find_row($restored['rows'], $t11, 'count', ['host' => 'm1'])['value']);

    $deleted = MeasurementDeleteService::delete(array_merge($baseInput, [
        'measurement' => 'multi_src', 'confirm_name' => 'multi_src',
    ]), $userId);
    t_same(true, $deleted['ok']);
    t_same(0, count($query->queryData(array_merge($dataFilters, ['measurement' => 'multi_src']), 500)['rows']));
    $notFound = false;
    try {
        MeasurementDeleteService::delete(array_merge($baseInput, [
            'measurement' => 'multi_src', 'confirm_name' => 'multi_src',
        ]), $userId);
    } catch (ApiException $e) {
        $notFound = $e->status === 404;
    }
    t_same(true, $notFound);
});

TestRunner::summary();
