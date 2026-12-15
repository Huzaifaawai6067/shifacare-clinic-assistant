<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Response;
use App\Models\Appointment;
use App\Models\Conversation;
use App\Services\AppointmentService;

final class AppointmentController
{
    /**
     * POST confirm: { token | pending_id, decision: "confirm" | "cancel" }
     * "cancel" only discards the proposal (it does NOT cancel an appointment).
     */
    public function confirm(array $user): void
    {
        $body = request_json();
        $decision = strtolower((string) ($body['decision'] ?? 'confirm'));
        $token = is_string($body['token'] ?? null) && $body['token'] !== '' ? $body['token'] : null;
        $pendingId = isset($body['pending_id']) && (is_int($body['pending_id']) || ctype_digit((string) $body['pending_id'])) ? (int) $body['pending_id'] : null;
        if (!in_array($decision, ['confirm', 'cancel'], true)) {
            Response::error('VALIDATION_ERROR', 'decision must be "confirm" or "cancel".', 422);
        }
        if ($token === null && $pendingId === null) {
            Response::error('VALIDATION_ERROR', 'A confirmation token is required.', 422);
        }

        $service = new AppointmentService();
        $conversation = new Conversation();

        if ($decision === 'cancel') {
            $done = $token !== null ? $service->discardPending($user, $token) : $service->discardPendingById($user, $pendingId);
            $message = 'Okay, I have not changed anything. Your appointments stay exactly as they were.';
            $conversation->addMessage((int) $user['id'], 'assistant', $message, 'system');
            Response::success(['discarded' => $done, 'appointments' => $service->getMyAppointments((int) $user['id'])], $message);
        }

        $result = $token !== null ? $service->confirmAction($user, $token) : $service->confirmPendingById($user, $pendingId);
        $appointments = $service->getMyAppointments((int) $user['id']);
        if ($result['ok']) {
            $conversation->addMessage((int) $user['id'], 'assistant', $result['message'], 'system');
            $conversation->saveState((int) $user['id'], ['reset_version' => (new \App\Models\Setting())->resetVersion()]);
            Response::success(['action' => $result['action'], 'appointment_id' => $result['appointment_id'], 'appointments' => $appointments], $result['message']);
        }

        $alternatives = array_map(static fn($s) => ['datetime' => $s, 'display' => human_datetime($s), 'reply_text' => substr($s, 11, 5) . ' on ' . date('l j F', strtotime($s)) . ' is fine'], $result['alternatives'] ?? []);
        if ($alternatives !== []) {
            $text = $result['message'] . ' The nearest free slots are: ' . implode('; ', array_column($alternatives, 'display')) . '.';
            $conversation->addMessage((int) $user['id'], 'assistant', $text, 'system');
        }
        Response::error($result['code'], $result['message'], $result['status'], ['appointments' => $appointments, 'alternatives' => $alternatives]);
    }

    public function doctors(array $user): void
    {
        Response::success(['doctors' => (new AppointmentService())->getDoctors()]);
    }

    /** Patients get only their own; reception gets all (with filters). */
    public function appointments(array $user): void
    {
        if ($user['role'] === 'RECEPTION') {
            $doctorId = isset($_GET['doctor_id']) && ctype_digit((string) $_GET['doctor_id']) ? (int) $_GET['doctor_id'] : null;
            $date = isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $_GET['date']) ? (string) $_GET['date'] : null;
            $status = isset($_GET['status']) && in_array($_GET['status'], ['BOOKED', 'CANCELLED'], true) ? $_GET['status'] : null;
            $rows = (new Appointment())->allWithPatients($doctorId, $date);
            if ($status !== null) {
                $rows = array_values(array_filter($rows, static fn($r) => $r['status'] === $status));
            }
            Response::success(['scope' => 'all', 'appointments' => array_map(static fn($r) => Appointment::publicView($r, true), $rows)]);
        }
        Response::success(['scope' => 'mine', 'appointments' => (new AppointmentService())->getMyAppointments((int) $user['id'])]);
    }
}
