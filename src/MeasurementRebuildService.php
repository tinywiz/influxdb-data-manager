<?php
declare(strict_types=1);

/**
 * Guarded measurement rebuild: copy one whole measurement into a staging
 * measurement in the same bucket while changing one or more fields' data types.
 *
 * InfluxDB field types are immutable per measurement/field/shard. A staging
 * measurement starts with fresh schema and can therefore hold the new type.
 * The source measurement is never modified by this service. Work is done one
 * bounded time window per HTTP step and progress is persisted in SQLite.
 */
final class MeasurementRebuildService
{
    // Keep the bounds safely inside our signed 64-bit nanosecond helpers.
    public const QUERY_START = '1677-09-21T00:12:44.000000000Z';
    public const QUERY_STOP = '2262-04-11T23:47:16.854775806Z';
    public const WINDOW_DEFAULT = 604800;
    public const WINDOW_ALLOWED = [3600, 21600, 86400, 604800, 2592000];
    private const MAX_WINDOWS = 10000;
    private const MAX_CONVERSIONS = 50;
    private const LOCK_SECONDS = 300;
    private const DIGEST_ZERO = '0000000000000000000000000000000000000000000000000000000000000000';
    public const STATUSES = ['running', 'failed', 'verified', 'activated', 'done', 'cancelled'];

    /**
     * Accept the new conversions map/list, or the legacy single field payload.
     * An empty map is valid: it copies a measurement unchanged (useful to
     * restore an original measurement name after a verified rebuild).
     *
     * @return array<string,string>
     */
    private static function normaliseConversions(array $input): array
    {
        $map = [];
        $raw = $input['conversions'] ?? null;
        if (is_array($raw)) {
            foreach ($raw as $key => $value) {
                if (is_array($value)) {
                    $field = trim((string)($value['field'] ?? ''));
                    $target = trim((string)($value['target_type'] ?? $value['type'] ?? ''));
                } elseif (is_string($value)) {
                    $field = trim((string)$key);
                    $target = trim($value);
                } else {
                    throw new InvalidArgumentException(t('Ogiltig field-konvertering.'));
                }
                if ($field === '') {
                    throw new InvalidArgumentException(t('Välj field för varje konvertering.'));
                }
                $field = validate_field_key($field);
                if (!in_array($target, ValueTransformer::TYPES, true)) {
                    throw new InvalidArgumentException(t('Välj en giltig måltyp (float, int, uint, bool eller string).'));
                }
                if (isset($map[$field])) {
                    throw new InvalidArgumentException(t('Fieldet "{field}" förekommer flera gånger i konverteringslistan.', ['field' => $field]));
                }
                $map[$field] = $target;
            }
        } elseif ($raw !== null) {
            throw new InvalidArgumentException(t('Ogiltig konverteringslista.'));
        } else {
            $legacyField = trim((string)($input['field'] ?? ''));
            $legacyType = (string)($input['target_type'] ?? '');
            if ($legacyField !== '' || $legacyType !== '') {
                if ($legacyField === '') {
                    throw new InvalidArgumentException(t('Välj field för varje konvertering.'));
                }
                $legacyField = validate_field_key($legacyField);
                if (!in_array($legacyType, ValueTransformer::TYPES, true)) {
                    throw new InvalidArgumentException(t('Välj en giltig måltyp (float, int, uint, bool eller string).'));
                }
                $map[$legacyField] = $legacyType;
            }
        }
        if (count($map) > self::MAX_CONVERSIONS) {
            throw new InvalidArgumentException(t('För många field-konverteringar (max {max}).', ['max' => self::MAX_CONVERSIONS]));
        }
        return $map;
    }

