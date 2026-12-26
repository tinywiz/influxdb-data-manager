<?php
declare(strict_types=1);

final class QueryService
{
    public function __construct(private InfluxClient $client)
    {
    }

    public function client(): InfluxClient
    {
        return $this->client;
    }

    /** @return list<string> */
    private function stringValues(string $csv): array
    {
        $values = [];
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new RuntimeException(t('Kunde inte skapa temporär ström.'));
        }
        fwrite($handle, $csv);
        rewind($handle);
        foreach (FluxCsv::streamRows($handle) as $row) {
            $v = $row['values']['_value'] ?? null;
            if (is_string($v) && $v !== '') {
                $values[$v] = true;
            }
        }
        fclose($handle);
        $out = array_keys($values);
        sort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    /** @return list<string> */
    public function measurements(string $bucket, string $lookback = '-30d', ?string $org = null): array
    {
        $flux = 'import "influxdata/influxdb/schema"' . "\n"
            . 'schema.measurements(bucket: ' . flux_quote($bucket) . ', start: ' . $lookback . ')';
        return $this->stringValues($this->client->queryCsv($flux, $org));
    }

    /** @return list<string> */
    public function fieldKeys(string $bucket, string $measurement, string $lookback = '-30d', ?string $org = null): array
    {
        $flux = 'import "influxdata/influxdb/schema"' . "\n"
            . 'schema.measurementFieldKeys(bucket: ' . flux_quote($bucket)
            . ', measurement: ' . flux_quote($measurement)
            . ', start: ' . $lookback . ')';
        return $this->stringValues($this->client->queryCsv($flux, $org));
    }

    /** @return list<string> */
    public function tagKeys(string $bucket, string $measurement, string $lookback = '-30d', ?string $org = null): array
    {
        $flux = 'import "influxdata/influxdb/schema"' . "\n"
            . 'schema.measurementTagKeys(bucket: ' . flux_quote($bucket)
            . ', measurement: ' . flux_quote($measurement)
            . ', start: ' . $lookback . ')';
        return $this->stringValues($this->client->queryCsv($flux, $org));
    }

    /** @return list<string> */
    public function tagValues(string $bucket, string $measurement, string $tag, string $lookback = '-30d', ?string $org = null): array
    {
        $flux = 'import "influxdata/influxdb/schema"' . "\n"
            . 'schema.measurementTagValues(bucket: ' . flux_quote($bucket)
            . ', measurement: ' . flux_quote($measurement)
            . ', tag: ' . flux_quote($tag)
            . ', start: ' . $lookback . ')';
        return $this->stringValues($this->client->queryCsv($flux, $org));
    }

    /**
     * Build a bounded, globally limited Flux query.
     * group() flattens all series so sort+limit apply to the whole result
     * instead of separately to every series table.
     *
     * @param array{bucket:string,measurement:string,field?:string,tags?:array<string,string>,value?:string,start:string,stop:string,org?:string} $f
     */
    private function buildDataFlux(array $f, int $limit): string
    {
        $lines = [];
        $lines[] = 'from(bucket: ' . flux_quote($f['bucket']) . ')';
        $lines[] = '  |> range(start: time(v: ' . flux_quote($f['start']) . '), stop: time(v: ' . flux_quote($f['stop']) . '))';
        $conditions = ['r._measurement == ' . flux_quote($f['measurement'])];
        if (($f['field'] ?? '') !== '') {
            $conditions[] = 'r._field == ' . flux_quote($f['field']);
        }
        foreach (($f['tags'] ?? []) as $key => $value) {
            $conditions[] = 'r[' . flux_quote((string)$key) . '] == ' . flux_quote((string)$value);
        }
        if (($f['value'] ?? '') !== '') {
            $conditions[] = 'string(v: r._value) == ' . flux_quote((string)$f['value']);
        }
        $lines[] = '  |> filter(fn: (r) => ' . implode(' and ', $conditions) . ')';
        // Group per field so mixed field value types (string/bool/float/...)
        // never end up in the same Flux table. The final global sort+limit is
        // applied in PHP after merging the per-field tables.
        $lines[] = '  |> group(columns: ["_field"])';
        $lines[] = '  |> sort(columns: ["_time"], desc: true)';
        $lines[] = '  |> limit(n: ' . max(1, $limit) . ')';
        return implode("\n", $lines);
    }

