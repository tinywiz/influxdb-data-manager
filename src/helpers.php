<?php
declare(strict_types=1);

/**
 * Validate an RFC3339 timestamp (nanosecond precision, timezone required) and
 * return its canonical UTC form. Never accepts free-form Flux fragments.
 */
function validate_rfc3339(string $value, string $label = 'Tid'): string
{
    $label = t($label);
    $value = trim($value);
    try {
        return ns_to_rfc3339(rfc3339_to_ns($value));
    } catch (InvalidArgumentException) {
        throw new InvalidArgumentException($label . t(' måste vara en giltig RFC3339-tid, till exempel 2026-01-31T12:00:00Z.'));
    }
}

/** @return int nanoseconds since the Unix epoch */
function rfc3339_to_ns(string $value): int
{
    $value = trim($value);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[Tt](\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,9}))?([Zz]|[+-]\d{2}:?\d{2})$/', $value, $m)) {
        throw new InvalidArgumentException(t('Ogiltig RFC3339-tid.'));
    }
    [$all, $y, $mo, $d, $h, $mi, $s, $frac, $tz] = $m;
    if (!checkdate((int)$mo, (int)$d, (int)$y) || (int)$h > 23 || (int)$mi > 59 || (int)$s > 59) {
        throw new InvalidArgumentException(t('Ogiltig RFC3339-tid.'));
    }
    if ($tz === 'Z' || $tz === 'z') {
        $tz = '+00:00';
    } elseif (strlen($tz) === 5) {
        $tz = substr($tz, 0, 3) . ':' . substr($tz, 3);
    }
    $dt = new DateTimeImmutable(sprintf('%s-%s-%sT%s:%s:%s%s', $y, $mo, $d, $h, $mi, $s, $tz));
    $seconds = $dt->getTimestamp();
    // Nanosecond timestamps are stored in a signed 64-bit integer. This covers
    // virtually the whole InfluxDB range (1677-09-21 … 2262-04-11), except for
    // the final fractional second at the lower 64-bit boundary.
    $limit = intdiv(PHP_INT_MAX, 1_000_000_000);
    if ($seconds > $limit || $seconds < -$limit) {
        throw new InvalidArgumentException(t('Tiden ligger utanför det nanosekundintervall som stöds.'));
    }
    $nanos = (int)str_pad($frac, 9, '0');
    if ($seconds === $limit && $nanos > PHP_INT_MAX - $limit * 1_000_000_000) {
        throw new InvalidArgumentException(t('Tiden ligger utanför det nanosekundintervall som stöds.'));
    }
    return $seconds * 1_000_000_000 + $nanos;
}

function ns_to_rfc3339(int $ns): string
{
    $seconds = intdiv($ns, 1_000_000_000);
    $nanos = $ns % 1_000_000_000;
    if ($nanos < 0) {
        $nanos += 1_000_000_000;
        $seconds--;
    }
    return gmdate('Y-m-d\TH:i:s', $seconds) . '.' . str_pad((string)$nanos, 9, '0', STR_PAD_LEFT) . 'Z';
}

function add_ns_to_rfc3339(string $time, int $deltaNs): string
{
    return ns_to_rfc3339(rfc3339_to_ns($time) + $deltaNs);
}

function validate_time_range(string $start, string $stop): array
{
    $start = validate_rfc3339($start, 'Starttid');
    $stop = validate_rfc3339($stop, 'Sluttid');
    $startNs = rfc3339_to_ns($start);
    $stopNs = rfc3339_to_ns($stop);
    if ($startNs >= $stopNs) {
        throw new InvalidArgumentException(t('Starttiden måste vara före sluttiden.'));
    }
    $maxDays = max(1, (int)(getenv('MAX_QUERY_RANGE_DAYS') ?: 366));
    $maxNs = $maxDays * 86400 * 1_000_000_000;
    if ($stopNs - $startNs > $maxNs) {
        throw new InvalidArgumentException(t('Tidsintervallet är för stort. Maximalt {days} dagar per fråga – dela upp i mindre intervall.', ['days' => $maxDays]));
    }
    return [$start, $stop];
}

/** Quote a value as a Flux string literal. */
function flux_quote(string $s): string
{
    return '"' . str_replace(
        ['\\', '"', "\n", "\r", "\t"],
        ['\\\\', '\\"', '\\n', '\\r', '\\t'],
        $s
    ) . '"';
}

/** Validate a Flux duration used as lookback, e.g. -30d. */
function validate_lookback(string $lookback): string
{
    $lookback = trim($lookback);
    if (!preg_match('/^-(?:[1-9]\d*)(?:s|m|h|d|w)$/', $lookback) || strlen($lookback) > 12) {
        throw new InvalidArgumentException(t('Ogiltigt sökfönster.'));
    }
    return $lookback;
}

