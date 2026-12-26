<?php
declare(strict_types=1);

/**
 * Minimal stateful mock of the InfluxDB 2 HTTP API used by the integration
 * tests. It intentionally understands only the Flux shapes this application
 * generates. Data is stored in a JSON file between built-in server requests.
 */

$dataFile = getenv('MOCK_INFLUX_DATA');
if (!is_string($dataFile) || $dataFile === '') {
    http_response_code(500);
    echo 'MOCK_INFLUX_DATA is not set';
    exit;
}

function mock_load(): array
{
    global $dataFile;
    $raw = file_get_contents($dataFile);
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('Mock dataset is invalid JSON.');
    }
    return $data;
}

function mock_save(array $data): void
{
    global $dataFile;
    file_put_contents($dataFile, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), LOCK_EX);
}

function mock_json(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function mock_fail(int $status, string $message): never
{
    mock_json(['code' => 'invalid', 'message' => $message], $status);
}

function mock_auth_header(): string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower($k) === 'authorization') {
                $h = $v;
            }
        }
    }
    return (string)$h;
}

function mock_require_auth(array $data): void
{
    if (mock_auth_header() !== 'Token ' . $data['token']) {
        mock_json(['code' => 'unauthorized', 'message' => 'unauthorized access'], 401);
    }
}

function mock_org(array $data, ?string $name = null): array
{
    $name = $name ?? (string)($_GET['org'] ?? '');
    foreach ($data['orgs'] as $o) {
        if ($o['name'] === $name || $o['id'] === $name) {
            return $o;
        }
    }
    mock_fail(404, 'organization "' . $name . '" not found');
}

function mock_bucket(array $data, string $name, ?array $org = null): array
{
    foreach ($data['buckets'] as $b) {
        if ($b['name'] === $name) {
            if ($org !== null && ($b['orgID'] ?? '') !== $org['id']) {
                mock_fail(404, 'bucket "' . $name . '" not found in organization');
            }
            return $b;
        }
    }
    mock_fail(404, 'bucket "' . $name . '" not found');
}

function mock_flux_string(string $encoded): string
{
    $v = json_decode('"' . $encoded . '"');
    return is_string($v) ? $v : $encoded;
}

function mock_flux_arg(string $flux, string $name): ?string
{
    if (preg_match('/\b' . preg_quote($name, '/') . '\s*:\s*"((?:\\\\.|[^"\\\\])*)"/s', $flux, $m)) {
        return mock_flux_string($m[1]);
    }
    return null;
}

function mock_rfc_ns(string $value): int
{
    if (!preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?Z$/', $value, $m)) {
        throw new RuntimeException('Bad mock RFC3339 time: ' . $value);
    }
    $dt = new DateTimeImmutable($m[1] . 'T' . $m[2] . '+00:00');
    return $dt->getTimestamp() * 1_000_000_000 + (int)str_pad($m[3] ?? '', 9, '0');
}

function mock_ns_rfc(int $ns): string
{
    $sec = intdiv($ns, 1_000_000_000);
    $frac = $ns % 1_000_000_000;
    if ($frac < 0) {
        $frac += 1_000_000_000;
        $sec--;
    }
    return gmdate('Y-m-d\TH:i:s', $sec) . '.' . str_pad((string)$frac, 9, '0', STR_PAD_LEFT) . 'Z';
}

function mock_flux_value_type(string $type): string
{
    return match ($type) {
        'float' => 'double',
        'int' => 'long',
        'uint' => 'unsignedLong',
        'bool' => 'boolean',
        default => 'string',
    };
}

function mock_csv_value(mixed $value, string $type): string
{
    if ($type === 'bool') {
        return ($value === true || $value === 'true' || $value === '1' || $value === 1) ? 'true' : 'false';
    }
    if ($type === 'float') {
        $v = json_encode((float)$value, JSON_PRESERVE_ZERO_FRACTION);
        return $v === false ? (string)$value : $v;
    }
    return (string)$value;
}

function mock_tag_entries(array $tags): array
{
    ksort($tags, SORT_STRING);
    return $tags;
}

