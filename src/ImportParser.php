<?php
declare(strict_types=1);

/**
 * Parses CSV and JSON import files into validated, typed field rows.
 *
 * CSV: header with time,measurement,field,value[,type][,tags], optional extra
 * tag columns. `tags` is a JSON object. JSON: an array of the same row objects,
 * or an array of point objects {time,measurement,tags,fields:{name:{value,type}}}.
 */
final class ImportParser
{
    public const MAX_FIELDS = 50000;
    public const MAX_BYTES = 5_000_000;
    private const RESERVED = ['time', 'measurement', 'field', 'value', 'type', 'tags'];

    /** @return list<array{time:string,measurement:string,field:string,value:mixed,type:string,tags:array<string,string>}> */
    public static function parse(string $format, string $data): array
    {
        if (strlen($data) > self::MAX_BYTES) {
            throw new InvalidArgumentException(t('Importfilen är för stor (max 5 MB). Dela upp den i mindre filer.'));
        }
        if (strlen($data) === 0) {
            throw new InvalidArgumentException(t('Importfilen är tom.'));
        }
        return match (strtolower(trim($format))) {
            'csv' => self::parseCsv($data),
            'json' => self::parseJson($data),
            default => throw new InvalidArgumentException(t('Importformatet måste vara csv eller json.')),
        };
    }