function validate_name(string $value, string $label, int $max = 255): string
{
    $label = t($label);
    $value = trim($value);
    if ($value === '' || mb_strlen($value) > $max || preg_match('/[\x00-\x1F\x7F]/', $value)) {
        throw new InvalidArgumentException(t('Ogiltigt värde för {label}.', ['label' => $label]));
    }
    return $value;
}

function validate_measurement(string $value, string $label = 'Measurement'): string
{
    return validate_name($value, $label, 255);
}

function validate_field_key(string $value): string
{
    return validate_name($value, 'Field', 255);
}

function validate_tag_key(string $value): string
{
    $value = trim($value);
    if ($value === '' || strlen($value) > 255 || str_starts_with($value, '_') || preg_match('/[\x00-\x1F\x7F]/', $value)) {
        throw new InvalidArgumentException(t('Ogiltig taggnyckel.'));
    }
    return $value;
}

function lp_escape_measurement(string $s): string
{
    return str_replace(['\\', ' ', ','], ['\\\\', '\\ ', '\\,'], $s);
}

function lp_escape_tag(string $s): string
{
    return str_replace(['\\', ',', ' ', '='], ['\\\\', '\\,', '\\ ', '\\='], $s);
}

function lp_escape_field_key(string $s): string
{
    return str_replace(['\\', ',', ' ', '='], ['\\\\', '\\,', '\\ ', '\\='], $s);
}

function lp_escape_string(string $s): string
{
    return str_replace(['\\', '"', "\n", "\r", "\t"], ['\\\\', '\\"', '\\n', '\\r', '\\t'], $s);
}

/**
 * Render one field value for the InfluxDB line protocol.
 * Throws InvalidArgumentException for values that do not match the chosen type.
 */
function line_protocol_field_value(mixed $value, string $type): string
{
    switch ($type) {
        case 'float':
            if (is_bool($value) || !is_numeric($value)) {
                throw new InvalidArgumentException(t('Ogiltigt float-värde.'));
            }
            $f = (float)$value;
            if (!is_finite($f)) {
                throw new InvalidArgumentException(t('Float-värdet måste vara ändligt.'));
            }
            $out = json_encode($f, JSON_PRESERVE_ZERO_FRACTION);
            return $out === false ? (string)$f : $out;
        case 'int':
            if (is_bool($value) || !preg_match('/^[+-]?\d+$/', trim((string)$value))) {
                throw new InvalidArgumentException(t('Ogiltigt integer-värde.'));
            }
            $n = trim((string)$value);
            if (strlen(ltrim($n, '+-')) > 19) {
                throw new InvalidArgumentException(t('Integer-värdet är utanför 64-bitarsomfånget.'));
            }
            $i = (int)$n;
            if ((string)$i !== ltrim($n, '+') && (string)$i !== $n) {
                throw new InvalidArgumentException(t('Integer-värdet är utanför 64-bitarsomfånget.'));
            }
            return $i . 'i';
        case 'uint':
            $n = trim((string)$value);
            if (!preg_match('/^\d+$/', $n)) {
                throw new InvalidArgumentException(t('Ogiltigt unsigned integer-värde.'));
            }
            $n = ltrim($n, '0');
            if ($n === '') {
                $n = '0';
            }
            if (strlen($n) > 20 || (strlen($n) === 20 && strcmp($n, '18446744073709551615') > 0)) {
                throw new InvalidArgumentException(t('Unsigned integer-värdet är utanför 64-bitarsomfånget.'));
            }
            return $n . 'u';
        case 'bool':
            if (is_bool($value)) {
                return $value ? 'true' : 'false';
            }
            $v = strtolower(trim((string)$value));
            if (in_array($v, ['true', '1'], true)) {
                return 'true';
            }
            if (in_array($v, ['false', '0'], true)) {
                return 'false';
            }
            throw new InvalidArgumentException(t('Boolean måste vara true eller false.'));
        case 'string':
            if (is_array($value) || is_object($value)) {
                throw new InvalidArgumentException(t('Ogiltigt strängvärde.'));
            }
            return '"' . lp_escape_string((string)$value) . '"';
        default:
            throw new InvalidArgumentException(t('Okänd datatyp: ') . $type);
    }
}

/**
 * @param array<string,string> $tags
 * @param list<array{field:string,value:mixed,type:string}> $fields
 */
function line_protocol_point(string $measurement, array $tags, array $fields, int $timestampNs): string
{
    if ($fields === []) {
        throw new InvalidArgumentException(t('En datapunkt måste innehålla minst ett field-värde.'));
    }
    $line = lp_escape_measurement($measurement);
    ksort($tags, SORT_STRING);
    foreach ($tags as $k => $v) {
        if ($v === null || $v === '') {
            continue;
        }
        $line .= ',' . lp_escape_tag((string)$k) . '=' . lp_escape_tag((string)$v);
    }
    $parts = [];
    foreach ($fields as $f) {
        $parts[] = lp_escape_field_key($f['field']) . '=' . line_protocol_field_value($f['value'], $f['type']);
    }
    return $line . ' ' . implode(',', $parts) . ' ' . $timestampNs;
}