function mock_annotated_csv(array $records, bool $desc, int $limit): string
{
    if ($records === []) {
        return '';
    }
    usort($records, function (array $a, array $b) use ($desc): int {
        $c = strcmp($a['time'], $b['time']);
        if ($c === 0) {
            $c = strcmp($a['measurement'] . $a['field'] . json_encode($a['tags']), $b['measurement'] . $b['field'] . json_encode($b['tags']));
        }
        return $desc ? -$c : $c;
    });
    if ($limit > 0) {
        $records = array_slice($records, 0, $limit);
    }
    $groups = [];
    foreach ($records as $r) {
        $groups[$r['field'] . "\x1f" . $r['type']][] = $r;
    }
    $fh = fopen('php://temp', 'w+');
    $table = 0;
    foreach ($groups as $group) {
        $tagKeys = [];
        foreach ($group as $r) {
            foreach (array_keys($r['tags']) as $k) {
                $tagKeys[(string)$k] = true;
            }
        }
        $tagKeys = array_keys($tagKeys);
        sort($tagKeys, SORT_STRING);
        $types = ['string', 'long', 'dateTime:RFC3339Nano', 'string', 'string', mock_flux_value_type($group[0]['type'])];
        foreach ($tagKeys as $_) {
            $types[] = 'string';
        }
        $header = ['', 'result', 'table', '_time', '_measurement', '_field', '_value'];
        foreach ($tagKeys as $k) {
            $header[] = $k;
        }
        fputcsv($fh, array_merge(['#datatype'], $types), ',', '"', '');
        fputcsv($fh, array_merge(['#group'], array_fill(0, count($types), 'false')), ',', '"', '');
        fputcsv($fh, array_merge(['#default', '_result'], array_fill(0, count($types) - 1, '')), ',', '"', '');
        fputcsv($fh, $header, ',', '"', '');
        foreach ($group as $r) {
            $row = ['', '_result', (string)$table, $r['time'], $r['measurement'], $r['field'], mock_csv_value($r['value'], $r['type'])];
            foreach ($tagKeys as $k) {
                $row[] = (string)($r['tags'][$k] ?? '');
            }
            fputcsv($fh, $row, ',', '"', '');
        }
        $table++;
    }
    rewind($fh);
    $csv = stream_get_contents($fh);
    fclose($fh);
    return (string)$csv;
}

function mock_metadata_csv(array $values): string
{
    $fh = fopen('php://temp', 'w+');
    fputcsv($fh, ['#datatype', 'string', 'long', 'string'], ',', '"', '');
    fputcsv($fh, ['#group', 'false', 'false', 'false'], ',', '"', '');
    fputcsv($fh, ['#default', '_result', '', ''], ',', '"', '');
    fputcsv($fh, ['', 'result', 'table', '_value'], ',', '"', '');
    $i = 0;
    foreach ($values as $v) {
        fputcsv($fh, ['', '_result', (string)$i, (string)$v], ',', '"', '');
        $i++;
    }
    rewind($fh);
    $csv = stream_get_contents($fh);
    fclose($fh);
    return (string)$csv;
}

