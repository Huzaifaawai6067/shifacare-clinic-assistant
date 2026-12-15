<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use PDO;

/**
 * Server-side proposals waiting for the patient's explicit Confirm.
 * The raw token is only ever sent to the browser; we store its SHA-256 hash.
 */
final class PendingConfirmation
{
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Creates a pending row. Older pending rows of the user are discarded.
     * @return array{token:string, id:int}
     */
    public function create(int $userId, string $action, ?int $appointmentId, int $doctorId, ?string $oldDt, ?string $newDt, array $snapshot, int $resetVersion): array
    {
        $this->discardForUser($userId);
        $token = bin2hex(random_bytes(32));
        $stmt = Database::pdo()->prepare(
            'INSERT INTO pending_confirmations (token_hash, user_id, action, appointment_id, doctor_id, old_datetime, new_datetime,
                                                snapshot_json, reset_version, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE))'
        );
        $stmt->execute([
            self::hashToken($token), $userId, $action, $appointmentId, $doctorId, $oldDt, $newDt,
            json_encode($snapshot), $resetVersion, CONFIRMATION_TTL_MINUTES,
        ]);
        return ['token' => $token, 'id' => (int) Database::pdo()->lastInsertId()];
    }

    public function findForUpdate(PDO $pdo, string $token): ?array
    {
        $stmt = $pdo->prepare('SELECT *, (expires_at < NOW()) AS is_expired FROM pending_confirmations WHERE token_hash = ? FOR UPDATE');
        $stmt->execute([self::hashToken($token)]);
        return $stmt->fetch() ?: null;
    }

    public function findByIdForUpdate(PDO $pdo, int $id): ?array
    {
        $stmt = $pdo->prepare('SELECT *, (expires_at < NOW()) AS is_expired FROM pending_confirmations WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /** The user's current, unexpired pending proposal (if any). */
    public function activeForUser(int $userId, int $resetVersion): ?array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT * FROM pending_confirmations
             WHERE user_id = ? AND status = 'PENDING' AND expires_at >= NOW() AND reset_version = ?
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$userId, $resetVersion]);
        return $stmt->fetch() ?: null;
    }

    public function markConfirmed(PDO $pdo, int $id): void
    {
        $pdo->prepare("UPDATE pending_confirmations SET status = 'CONFIRMED', used_at = NOW() WHERE id = ?")->execute([$id]);
    }

    public function discardById(int $id, int $userId): int
    {
        $stmt = Database::pdo()->prepare("UPDATE pending_confirmations SET status = 'DISCARDED', used_at = NOW() WHERE id = ? AND user_id = ? AND status = 'PENDING'");
        $stmt->execute([$id, $userId]);
        return $stmt->rowCount();
    }

    public function discardForUser(int $userId): void
    {
        Database::pdo()->prepare("UPDATE pending_confirmations SET status = 'DISCARDED', used_at = NOW() WHERE user_id = ? AND status = 'PENDING'")->execute([$userId]);
    }

    public function deleteAll(PDO $pdo): void
    {
        $pdo->exec('DELETE FROM pending_confirmations');
    }
}
