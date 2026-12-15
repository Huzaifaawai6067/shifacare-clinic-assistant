<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\Appointment;
use App\Models\ChangeLog;
use App\Models\Conversation;
use App\Models\PendingConfirmation;
use App\Models\Setting;

/**
 * Reception "Reset demo data": restores exactly the three seed appointments,
 * clears history, chats and pending confirmations - atomically.
 * Uses DELETE (not TRUNCATE) because TRUNCATE implicitly commits in MySQL.
 */
final class ResetService
{
    /** Same rows as database/database.sql. Keep the two in sync. */
    public const SEED_APPOINTMENTS = [
        ['id' => 1, 'patient_email' => 'bilal@shifacare.example', 'doctor_id' => 1, 'slot' => '2026-12-17 11:00:00', 'reason' => 'Seed appointment'],
        ['id' => 2, 'patient_email' => 'usama@shifacare.example', 'doctor_id' => 2, 'slot' => '2026-12-16 16:00:00', 'reason' => 'Seed appointment'],
        ['id' => 3, 'patient_email' => 'rabia@shifacare.example', 'doctor_id' => 3, 'slot' => '2026-12-17 11:00:00', 'reason' => 'Seed appointment (for her child)'],
    ];

    public function reset(): int
    {
        return Database::transaction(function (\PDO $pdo): int {
            $settings = new Setting();
            // Exclusive lock: waits for running confirmations and blocks new ones.
            $settings->lockExclusive($pdo);

            (new ChangeLog())->deleteAll($pdo);
            (new PendingConfirmation())->deleteAll($pdo);
            (new Conversation())->deleteAll($pdo);
            (new Appointment())->deleteAll($pdo);

            $insert = $pdo->prepare(
                "INSERT INTO appointments (id, patient_id, doctor_id, slot_datetime, status, reason)
                 SELECT ?, u.id, ?, ?, 'BOOKED', ? FROM users u WHERE u.email = ?"
            );
            foreach (self::SEED_APPOINTMENTS as $seed) {
                $insert->execute([$seed['id'], $seed['doctor_id'], $seed['slot'], $seed['reason'], $seed['patient_email']]);
                if ($insert->rowCount() !== 1) {
                    throw new \RuntimeException('Seed user missing: ' . $seed['patient_email']);
                }
            }
            return $settings->bumpResetVersion($pdo);
        });
    }
}
