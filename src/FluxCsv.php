<?php
declare(strict_types=1);

/**
 * Parser for the Flux annotated CSV dialect.
 *
 * Flux emits one annotation block (#datatype, #group, #default) and one header
 * per table. Multiple tables and repeated headers are normal, so the parser
 * resets its column state at every #datatype line. fgetcsv() handles quoted
 * fields, including embedded newlines.
 */
final class FluxCsv
{
    private const RESERVED = ['result', 'table', '_start', '_stop', '_time', '_measurement', '_field', '_value'];

    /**
     * @param resource $handle
     * @return Generator<int,array{columns:list<string>,types:list<string>,values:array<string,string>}>
     */
    public static function streamRows($handle): Generator
    {
        $columns = null;
        $types = [];
        $expectHeader = false;
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($row === [null] || $row === []) {
                continue;
            }
            $first = (string)($row[0] ?? '');
            if ($first !== '' && $first[0] === '#') {
                $annotation = substr($first, 1);
                if ($annotation === 'datatype') {
                    $types = array_map('strval', array_slice($row, 1));
                    $expectHeader = true;
                } elseif ($annotation === 'error') {
                    $msg = trim(implode(', ', array_map('strval', array_slice($row, 1))));
                    throw new InfluxException(t('Flux-fel: ') . ($msg !== '' ? $msg : t('okänt fel')));
                }
                continue;
            }
            if ($expectHeader) {
                $columns = array_map('strval', array_slice($row, 1));
                $expectHeader = false;
                continue;
            }
            if ($columns === null) {
                continue;
            }
            $values = array_slice($row, 1, count($columns));
            if (count($values) < count($columns)) {
                $values = array_pad($values, count($columns), '');
            }
            $values = array_map(static fn($v): string => $v === null ? '' : (string)$v, $values);
            /** @var array<string,string> $assoc */
            $assoc = array_combine($columns, $values);
            yield ['columns' => $columns, 'types' => $types, 'values' => $assoc];
        }
    }

    /** @return list<array{columns:list<string>,types:list<string>,values:array<string,string>}> */
    public static function parseRows(string $csv): array
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new RuntimeException(t('Kunde inte skapa temporär ström för CSV.'));
        }
        fwrite($handle, $csv);
        rewind($handle);
        $rows = iterator_to_array(self::streamRows($handle), false);
        fclose($handle);
        return $rows;
    }

    /**
     * Stream normalized field rows from a Flux annotated CSV stream.
     *
     * @param resource $handle
     * @return Generator<int,array{time:string,measurement:string,field:string,value:mixed,type:string,tags:array<string,string>}>
     */
    public static function streamRecords($handle): Generator
    {
        foreach (self::streamRows($handle) as $row) {
            $record = self::toRecord($row['columns'], $row['types'], $row['values']);
            if ($record !== null) {
                yield $record;
            }
        }
    }

    /** @return list<array{time:string,measurement:string,field:string,value:mixed,type:string,tags:array<string,string>}> */
    public static function parseRecords(string $csv): array
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new RuntimeException(t('Kunde inte skapa temporär ström för CSV.'));
        }
        fwrite($handle, $csv);
        rewind($handle);
        $rows = iterator_to_array(self::streamRecords($handle), false);
        fclose($handle);
        return $rows;
    }

    public static function datatypeToFieldType(string $datatype): string
    {
        $base = strtolower(explode(':', $datatype, 2)[0]);
        return match ($base) {
            'double', 'float' => 'float',
            'long' => 'int',
            'unsignedlong' => 'uint',
            'boolean' => 'bool',
            'string' => 'string',
            default => 'string',
        };
    }

    public static function convertValue(string $raw, string $datatype): mixed
    {
        $base = strtolower(explode(':', $datatype, 2)[0]);
        if ($base === 'string' || $base === '' || str_starts_with($base, 'datetime') || $base === 'duration' || $base === 'base64binary') {
            return $raw;
        }
        if ($raw === '') {
            return null;
        }
        switch ($base) {
            case 'double':
            case 'float':
                return is_numeric($raw) ? (float)$raw : null;
            case 'long':
                return is_numeric($raw) ? (int)$raw : null;
            case 'unsignedlong':
                if (!preg_match('/^\d+$/', $raw)) {
                    return null;
                }
                $n = ltrim($raw, '0');
                $n = $n === '' ? '0' : $n;
                return (strlen($n) < 19) ? (int)$n : $n;
            case 'boolean':
                return $raw === 'true' || $raw === '1';
            default:
                return $raw;
        }
    }

    /**
     * @param list<string> $columns
     * @param list<string> $types
     * @param array<string,string> $values
     * @return array{time:string,measurement:string,field:string,value:mixed,type:string,tags:array<string,string>}|null
     */
    private static function toRecord(array $columns, array $types, array $values): ?array
    {
        foreach (['_time', '_measurement', '_field', '_value'] as $required) {
            if (!array_key_exists($required, $values)) {
                return null;
            }
        }
        $typeIndex = array_search('_value', $columns, true);
        $datatype = $typeIndex === false ? 'string' : ($types[$typeIndex] ?? 'string');
        $type = self::datatypeToFieldType($datatype);
        $value = self::convertValue($values['_value'], $datatype);
        $timeRaw = $values['_time'];
        if ($timeRaw === '') {
            return null;
        }
        try {
            $time = ns_to_rfc3339(rfc3339_to_ns($timeRaw));
        } catch (InvalidArgumentException) {
            return null;
        }
        $tags = [];
        foreach ($columns as $column) {
            if (in_array($column, self::RESERVED, true) || str_starts_with($column, '_')) {
                continue;
            }
            $v = $values[$column] ?? '';
            if ($v !== '') {
                $tags[$column] = $v;
            }
        }
        return [
            'time' => $time,
            'measurement' => $values['_measurement'],
            'field' => $values['_field'],
            'value' => $value,
            'type' => $type,
            'tags' => $tags,
        ];
    }
}