    /** @return array<string,string> */
    private static function jobConversions(array $job): array
    {
        $decoded = json_decode((string)($job['field_map'] ?? ''), true);
        if (!is_array($decoded)) {
            $decoded = [];
        }
        $map = [];
        foreach ($decoded as $field => $type) {
            if (is_string($type) && in_array($type, ValueTransformer::TYPES, true)) {
                $map[(string)$field] = $type;
            }
        }
        if ($map === [] && trim((string)($job['field'] ?? '')) !== ''
            && in_array((string)($job['target_type'] ?? ''), ValueTransformer::TYPES, true)) {
            $map[(string)$job['field']] = (string)$job['target_type'];
        }
        return $map;
    }

    /** @return array<string,mixed> */
    public static function start(array $input, int $userId): array
    {
        $connectionId = isset($input['connection_id']) && $input['connection_id'] !== ''
            ? (int)$input['connection_id']
            : (int)(ConnectionService::activeId($userId) ?? 0);
        if ($connectionId <= 0) {
            throw new InvalidArgumentException(t('Ingen InfluxDB-anslutning är konfigurerad.'));
        }
        $connection = ConnectionService::get($connectionId);
        $client = new InfluxClient((string)$connection['url'], (string)$connection['org'], ConnectionService::tokenFor($connection));
        $org = trim((string)($input['org'] ?? ''));
        $org = $org === '' ? (string)$connection['org'] : validate_org($org);
        $bucket = validate_bucket((string)($input['bucket'] ?? ''));
        $source = validate_measurement((string)($input['source_measurement'] ?? ''), t('Käll-measurement'));
        $staging = validate_measurement((string)($input['staging_measurement'] ?? ''), 'Staging-measurement');
        if ($staging === $source) {
            throw new InvalidArgumentException(t('Staging-measurementen måste ha ett annat namn än källan.'));
        }
        $conversions = self::normaliseConversions($input);
        $field = (string)(array_key_first($conversions) ?? '');
        $targetType = $field === '' ? '' : (string)$conversions[$field];
        $window = (int)($input['window_seconds'] ?? self::WINDOW_DEFAULT);
        if (!in_array($window, self::WINDOW_ALLOWED, true)) {
            throw new InvalidArgumentException(t('Ogiltigt tidsfönster.'));
        }

        $sourceBounds = self::timeBounds($client, $bucket, $source, $org, null);
        if ($sourceBounds === null) {
            throw new InvalidArgumentException(t('Käll-measurementen innehåller inga datapunkter.'));
        }
        foreach ($conversions as $convertField => $_targetType) {
            if (self::timeBounds($client, $bucket, $source, $org, $convertField) === null) {
                throw new InvalidArgumentException(t('Fieldet "') . $convertField . t('" finns inte i käll-measurementen.'));
            }
        }
        if (self::timeBounds($client, $bucket, $staging, $org, null) !== null) {
            throw new ApiException(t('Staging-measurementen "') . $staging . t('" finns redan eller innehåller data. Välj ett annat namn.'), 409);
        }

        [$oldest, $newest] = $sourceBounds;
        $rangeStart = $oldest;
        $rangeEnd = $newest + 1;
        if (!is_int($rangeEnd) || $rangeEnd <= $rangeStart) {
            throw new InvalidArgumentException(t('Källans tidsintervall kunde inte beräknas.'));
        }
        $windowNs = $window * 1_000_000_000;
        $span = $rangeEnd - $rangeStart;
        if (is_int($span)) {
            $totalWindows = intdiv($span, $windowNs) + (($span % $windowNs) !== 0 ? 1 : 0);
        } else {
            // The timestamp difference overflowed a signed 64-bit integer.
            // Keep a progress estimate; termination is based on the cursor.
            $totalWindows = max(1, (int)ceil(((float)$rangeEnd - (float)$rangeStart) / $windowNs));
        }
        if ($totalWindows > self::MAX_WINDOWS) {
            throw new InvalidArgumentException(
                t('Measurementen sträcker sig över för många tidsfönster (') . $totalWindows . t('). Använd ett större tidsfönster eller dela upp arbetet.')
            );
        }

        $id = bin2hex(random_bytes(16));
        $now = time();
        $state = [
            'cursor_ns' => $rangeStart,
            'expected_counts' => [],
            'actual_counts' => [],
            'expected_digest' => self::DIGEST_ZERO,
            'actual_digest' => self::DIGEST_ZERO,
            'source_types' => [],
            'source_rows' => 0,
            'converted_rows' => 0,
        ];
        Database::pdo()->prepare(
            'INSERT INTO rebuild_jobs
             (id, user_id, connection_id, org, bucket, source_measurement, staging_measurement, field, target_type, field_map,
              window_seconds, range_start_ns, range_end_ns, phase, window_index, total_windows, state, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?)'
        )->execute([
            $id, $userId, $connectionId, $org, $bucket, $source, $staging, $field, $targetType,
            json_encode($conversions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $window, $rangeStart, $rangeEnd, 'copy', $totalWindows,
            json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'running', $now, $now,
        ]);
        Audit::log('rebuild.start', [
            'id' => $id, 'bucket' => $bucket, 'source' => $source, 'staging' => $staging,
            'field' => $field, 'target_type' => $targetType, 'conversions' => $conversions, 'windows' => $totalWindows,
        ]);
        return self::view(self::requireOwned($id, $userId));
    }

    /** @return list<array<string,mixed>> */
    public static function listJobs(int $userId, int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = Database::pdo()->prepare('SELECT * FROM rebuild_jobs WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map([self::class, 'view'], $stmt->fetchAll());
    }

    public static function get(string $id, int $userId): array
    {
        return self::view(self::requireOwned($id, $userId));
    }

    private static function requireOwned(string $id, int $userId): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            throw new InvalidArgumentException(t('Ogiltigt rebuild-jobb-id.'));
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM rebuild_jobs WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiException(t('Rebuild-jobbet hittades inte.'), 404);
        }
        return $row;
    }

