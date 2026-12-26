<?php
declare(strict_types=1);

/**
 * Small InfluxDB 2.x HTTP API client built on cURL.
 *
 * All user-supplied values must be validated/quoted by the caller before they
 * are placed in Flux. The client only deals with HTTP and error reporting.
 */
final class InfluxClient
{
    private string $baseUrl;
    private string $token;
    private int $timeout;

    public function __construct(string $baseUrl, private string $defaultOrg, string $token, ?int $timeout = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->token = $token;
        $this->timeout = $timeout ?? max(3, min(300, (int)(getenv('INFLUX_TIMEOUT') ?: 30)));
        if (!function_exists('curl_init')) {
            throw new RuntimeException(t('PHP-tillägget curl krävs för att kontakta InfluxDB.'));
        }
    }

    public function org(?string $org = null): string
    {
        return ($org !== null && trim($org) !== '') ? trim($org) : $this->defaultOrg;
    }

    private function buildUrl(string $path, array $query = []): string
    {
        $url = $this->baseUrl . '/' . ltrim($path, '/');
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        return $url;
    }

    /** @return array{status:int,body:string} */
    private function request(
        string $method,
        string $path,
        ?string $body = null,
        array $query = [],
        array $headers = [],
        ?int $timeout = null,
        bool $jsonAccept = true
    ): array {
        $ch = curl_init($this->buildUrl($path, $query));
        $headerList = ['Authorization: Token ' . $this->token, 'User-Agent: InfluxDB-Data-Manager/' . APP_VERSION];
        $hasAccept = false;
        foreach ($headers as $h) {
            if (stripos($h, 'Accept:') === 0) {
                $hasAccept = true;
            }
            $headerList[] = $h;
        }
        if ($jsonAccept && !$hasAccept) {
            $headerList[] = 'Accept: application/json';
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headerList,
            CURLOPT_TIMEOUT => $timeout ?? $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($response === false || $errno !== 0) {
            throw new InfluxException($this->networkError($error), 0);
        }
        if ($status < 200 || $status >= 300) {
            throw new InfluxException($this->errorMessage($status, (string)$response), $status);
        }
        return ['status' => $status, 'body' => (string)$response];
    }

    /**
     * Stream a query response to a temporary stream (spills to disk). Used for
     * exports so a large result is never held in PHP memory as one string.
     *
     * @return resource rewound temp stream
     */
    public function queryCsvToTemp(string $flux, ?string $org = null, ?int $timeout = null)
    {
        $fh = tmpfile();
        if ($fh === false) {
            throw new RuntimeException(t('Kunde inte skapa en temporär fil för exporten.'));
        }
        $ch = curl_init($this->buildUrl('/api/v2/query', ['org' => $this->org($org)]));
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $this->queryBody($flux),
            CURLOPT_HTTPHEADER => [
                'Authorization: Token ' . $this->token,
                'User-Agent: InfluxDB-Data-Manager/' . APP_VERSION,
                'Accept: application/csv',
                'Content-Type: application/json',
            ],
            CURLOPT_TIMEOUT => $timeout ?? max($this->timeout, (int)(getenv('EXPORT_TIMEOUT') ?: 120)),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FILE => $fh,
        ]);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($ok === false || $errno !== 0) {
            fclose($fh);
            throw new InfluxException($this->networkError($error), 0);
        }
        if ($status < 200 || $status >= 300) {
            rewind($fh);
            $text = (string)stream_get_contents($fh, 8192);
            fclose($fh);
            throw new InfluxException($this->errorMessage($status, $text), $status);
        }
        rewind($fh);
        return $fh;
    }

    /**
     * The query API only includes #datatype annotations when a dialect is
     * requested explicitly in a JSON query object. Those annotations are
     * needed to distinguish integers, unsigned integers, floats, booleans and
     * strings without guessing.
     */
    private function queryBody(string $flux): string
    {
        return json_encode([
            'query' => $flux,
            'type' => 'flux',
            'dialect' => [
                'annotations' => ['datatype', 'group', 'default'],
                'header' => true,
                'delimiter' => ',',
                'commentPrefix' => '#',
                'dateTimeFormat' => 'RFC3339Nano',
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function networkError(string $curlError): string
    {
        $detail = trim(str_replace($this->token, '***', $curlError));
        if (str_contains(strtolower($detail), 'timed out')) {
            return t('InfluxDB svarade inte i tid. Kontrollera URL:en, nätverket eller höj INFLUX_TIMEOUT.');
        }
        if (str_contains(strtolower($detail), 'resolve host') || str_contains(strtolower($detail), 'could not resolve')) {
            return t('Kunde inte slå upp InfluxDB-värden. Kontrollera URL:en och DNS.');
        }
        if (str_contains(strtolower($detail), 'refused')) {
            return t('Kunde inte ansluta till InfluxDB: anslutningen nekades. Kontrollera URL och port.');
        }
        return t('Kunde inte ansluta till InfluxDB: ') . ($detail !== '' ? $detail : t('okänt nätverksfel'));
    }

    private function errorMessage(int $status, string $body): string
    {
        $message = '';
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $m = $decoded['message'] ?? $decoded['error'] ?? '';
            if (is_string($m)) {
                $message = $m;
            }
        }
        if ($message === '') {
            $message = trim(strip_tags($body));
        }
        if (function_exists('mb_substr')) {
            $message = mb_substr($message, 0, 600);
        } else {
            $message = substr($message, 0, 600);
        }
        $message = str_replace($this->token, '***', $message);
        $message = preg_replace('/\s+/', ' ', $message) ?? $message;
        $prefix = match ($status) {
            401 => t('InfluxDB avvisade autentiseringen (HTTP 401). Kontrollera API-token och organisationen.'),
            403 => t('InfluxDB nekade åtkomst (HTTP 403). API-token saknar behörighet för åtgärden.'),
            404 => t('InfluxDB hittade inte resursen (HTTP 404). Kontrollera organisation, bucket och anslutning.'),
            default => t('InfluxDB svarade HTTP ') . $status . '.',
        };
        return $prefix . ($message !== '' ? ' ' . $message : '');
    }

    /** @return array<string,mixed> */
    public function health(): array
    {
        $r = $this->request('GET', '/health');
        $d = json_decode($r['body'], true);
        return is_array($d) ? $d : ['status' => 'pass', 'message' => $r['body']];
    }

    /** Lightweight request verifying that the token can access the organization. */
    public function verifyAccess(string $org): void
    {
        $this->request('GET', '/api/v2/buckets', null, ['org' => $this->org($org), 'limit' => 1]);
    }

    /** @return list<array<string,mixed>> */
    public function organizations(int $maxPages = 10): array
    {
        $out = [];
        $offset = 0;
        for ($page = 0; $page < $maxPages; $page++) {
            $r = $this->request('GET', '/api/v2/orgs', null, ['limit' => 100, 'offset' => $offset]);
            $j = json_decode($r['body'], true);
            $orgs = is_array($j['orgs'] ?? null) ? $j['orgs'] : [];
            foreach ($orgs as $o) {
                if (!is_array($o)) {
                    continue;
                }
                $out[] = [
                    'id' => (string)($o['id'] ?? ''),
                    'name' => (string)($o['name'] ?? ''),
                    'description' => (string)($o['description'] ?? ''),
                ];
            }
            if (count($orgs) < 100) {
                break;
            }
            $offset += 100;
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public function buckets(string $org, int $maxPages = 20): array
    {
        $out = [];
        $offset = 0;
        for ($page = 0; $page < $maxPages; $page++) {
            $r = $this->request('GET', '/api/v2/buckets', null, ['org' => $this->org($org), 'limit' => 100, 'offset' => $offset]);
            $j = json_decode($r['body'], true);
            $buckets = is_array($j['buckets'] ?? null) ? $j['buckets'] : [];
            foreach ($buckets as $b) {
                if (!is_array($b)) {
                    continue;
                }
                $retention = null;
                if (is_array($b['retentionRules'] ?? null)) {
                    foreach ($b['retentionRules'] as $rule) {
                        if (is_array($rule) && (int)($rule['everySeconds'] ?? 0) > 0) {
                            $retention = (int)$rule['everySeconds'];
                        }
                    }
                }
                $out[] = [
                    'id' => (string)($b['id'] ?? ''),
                    'name' => (string)($b['name'] ?? ''),
                    'description' => (string)($b['description'] ?? ''),
                    'type' => (string)($b['type'] ?? 'user'),
                    'retention_seconds' => $retention,
                ];
            }
            if (count($buckets) < 100) {
                break;
            }
            $offset += 100;
        }
        return $out;
    }

    public function queryCsv(string $flux, ?string $org = null): string
    {
        $r = $this->request(
            'POST',
            '/api/v2/query',
            $this->queryBody($flux),
            ['org' => $this->org($org)],
            ['Accept: application/csv', 'Content-Type: application/json'],
            null,
            false
        );
        return $r['body'];
    }

    /** @param list<string> $lines line-protocol lines for one bucket */
    public function write(string $bucket, array $lines, ?string $org = null): void
    {
        if ($lines === []) {
            return;
        }
        $this->request(
            'POST',
            '/api/v2/write',
            implode("\n", $lines) . "\n",
            ['org' => $this->org($org), 'bucket' => $bucket, 'precision' => 'ns'],
            ['Content-Type: text/plain; charset=utf-8']
        );
    }

    public function delete(string $bucket, string $start, string $stop, string $predicate, ?string $org = null): void
    {
        $payload = json_encode(['start' => $start, 'stop' => $stop, 'predicate' => $predicate], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->request(
            'POST',
            '/api/v2/delete',
            $payload,
            ['org' => $this->org($org), 'bucket' => $bucket],
            ['Content-Type: application/json']
        );
    }
}
