<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use PDO;

final class Appointment
{
    private const SELECT = 'SELECT a.id, a.patient_id, a.doctor_id, a.slot_datetime, a.status, a.reason,
                                   a.created_at, a.updated_at, d.full_name AS doctor_name, d.specialty
                            FROM appointments a JOIN doctors d ON d.id = a.doctor_id';

    /** A patient's own appointments (BOOKED first, upcoming order). */
    public function forPatient(int $patientId, bool $bookedOnly = false): array
    {
        $sql = self::SELECT . ' WHERE a.patient_id = ?' . ($bookedOnly ? " AND a.status = 'BOOKED'" : '')
             . " ORDER BY (a.status = 'BOOKED') DESC, a.slot_datetime ASC";
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute([$patientId]);
        return $stmt->fetchAll();
    }

    /** Reception view: every appointment with patient name, optional filters. */
    public function allWithPatients(?int $doctorId = null, ?string $date = null): array
    {
        $sql = 'SELECT a.id, a.patient_id, a.doctor_id, a.slot_datetime, a.status, a.reason, a.updated_at,
                       d.full_name AS doctor_name, d.specialty, u.full_name AS patient_name, u.email AS patient_email
                FROM appointments a
                JOIN doctors d ON d.id = a.doctor_id
                JOIN users u ON u.id = a.patient_id
                WHERE 1 = 1';
        $params = [];
        if ($doctorId !== null) {
            $sql .= ' AND a.doctor_id = ?';
            $params[] = $doctorId;
        }
        if ($date !== null) {
            $sql .= ' AND a.slot_datetime >= ? AND a.slot_datetime < ?';
            $params[] = $date . ' 00:00:00';
            $params[] = date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00';
        }
        $sql .= ' ORDER BY a.slot_datetime ASC, a.id ASC';
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function find(int $id): ?array
    {
        $stmt = Database::pdo()->prepare(self::SELECT . ' WHERE a.id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /** Lock the row inside a transaction (SELECT ... FOR UPDATE). */
    public function findForUpdate(PDO $pdo, int $id): ?array
    {
        $stmt = $pdo->prepare('SELECT id, patient_id, doctor_id, slot_datetime, status FROM appointments WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /**
     * BOOKED slot start times for a doctor between two datetimes.
     * Returns only times - never patient identities.
     * @return array<string, true> set of 'Y-m-d H:i:s'
     */
    public function bookedSlots(int $doctorId, string $from, string $to, ?int $excludeAppointmentId = null): array
    {
        $sql = "SELECT slot_datetime FROM appointments
                WHERE doctor_id = ? AND status = 'BOOKED' AND slot_datetime >= ? AND slot_datetime < ?";
        $params = [$doctorId, $from, $to];
        if ($excludeAppointmentId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeAppointmentId;
        }
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        $set = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $slot) {
            $set[$slot] = true;
        }
        return $set;
    }

    public function isSlotBooked(int $doctorId, string $slot, ?int $excludeAppointmentId = null, ?PDO $pdo = null): bool
    {
        $sql = "SELECT COUNT(*) FROM appointments WHERE doctor_id = ? AND slot_datetime = ? AND status = 'BOOKED'";
        $params = [$doctorId, $slot];
        if ($excludeAppointmentId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeAppointmentId;
        }
        $stmt = ($pdo ?? Database::pdo())->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn() > 0;
    }

    /** Does this patient already hold another BOOKED appointment at the same time? */
    public function patientHasSlot(int $patientId, string $slot, ?int $excludeAppointmentId = null, ?PDO $pdo = null): bool
    {
        $sql = "SELECT COUNT(*) FROM appointments WHERE patient_id = ? AND slot_datetime = ? AND status = 'BOOKED'";
        $params = [$patientId, $slot];
        if ($excludeAppointmentId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeAppointmentId;
        }
        $stmt = ($pdo ?? Database::pdo())->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn() > 0;
    }

    public function insert(PDO $pdo, int $patientId, int $doctorId, string $slot, string $reason = 'Booked via AI assistant'): int
    {
        $stmt = $pdo->prepare("INSERT INTO appointments (patient_id, doctor_id, slot_datetime, status, reason) VALUES (?, ?, ?, 'BOOKED', ?)");
        $stmt->execute([$patientId, $doctorId, $slot, $reason]);
        return (int) $pdo->lastInsertId();
    }

    public function moveSlot(PDO $pdo, int $id, string $newSlot): void
    {
        $pdo->prepare('UPDATE appointments SET slot_datetime = ? WHERE id = ?')->execute([$newSlot, $id]);
    }

    public function cancel(PDO $pdo, int $id): void
    {
        $pdo->prepare("UPDATE appointments SET status = 'CANCELLED' WHERE id = ?")->execute([$id]);
    }

    public function deleteAll(PDO $pdo): void
    {
        $pdo->exec('DELETE FROM appointments');
    }

    /** Public shape for the frontend. */
    public static function publicView(array $row, bool $withPatient = false): array
    {
        $view = [
            'id'             => (int) $row['id'],
            'doctor_id'      => (int) $row['doctor_id'],
            'doctor_name'    => $row['doctor_name'],
            'specialty'      => $row['specialty'],
            'slot_datetime'  => $row['slot_datetime'],
            'date'           => substr($row['slot_datetime'], 0, 10),
            'time'           => substr($row['slot_datetime'], 11, 5),
            'display'        => human_datetime($row['slot_datetime']),
            'status'         => $row['status'],
        ];
        if ($withPatient) {
            $view['patient_id'] = (int) $row['patient_id'];
            $view['patient_name'] = $row['patient_name'];
            $view['updated_at'] = $row['updated_at'];
        }
        return $view;
    }
}