    /**
     * @param array{bucket:string,measurement:string,field?:string,tags?:array<string,string>,value?:string,start:string,stop:string,org?:string} $f
     * @return array{rows:list<array<string,mixed>>,has_more:bool}
     */
    public function queryData(array $f, int $limit): array
    {
        if (($f['field'] ?? '') === '') {
            $fields = $this->fieldCountForRange($f);
            $rawCap = max(10000, (int)(getenv('MAX_RAW_QUERY_ROWS') ?: 100000));
            if ($fields > 0 && $fields * max(1, $limit) > $rawCap) {
                throw new ApiException(
                    t('Measurementen har ') . $fields . t(' fields och en förfrågan utan field-filter kan returnera för många rader. ')
                    . t('Välj ett field eller sänk Max rader (rå gräns ') . $rawCap . t(' rader).'), 422
                );
            }
        }
        $flux = $this->buildDataFlux($f, $limit + 1);
        $csv = $this->client->queryCsv($flux, $f['org'] ?? null);
        $rows = FluxCsv::parseRecords($csv);
        // Flux limit is per table. group(columns:["_field"]) yields one table
        // per field, so merge and apply the requested total limit here.
        usort($rows, static function (array $a, array $b): int {
            $c = strcmp((string)$b['time'], (string)$a['time']);
            if ($c !== 0) {
                return $c;
            }
            $c = strcmp((string)$a['field'], (string)$b['field']);
            if ($c !== 0) {
                return $c;
            }
            $c = strcmp((string)$a['measurement'], (string)$b['measurement']);
            if ($c !== 0) {
                return $c;
            }
            return strcmp(
                json_encode($a['tags'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
                json_encode($b['tags'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''
            );
        });
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }
        return ['rows' => array_values($rows), 'has_more' => $hasMore];
    }

    /**
     * @param array{bucket:string,measurement:string,field?:string,tags?:array<string,string>,value?:string,start:string,stop:string,org?:string} $f
     * @return resource rewound stream of annotated CSV
     */
    public function exportToTemp(array $f, int $maxRows)
    {
        if (($f['field'] ?? '') === '') {
            $fields = $this->fieldCountForRange($f);
            $rawCap = max(100000, (int)(getenv('MAX_RAW_EXPORT_ROWS') ?: 2000000));
            if ($fields > 0 && $fields * max(1, $maxRows) > $rawCap) {
                throw new ApiException(
                    t('Measurementen har ') . $fields . t(' fields – välj ett field eller begränsa tidsintervallet innan exporten ')
                    . t('(rå gräns ') . $rawCap . t(' rader).'), 422
                );
            }
        }
        return $this->client->queryCsvToTemp($this->buildDataFlux($f, $maxRows + 1), $f['org'] ?? null);
    }

    /** Count field keys in the exact query range without reading all values. */
    private function fieldCountForRange(array $f): int
    {
        $flux = 'import "influxdata/influxdb/schema"' . "\n"
            . 'schema.measurementFieldKeys(bucket: ' . flux_quote($f['bucket'])
            . ', measurement: ' . flux_quote($f['measurement'])
            . ', start: time(v: ' . flux_quote($f['start']) . ')'
            . ', stop: time(v: ' . flux_quote($f['stop']) . '))';
        return count($this->stringValues($this->client->queryCsv($flux, $f['org'] ?? null)));
    }

    /** Stable canonical point identity. */
    public static function pointKey(string $time, string $measurement, array $tags): string
    {
        ksort($tags, SORT_STRING);
        return $time . "\x1f" . $measurement . "\x1f" . json_encode($tags, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Fetch every field of the selected points (whole InfluxDB point identity).
     * Selected timestamps are sent as explicit time values, so only matching
     * points are read – the surrounding time range is never transferred.
     *
     * @param list<array{time:string,measurement:string,tags?:array<string,string>}> $selectors
     * @return array<string,array{key:string,time:string,measurement:string,tags:array<string,string>,fields:array<string,array{value:mixed,type:string}>}>
     */
    public function fetchPoints(string $bucket, array $selectors, bool $requireAll = true, ?string $org = null): array
    {
        $groups = [];
        $requested = [];
        $normalized = [];
        foreach ($selectors as $selector) {
            if (!is_array($selector)) {
                throw new InvalidArgumentException(t('Ogiltigt urval av datapunkter.'));
            }
            $time = validate_rfc3339((string)($selector['time'] ?? ''), 'Tid');
            $measurement = validate_measurement((string)($selector['measurement'] ?? ''));
            $tags = $selector['tags'] ?? [];
            if (!is_array($tags)) {
                throw new InvalidArgumentException(t('Ogiltiga taggar i urvalet.'));
            }
            $cleanTags = [];
            foreach ($tags as $k => $v) {
                $k = validate_tag_key((string)$k);
                $v = (string)$v;
                if (strlen($v) > 500 || preg_match('/[\x00-\x1F\x7F]/', $v)) {
                    throw new InvalidArgumentException(t('Ogiltigt taggvärde i urvalet.'));
                }
                if ($v !== '') {
                    $cleanTags[$k] = $v;
                }
            }
            ksort($cleanTags, SORT_STRING);
            $key = self::pointKey($time, $measurement, $cleanTags);
            $requested[$key] = true;
            $groupKey = $measurement . "\x1f" . json_encode($cleanTags, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = ['measurement' => $measurement, 'tags' => $cleanTags, 'times' => []];
            }
            $groups[$groupKey]['times'][$time] = true;
            $normalized[] = ['time' => $time, 'measurement' => $measurement, 'tags' => $cleanTags];
        }
        if ($requested === []) {
            return [];
        }
        if (count($requested) > 2000) {
            throw new ApiException(t('För många datapunkter i en åtgärd (max 2000). Dela upp i mindre urval.'), 422);
        }

        $found = [];
        foreach ($groups as $group) {
            $times = array_keys($group['times']);
            for ($offset = 0; $offset < count($times); $offset += 100) {
                $chunk = array_slice($times, $offset, 100);
                $ns = array_map('rfc3339_to_ns', $chunk);
                $minNs = min($ns);
                $maxNs = max($ns);
                $min = ns_to_rfc3339($minNs);
                $max = ns_to_rfc3339($maxNs + 1);
                $conditions = ['r._measurement == ' . flux_quote($group['measurement'])];
                foreach ($group['tags'] as $k => $v) {
                    $conditions[] = 'r[' . flux_quote((string)$k) . '] == ' . flux_quote((string)$v);
                }
                $timeConds = [];
                foreach ($chunk as $t) {
                    $timeConds[] = 'r["_time"] == time(v: ' . flux_quote($t) . ')';
                }
                $conditions[] = '(' . implode(' or ', $timeConds) . ')';
                $flux = 'from(bucket: ' . flux_quote($bucket) . ')' . "\n"
                    . '  |> range(start: time(v: ' . flux_quote($min) . '), stop: time(v: ' . flux_quote($max) . '))' . "\n"
                    . '  |> filter(fn: (r) => ' . implode(' and ', $conditions) . ')' . "\n"
                    . '  |> group(columns: ["_field"])' . "\n"
                    . '  |> limit(n: 100000)';
                $csv = $this->client->queryCsv($flux, $org);
                $records = FluxCsv::parseRecords($csv);
                if (count($records) >= 100000) {
                    throw new ApiException(t('Urvalet gav för många field-värden för att hantera säkert. Dela upp i mindre grupper.'), 422);
                }
                foreach ($records as $record) {
                    $key = self::pointKey($record['time'], $record['measurement'], $record['tags']);
                    if (!isset($requested[$key])) {
                        continue;
                    }
                    if (!isset($found[$key])) {
                        $found[$key] = [
                            'key' => $key,
                            'time' => $record['time'],
                            'measurement' => $record['measurement'],
                            'tags' => $record['tags'],
                            'fields' => [],
                        ];
                    }
                    $found[$key]['fields'][$record['field']] = ['value' => $record['value'], 'type' => $record['type']];
                }
            }
        }

        if ($requireAll) {
            $missing = 0;
            foreach ($requested as $key => $_) {
                if (!isset($found[$key])) {
                    $missing++;
                }
            }
            if ($missing > 0) {
                throw new ApiException(t('{missing} av de valda datapunkterna kunde inte hittas längre. Uppdatera data och försök igen.', ['missing' => $missing]), 409);
            }
        }
        return $found;
    }
}
