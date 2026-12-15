<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\Appointment;
use App\Models\ChangeLog;
use App\Models\Doctor;
use App\Models\PendingConfirmation;
use App\Models\Setting;

/**
 * Proposals and the ONLY place where appointments are written.
 * Chat can only create a pending proposal; confirmAction() performs the change
 * inside a transaction after re-checking everything.
 */
final class AppointmentService
{
    private Appointment $appointments;
    private Doctor $doctors;
    private AvailabilityService $availability;
    private PendingConfirmation $pending;
    private Setting $settings;
    private ChangeLog $logs;

    public function __construct()
    {
        $this->appointments = new Appointment();
        $this->doctors = new Doctor();
        $this->availability = new AvailabilityService();
        $this->pending = new PendingConfirmation();
        $this->settings = new Setting();
        $this->logs = new ChangeLog();
    }

    public function getDoctors(): array
    {
        return array_values(array_map([Doctor::class, 'publicView'], $this->doctors->all()));
    }

    public function getMyAppointments(int $patientId): array
    {
        return array_map(static fn($a) => Appointment::publicView($a), $this->appointments->forPatient($patientId));
    }

    /** Patient's BOOKED appointment that they own, or null. */
    public function ownedBooked(int $patientId, ?int $appointmentId): ?array
    {
        if ($appointmentId === null) {
            return null;
        }
        $appt = $this->appointments->find($appointmentId);
        if ($appt === null || (int) $appt['patient_id'] !== $patientId) {
            return null;
        }
        return $appt;
    }

    /**
     * @return array{ok:bool, validation:array, alternatives?:array, pending?:array}
     */
    public function proposeBooking(array $user, int $doctorId, string $slot): array
    {
        $v = $this->availability->validateSlot($doctorId, $slot, (int) $user['id']);
        if (!$v['ok']) {
            return ['ok' => false, 'validation' => $v, 'alternatives' => $this->availability->alternativesFor($v, (int) $user['id'])];
        }
        $created = $this->pending->create((int) $user['id'], 'BOOK', null, $doctorId, null, $slot, [], $this->settings->resetVersion());
        return ['ok' => true, 'validation' => $v, 'pending' => $this->card($created, 'BOOK', null, $v['doctor'], null, $slot)];
    }

    public function proposeReschedule(array $user, int $appointmentId, string $newSlot): array
    {
        $appt = $this->ownedBooked((int) $user['id'], $appointmentId);
        if ($appt === null) {
            return ['ok' => false, 'validation' => ['ok' => false, 'code' => 'APPOINTMENT_NOT_FOUND', 'message' => 'I could not find that appointment in your account.', 'doctor' => null, 'slot' => null]];
        }
        if ($appt['status'] !== 'BOOKED') {
            return ['ok' => false, 'validation' => ['ok' => false, 'code' => 'APPOINTMENT_CANCELLED', 'message' => 'That appointment is cancelled, so it cannot be rescheduled. I can book a new appointment instead.', 'doctor' => null, 'slot' => null]];
        }
        if ($appt['slot_datetime'] === $newSlot) {
            return ['ok' => false, 'validation' => ['ok' => false, 'code' => 'SAME_SLOT', 'message' => 'Your appointment is already at ' . human_datetime($newSlot) . '. Nothing needs to change.', 'doctor' => null, 'slot' => null]];
        }
        $v = $this->availability->validateSlot((int) $appt['doctor_id'], $newSlot, (int) $user['id'], (int) $appt['id']);
        if (!$v['ok']) {
            return ['ok' => false, 'validation' => $v, 'alternatives' => $this->availability->alternativesFor($v, (int) $user['id'], (int) $appt['id']), 'appointment' => $appt];
        }
        $snapshot = ['slot_datetime' => $appt['slot_datetime'], 'status' => $appt['status'], 'doctor_id' => (int) $appt['doctor_id']];
        $created = $this->pending->create((int) $user['id'], 'RESCHEDULE', (int) $appt['id'], (int) $appt['doctor_id'], $appt['slot_datetime'], $newSlot, $snapshot, $this->settings->resetVersion());
        return ['ok' => true, 'validation' => $v, 'pending' => $this->card($created, 'RESCHEDULE', (int) $appt['id'], $v['doctor'], $appt['slot_datetime'], $newSlot)];
    }