/** Convert a loosely typed input value to the requested field type. */
function coerce_typed_value(mixed $value, string $type): mixed
{
    switch ($type) {
        case 'float':
            if (is_bool($value) || !is_numeric($value) || !is_finite((float)$value)) {
                throw new InvalidArgumentException(t('Ogiltigt float-värde.'));
            }
            return (float)$value;
        case 'int':
            if (is_bool($value)) {
                throw new InvalidArgumentException(t('Ogiltigt integer-värde.'));
            }
            $s = trim((string)$value);
            if (!preg_match('/^[+-]?\d+$/', $s) || strlen(ltrim($s, '+-')) > 19) {
                throw new InvalidArgumentException(t('Ogiltigt integer-värde.'));
            }
            $i = (int)$s;
            if ((string)$i !== ltrim($s, '+')) {
                throw new InvalidArgumentException(t('Integer-värdet är utanför 64-bitarsomfånget.'));
            }
            return $i;
        case 'uint':
            if (is_bool($value)) {
                throw new InvalidArgumentException(t('Ogiltigt unsigned integer-värde.'));
            }
            $s = trim((string)$value);
            if (!preg_match('/^\d+$/', $s)) {
                throw new InvalidArgumentException(t('Ogiltigt unsigned integer-värde.'));
            }
            $normalized = ltrim($s, '0');
            $normalized = $normalized === '' ? '0' : $normalized;
            if (strlen($normalized) > 20 || (strlen($normalized) === 20 && strcmp($normalized, '18446744073709551615') > 0)) {
                throw new InvalidArgumentException(t('Unsigned integer-värdet är utanför 64-bitarsomfånget.'));
            }
            return (strlen($normalized) < 19) ? (int)$normalized : $normalized;
        case 'bool':
            if (is_bool($value)) {
                return $value;
            }
            $s = strtolower(trim((string)$value));
            if (in_array($s, ['true', '1'], true)) {
                return true;
            }
            if (in_array($s, ['false', '0'], true)) {
                return false;
            }
            throw new InvalidArgumentException(t('Boolean måste vara true eller false.'));
        case 'string':
            if (is_array($value) || is_object($value)) {
                throw new InvalidArgumentException(t('Ogiltigt strängvärde.'));
            }
            if (is_bool($value)) {
                return $value ? 'true' : 'false';
            }
            return (string)$value;
        default:
            throw new InvalidArgumentException(t('Okänd datatyp.'));
    }
}

/** Best-effort inference used by CSV imports that omit the type column. */
function guess_type_from_value(string $value): string
{
    $v = trim($value);
    if (in_array(strtolower($v), ['true', 'false'], true)) {
        return 'bool';
    }
    if (preg_match('/^[+-]?\d+$/', $v) && strlen(ltrim($v, '+-')) <= 19) {
        return 'int';
    }
    if (is_numeric($v)) {
        return 'float';
    }
    return 'string';
}

function type_label(string $type): string
{
    return match ($type) {
        'float' => 'Float',
        'int' => 'Integer',
        'uint' => t('Unsigned integer'),
        'bool' => 'Boolean',
        'string' => 'String',
        default => $type,
    };
}

function normalize_email_or_username(string $username): string
{
    return mb_strtolower(trim($username));
}

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? t('okänd'));
}

function request_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    $trustProxy = filter_var(getenv('TRUST_PROXY') ?: 'false', FILTER_VALIDATE_BOOLEAN);
    if ($trustProxy) {
        $proto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if ($proto === 'https' || str_starts_with($proto, 'https,')) {
            return true;
        }
    }
    return false;
}

function user_agent(): string
{
    return substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300);
}

function utc_now(): int
{
    return time();
}

function iso_utc(int $timestamp): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
}

/** Validate an InfluxDB organization name or ID passed through a request. */
function validate_org(string $org): string
{
    $org = trim($org);
    if ($org === '' || mb_strlen($org) > 200 || preg_match('/[\x00-\x1F\x7F]/', $org)) {
        throw new InvalidArgumentException(t('Organisation saknas eller är ogiltig.'));
    }
    return $org;
}

function validate_bucket(string $bucket): string
{
    return validate_name($bucket, 'Bucket', 255);
}

function audit_details(array $details): string
{
    $json = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        $json = '{}';
    }
    return strlen($json) > 4000 ? substr($json, 0, 4000) : $json;
}

/** Text representation of a typed value in CSV exports. */
function export_value_for_csv(mixed $value, string $type): string
{
    if ($value === null) {
        return '';
    }
    if ($type === 'bool') {
        return $value ? 'true' : 'false';
    }
    if ($type === 'float') {
        $encoded = json_encode((float)$value, JSON_PRESERVE_ZERO_FRACTION);
        return $encoded === false ? (string)$value : $encoded;
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    return (string)$value;
}