    /**
     * Return [first_ns, last_ns] for the measurement (optionally only one
     * field). The query keeps only _time before grouping, so mixed field value
     * types cannot cause a Flux schema collision.
     *
     * @return array{0:int,1:int}|null
     */
    private static function timeBounds(InfluxClient $client, string $bucket, string $measurement, string $org, ?string $field): ?array
    {
        $filter = 'r._measurement == ' . flux_quote($measurement);
        if ($field !== null) {
            $filter .= ' and r._field == ' . flux_quote($field);
        }
        $base = 'from(bucket: ' . flux_quote($bucket) . ')' . "\n"
            . '  |> range(start: time(v: ' . flux_quote(self::QUERY_START) . '), stop: time(v: ' . flux_quote(self::QUERY_STOP) . '))' . "\n"
            . '  |> filter(fn: (r) => ' . $filter . ')' . "\n"
            . '  |> keep(columns: ["_time"])' . "\n"
            . '  |> group()' . "\n"
            . '  |> sort(columns: ["_time"], desc: %s)' . "\n"
            . '  |> limit(n: 1)';
        $first = self::boundQuery($client, sprintf($base, 'false'), $org);
        if ($first === null) {
            return null;
        }
        $last = self::boundQuery($client, sprintf($base, 'true'), $org);
        if ($last === null) {
            return null;
        }
        return [$first, $last];
    }

    public static function measurementExists(InfluxClient $client, string $bucket, string $measurement, string $org): bool
    {
        return self::timeBounds($client, $bucket, $measurement, $org, null) !== null;
    }

    private static function boundQuery(InfluxClient $client, string $flux, string $org): ?int
    {
        $rows = FluxCsv::parseRows($client->queryCsv($flux, $org));
        foreach ($rows as $row) {
            $raw = $row['values']['_time'] ?? '';
            if ($raw !== '') {
                return rfc3339_to_ns($raw);
            }
        }
        return null;
    }