function mock_handle_query(array $data): never
{
    $raw = (string)file_get_contents('php://input');
    $decoded = json_decode($raw, true);
    $flux = (is_array($decoded) && isset($decoded['query']) && is_string($decoded['query'])) ? $decoded['query'] : $raw;
    if (is_array($decoded) && isset($decoded['dialect']) && is_array($decoded['dialect'])) {
        $annotations = $decoded['dialect']['annotations'] ?? [];
        if (!is_array($annotations) || !in_array('datatype', $annotations, true)) {
            mock_fail(400, 'mock expected datatype annotations in dialect');
        }
    }
    $org = mock_org($data);
    $bucketName = mock_flux_arg($flux, 'bucket');
    if ($bucketName === null) {
        mock_fail(400, 'missing bucket');
    }
    $bucket = mock_bucket($data, $bucketName, $org);
    $records = array_values(array_filter($data['records'], fn(array $r): bool => ($r['bucket'] ?? 'metrics') === $bucket['name']));

    if (str_contains($flux, 'schema.measurementFieldKeys')) {
        $measurement = mock_flux_arg($flux, 'measurement');
        $values = [];
        foreach ($records as $r) {
            if ($r['measurement'] === $measurement) {
                $values[$r['field']] = true;
            }
        }
        $values = array_keys($values);
        sort($values);
        header('Content-Type: text/csv');
        echo mock_metadata_csv($values);
        exit;
    }
    if (str_contains($flux, 'schema.measurementTagValues')) {
        $measurement = mock_flux_arg($flux, 'measurement');
        $tag = mock_flux_arg($flux, 'tag');
        $values = [];
        foreach ($records as $r) {
            if ($r['measurement'] === $measurement && isset($r['tags'][$tag])) {
                $values[(string)$r['tags'][$tag]] = true;
            }
        }
        $values = array_keys($values);
        sort($values);
        header('Content-Type: text/csv');
        echo mock_metadata_csv($values);
        exit;
    }
    if (str_contains($flux, 'schema.measurementTagKeys')) {
        $measurement = mock_flux_arg($flux, 'measurement');
        $values = [];
        foreach ($records as $r) {
            if ($r['measurement'] === $measurement) {
                foreach (array_keys($r['tags']) as $k) {
                    $values[(string)$k] = true;
                }
            }
        }
        $values = array_keys($values);
        sort($values);
        header('Content-Type: text/csv');
        echo mock_metadata_csv($values);
        exit;
    }
    if (str_contains($flux, 'schema.measurements')) {
        $values = [];
        foreach ($records as $r) {
            $values[$r['measurement']] = true;
        }
        $values = array_keys($values);
        sort($values);
        header('Content-Type: text/csv');
        echo mock_metadata_csv($values);
        exit;
    }

    // A regular data or point-lookup query.
    $measurementConds = [];
    if (preg_match_all('/r\._measurement\s*==\s*"((?:\\\\.|[^"\\\\])*)"/', $flux, $m)) {
        foreach ($m[1] as $x) {
            $measurementConds[] = mock_flux_string($x);
        }
    }
    $fieldConds = [];
    if (preg_match_all('/r\._field\s*==\s*"((?:\\\\.|[^"\\\\])*)"/', $flux, $m)) {
        foreach ($m[1] as $x) {
            $fieldConds[] = mock_flux_string($x);
        }
    }
    $tagConds = [];
    if (preg_match_all('/r\["((?:\\\\.|[^"\\\\])*)"\]\s*==\s*"((?:\\\\.|[^"\\\\])*)"/', $flux, $m, PREG_SET_ORDER)) {
        foreach ($m as $pair) {
            $tagConds[] = [mock_flux_string($pair[1]), mock_flux_string($pair[2])];
        }
    }
    $exactTimes = [];
    if (preg_match_all('/r\["_time"\]\s*==\s*time\(v:\s*"((?:\\\\.|[^"\\\\])*)"\)/', $flux, $m)) {
        foreach ($m[1] as $x) {
            $exactTimes[] = mock_flux_string($x);
        }
    }
    $valueCond = null;
    if (preg_match('/string\(v:\s*r\._value\)\s*==\s*"((?:\\\\.|[^"\\\\])*)"/', $flux, $m)) {
        $valueCond = mock_flux_string($m[1]);
    }
    $startNs = null;
    $stopNs = null;
    if (preg_match('/range\(\s*start:\s*time\(v:\s*"((?:\\\\.|[^"\\\\])*)"\)\s*,\s*stop:\s*time\(v:\s*"((?:\\\\.|[^"\\\\])*)"\)\s*\)/', $flux, $m)) {
        $startNs = mock_rfc_ns(mock_flux_string($m[1]));
        $stopNs = mock_rfc_ns(mock_flux_string($m[2]));
    }
    $limit = 0;
    if (preg_match('/limit\(n:\s*(\d+)\)/', $flux, $m)) {
        $limit = (int)$m[1];
    }
    $desc = str_contains($flux, 'desc: true');

    $filtered = [];
    foreach ($records as $r) {
        if ($measurementConds !== [] && !in_array($r['measurement'], $measurementConds, true)) {
            continue;
        }
        if ($fieldConds !== [] && !in_array($r['field'], $fieldConds, true)) {
            continue;
        }
        $ok = true;
        foreach ($tagConds as [$k, $v]) {
            if (!isset($r['tags'][$k]) || (string)$r['tags'][$k] !== $v) {
                $ok = false;
                break;
            }
        }
        if (!$ok) {
            continue;
        }
        if ($valueCond !== null) {
            $s = match ($r['type']) {
                'bool' => $r['value'] ? 'true' : 'false',
                'float' => (string)(float)$r['value'],
                default => (string)$r['value'],
            };
            if ($s !== $valueCond) {
                continue;
            }
        }
        $ns = mock_rfc_ns($r['time']);
        if ($startNs !== null && ($ns < $startNs || $ns >= $stopNs)) {
            continue;
        }
        if ($exactTimes !== [] && !in_array($r['time'], $exactTimes, true)) {
            continue;
        }
        $filtered[] = $r;
    }
    header('Content-Type: text/csv');
    echo mock_annotated_csv($filtered, $desc, $limit);
    exit;
}

function mock_unescape(string $s): string
{
    $out = '';
    $n = strlen($s);
    for ($i = 0; $i < $n; $i++) {
        $c = $s[$i];
        if ($c === '\\' && $i + 1 < $n) {
            $next = $s[++$i];
            $out .= match ($next) { 'n' => "\n", 'r' => "\r", 't' => "\t", default => $next };
        } else {
            $out .= $c;
        }
    }
    return $out;
}

