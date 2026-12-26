<?php
declare(strict_types=1);

/**
 * Preview-first data modification engine.
 *
 * Every write, move, copy, delete and import is first turned into a stored
 * server-side plan. The client only receives a trimmed preview and an opaque
 * ID. Applying consumes the preview; nothing is taken on trust from the client.
 */
final class OperationService
{
    /** @return array{client:InfluxClient,query:QueryService,connection:array<string,mixed>,org:string} */
    private static function context(array $input, int $userId): array
    {
        $connId = isset($input['connection_id']) && $input['connection_id'] !== ''
            ? (int)$input['connection_id']
            : (ConnectionService::activeId($userId) ?? 0);
        if ($connId <= 0) {
            throw new ApiException(t('Ingen InfluxDB-anslutning är konfigurerad.'), 422);
        }
        $connection = ConnectionService::get($connId);
        $token = ConnectionService::tokenFor($connection);
        $client = new InfluxClient((string)$connection['url'], (string)$connection['org'], $token);
        $orgInput = $input['org'] ?? null;
        $org = ($orgInput !== null && trim((string)$orgInput) !== '')
            ? validate_org((string)$orgInput)
            : (string)$connection['org'];
        return ['client' => $client, 'query' => new QueryService($client), 'connection' => $connection, 'org' => $org];
    }

