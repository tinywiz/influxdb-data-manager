<?php
declare(strict_types=1);

/**
 * Explicit, confirmed deletion of one complete measurement.
 *
 * InfluxDB's Delete API removes points, not schema objects, but deleting every
 * point for a predicate makes the measurement disappear from query results and
 * from schema.measurements(). A writer that is still sending data will recreate
 * the measurement on its next write — the UI warns about this and asks the
 * administrator to stop data collection first.
 */
final class MeasurementDeleteService
{
    /** @return array<string,mixed> */
    public static function delete(array $input, int $userId): array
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
        $measurement = validate_measurement((string)($input['measurement'] ?? ''));
        $confirmName = trim((string)($input['confirm_name'] ?? ''));
        if ($confirmName !== $measurement) {
            throw new ApiException(t('Bekräftelsen måste exakt matcha measurementens namn.'), 422);
        }
        if (!MeasurementRebuildService::measurementExists($client, $bucket, $measurement, $org)) {
            throw new ApiException(t('Measurementen "{measurement}" hittades inte eller innehåller inga data.', [
                'measurement' => $measurement,
            ]), 404);
        }
        $client->delete(
            $bucket,
            MeasurementRebuildService::QUERY_START,
            MeasurementRebuildService::QUERY_STOP,
            OperationService::buildDeletePredicate($measurement, []),
            $org
        );
        Audit::log('measurement.delete', [
            'connection_id' => $connectionId,
            'org' => $org,
            'bucket' => $bucket,
            'measurement' => $measurement,
        ]);
        return [
            'ok' => true,
            'bucket' => $bucket,
            'measurement' => $measurement,
            'message' => t('Measurementen "{measurement}" har tagits bort.', ['measurement' => $measurement]),
        ];
    }
}