    /** @return list<array{time:string,measurement:string,field:string,value:mixed,type:string,tags:array<string,string>}> */
    private static function parseCsv(string $data): array
    {
        if (str_starts_with($data, "\xEF\xBB\xBF")) {
            $data = substr($data, 3);
        }
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new RuntimeException(t('Kunde inte läsa importfilen.'));
        }
        fwrite($handle, $data);
        rewind($handle);
        try {
            $header = fgetcsv($handle, null, ',', '"', '');
            if ($header === false || $header === [null] || count($header) === 0) {
                throw new InvalidArgumentException(t('CSV-filen saknar rubrikrad.'));
            }
            $map = [];
            $reservedSeen = [];
            $tagColumns = [];
            foreach ($header as $index => $cell) {
                $raw = trim((string)$cell);
                if ($raw === '') {
                    continue;
                }
                $candidate = strtolower(ltrim($raw, '_'));
                if (in_array($candidate, self::RESERVED, true)) {
                    if (isset($reservedSeen[$candidate])) {
                        throw new InvalidArgumentException(t('Kolumnen "{column}" förekommer flera gånger i CSV-rubriken.', ['column' => $raw]));
                    }
                    $reservedSeen[$candidate] = $index;
                    $map[$candidate] = $index;
                } else {
                    $key = validate_tag_key($raw);
                    if (isset($tagColumns[$key])) {
                        throw new InvalidArgumentException(t('Taggkolumnen "{column}" förekommer flera gånger i CSV-rubriken.', ['column' => $key]));
                    }
                    $tagColumns[$key] = $index;
                }
            }
            foreach (['time', 'measurement', 'field', 'value'] as $required) {
                if (!isset($map[$required])) {
                    throw new InvalidArgumentException(t('CSV-filen måste innehålla kolumnen "{column}".', ['column' => $required]));
                }
            }
            $rows = [];
            $line = 1;
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $line++;
                if ($row === [null] || $row === []) {
                    continue;
                }
                $nonEmpty = false;
                foreach ($row as $cell) {
                    if (trim((string)$cell) !== '') {
                        $nonEmpty = true;
                        break;
                    }
                }
                if (!$nonEmpty) {
                    continue;
                }
                if (count($row) !== count($header)) {
                    throw new InvalidArgumentException(t('CSV-rad {line} har fel antal kolumner ({actual} istället för {expected}).', [
                        'line' => $line, 'actual' => count($row), 'expected' => count($header),
                    ]));
                }
                $get = static fn(string $name): string => isset($map[$name]) ? (string)($row[$map[$name]] ?? '') : '';
                try {
                    $time = ns_to_rfc3339(rfc3339_to_ns(trim($get('time'))));
                    $measurement = validate_measurement($get('measurement'));
                    $field = validate_field_key($get('field'));
                    $type = strtolower(trim($get('type')));
                    $valueRaw = $get('value');
                    if ($type === '') {
                        $type = guess_type_from_value($valueRaw);
                    }
                    if (!in_array($type, ValueTransformer::TYPES, true)) {
                        throw new InvalidArgumentException(t('Okänd datatyp "{type}".', ['type' => $type]));
                    }
                    $value = $type === 'string' ? $valueRaw : coerce_typed_value($valueRaw, $type);
                    $tags = [];
                    if (isset($map['tags']) && trim($get('tags')) !== '') {
                        $decoded = json_decode($get('tags'), true);
                        if (!is_array($decoded)) {
                            throw new InvalidArgumentException(t('Kolumnen tags måste innehålla ett JSON-objekt.'));
                        }
                        $tags = self::normalizeTags($decoded);
                    }
                    foreach ($tagColumns as $key => $index) {
                        $v = (string)($row[$index] ?? '');
                        if ($v !== '') {
                            $tags[$key] = self::validateTagValue($v);
                        }
                    }
                    $rows[] = [
                        'time' => $time,
                        'measurement' => $measurement,
                        'field' => $field,
                        'value' => $value,
                        'type' => $type,
                        'tags' => $tags,
                    ];
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException(t('CSV-rad {line}: ', ['line' => $line]) . $e->getMessage());
                }
                if (count($rows) > self::MAX_FIELDS) {
                    throw new InvalidArgumentException(t('Importen innehåller fler än ') . self::MAX_FIELDS . t(' field-värden. Dela upp den.'));
                }
            }
            if ($rows === []) {
                throw new InvalidArgumentException(t('CSV-filen innehåller inga datarader.'));
            }
            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /** @return list<array{time:string,measurement:string,field:string,value:mixed,type:string,tags:array<string,string>}> */
    private static function parseJson(string $data): array
    {
        try {
            $decoded = json_decode($data, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $e) {
            throw new InvalidArgumentException(t('Ogiltig JSON: ') . $e->getMessage());
        }
        if (!is_array($decoded)) {
            throw new InvalidArgumentException(t('JSON-importen måste innehålla en lista med rader eller punkter.'));
        }
        if (isset($decoded['rows']) && is_array($decoded['rows'])) {
            $decoded = $decoded['rows'];
        } elseif (isset($decoded['points']) && is_array($decoded['points'])) {
            $decoded = $decoded['points'];
        }
        if (!array_is_list($decoded)) {
            $decoded = [$decoded];
        }
        $rows = [];
        foreach ($decoded as $i => $item) {
            $number = $i + 1;
            if (!is_array($item)) {
                throw new InvalidArgumentException(t('JSON-post {number} är inte ett objekt.', ['number' => $number]));
            }
            try {
                if (array_key_exists('fields', $item) && is_array($item['fields'])) {
                    $rows = array_merge($rows, self::expandPoint($item));
                } else {
                    $rows[] = self::normalizeRow($item);
                }
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException(t('JSON-post {number}: ', ['number' => $number]) . $e->getMessage());
            }
            if (count($rows) > self::MAX_FIELDS) {
                throw new InvalidArgumentException(t('Importen innehåller fler än ') . self::MAX_FIELDS . t(' field-värden. Dela upp den.'));
            }
        }
        if ($rows === []) {
            throw new InvalidArgumentException(t('JSON-filen innehåller inga datarader.'));
        }
        return $rows;
    }

    private static function pick(array $item, string $key): mixed
    {
        if (array_key_exists($key, $item)) {
            return $item[$key];
        }
        if (array_key_exists('_' . $key, $item)) {
            return $item['_' . $key];
        }
        return null;
    }

    /** @return array{time:string,measurement:string,field:string,value:mixed,type:string,tags:array<string,string>} */
    private static function normalizeRow(array $item): array
    {
        $timeRaw = self::pick($item, 'time');
        $measurement = self::pick($item, 'measurement');
        $field = self::pick($item, 'field');
        $value = self::pick($item, 'value');
        $type = self::pick($item, 'type');
        $tags = self::pick($item, 'tags');
        if (!is_string($timeRaw) || !is_string($measurement) || !is_string($field)) {
            throw new InvalidArgumentException(t('time, measurement och field måste vara strängar.'));
        }
        if ($value === null) {
            throw new InvalidArgumentException(t('value saknas.'));
        }
        if (is_array($value) || is_object($value)) {
            throw new InvalidArgumentException(t('value måste vara en enkel datatyp.'));
        }
        if ($type === null || $type === '') {
            $type = self::inferJsonType($value);
        }
        $type = strtolower((string)$type);
        if (!in_array($type, ValueTransformer::TYPES, true)) {
            throw new InvalidArgumentException(t('Okänd datatyp "{type}".', ['type' => $type]));
        }
        $value = coerce_typed_value($value, $type);
        return [
            'time' => ns_to_rfc3339(rfc3339_to_ns(trim($timeRaw))),
            'measurement' => validate_measurement($measurement),
            'field' => validate_field_key($field),
            'value' => $value,
            'type' => $type,
            'tags' => is_array($tags) ? self::normalizeTags($tags) : [],
        ];
    }

    /** @return list<array{time:string,measurement:string,field:string,value:mixed,type:string,tags:array<string,string>}> */
    private static function expandPoint(array $item): array
    {
        $time = self::pick($item, 'time');
        $measurement = self::pick($item, 'measurement');
        $tags = self::pick($item, 'tags');
        if (!is_string($time) || !is_string($measurement)) {
            throw new InvalidArgumentException(t('time och measurement måste vara strängar.'));
        }
        $time = ns_to_rfc3339(rfc3339_to_ns(trim($time)));
        $measurement = validate_measurement($measurement);
        $tags = is_array($tags) ? self::normalizeTags($tags) : [];
        $rows = [];
        foreach ($item['fields'] as $fieldName => $definition) {
            $field = validate_field_key((string)$fieldName);
            if (is_array($definition) && array_key_exists('value', $definition)) {
                $value = $definition['value'];
                $type = $definition['type'] ?? self::inferJsonType($value);
            } else {
                $value = $definition;
                $type = self::inferJsonType($value);
            }
            if ($value === null || is_array($value) || is_object($value)) {
                throw new InvalidArgumentException(t('Ogiltigt värde för field "{field}".', ['field' => $field]));
            }
            $type = strtolower((string)$type);
            if (!in_array($type, ValueTransformer::TYPES, true)) {
                throw new InvalidArgumentException(t('Okänd datatyp "{type}" för field "{field}".', ['type' => $type, 'field' => $field]));
            }
            $rows[] = [
                'time' => $time,
                'measurement' => $measurement,
                'field' => $field,
                'value' => coerce_typed_value($value, $type),
                'type' => $type,
                'tags' => $tags,
            ];
        }
        if ($rows === []) {
            throw new InvalidArgumentException(t('Punkten saknar field-värden.'));
        }
        return $rows;
    }

    private static function inferJsonType(mixed $value): string
    {
        if (is_bool($value)) {
            return 'bool';
        }
        if (is_int($value)) {
            return 'int';
        }
        if (is_float($value)) {
            return 'float';
        }
        return 'string';
    }

    /** @return array<string,string> */
    public static function normalizeTags(array $tags, int $max = 50): array
    {
        $out = [];
        foreach ($tags as $k => $v) {
            $k = validate_tag_key((string)$k);
            if ($v === null) {
                continue;
            }
            if (is_array($v) || is_object($v)) {
                throw new InvalidArgumentException(t('Taggvärdet för "{key}" måste vara en enkel datatyp.', ['key' => $k]));
            }
            if (is_bool($v)) {
                $v = $v ? 'true' : 'false';
            }
            $out[$k] = self::validateTagValue((string)$v);
        }
        if (count($out) > $max) {
            throw new InvalidArgumentException(t('För många taggar (max ') . $max . ').');
        }
        return $out;
    }

    private static function validateTagValue(string $value): string
    {
        if (strlen($value) > 500 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentException(t('Ogiltigt taggvärde.'));
        }
        return $value;
    }

    /**
     * Group rows into complete point writes and reject duplicate field rows.
     * @param list<array{time:string,measurement:string,field:string,value:mixed,type:string,tags:array<string,string>}> $rows
     * @return list<array{time:string,measurement:string,tags:array<string,string>,fields:list<array{field:string,value:mixed,type:string}>}>
     */
    public static function groupWrites(array $rows): array
    {
        $points = [];
        foreach ($rows as $i => $row) {
            $key = QueryService::pointKey($row['time'], $row['measurement'], $row['tags']);
            if (!isset($points[$key])) {
                $points[$key] = [
                    'time' => $row['time'],
                    'measurement' => $row['measurement'],
                    'tags' => $row['tags'],
                    'fields' => [],
                ];
            }
            if (isset($points[$key]['fields'][$row['field']])) {
                throw new InvalidArgumentException(
                    t('Fältet "') . $row['field'] . t('" förekommer flera gånger för samma datapunkt (rad ') . ($i + 1) . t('). Ta bort dubbletten.')
                );
            }
            $points[$key]['fields'][$row['field']] = ['field' => $row['field'], 'value' => $row['value'], 'type' => $row['type']];
        }
        $out = [];
        foreach ($points as $p) {
            $p['fields'] = array_values($p['fields']);
            $out[] = $p;
        }
        return $out;
    }
}