/** Split on a delimiter unless escaped or inside double quotes. */
function mock_split(string $s, string $delim): array
{
    $out = [];
    $cur = '';
    $quoted = false;
    $n = strlen($s);
    for ($i = 0; $i < $n; $i++) {
        $c = $s[$i];
        if ($c === '\\' && $i + 1 < $n) {
            $cur .= $c . $s[++$i];
            continue;
        }
        if ($c === '"') {
            $quoted = !$quoted;
            $cur .= $c;
            continue;
        }
        if ($c === $delim && !$quoted) {
            $out[] = $cur;
            $cur = '';
            continue;
        }
        $cur .= $c;
    }
    if ($cur !== '' || $out !== []) {
        $out[] = $cur;
    }
    return $out;
}

function mock_split_keyval(string $s): array
{
    $n = strlen($s);
    $quoted = false;
    for ($i = 0; $i < $n; $i++) {
        $c = $s[$i];
        if ($c === '\\') {
            $i++;
            continue;
        }
        if ($c === '"') {
            $quoted = !$quoted;
            continue;
        }
        if ($c === '=' && !$quoted) {
            return [substr($s, 0, $i), substr($s, $i + 1)];
        }
    }
    throw new RuntimeException('Missing = in line protocol segment: ' . $s);
}

/** Split line protocol into [measurement+tags, fields, timestamp], respecting escaped spaces. */
function mock_line_parts(string $line): array
{
    $parts = [];
    $cur = '';
    $quoted = false;
    $n = strlen($line);
    for ($i = 0; $i < $n; $i++) {
        $c = $line[$i];
        if ($c === '\\' && $i + 1 < $n) {
            $cur .= $c . $line[++$i];
            continue;
        }
        if ($c === '"') {
            $quoted = !$quoted;
            $cur .= $c;
            continue;
        }
        if ($c === ' ' && !$quoted) {
            if ($cur !== '') {
                $parts[] = $cur;
                $cur = '';
            }
            continue;
        }
        $cur .= $c;
    }
    if ($cur !== '') {
        $parts[] = $cur;
    }
    if (count($parts) !== 3) {
        throw new RuntimeException('Line protocol must have 3 space-separated parts (got ' . count($parts)
            . ', length ' . strlen($line) . ', hex ' . bin2hex($line)
            . ', parts ' . json_encode($parts) . ', php ' . PHP_VERSION . '): ' . $line);
    }
    return $parts;
}

