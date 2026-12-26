<?php
declare(strict_types=1);

/**
 * Server-side, single-use, short-lived previews. The client only receives an
 * opaque ID and a trimmed view; the complete plan never leaves the server.
 */
final class PreviewStore
{
    public const TTL = 900;
    public const MAX_CHANGES_IN_VIEW = 500;

    public static function create(array $plan, int $userId): array
    {
        $now = time();
        $expires = $now + self::TTL;
        $id = bin2hex(random_bytes(16));
        $payload = json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($payload) > 24_000_000) {
            throw new ApiException(t('Förhandsgranskningen är för stor. Dela upp åtgärden i mindre delar.'), 422);
        }
        Database::pdo()->prepare('DELETE FROM previews WHERE expires_at < ?')->execute([$now]);
        Database::pdo()->prepare(
            'INSERT INTO previews (id, user_id, kind, connection_id, bucket, payload, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $id, $userId, (string)$plan['kind'], (int)$plan['connection_id'], (string)$plan['bucket'],
            $payload, $now, $expires,
        ]);
        return self::view($id, $plan, $now, $expires);
    }

    public static function view(string $id, array $plan, int $created, int $expires): array
    {
        $changes = array_values($plan['changes'] ?? []);
        $errors = array_values($plan['errors'] ?? []);
        return [
            'id' => $id,
            'kind' => (string)$plan['kind'],
            'title' => (string)($plan['title'] ?? ''),
            'connection_id' => (int)$plan['connection_id'],
            'connection_name' => (string)($plan['connection_name'] ?? ''),
            'bucket' => (string)$plan['bucket'],
            'target_bucket' => $plan['target_bucket'] ?? null,
            'target_measurement' => $plan['target_measurement'] ?? null,
            'counts' => $plan['counts'] ?? [],
            'warnings' => array_values($plan['warnings'] ?? []),
            'errors' => array_slice($errors, 0, 50),
            'error_count' => count($errors),
            'changes' => array_slice($changes, 0, self::MAX_CHANGES_IN_VIEW),
            'change_count' => count($changes),
            'apply_allowed' => $errors === [],
            'created_at' => iso_utc($created),
            'expires_at' => iso_utc($expires),
        ];
    }

    /** Validate ownership/expiry and atomically consume the preview. */
    public static function consume(string $id, int $userId): array
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM previews WHERE id = ? AND user_id = ?');
            $stmt->execute([$id, $userId]);
            $row = $stmt->fetch();
            if (!$row) {
                $pdo->rollBack();
                throw new ApiException(t('Förhandsgranskningen hittades inte eller har redan använts. Skapa en ny förhandsgranskning.'), 404);
            }
            if ((int)$row['expires_at'] < time()) {
                $pdo->prepare('DELETE FROM previews WHERE id = ?')->execute([$id]);
                $pdo->commit();
                throw new ApiException(t('Förhandsgranskningen har gått ut. Skapa en ny förhandsgranskning.'), 410);
            }
            $del = $pdo->prepare('DELETE FROM previews WHERE id = ? AND user_id = ?');
            $del->execute([$id, $userId]);
            if ($del->rowCount() !== 1) {
                $pdo->rollBack();
                throw new ApiException(t('Förhandsgranskningen är redan använd.'), 409);
            }
            $pdo->commit();
            $plan = json_decode((string)$row['payload'], true);
            if (!is_array($plan)) {
                throw new ApiException(t('Förhandsgranskningen är skadad. Skapa en ny.'), 422);
            }
            return $plan;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