    public function proposeCancellation(array $user, int $appointmentId): array
    {
        $appt = $this->ownedBooked((int) $user['id'], $appointmentId);
        if ($appt === null) {
            return ['ok' => false, 'validation' => ['ok' => false, 'code' => 'APPOINTMENT_NOT_FOUND', 'message' => 'I could not find that appointment in your account.', 'doctor' => null, 'slot' => null]];
        }
        if ($appt['status'] !== 'BOOKED') {
            return ['ok' => false, 'validation' => ['ok' => false, 'code' => 'APPOINTMENT_CANCELLED', 'message' => 'That appointment is already cancelled.', 'doctor' => null, 'slot' => null]];
        }
        if ($appt['slot_datetime'] < DateParserService::nowString()) {
            return ['ok' => false, 'validation' => ['ok' => false, 'code' => 'PAST_DATETIME', 'message' => 'That appointment is already in the past.', 'doctor' => null, 'slot' => null]];
        }
        $doctor = $this->doctors->find((int) $appt['doctor_id']);
        $snapshot = ['slot_datetime' => $appt['slot_datetime'], 'status' => $appt['status'], 'doctor_id' => (int) $appt['doctor_id']];
        $created = $this->pending->create((int) $user['id'], 'CANCEL', (int) $appt['id'], (int) $appt['doctor_id'], $appt['slot_datetime'], null, $snapshot, $this->settings->resetVersion());
        return ['ok' => true, 'validation' => ['ok' => true, 'code' => 'OK', 'message' => '', 'doctor' => $doctor, 'slot' => null], 'pending' => $this->card($created, 'CANCEL', (int) $appt['id'], $doctor, $appt['slot_datetime'], null)];
    }

