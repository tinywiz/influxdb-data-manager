<?php
declare(strict_types=1);

final class Audit
{
    /**
     * Write an audit entry. Details must never contain passwords, API tokens or
     * other secrets – callers are responsible for filtering them out.
     */
    public static function log(string $action, array $details = [], ?int $userId = null, ?string $username = null): void
    {
        try {
            if ($username === null) {
                $u = Auth::userOrNull();
                if ($userId === null && $u !== null) {
                    $userId = (int)$u['id'];
                }
                if ($username === null && $u !== null) {
                    $username = (string)$u['username'];
                }
            }
            $stmt = Database::pdo()->prepare(
                'INSERT INTO audit_log (user_id, username, action, details, ip, created_at) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$userId, $username ?? '', $action, audit_details($details), client_ip(), utc_now()]);
        } catch (Throwable $e) {
            error_log(t('Kunde inte skriva audit-logg: ') . $e->getMessage());
        }
    }

    /** @return list<array<string,mixed>> */
    public static function recent(int $limit = 200, int $offset = 0): array
    {
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $stmt = Database::pdo()->prepare('SELECT id, user_id, username, action, details, ip, created_at FROM audit_log ORDER BY id DESC LIMIT ? OFFSET ?');
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->bindValue(2, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $decoded = json_decode((string)$row['details'], true);
            $row['details'] = is_array($decoded) ? $decoded : [];
            $row['created_at'] = iso_utc((int)$row['created_at']);
        }
        return $rows;
    }
}