    /**
     * Perform one bounded unit of work. Returns the refreshed job row.
     */
    public static function step(string $id, int $userId): array
    {
        $pdo = Database::pdo();
        $now = time();
        $claim = $pdo->prepare(
            "UPDATE rebuild_jobs SET locked_until = ?, updated_at = ?
             WHERE id = ? AND user_id = ? AND status = 'running' AND (locked_until IS NULL OR locked_until < ?)"
        );
        $claim->execute([$now + self::LOCK_SECONDS, $now, $id, $userId, $now]);
        if ($claim->rowCount() !== 1) {
            $row = self::requireOwned($id, $userId);
            if ($row['status'] === 'running') {
                throw new ApiException(t('Rebuild-jobbet bearbetas redan av en annan förfrågan. Försök igen om en stund.'), 409);
            }
            return self::view($row);
        }
        $job = self::requireOwned($id, $userId);
        try {
            $job = self::processStep($job);
            return self::view($job);
        } catch (Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 2000);
            $pdo->prepare(
                "UPDATE rebuild_jobs SET status = 'failed', error = ?, locked_until = NULL, updated_at = ?
                 WHERE id = ? AND user_id = ? AND status = 'running'"
            )->execute([$message, time(), $id, $userId]);
            Audit::log('rebuild.failed', [
                'id' => $id, 'bucket' => (string)$job['bucket'], 'source' => (string)$job['source_measurement'],
                'staging' => (string)$job['staging_measurement'], 'error' => $message,
            ]);
            return self::view(self::requireOwned($id, $userId));
        }
    }

    private static function processStep(array $job): array
    {
        $state = json_decode((string)$job['state'], true);
        if (!is_array($state)) {
            throw new RuntimeException(t('Rebuild-jobbets interna tillstånd är skadat.'));
        }
        $connection = ConnectionService::get((int)$job['connection_id']);
        $client = new InfluxClient((string)$connection['url'], (string)$connection['org'], ConnectionService::tokenFor($connection));
        $org = (string)$job['org'];
        $bucket = (string)$job['bucket'];
        $rangeStart = (int)$job['range_start_ns'];
        $rangeEnd = (int)$job['range_end_ns'];
        $windowNs = (int)$job['window_seconds'] * 1_000_000_000;
        $totalWindows = (int)$job['total_windows'];
        $index = (int)$job['window_index'];
        $cursor = (int)($state['cursor_ns'] ?? $rangeStart);

        if ($cursor >= $rangeEnd) {
            // Defensive recovery if a previous process stopped at the boundary.
            if ((string)$job['phase'] === 'copy') {
                $job['phase'] = 'validate';
                $job['window_index'] = 0;
                $state['cursor_ns'] = $rangeStart;
                $state['actual_counts'] = [];
                $state['actual_digest'] = self::DIGEST_ZERO;
                return self::saveJob($job, $state);
            }
            throw new RuntimeException(t('Rebuild-jobbet har ett ogiltigt fönsterläge.'));
        }

        $stop = $cursor + $windowNs;
        if (!is_int($stop) || $stop > $rangeEnd) {
            $stop = $rangeEnd;
        }
        $startIso = ns_to_rfc3339($cursor);
        $stopIso = ns_to_rfc3339($stop);

        if ((string)$job['phase'] === 'copy') {
            self::copyWindow($client, $job, $state, $startIso, $stopIso);
            $cursor = $stop;
            $index++;
            $state['cursor_ns'] = $cursor;
            $job['window_index'] = $index;
            if ($cursor >= $rangeEnd) {
                foreach (self::jobConversions($job) as $convertField => $_targetType) {
                    if ((int)($state['expected_counts'][$convertField] ?? 0) < 1) {
                        throw new RuntimeException(t('Fieldet "') . $convertField . t('" hittades inte i källdatan.'));
                    }
                }
                $stagingBounds = self::timeBounds($client, $bucket, (string)$job['staging_measurement'], $org, null);
                if ($stagingBounds === null || $stagingBounds[0] !== $rangeStart || $stagingBounds[1] !== $rangeEnd - 1) {
                    throw new RuntimeException(t('Staging-measurementens tidsomfång stämmer inte med källan. Kontrollera att ingen annan skriver till staging-measurementen.'));
                }
                $job['phase'] = 'validate';
                $job['window_index'] = 0;
                $state['cursor_ns'] = $rangeStart;
                $state['actual_counts'] = [];
                $state['actual_digest'] = self::DIGEST_ZERO;
                Audit::log('rebuild.copy_complete', [
                    'id' => (string)$job['id'], 'bucket' => $bucket, 'source' => (string)$job['source_measurement'],
                    'staging' => (string)$job['staging_measurement'], 'source_rows' => (int)($state['source_rows'] ?? 0),
                ]);
            }
            return self::saveJob($job, $state);
        }

        if ((string)$job['phase'] === 'validate') {
            self::validateWindow($client, $job, $state, $startIso, $stopIso);
            $cursor = $stop;
            $index++;
            $state['cursor_ns'] = $cursor;
            $job['window_index'] = $index;
            if ($cursor >= $rangeEnd) {
                $expected = self::sortCounts($state['expected_counts'] ?? []);
                $actual = self::sortCounts($state['actual_counts'] ?? []);
                $problems = [];
                if ($expected !== $actual) {
                    $fields = array_unique(array_merge(array_keys($expected), array_keys($actual)));
                    sort($fields);
                    foreach ($fields as $f) {
                        $e = (int)($expected[$f] ?? 0);
                        $a = (int)($actual[$f] ?? 0);
                        if ($e !== $a) {
                            $problems[] = $f . t(': källa ') . $e . t(', staging ') . $a;
                        }
                    }
                }
                if (($state['expected_digest'] ?? '') !== ($state['actual_digest'] ?? '')) {
                    $problems[] = t('kontrollsumman skiljer sig');
                }
                $finalStagingBounds = self::timeBounds($client, $bucket, (string)$job['staging_measurement'], $org, null);
                if ($finalStagingBounds === null || $finalStagingBounds[0] !== $rangeStart || $finalStagingBounds[1] !== $rangeEnd - 1) {
                    $problems[] = t('staging-measurementens tidsomfång har ändrats sedan kopieringen');
                }
                if ($problems !== []) {
                    throw new RuntimeException(t('Valideringen misslyckades: ') . implode('; ', array_slice($problems, 0, 20)));
                }
                $job['status'] = 'verified';
                $job['error'] = null;
                $state['validated_at'] = time();
                Audit::log('rebuild.verified', [
                    'id' => (string)$job['id'], 'bucket' => $bucket, 'source' => (string)$job['source_measurement'],
                    'staging' => (string)$job['staging_measurement'], 'source_rows' => (int)($state['source_rows'] ?? 0),
                    'fields' => count($expected),
                ]);
            }
            return self::saveJob($job, $state);
        }

        throw new RuntimeException(t('Okänd rebuild-fas.'));
    }

    private static function saveJob(array $job, array $state): array
    {
        $job['state'] = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $stmt = Database::pdo()->prepare(
            'UPDATE rebuild_jobs SET phase = ?, window_index = ?, state = ?, status = ?, error = ?,
             updated_at = ?, locked_until = NULL, activated_at = ?, completed_at = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $job['phase'], (int)$job['window_index'], $job['state'], $job['status'],
            $job['error'] ?? null, time(),
            $job['activated_at'] ?? null, $job['completed_at'] ?? null, $job['id'],
        ]);
        return self::requireOwned((string)$job['id'], (int)$job['user_id']);
    }

    private static function copyWindow(InfluxClient $client, array $job, array &$state, string $startIso, string $stopIso): void
    {
        $conversions = self::jobConversions($job);
        $fx = self::windowFlux($job, $startIso, $stopIso, (string)$job['source_measurement']);
        $temp = $client->queryCsvToTemp($fx, (string)$job['org']);
        $lines = [];
        $bytes = 0;
        $flush = static function () use (&$lines, &$bytes, $client, $job): void {
            if ($lines !== []) {
                $client->write((string)$job['bucket'], $lines, (string)$job['org']);
                $lines = [];
                $bytes = 0;
            }
        };
        try {
            foreach (FluxCsv::streamRecords($temp) as $record) {
                $field = (string)$record['field'];
                $type = (string)$record['type'];
                $value = $record['value'];
                $state['source_rows'] = (int)($state['source_rows'] ?? 0) + 1;
                $state['source_types'][$field][$type] = (int)($state['source_types'][$field][$type] ?? 0) + 1;
                if (array_key_exists($field, $conversions)) {
                    $targetType = $conversions[$field];
                    try {
                        $converted = ValueTransformer::apply($value, $type, 'convert', null, $targetType);
                    } catch (InvalidArgumentException $e) {
                        $rawValue = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
                        if (!is_string($rawValue)) {
                            $rawValue = '?';
                        }
                        if (strlen($rawValue) > 200) {
                            $rawValue = substr($rawValue, 0, 200) . '…';
                        }
                        throw new RuntimeException(
                            t('Kunde inte konvertera field "') . $field . t('" vid ') . $record['time'] . t(' (värde ') . $rawValue . '): ' . $e->getMessage()
                        );
                    }
                    $value = $converted['value'];
                    $type = $converted['type'];
                    $state['converted_rows'] = (int)($state['converted_rows'] ?? 0) + 1;
                }
                $state['expected_counts'][$field] = (int)($state['expected_counts'][$field] ?? 0) + 1;
                $state['expected_digest'] = self::digestXor(
                    (string)$state['expected_digest'],
                    self::recordDigest((string)$record['time'], $field, $type, $value, is_array($record['tags']) ? $record['tags'] : [])
                );
                $line = line_protocol_point(
                    (string)$job['staging_measurement'],
                    is_array($record['tags']) ? $record['tags'] : [],
                    [['field' => $field, 'value' => $value, 'type' => $type]],
                    rfc3339_to_ns((string)$record['time'])
                );
                $lines[] = $line;
                $bytes += strlen($line) + 1;
                if (count($lines) >= 1000 || $bytes >= 500000) {
                    $flush();
                }
            }
            $flush();
        } finally {
            fclose($temp);
        }
    }

    private static function validateWindow(InfluxClient $client, array $job, array &$state, string $startIso, string $stopIso): void
    {
        $conversions = self::jobConversions($job);
        $fx = self::windowFlux($job, $startIso, $stopIso, (string)$job['staging_measurement']);
        $temp = $client->queryCsvToTemp($fx, (string)$job['org']);
        try {
            foreach (FluxCsv::streamRecords($temp) as $record) {
                $field = (string)$record['field'];
                if (array_key_exists($field, $conversions) && (string)$record['type'] !== $conversions[$field]) {
                    throw new RuntimeException(
                        t('Staging-fieldet "') . $field . t('" har typen ') . $record['type'] . t(' istället för ') . $conversions[$field] . t(' vid ') . $record['time'] . '.'
                    );
                }
                $state['actual_counts'][$field] = (int)($state['actual_counts'][$field] ?? 0) + 1;
                $state['actual_digest'] = self::digestXor(
                    (string)$state['actual_digest'],
                    self::recordDigest((string)$record['time'], $field, (string)$record['type'], $record['value'], is_array($record['tags']) ? $record['tags'] : [])
                );
            }
        } finally {
            fclose($temp);
        }
    }

    private static function windowFlux(array $job, string $startIso, string $stopIso, string $measurement): string
    {
        return 'from(bucket: ' . flux_quote((string)$job['bucket']) . ')' . "\n"
            . '  |> range(start: time(v: ' . flux_quote($startIso) . '), stop: time(v: ' . flux_quote($stopIso) . '))' . "\n"
            . '  |> filter(fn: (r) => r._measurement == ' . flux_quote($measurement) . ')' . "\n"
            . '  |> group(columns: ["_field"])';
    }

    private static function sortCounts(array $counts): array
    {
        $out = [];
        foreach ($counts as $field => $count) {
            $out[(string)$field] = (int)$count;
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    private static function recordDigest(string $time, string $field, string $type, mixed $value, array $tags): string
    {
        ksort($tags, SORT_STRING);
        $pairs = [];
        foreach ($tags as $k => $v) {
            $pairs[] = [(string)$k, (string)$v];
        }
        $payload = json_encode(
            [$time, $field, $type, $value, $pairs],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );
        return hash('sha256', (string)$payload, true);
    }

    private static function digestXor(string $hex, string $binaryHash): string
    {
        $current = hex2bin($hex);
        if ($current === false || strlen($current) !== strlen($binaryHash)) {
            throw new RuntimeException(t('Ogiltig intern kontrollsumma.'));
        }
        return bin2hex($current ^ $binaryHash);
    }

    /** @return array<string,mixed> */
    private static function view(array $job): array
    {
        $state = json_decode((string)$job['state'], true);
        if (!is_array($state)) {
            $state = [];
        }
        $conversions = self::jobConversions($job);
        $expected = self::sortCounts($state['expected_counts'] ?? []);
        $actual = self::sortCounts($state['actual_counts'] ?? []);
        $fields = array_unique(array_merge(array_keys($expected), array_keys($actual)));
        sort($fields);
        $fieldCounts = [];
        foreach ($fields as $field) {
            $fieldCounts[] = [
                'field' => $field,
                'expected' => (int)($expected[$field] ?? 0),
                'actual' => (int)($actual[$field] ?? 0),
            ];
        }
        $status = (string)$job['status'];
        $total = max(1, (int)$job['total_windows']);
        $index = (int)$job['window_index'];
        $progress = 0;
        if (in_array($status, ['verified', 'activated', 'done'], true)) {
            $progress = 100;
        } elseif ($status === 'running') {
            $fraction = min(1.0, $index / $total);
            $progress = (string)$job['phase'] === 'copy' ? (int)floor($fraction * 50) : 50 + (int)floor($fraction * 50);
        } elseif ($status === 'failed') {
            $fraction = min(1.0, $index / $total);
            $progress = (string)$job['phase'] === 'copy' ? (int)floor($fraction * 50) : 50 + (int)floor($fraction * 50);
        }
        return [
            'id' => (string)$job['id'],
            'status' => $status,
            'phase' => (string)$job['phase'],
            'connection_id' => (int)$job['connection_id'],
            'org' => (string)$job['org'],
            'bucket' => (string)$job['bucket'],
            'source_measurement' => (string)$job['source_measurement'],
            'staging_measurement' => (string)$job['staging_measurement'],
            'field' => (string)$job['field'],
            'target_type' => (string)$job['target_type'],
            'conversions' => $conversions,
            'conversion_count' => count($conversions),
            'window_seconds' => (int)$job['window_seconds'],
            'total_windows' => (int)$job['total_windows'],
            'window_index' => (int)$job['window_index'],
            'range_start' => ns_to_rfc3339((int)$job['range_start_ns']),
            'range_end' => ns_to_rfc3339((int)$job['range_end_ns']),
            'source_rows' => (int)($state['source_rows'] ?? 0),
            'converted_rows' => (int)($state['converted_rows'] ?? 0),
            'field_counts' => $fieldCounts,
            'source_types' => $state['source_types'] ?? [],
            'progress' => $progress,
            'error' => $job['error'] !== null && $job['error'] !== '' ? (string)$job['error'] : null,
            'created_at' => iso_utc((int)$job['created_at']),
            'updated_at' => iso_utc((int)$job['updated_at']),
            'activated_at' => $job['activated_at'] !== null ? iso_utc((int)$job['activated_at']) : null,
            'completed_at' => $job['completed_at'] !== null ? iso_utc((int)$job['completed_at']) : null,
        ];
    }

    public static function activate(string $id, int $userId): array
    {
        $job = self::requireOwned($id, $userId);
        if ((string)$job['status'] === 'verified') {
            Database::pdo()->prepare("UPDATE rebuild_jobs SET status = 'activated', activated_at = ?, updated_at = ? WHERE id = ? AND user_id = ? AND status = 'verified'")
                ->execute([time(), time(), $id, $userId]);
            Audit::log('rebuild.activate', [
                'id' => $id, 'bucket' => (string)$job['bucket'], 'source' => (string)$job['source_measurement'],
                'staging' => (string)$job['staging_measurement'],
            ]);
        } elseif ((string)$job['status'] !== 'activated' && (string)$job['status'] !== 'done') {
            throw new ApiException(t('Endast ett verifierat rebuild-jobb kan aktiveras.'), 409);
        }
        return self::view(self::requireOwned($id, $userId));
    }

    /** Delete a staging measurement for a failed, cancelled or verified (not activated) job. */
    public static function deleteStaging(string $id, int $userId): array
    {
        $job = self::requireOwned($id, $userId);
        $status = (string)$job['status'];
        if (!in_array($status, ['running', 'failed', 'verified', 'cancelled'], true)) {
            throw new ApiException(t('Staging-measurementen kan inte tas bort efter att den har aktiverats. Ta bort den gamla measurementen istället.'), 409);
        }
        $now = time();
        if ($job['locked_until'] !== null && (int)$job['locked_until'] >= $now && $status === 'running') {
            throw new ApiException(t('Jobbet bearbetas just nu. Vänta tills steget är klart.'), 409);
        }
        $connection = ConnectionService::get((int)$job['connection_id']);
        $client = new InfluxClient((string)$connection['url'], (string)$connection['org'], ConnectionService::tokenFor($connection));
        $client->delete(
            (string)$job['bucket'],
            self::QUERY_START,
            self::QUERY_STOP,
            OperationService::buildDeletePredicate((string)$job['staging_measurement'], []),
            (string)$job['org']
        );
        Database::pdo()->prepare("UPDATE rebuild_jobs SET status = 'cancelled', locked_until = NULL, updated_at = ? WHERE id = ? AND user_id = ?")
            ->execute([time(), $id, $userId]);
        Audit::log('rebuild.delete_staging', [
            'id' => $id, 'bucket' => (string)$job['bucket'], 'staging' => (string)$job['staging_measurement'],
        ]);
        return self::view(self::requireOwned($id, $userId));
    }

    /**
     * Remove the old source measurement after the user has activated staging
     * and typed the exact source name.
     */
    public static function deleteSource(string $id, int $userId, string $confirmName): array
    {
        $job = self::requireOwned($id, $userId);
        if ((string)$job['status'] !== 'activated') {
            throw new ApiException(t('Aktivera staging-measurementen innan käll-measurementen kan tas bort.'), 409);
        }
        if ($confirmName !== (string)$job['source_measurement']) {
            throw new ApiException(t('Bekräftelsen måste exakt matcha käll-measurementens namn.'), 422);
        }
        $connection = ConnectionService::get((int)$job['connection_id']);
        $client = new InfluxClient((string)$connection['url'], (string)$connection['org'], ConnectionService::tokenFor($connection));
        $client->delete(
            (string)$job['bucket'],
            self::QUERY_START,
            self::QUERY_STOP,
            OperationService::buildDeletePredicate((string)$job['source_measurement'], []),
            (string)$job['org']
        );
        Database::pdo()->prepare("UPDATE rebuild_jobs SET status = 'done', completed_at = ?, updated_at = ?, locked_until = NULL WHERE id = ? AND user_id = ?")
            ->execute([time(), time(), $id, $userId]);
        Audit::log('rebuild.delete_source', [
            'id' => $id, 'bucket' => (string)$job['bucket'], 'source' => (string)$job['source_measurement'],
            'staging' => (string)$job['staging_measurement'],
        ]);
        return self::view(self::requireOwned($id, $userId));
    }
}