    /**
     * @param list<array<string,mixed>> $raw
     * @return list<array{time:string,measurement:string,tags:array<string,string>,field:?string}>
     */
    private static function normalizeSelection(mixed $raw): array
    {
        if (!is_array($raw) || $raw === []) {
            throw new InvalidArgumentException(t('Du måste välja minst en datapunkt.'));
        }
        if (count($raw) > 5000) {
            throw new InvalidArgumentException(t('För många valda rader (max 5000).'));
        }
        $out = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException(t('Ogiltigt urval.'));
            }
            $time = validate_rfc3339((string)($item['time'] ?? ''), 'Tid');
            $measurement = validate_measurement((string)($item['measurement'] ?? ''));
            $tagsRaw = $item['tags'] ?? [];
            if (!is_array($tagsRaw)) {
                throw new InvalidArgumentException(t('Ogiltiga taggar i urvalet.'));
            }
            $tags = ImportParser::normalizeTags($tagsRaw);
            $field = null;
            if (isset($item['field']) && $item['field'] !== '') {
                $field = validate_field_key((string)$item['field']);
            }
            $out[] = ['time' => $time, 'measurement' => $measurement, 'tags' => $tags, 'field' => $field];
        }
        return $out;
    }

    /** @param list<array<string,string>> $tags */
    private static function selectorsFromSelection(array $selection): array
    {
        $out = [];
        foreach ($selection as $item) {
            $out[] = ['time' => $item['time'], 'measurement' => $item['measurement'], 'tags' => $item['tags']];
        }
        return $out;
    }

    private static function basePlan(string $kind, string $title, array $ctx, string $bucket): array
    {
        return [
            'kind' => $kind,
            'title' => $title,
            'connection_id' => (int)$ctx['connection']['id'],
            'connection_name' => (string)$ctx['connection']['name'],
            'bucket' => $bucket,
            'org' => $ctx['org'],
            'target_bucket' => null,
            'target_measurement' => null,
            'counts' => ['points' => 0, 'fields' => 0],
            'warnings' => [],
            'errors' => [],
            'changes' => [],
            'writes' => [],
            'deletes' => [],
        ];
    }

    private static function addError(array &$plan, string $message): void
    {
        if (count($plan['errors']) < 500) {
            $plan['errors'][] = $message;
        }
    }

    /**
     * @param list<array{time:string,measurement:string,tags:array<string,string>,field:?string}> $selection
     */
    public static function preview(array $input, int $userId): array
    {
        $ctx = self::context($input, $userId);
        $bucket = validate_bucket((string)($input['bucket'] ?? ''));
        if ($bucket === '') {
            throw new InvalidArgumentException(t('Bucket krävs.'));
        }
        $kind = (string)($input['kind'] ?? '');
        if ($kind === 'import') {
            $plan = self::buildImportPlan($input, $ctx, $bucket);
        } else {
            $selection = self::normalizeSelection($input['selection'] ?? []);
            $params = is_array($input['params'] ?? null) ? $input['params'] : [];
            $plan = match ($kind) {
                'transform' => self::buildTransformPlan($selection, $params, $ctx, $bucket),
                'delete' => self::buildDeletePlan($selection, $ctx, $bucket),
                'timestamp' => self::buildTimestampPlan($selection, $params, $ctx, $bucket),
                'measurement' => self::buildMeasurementPlan($selection, $params, $ctx, $bucket),
                'copy' => self::buildCopyPlan($selection, $params, $ctx, $bucket),
                default => throw new InvalidArgumentException(t('Okänd åtgärdstyp.')),
            };
        }
        $plan['created_at'] = time();
        $view = PreviewStore::create($plan, $userId);
        Audit::log('preview.create', [
            'kind' => $kind, 'bucket' => $bucket, 'points' => $plan['counts']['points'] ?? 0,
            'fields' => $plan['counts']['fields'] ?? 0, 'errors' => count($plan['errors']),
        ]);
        return $view;
    }

    /**
     * @param list<array{time:string,measurement:string,tags:array<string,string>,field:?string}> $selection
     */
    private static function buildTransformPlan(array $selection, array $params, array $ctx, string $bucket): array
    {
        $dedup = [];
        foreach ($selection as $item) {
            if ($item['field'] === null) {
                throw new InvalidArgumentException(t('Field krävs för värdeändringar.'));
            }
            $k = QueryService::pointKey($item['time'], $item['measurement'], $item['tags']) . "\x1f" . $item['field'];
            $dedup[$k] = $item;
        }
        $selection = array_values($dedup);
        $operation = (string)($params['operation'] ?? 'set');
        $operand = $params['operand'] ?? null;
        $targetType = trim((string)($params['target_type'] ?? ''));
        if ($targetType === '') {
            $targetType = null;
        }
        $titles = [
            'set' => t('Ange nya field-värden'),
            'multiply' => t('Multiplicera field-värden'),
            'divide' => t('Dividera field-värden'),
            'add' => t('Addera till field-värden'),
            'subtract' => t('Subtrahera från field-värden'),
            'convert' => t('Konvertera datatyper'),
        ];
        if (!in_array($operation, ValueTransformer::OPERATIONS, true)) {
            throw new InvalidArgumentException(t('Välj en giltig åtgärd.'));
        }
        $plan = self::basePlan('transform', $titles[$operation], $ctx, $bucket);
        $points = $ctx['query']->fetchPoints($bucket, self::selectorsFromSelection($selection), true, $ctx['org']);
        $uniquePoints = [];
        $typeChanged = false;
        $unchanged = 0;
        foreach ($selection as $item) {
            $pkey = QueryService::pointKey($item['time'], $item['measurement'], $item['tags']);
            $uniquePoints[$pkey] = true;
            $point = $points[$pkey];
            $field = (string)$item['field'];
            if (!isset($point['fields'][$field])) {
                throw new ApiException(t('Field-värdet "') . $field . t('" kunde inte hittas längre. Uppdatera data och försök igen.'), 409);
            }
            $before = $point['fields'][$field];
            try {
                $result = ValueTransformer::apply($before['value'], $before['type'], $operation, $operand, $targetType);
                if ($result['type'] !== $before['type']) {
                    $typeChanged = true;
                }
                if ($result['type'] === $before['type'] && $result['value'] === $before['value']) {
                    $unchanged++;
                }
                $plan['changes'][] = [
                    'action' => 'update',
                    'time' => $item['time'],
                    'measurement' => $item['measurement'],
                    'field' => $field,
                    'tags' => $item['tags'],
                    'before' => $before['value'],
                    'before_type' => $before['type'],
                    'after' => $result['value'],
                    'after_type' => $result['type'],
                ];
                $plan['writes'][] = [
                    'bucket' => $bucket,
                    'time' => $item['time'],
                    'measurement' => $item['measurement'],
                    'tags' => $item['tags'],
                    'fields' => [['field' => $field, 'value' => $result['value'], 'type' => $result['type']]],
                ];
            } catch (InvalidArgumentException $e) {
                self::addError($plan, $field . ' @ ' . $item['time'] . ': ' . $e->getMessage());
            }
        }
        $plan['counts'] = ['points' => count($uniquePoints), 'fields' => count($selection)];
        if ($typeChanged) {
            $plan['warnings'][] = t('Ett eller flera värden byter datatyp. InfluxDB lagrar field-typ per shard; om typen redan är etablerad i sharden kan skrivningen nekas.');
        }
        if ($unchanged > 0 && $unchanged === count($selection)) {
            $plan['warnings'][] = t('Åtgärden ändrar inga värden (alla är redan lika med resultatet).');
        }
        $plan['warnings'][] = t('Ändringar skriver över field-värdet på samma datapunkt. Övriga fields påverkas inte.');
        return $plan;
    }

    /**
     * @param list<array{time:string,measurement:string,tags:array<string,string>,field:?string}> $selection
     */
    private static function buildDeletePlan(array $selection, array $ctx, string $bucket): array
    {
        $points = $ctx['query']->fetchPoints($bucket, self::selectorsFromSelection($selection), true, $ctx['org']);
        $plan = self::basePlan('delete', t('Radera datapunkter'), $ctx, $bucket);
        $fields = 0;
        foreach ($points as $point) {
            foreach ($point['fields'] as $field => $f) {
                $fields++;
                $plan['changes'][] = [
                    'action' => 'delete',
                    'time' => $point['time'],
                    'measurement' => $point['measurement'],
                    'field' => $field,
                    'tags' => $point['tags'],
                    'before' => $f['value'],
                    'before_type' => $f['type'],
                    'after' => null,
                    'after_type' => null,
                ];
            }
            $plan['deletes'][] = ['time' => $point['time'], 'measurement' => $point['measurement'], 'tags' => $point['tags']];
        }
        $plan['counts'] = ['points' => count($points), 'fields' => $fields];
        $plan['warnings'][] = t('Radering tar bort hela InfluxDB-punkten: samtliga field-värden med samma measurement, taggar och tidpunkt försvinner. Det går inte att ångra.');
        $plan['title'] = t('Radera ') . count($points) . t(' datapunkter (') . $fields . t(' field-värden)');
        return $plan;
    }

    /** @param list<array{time:string,measurement:string,tags:array<string,string>,field:?string}> $selection */
    private static function buildTimestampPlan(array $selection, array $params, array $ctx, string $bucket): array
    {
        $mode = (string)($params['mode'] ?? 'add');
        $deltaSeconds = 0;
        $newTimeFixed = null;
        if ($mode === 'add') {
            $deltaRaw = trim((string)($params['delta_seconds'] ?? ''));
            if (!preg_match('/^-?\d{1,10}$/', $deltaRaw)) {
                throw new InvalidArgumentException(t('Ange ett heltal fler sekunder att flytta tidpunkterna med (kan vara negativt).'));
            }
            $deltaSeconds = (int)$deltaRaw;
            if ($deltaSeconds === 0) {
                throw new InvalidArgumentException(t('Tidsförskjutningen kan inte vara 0 sekunder.'));
            }
            if (abs($deltaSeconds) > 315_360_000) {
                throw new InvalidArgumentException(t('Tidsförskjutningen är för stor (max 10 år).'));
            }
        } elseif ($mode === 'set') {
            $newTimeFixed = validate_rfc3339((string)($params['new_time'] ?? ''), 'Ny tid');
        } else {
            throw new InvalidArgumentException(t('Ogiltigt tidsläge.'));
        }
        $points = $ctx['query']->fetchPoints($bucket, self::selectorsFromSelection($selection), true, $ctx['org']);
        $plan = self::basePlan('timestamp', t('Flytta tidpunkter'), $ctx, $bucket);
        $destinations = [];
        $destSources = [];
        $validSources = [];
        $fields = 0;
        foreach ($points as $pkey => $point) {
            $newNs = $mode === 'add' ? rfc3339_to_ns($point['time']) + $deltaSeconds * 1_000_000_000 : rfc3339_to_ns($newTimeFixed);
            if (!is_int($newNs)) {
                self::addError($plan, t('Den nya tiden för ') . $point['time'] . t(' ligger utanför det intervall som stöds.'));
                continue;
            }
            $newTime = ns_to_rfc3339($newNs);
            $destKey = QueryService::pointKey($newTime, $point['measurement'], $point['tags']);
            if ($destKey === $pkey) {
                self::addError($plan, t('Tidpunkten ') . $point['time'] . t(' ändras inte av åtgärden.'));
                continue;
            }
            if (isset($destSources[$destKey])) {
                self::addError($plan, t('Två valda punkter skulle få samma nya tid (') . $newTime . t(') för samma measurement och taggar.'));
                continue;
            }
            $destSources[$destKey] = $pkey;
            $destinations[] = ['time' => $newTime, 'measurement' => $point['measurement'], 'tags' => $point['tags']];
            $validSources[$pkey] = $newTime;
        }
        if ($destinations !== []) {
            $existing = $ctx['query']->fetchPoints($bucket, $destinations, false, $ctx['org']);
            foreach ($destinations as $dest) {
                $dk = QueryService::pointKey($dest['time'], $dest['measurement'], $dest['tags']);
                if (isset($existing[$dk])) {
                    self::addError($plan, t('En datapunkt finns redan vid måltiden ') . $dest['time'] . t(' för measurement "') . $dest['measurement'] . t('". Flytten blockeras för att undvika att befintliga värden skrivs över.'));
                }
            }
        }
        foreach ($points as $pkey => $point) {
            if (!isset($validSources[$pkey])) {
                continue;
            }
            $newTime = $validSources[$pkey];
            $writeFields = [];
            foreach ($point['fields'] as $field => $f) {
                $fields++;
                $writeFields[] = ['field' => $field, 'value' => $f['value'], 'type' => $f['type']];
                $plan['changes'][] = [
                    'action' => 'move',
                    'time' => $point['time'],
                    'measurement' => $point['measurement'],
                    'field' => $field,
                    'tags' => $point['tags'],
                    'before' => $f['value'],
                    'before_type' => $f['type'],
                    'after' => $f['value'],
                    'after_type' => $f['type'],
                    'new_time' => $newTime,
                    'new_measurement' => $point['measurement'],
                ];
            }
            $plan['writes'][] = ['bucket' => $bucket, 'time' => $newTime, 'measurement' => $point['measurement'], 'tags' => $point['tags'], 'fields' => $writeFields];
            $plan['deletes'][] = ['time' => $point['time'], 'measurement' => $point['measurement'], 'tags' => $point['tags']];
        }
        $plan['counts'] = ['points' => count($validSources), 'fields' => $fields];
        $plan['warnings'][] = t('Varje utvald datapunkt flyttas med alla sina field-värden: nya punkter skrivs först, därefter raderas originalen. Om skrivningen misslyckas utförs inga raderingar.');
        if ($mode === 'set' && count($points) > 1) {
            $plan['warnings'][] = t('Alla valda punkter får samma nya tid. Om de delar measurement och taggar skapas en kollision.');
        }
        return $plan;
    }

    /** @param list<array{time:string,measurement:string,tags:array<string,string>,field:?string}> $selection */
    private static function buildMeasurementPlan(array $selection, array $params, array $ctx, string $bucket): array
    {
        $newMeasurement = validate_measurement((string)($params['new_measurement'] ?? ''), t('Ny measurement'));
        $points = $ctx['query']->fetchPoints($bucket, self::selectorsFromSelection($selection), true, $ctx['org']);
        $plan = self::basePlan('measurement', t('Byt measurement'), $ctx, $bucket);
        $destinations = [];
        $allValid = true;
        foreach ($points as $point) {
            if ($point['measurement'] === $newMeasurement) {
                self::addError($plan, t('Measurement är redan "') . $newMeasurement . t('" för tidpunkten ') . $point['time'] . '.');
                $allValid = false;
                continue;
            }
            $destinations[] = ['time' => $point['time'], 'measurement' => $newMeasurement, 'tags' => $point['tags']];
        }
        if ($destinations !== []) {
            $existing = $ctx['query']->fetchPoints($bucket, $destinations, false, $ctx['org']);
            foreach ($destinations as $dest) {
                $dk = QueryService::pointKey($dest['time'], $dest['measurement'], $dest['tags']);
                if (isset($existing[$dk])) {
                    self::addError($plan, t('En datapunkt finns redan i measurement "') . $newMeasurement . t('" vid ') . $dest['time'] . t('. Flytten blockeras för att undvika att befintliga värden skrivs över.'));
                    $allValid = false;
                }
            }
        }
        $fields = 0;
        foreach ($points as $point) {
            $writeFields = [];
            foreach ($point['fields'] as $field => $f) {
                $fields++;
                $writeFields[] = ['field' => $field, 'value' => $f['value'], 'type' => $f['type']];
                $plan['changes'][] = [
                    'action' => 'move',
                    'time' => $point['time'],
                    'measurement' => $point['measurement'],
                    'field' => $field,
                    'tags' => $point['tags'],
                    'before' => $f['value'],
                    'before_type' => $f['type'],
                    'after' => $f['value'],
                    'after_type' => $f['type'],
                    'new_time' => $point['time'],
                    'new_measurement' => $newMeasurement,
                ];
            }
            if ($allValid) {
                $plan['writes'][] = ['bucket' => $bucket, 'time' => $point['time'], 'measurement' => $newMeasurement, 'tags' => $point['tags'], 'fields' => $writeFields];
                $plan['deletes'][] = ['time' => $point['time'], 'measurement' => $point['measurement'], 'tags' => $point['tags']];
            }
        }
        if (!$allValid) {
            // Do not present writable operations when any collision exists.
            $plan['writes'] = [];
            $plan['deletes'] = [];
        }
        $plan['counts'] = ['points' => count($points), 'fields' => $fields];
        $plan['warnings'][] = t('Alla field-värden flyttas till den nya measurementen. Nya punkter skrivs först; originalen raderas därefter. Om skrivningen misslyckas utförs inga raderingar.');
        $plan['warnings'][] = t('Datatypsschemat kan skilja mellan measurements. En skrivning kan nekas om typen inte är kompatibel i sharden.');
        return $plan;
    }

    /** @param list<array{time:string,measurement:string,tags:array<string,string>,field:?string}> $selection */
    private static function buildCopyPlan(array $selection, array $params, array $ctx, string $bucket): array
    {
        $targetBucket = validate_bucket((string)($params['target_bucket'] ?? ''));
        $targetBucket = validate_bucket($targetBucket);
        if ($targetBucket === '') {
            throw new InvalidArgumentException(t('Mål-bucket krävs.'));
        }
        $targetMeasurementRaw = trim((string)($params['target_measurement'] ?? ''));
        $targetMeasurement = $targetMeasurementRaw === '' ? null : validate_measurement($targetMeasurementRaw, t('Mål-measurement'));
        $deltaRaw = trim((string)($params['delta_seconds'] ?? '0'));
        if (!preg_match('/^-?\d{1,10}$/', $deltaRaw)) {
            throw new InvalidArgumentException(t('Tidsförskjutning måste vara ett heltal sekunder.'));
        }
        $deltaSeconds = (int)$deltaRaw;
        if (abs($deltaSeconds) > 315_360_000) {
            throw new InvalidArgumentException(t('Tidsförskjutningen är för stor (max 10 år).'));
        }
        $buckets = $ctx['client']->buckets($ctx['org']);
        $bucketNames = array_column($buckets, 'name');
        if (!in_array($targetBucket, $bucketNames, true)) {
            throw new InvalidArgumentException(t('Mål-bucketen "') . $targetBucket . t('" hittades inte eller så saknar token åtkomst till den.'));
        }
        $points = $ctx['query']->fetchPoints($bucket, self::selectorsFromSelection($selection), true, $ctx['org']);
        $plan = self::basePlan('copy', t('Kopiera datapunkter'), $ctx, $bucket);
        $plan['target_bucket'] = $targetBucket;
        $plan['target_measurement'] = $targetMeasurement;
        $destinations = [];
        $destInfo = [];
        foreach ($points as $pkey => $point) {
            $newMeasurement = $targetMeasurement ?? $point['measurement'];
            $newNs = rfc3339_to_ns($point['time']) + $deltaSeconds * 1_000_000_000;
            if (!is_int($newNs)) {
                self::addError($plan, t('Den nya tiden för ') . $point['time'] . t(' ligger utanför det intervall som stöds.'));
                continue;
            }
            $newTime = $deltaSeconds === 0 ? $point['time'] : ns_to_rfc3339($newNs);
            $dk = QueryService::pointKey($newTime, $newMeasurement, $point['tags']);
            if ($targetBucket === $bucket && $newTime === $point['time'] && $newMeasurement === $point['measurement']) {
                self::addError($plan, t('Käll- och målidentiteten är identisk för ') . $point['time'] . t('. Ändra mål-bucket, measurement eller tid.'));
                continue;
            }
            $destinations[] = ['time' => $newTime, 'measurement' => $newMeasurement, 'tags' => $point['tags']];
            $destInfo[$pkey] = ['time' => $newTime, 'measurement' => $newMeasurement, 'key' => $dk];
        }
        if ($destinations !== []) {
            $existing = $ctx['query']->fetchPoints($targetBucket, $destinations, false, $ctx['org']);
            foreach ($destInfo as $pkey => $info) {
                if (isset($existing[$info['key']])) {
                    self::addError($plan, t('Målet ') . $info['time'] . t(' i "') . $targetBucket . t('" (measurement "') . $info['measurement'] . t('") finns redan. Kopian blockeras för att undvika att befintliga värden skrivs över.'));
                }
            }
        }
        $fields = 0;
        foreach ($points as $pkey => $point) {
            if (!isset($destInfo[$pkey])) {
                continue;
            }
            $info = $destInfo[$pkey];
            $writeFields = [];
            foreach ($point['fields'] as $field => $f) {
                $fields++;
                $writeFields[] = ['field' => $field, 'value' => $f['value'], 'type' => $f['type']];
                $plan['changes'][] = [
                    'action' => 'copy',
                    'time' => $point['time'],
                    'measurement' => $point['measurement'],
                    'field' => $field,
                    'tags' => $point['tags'],
                    'before' => $f['value'],
                    'before_type' => $f['type'],
                    'after' => $f['value'],
                    'after_type' => $f['type'],
                    'new_time' => $info['time'],
                    'new_measurement' => $info['measurement'],
                    'new_bucket' => $targetBucket,
                ];
            }
            $plan['writes'][] = ['bucket' => $targetBucket, 'time' => $info['time'], 'measurement' => $info['measurement'], 'tags' => $point['tags'], 'fields' => $writeFields];
        }
        $plan['counts'] = ['points' => count($destInfo), 'fields' => $fields];
        $plan['warnings'][] = t('Kopierade punkter skrivs till målet; originalen lämnas orörda. Kollisioner med befintliga målpunkter blockeras.');
        return $plan;
    }

    private static function buildImportPlan(array $input, array $ctx, string $bucket): array
    {
        $format = (string)($input['format'] ?? '');
        $data = (string)($input['data'] ?? '');
        $rows = ImportParser::parse($format, $data);
        $writes = ImportParser::groupWrites($rows);
        $plan = self::basePlan('import', t('Importera data'), $ctx, $bucket);
        $existing = [];
        if (count($writes) <= 500) {
            $selectors = array_map(static fn(array $w): array => ['time' => $w['time'], 'measurement' => $w['measurement'], 'tags' => $w['tags']], $writes);
            $existing = $ctx['query']->fetchPoints($bucket, $selectors, false, $ctx['org']);
        }
        $overwrite = 0;
        $fieldCount = 0;
        foreach ($writes as $i => $w) {
            $pointKey = QueryService::pointKey($w['time'], $w['measurement'], $w['tags']);
            foreach ($w['fields'] as $f) {
                $fieldCount++;
                $before = $existing[$pointKey]['fields'][$f['field']] ?? null;
                if ($before !== null) {
                    $overwrite++;
                }
                $plan['changes'][] = [
                    'action' => 'import',
                    'time' => $w['time'],
                    'measurement' => $w['measurement'],
                    'field' => $f['field'],
                    'tags' => $w['tags'],
                    'before' => $before['value'] ?? null,
                    'before_type' => $before['type'] ?? null,
                    'after' => $f['value'],
                    'after_type' => $f['type'],
                ];
            }
            $plan['writes'][] = ['bucket' => $bucket, 'time' => $w['time'], 'measurement' => $w['measurement'], 'tags' => $w['tags'], 'fields' => $w['fields']];
        }
        $plan['counts'] = ['points' => count($writes), 'fields' => $fieldCount];
        $plan['warnings'][] = t('Importen skriver över befintliga field-värden med samma measurement, taggar, tid och field. Övriga fields påverkas inte.');
        if (count($writes) > 500) {
            $plan['warnings'][] = t('Kontroll av befintliga värden hoppades över för stora importer (fler än 500 punkter). Kontrollera urvalet i tabellen efter importen.');
        }
        if ($overwrite > 0) {
            $plan['warnings'][] = $overwrite . t(' befintliga field-värden kommer att skrivas över.');
        }
        $plan['warnings'][] = t('InfluxDB lagrar datatyp per field och shard. En typkonflikt kan göra att en del av importen nekas.');
        $plan['title'] = t('Importera ') . $fieldCount . t(' field-värden (') . count($writes) . t(' datapunkter)');
        return $plan;
    }

    /**
     * Apply a previously stored preview. The preview is consumed exactly once,
     * even if an InfluxDB write fails.
     */
    public static function apply(string $previewId, int $userId): array
    {
        $plan = PreviewStore::consume($previewId, $userId);
        if (!empty($plan['errors'])) {
            throw new ApiException(t('Förhandsgranskningen innehåller fel och kan inte tillämpas. Skapa en ny förhandsgranskning.'), 422);
        }
        $connection = ConnectionService::get((int)$plan['connection_id']);
        $token = ConnectionService::tokenFor($connection);
        $client = new InfluxClient((string)$connection['url'], (string)$connection['org'], $token);
        $org = (string)($plan['org'] ?? $connection['org']);
        $kind = (string)$plan['kind'];
        $writesByBucket = [];
        foreach (($plan['writes'] ?? []) as $w) {
            $bucket = (string)$w['bucket'];
            $timestamp = rfc3339_to_ns((string)$w['time']);
            $line = line_protocol_point((string)$w['measurement'], is_array($w['tags']) ? $w['tags'] : [], is_array($w['fields']) ? $w['fields'] : [], $timestamp);
            $writesByBucket[$bucket][] = ['line' => $line, 'fields' => count($w['fields'])];
        }
        $fieldsWritten = 0;
        $writeFailure = null;
        $allWritesOk = true;
        foreach ($writesByBucket as $bucket => $items) {
            $chunk = [];
            $chunkBytes = 0;
            $chunkFields = 0;
            $flush = static function () use (&$chunk, &$chunkBytes, &$chunkFields, &$fieldsWritten, &$allWritesOk, &$writeFailure, $client, $bucket, $org): void {
                if ($chunk === []) {
                    return;
                }
                try {
                    $client->write($bucket, $chunk, $org);
                    $fieldsWritten += $chunkFields;
                } catch (InfluxException $e) {
                    $allWritesOk = false;
                    if ($writeFailure === null) {
                        $writeFailure = $e->getMessage();
                    }
                }
                $chunk = [];
                $chunkBytes = 0;
                $chunkFields = 0;
            };
            foreach ($items as $item) {
                if ($allWritesOk === false) {
                    break;
                }
                if ($chunk !== [] && ($chunkBytes + strlen($item['line']) > 500000 || count($chunk) >= 1000)) {
                    $flush();
                }
                $chunk[] = $item['line'];
                $chunkBytes += strlen($item['line']);
                $chunkFields += $item['fields'];
            }
            if ($allWritesOk) {
                $flush();
            }
            if (!$allWritesOk) {
                break;
            }
        }

        $pointsDeleted = 0;
        $deleteTotal = count($plan['deletes'] ?? []);
        $deleteErrors = [];
        if ($allWritesOk) {
            foreach (($plan['deletes'] ?? []) as $d) {
                try {
                    $start = (string)$d['time'];
                    $stop = ns_to_rfc3339(rfc3339_to_ns($start) + 1);
                    $predicate = self::buildDeletePredicate((string)$d['measurement'], is_array($d['tags']) ? $d['tags'] : []);
                    $client->delete((string)$plan['bucket'], $start, $stop, $predicate, $org);
                    $pointsDeleted++;
                } catch (InfluxException $e) {
                    $deleteErrors[] = 'Punkt ' . $d['time'] . ': ' . $e->getMessage();
                }
            }
        }
        $ok = $allWritesOk && $deleteErrors === [];
        $message = self::applyMessage($kind, $fieldsWritten, $pointsDeleted, $deleteTotal, $allWritesOk, $deleteErrors, $writeFailure);
        $result = [
            'ok' => $ok,
            'kind' => $kind,
            'message' => $message,
            'fields_written' => $fieldsWritten,
            'points_deleted' => $pointsDeleted,
            'deletes_expected' => $deleteTotal,
            'errors' => array_slice(array_merge($writeFailure !== null ? [$writeFailure] : [], $deleteErrors), 0, 25),
        ];
        Audit::log('preview.apply', [
            'kind' => $kind, 'bucket' => (string)$plan['bucket'], 'ok' => $ok,
            'fields_written' => $fieldsWritten, 'points_deleted' => $pointsDeleted, 'deletes_expected' => $deleteTotal,
            'errors' => count($result['errors']),
        ]);
        return $result;
    }

    private static function applyMessage(
        string $kind,
        int $fieldsWritten,
        int $pointsDeleted,
        int $deleteTotal,
        bool $writesOk,
        array $deleteErrors,
        ?string $writeFailure
    ): string {
        if (!$writesOk) {
            $msg = t('Skrivningen till InfluxDB misslyckades: ') . ($writeFailure ?? t('okänt fel'))
                . t(' Inga raderingar har utförts. Kontrollera data innan du försöker igen – en del poster kan redan ha skrivits.');
            return $msg;
        }
        $base = match ($kind) {
            'transform' => $fieldsWritten . t(' field-värden uppdaterades.'),
            'import' => $fieldsWritten . t(' field-värden importerades.'),
            'delete' => $pointsDeleted . t(' av ') . $deleteTotal . t(' datapunkter raderades.'),
            'timestamp', 'measurement' => $pointsDeleted . t(' av ') . $deleteTotal . t(' datapunkter flyttades (') . $fieldsWritten . t(' field-värden skrevs).'),
            'copy' => $fieldsWritten . t(' field-värden kopierades till målet.'),
            default => $fieldsWritten . t(' field-värden skrevs.'),
        };
        if ($deleteErrors !== []) {
            $base .= ' ' . count($deleteErrors) . t(' radering(ar) misslyckades. Originals poster kan finnas kvar; skapa en ny förhandsgranskning för att försöka igen.');
        }
        return $base;
    }

    /** Build an InfluxQL delete predicate with quoted identifier and string values. */
    public static function buildDeletePredicate(string $measurement, array $tags): string
    {
        $parts = ['_measurement=' . self::influxString($measurement)];
        ksort($tags, SORT_STRING);
        foreach ($tags as $k => $v) {
            $key = (string)$k;
            $identifier = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) === 1
                ? $key
                : '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $key) . '"';
            $parts[] = $identifier . '=' . self::influxString((string)$v);
        }
        return implode(' AND ', $parts);
    }

    private static function influxString(string $s): string
    {
        $json = json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? '""' : $json;
    }
}
