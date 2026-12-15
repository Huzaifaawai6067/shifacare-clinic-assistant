<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use PDO;

final class ChangeLog
{
    public function insert(PDO $pdo, array $entry): void
    {
        $stmt = $pdo->prepare(
            'INSERT INTO change_logs (appointment_id, patient_id, doctor_id, action, old_datetime, new_datetime,
                                      old_status, new_status, changed_by_user_id, changed_by_role)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $entry['appointment_id'], $entry['patient_id'], $entry['doctor_id'], $entry['action'],
            $entry['old_datetime'], $entry['new_datetime'], $entry['old_status'], $entry['new_status'],
            $entry['changed_by_user_id'], $entry['changed_by_role'],
        ]);
    }

    /** Reception-only: full history, newest first. */
    public function all(int $limit = 200): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT c.id, c.appointment_id, c.action, c.old_datetime, c.new_datetime, c.old_status, c.new_status,
                    c.changed_by_role, c.created_at, d.full_name AS doctor_name, p.full_name AS patient_name,
                    b.full_name AS changed_by_name
             FROM change_logs c
             JOIN doctors d ON d.id = c.doctor_id
             JOIN users p ON p.id = c.patient_id
             JOIN users b ON b.id = c.changed_by_user_id
             ORDER BY c.id DESC
             LIMIT ' . max(1, min(500, $limit))
        );
        $stmt->execute();
        return array_map([self::class, 'publicView'], $stmt->fetchAll());
    }

    public function deleteAll(PDO $pdo): void
    {
        $pdo->exec('DELETE FROM change_logs');
    }

    public static function publicView(array $row): array
    {
        $by = $row['changed_by_role'] === 'PATIENT' ? 'patient' : 'reception';
        $summary = match ($row['action']) {
            'BOOKED'      => 'Booked for ' . short_datetime($row['new_datetime']) . ' by ' . $by,
            'RESCHEDULED' => 'Rescheduled from ' . short_datetime($row['old_datetime']) . ' to ' . short_datetime($row['new_datetime']) . ' by ' . $by,
            'CANCELLED'   => 'Cancelled (was ' . short_datetime($row['old_datetime']) . ') by ' . $by,
            default       => $row['action'],
        };
        return [
            'id'             => (int) $row['id'],
            'appointment_id' => (int) $row['appointment_id'],
            'action'         => $row['action'],
            'patient_name'   => $row['patient_name'],
            'doctor_name'    => $row['doctor_name'],
            'old_datetime'   => $row['old_datetime'],
            'new_datetime'   => $row['new_datetime'],
            'old_status'     => $row['old_status'],
            'new_status'     => $row['new_status'],
            'changed_by'     => $row['changed_by_name'],
            'changed_by_role'=> $row['changed_by_role'],
            'created_at'     => $row['created_at'],
            'summary'        => $summary,
        ];
    }
}