function mock_handle_write(array $data): never
{
    $org = mock_org($data);
    $bucket = mock_bucket($data, (string)($_GET['bucket'] ?? ''), $org);
    $body = (string)file_get_contents('php://input');
    $lines = preg_split('/\r?\n/', trim($body));
    $records = $data['records'];
    foreach ($lines as $line) {
        if ($line === '') {
            continue;
        }
        try {
            [$keyPart, $fieldPart, $tsPart] = mock_line_parts($line);
            $keySegs = mock_split($keyPart, ',');
            $measurement = mock_unescape(array_shift($keySegs));
            $tags = [];
            foreach ($keySegs as $seg) {
                [$k, $v] = mock_split_keyval($seg);
                $tags[mock_unescape($k)] = mock_unescape($v);
            }
            ksort($tags, SORT_STRING);
            if (!preg_match('/^-?\d+$/', $tsPart)) {
                throw new RuntimeException('Invalid timestamp');
            }
            $time = mock_ns_rfc((int)$tsPart);
            $fields = [];
            foreach (mock_split($fieldPart, ',') as $seg) {
                [$k, $vraw] = mock_split_keyval($seg);
                $fieldKey = mock_unescape($k);
                if (str_starts_with($vraw, '"') && str_ends_with($vraw, '"')) {
                    $value = mock_unescape(substr($vraw, 1, -1));
                    $type = 'string';
                } elseif (str_ends_with($vraw, 'i')) {
                    $value = (int)substr($vraw, 0, -1);
                    $type = 'int';
                } elseif (str_ends_with($vraw, 'u')) {
                    $s = substr($vraw, 0, -1);
                    $value = (strlen($s) < 19) ? (int)$s : $s;
                    $type = 'uint';
                } elseif ($vraw === 'true' || $vraw === 'false') {
                    $value = $vraw === 'true';
                    $type = 'bool';
                } else {
                    $value = (float)$vraw;
                    $type = 'float';
                }
                $fields[$fieldKey] = ['value' => $value, 'type' => $type];
            }
        } catch (Throwable $e) {
            mock_fail(400, 'unable to parse points: ' . $e->getMessage());
        }
        foreach ($fields as $fieldKey => $f) {
            $replaced = false;
            foreach ($records as $i => $r) {
                $sameTags = mock_tag_entries($r['tags']) === $tags;
                if (($r['bucket'] ?? 'metrics') === $bucket['name'] && $r['measurement'] === $measurement && $r['field'] === $fieldKey && $r['time'] === $time && $sameTags) {
                    $records[$i]['value'] = $f['value'];
                    $records[$i]['type'] = $f['type'];
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $records[] = [
                    'bucket' => $bucket['name'], 'time' => $time, 'measurement' => $measurement,
                    'field' => $fieldKey, 'value' => $f['value'], 'type' => $f['type'], 'tags' => $tags,
                ];
            }
        }
    }
    $data['records'] = $records;
    mock_save($data);
    http_response_code(204);
    exit;
}

function mock_handle_delete(array $data): never
{
    $org = mock_org($data);
    $bucket = mock_bucket($data, (string)($_GET['bucket'] ?? ''), $org);
    $b = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($b) || !isset($b['start'], $b['stop'], $b['predicate'])) {
        mock_fail(400, 'invalid delete request');
    }
    $startNs = mock_rfc_ns((string)$b['start']);
    $stopNs = mock_rfc_ns((string)$b['stop']);
    $predicate = (string)$b['predicate'];
    $conds = [];
    $offset = 0;
    while ($offset < strlen($predicate)) {
        if (!preg_match('/^\s*(?:"((?:\\\\.|[^"\\\\])*)"|([A-Za-z_][A-Za-z0-9_]*))\s*=\s*"((?:\\\\.|[^"\\\\])*)"\s*(?:AND\s+|$)/i', substr($predicate, $offset), $m)) {
            mock_fail(400, 'cannot parse predicate: ' . $predicate);
        }
        $key = $m[1] !== '' ? mock_flux_string($m[1]) : $m[2];
        $conds[] = [$key, mock_flux_string($m[3])];
        $offset += strlen($m[0]);
    }
    $kept = [];
    $removed = 0;
    foreach ($data['records'] as $r) {
        if (($r['bucket'] ?? 'metrics') !== $bucket['name']) {
            $kept[] = $r;
            continue;
        }
        $match = true;
        foreach ($conds as [$k, $v]) {
            if ($k === '_measurement') {
                if ($r['measurement'] !== $v) {
                    $match = false;
                }
            } elseif (!isset($r['tags'][$k]) || (string)$r['tags'][$k] !== $v) {
                $match = false;
            }
        }
        $ns = mock_rfc_ns($r['time']);
        if ($match && $ns >= $startNs && $ns < $stopNs) {
            $removed++;
            continue;
        }
        $kept[] = $r;
    }
    $data['records'] = $kept;
    mock_save($data);
    http_response_code(204);
    exit;
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$data = mock_load();

try {
    if ($path === '/health' && $method === 'GET') {
        mock_json(['status' => 'pass', 'message' => 'ready for queries and writes', 'version' => '2.7.0-mock']);
    }
    if ($path === '/api/v2/orgs' && $method === 'GET') {
        mock_require_auth($data);
        mock_json(['orgs' => $data['orgs'], 'links' => []]);
    }
    if ($path === '/api/v2/buckets' && $method === 'GET') {
        mock_require_auth($data);
        $org = mock_org($data);
        $buckets = array_values(array_filter($data['buckets'], fn(array $b): bool => ($b['orgID'] ?? '') === $org['id']));
        $offset = (int)($_GET['offset'] ?? 0);
        $limit = (int)($_GET['limit'] ?? 100);
        $buckets = array_slice($buckets, $offset, $limit);
        mock_json(['buckets' => $buckets, 'links' => []]);
    }
    if ($path === '/api/v2/query' && $method === 'POST') {
        mock_require_auth($data);
        mock_handle_query($data);
    }
    if ($path === '/api/v2/write' && $method === 'POST') {
        mock_require_auth($data);
        mock_handle_write($data);
    }
    if ($path === '/api/v2/delete' && $method === 'POST') {
        mock_require_auth($data);
        mock_handle_delete($data);
    }
    mock_fail(404, 'unknown mock endpoint ' . $method . ' ' . $path);
} catch (Throwable $e) {
    mock_fail(500, 'mock error: ' . $e->getMessage());
}