    /**
     * Execute a pending proposal. Everything is re-checked inside one transaction.
     * @return array{ok:bool, code:string, message:string, status:int, alternatives?:array, appointment_id?:int}
     */
    public function confirmAction(array $user, string $token): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return $this->result(false, 'TOKEN_INVALID', 'This confirmation is not valid. Please ask again.', 400);
        }
        return $this->executeConfirmation($user, fn(\PDO $pdo) => $this->pending->findForUpdate($pdo, $token));
    }

    /**
     * Conversational "Yes": confirms the patient's CURRENT server-side proposal.
     * Same handler, same checks as the Confirm button. The AI is never involved.
     */
    public function confirmPendingById(array $user, int $pendingId): array
    {
        return $this->executeConfirmation($user, fn(\PDO $pdo) => $this->pending->findByIdForUpdate($pdo, $pendingId));
    }

    private function executeConfirmation(array $user, callable $loadPending): array
    {
        $userId = (int) $user['id'];
        $alternativesContext = null;

        try {
            return Database::transaction(function (\PDO $pdo) use ($user, $userId, $loadPending, &$alternativesContext) {
                // Shared lock: blocks while a Reset is running, and Reset waits for us.
                $currentVersion = $this->settings->lockShared($pdo);
                $p = $loadPending($pdo);

                if ($p === null || (int) $p['user_id'] !== $userId) {
                    return $this->result(false, 'TOKEN_INVALID', 'This confirmation is not valid for your account. Please ask again.', 403);
                }
                if ($p['status'] === 'CONFIRMED') {
                    return $this->result(false, 'ALREADY_CONFIRMED', 'This change was already confirmed. Nothing was done twice.', 409);
                }
                if ($p['status'] === 'DISCARDED') {
                    return $this->result(false, 'TOKEN_USED', 'This proposal was cancelled or replaced. Please ask again.', 409);
                }
                if ((int) $p['reset_version'] !== $currentVersion) {
                    return $this->result(false, 'DATA_RESET', 'The demo data was reset, so this proposal is no longer valid. Please ask again.', 409);
                }
                if ((int) $p['is_expired'] === 1) {
                    return $this->result(false, 'TOKEN_EXPIRED', 'This confirmation expired. Please ask again and confirm within ' . CONFIRMATION_TTL_MINUTES . ' minutes.', 410);
                }

                $action = $p['action'];
                $doctorId = (int) $p['doctor_id'];
                $newSlot = $p['new_datetime'];
                $snapshot = json_decode((string) $p['snapshot_json'], true) ?: [];
                $appointmentId = $p['appointment_id'] !== null ? (int) $p['appointment_id'] : null;
                $alternativesContext = ['doctor_id' => $doctorId, 'slot' => $newSlot, 'exclude' => $appointmentId];

                $current = null;
                if ($appointmentId !== null) {
                    $current = $this->appointments->findForUpdate($pdo, $appointmentId);
                    if ($current === null || (int) $current['patient_id'] !== $userId) {
                        return $this->result(false, 'APPOINTMENT_NOT_FOUND', 'That appointment no longer exists in your account.', 404);
                    }
                    if ($current['status'] !== 'BOOKED') {
                        return $this->result(false, 'APPOINTMENT_CANCELLED', 'That appointment is cancelled, so it cannot be changed.', 409);
                    }
                    if ($current['slot_datetime'] !== ($snapshot['slot_datetime'] ?? null) || (int) $current['doctor_id'] !== (int) ($snapshot['doctor_id'] ?? 0)) {
                        return $this->result(false, 'STALE_CONFIRMATION', 'Your appointment changed after this proposal was made. Please ask again so I can check the latest details.', 409);
                    }
                }

                if ($action !== 'CANCEL') {
                    // Re-validate every scheduling rule at the moment of confirmation.
                    $v = $this->availability->validateSlot($doctorId, $newSlot, $userId, $appointmentId);
                    if (!$v['ok']) {
                        $code = $v['code'];
                        return $this->result(false, $code, $v['message'], $code === 'SLOT_UNAVAILABLE' ? 409 : 422)
                            + ['alternatives' => $this->availability->alternativesFor($v, $userId, $appointmentId)];
                    }
                }

                $role = $user['role'];
                if ($action === 'BOOK') {
                    $appointmentId = $this->appointments->insert($pdo, $userId, $doctorId, $newSlot);
                    $this->logs->insert($pdo, [
                        'appointment_id' => $appointmentId, 'patient_id' => $userId, 'doctor_id' => $doctorId,
                        'action' => 'BOOKED', 'old_datetime' => null, 'new_datetime' => $newSlot,
                        'old_status' => null, 'new_status' => 'BOOKED', 'changed_by_user_id' => $userId, 'changed_by_role' => $role,
                    ]);
                    $message = 'Booked! Your appointment with ' . $this->doctorName($doctorId) . ' is on ' . human_datetime($newSlot) . '.';
                } elseif ($action === 'RESCHEDULE') {
                    $this->appointments->moveSlot($pdo, $appointmentId, $newSlot);
                    $this->logs->insert($pdo, [
                        'appointment_id' => $appointmentId, 'patient_id' => $userId, 'doctor_id' => $doctorId,
                        'action' => 'RESCHEDULED', 'old_datetime' => $current['slot_datetime'], 'new_datetime' => $newSlot,
                        'old_status' => 'BOOKED', 'new_status' => 'BOOKED', 'changed_by_user_id' => $userId, 'changed_by_role' => $role,
                    ]);
                    $message = 'Done! Your appointment with ' . $this->doctorName($doctorId) . ' moved from ' . human_datetime($current['slot_datetime']) . ' to ' . human_datetime($newSlot) . '. The old slot is now free.';
                } else {
                    $this->appointments->cancel($pdo, $appointmentId);
                    $this->logs->insert($pdo, [
                        'appointment_id' => $appointmentId, 'patient_id' => $userId, 'doctor_id' => $doctorId,
                        'action' => 'CANCELLED', 'old_datetime' => $current['slot_datetime'], 'new_datetime' => null,
                        'old_status' => 'BOOKED', 'new_status' => 'CANCELLED', 'changed_by_user_id' => $userId, 'changed_by_role' => $role,
                    ]);
                    $message = 'Cancelled. Your appointment with ' . $this->doctorName($doctorId) . ' on ' . human_datetime($current['slot_datetime']) . ' is cancelled and the slot is free again.';
                }

                $this->pending->markConfirmed($pdo, (int) $p['id']);
                return $this->result(true, 'CONFIRMED', $message, 200) + ['appointment_id' => $appointmentId, 'action' => $action];
            });
        } catch (\PDOException $e) {
            if (Database::isDuplicateKey($e)) {
                // Another patient won the race for this slot at the same moment.
                $alts = [];
                if ($alternativesContext !== null && $alternativesContext['slot'] !== null) {
                    $alts = $this->availability->findNearestAvailableSlots($alternativesContext['doctor_id'], $alternativesContext['slot'], 3, $alternativesContext['exclude'], $userId);
                }
                return $this->result(false, 'SLOT_UNAVAILABLE', 'Sorry, that slot was just booked by someone else. Nothing was changed.', 409) + ['alternatives' => $alts];
            }
            throw $e;
        }
    }

    /** The current proposal as a card (without the token) - used after a page refresh. */
    public function currentPendingCard(array $user): ?array
    {
        $p = $this->pending->activeForUser((int) $user['id'], $this->settings->resetVersion());
        if ($p === null) {
            return null;
        }
        $doctor = $this->doctors->find((int) $p['doctor_id']);
        $card = $this->card(['token' => null, 'id' => (int) $p['id']], $p['action'], $p['appointment_id'] !== null ? (int) $p['appointment_id'] : null, $doctor, $p['old_datetime'], $p['new_datetime']);
        return $card;
    }

    public function discardPendingById(array $user, int $pendingId): bool
    {
        return $this->pending->discardById($pendingId, (int) $user['id']) > 0;
    }

    /** Patient pressed Cancel/No on a proposal: discard it, change nothing else. */
    public function discardPending(array $user, ?string $token = null): bool
    {
        $userId = (int) $user['id'];
        if ($token === null) {
            $this->pending->discardForUser($userId);
            return true;
        }
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return false;
        }
        $stmt = Database::pdo()->prepare('SELECT id FROM pending_confirmations WHERE token_hash = ? AND user_id = ?');
        $stmt->execute([PendingConfirmation::hashToken($token), $userId]);
        $id = $stmt->fetchColumn();
        return $id !== false && $this->pending->discardById((int) $id, $userId) > 0;
    }

    /** The confirmation-card object the frontend renders. */
    private function card(array $created, string $action, ?int $appointmentId, array $doctor, ?string $old, ?string $new): array
    {
        return [
            'token'           => $created['token'],
            'pending_id'      => $created['id'],
            'action'          => $action,
            'appointment_id'  => $appointmentId,
            'doctor_id'       => $doctor['id'],
            'doctor_name'     => $doctor['full_name'],
            'specialty'       => $doctor['specialty'],
            'old_datetime'    => $old,
            'new_datetime'    => $new,
            'old_display'     => $old ? human_datetime($old) : null,
            'new_display'     => $new ? human_datetime($new) : null,
            'expires_in_seconds' => CONFIRMATION_TTL_MINUTES * 60,
        ];
    }

    private function doctorName(int $id): string
    {
        return $this->doctors->find($id)['full_name'] ?? 'the doctor';
    }

    private function result(bool $ok, string $code, string $message, int $status): array
    {
        return ['ok' => $ok, 'code' => $code, 'message' => $message, 'status' => $status];
    }
}
