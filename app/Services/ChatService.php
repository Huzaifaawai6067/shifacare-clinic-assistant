<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Appointment;
use App\Models\Conversation;
use App\Models\Doctor;
use App\Models\PendingConfirmation;
use App\Models\Setting;
use App\Models\User;

/**
 * Orchestrates one chat turn:
 *   safety check -> Yes/No on a pending proposal -> understand (AI, else local)
 *   -> merge with conversation memory -> validate with real data -> propose.
 * It NEVER mutates appointments except through AppointmentService::confirm*().
 */
final class ChatService
{
    private Conversation $conversation;
    private Setting $settings;
    private PendingConfirmation $pending;
    private Appointment $appointmentModel;
    private Doctor $doctors;
    private AppointmentService $appointments;
    private AvailabilityService $availability;
    private LocalIntentService $local;
    private SafetyService $safety;
    private AIService $ai;

    public function __construct(?AIService $ai = null)
    {
        $this->conversation = new Conversation();
        $this->settings = new Setting();
        $this->pending = new PendingConfirmation();
        $this->appointmentModel = new Appointment();
        $this->doctors = new Doctor();
        $this->appointments = new AppointmentService();
        $this->availability = new AvailabilityService();
        $this->local = new LocalIntentService();
        $this->safety = new SafetyService();
        $this->ai = $ai ?? new AIService();
    }

    /** Main entry point. Returns the payload for the API response. */
    public function handle(array $user, string $message): array
    {
        $userId = (int) $user['id'];
        $resetVersion = $this->settings->resetVersion();
        $state = $this->loadState($userId, $resetVersion);
        $this->conversation->addMessage($userId, 'user', $message);

        $booked = $this->bookedUpcoming($userId);
        $pending = $this->pending->activeForUser($userId, $resetVersion);

        // 1. Safety first - before any booking logic.
        $safetyClass = $this->safety->classify($message);
        if ($safetyClass !== SafetyService::NONE) {
            return $this->finish($user, $state, $this->safetyResponse($user, $safetyClass, $state), 'safety');
        }

        $local = $this->local->interpret($message, $booked, $state);

        // 2. Plain Yes / No on the CURRENT server-side proposal (never decided by the AI).
        if ($pending !== null) {
            if ($local['yes']) {
                return $this->finish($user, $state, $this->confirmViaChat($user, $pending, $state), 'system');
            }
            if ($local['no']) {
                $this->appointments->discardPending($user);
                $state = $this->clearFlow($state);
                return $this->finish($user, $state, ['reply' => 'Okay, I have not changed anything. Your appointments stay exactly as they were.', 'pending_discarded' => true], 'system');
            }
            // Any other message replaces the old proposal, so a later "Yes" can never
            // confirm something the patient has moved on from.
            $this->appointments->discardPending($user);
            $replacedPending = true;
        } else {
            if ($local['no']) {
                $state = $this->clearFlow($state);
                return $this->finish($user, $state, ['reply' => 'Okay, nothing has been booked or changed. Let me know if you need anything else.'], 'system');
            }
            if ($local['yes'] && !empty($state['offers']['slots']) && count($state['offers']['slots']) === 1) {
                $local['action'] = 'NONE';
                $local['ordinal'] = 1;
            } elseif ($local['yes'] && !empty($state['last_failed'])) {
                return $this->finish($user, $state, ['reply' => 'Please pick one of the times I suggested (for example "11:30 is fine"), or tell me another day and time.', 'alternatives' => $this->altView($state['offers'] ?? null)], 'system');
            }
        }

        // 3. Understand the request: AI first (if configured), local parser as fallback.
        $source = 'local';
        $notice = null;
        $interp = $local;
        if ($this->ai->isConfigured()) {
            $ai = $this->ai->interpret($this->buildPrompt($user, $booked, $state), $this->historyForAi($userId), $message, array_keys($this->doctors->all()));
            if ($ai['ok']) {
                $data = $ai['data'];
                if ($data['safety'] !== 'NONE') {
                    $map = ['EMERGENCY' => SafetyService::EMERGENCY, 'MEDICAL' => SafetyService::MEDICAL, 'PRIVACY' => SafetyService::PRIVACY];
                    return $this->finish($user, $state, $this->safetyResponse($user, $map[$data['safety']], $state), 'safety');
                }
                $interp = $this->mergeAiWithLocal($data, $local, $booked);
                $source = 'ai';
                $aiProvider = $ai['provider'] ?? null;
            } else {
                $notice = $this->aiFailureNotice($ai['error'] ?? 'AI_UNAVAILABLE');
            }
        }

        // 4. Merge with conversation memory (offered slots, missing details).
        $interp = $this->applyConversationContext($interp, $state, $booked);

        // 5. Execute with real data.
        $response = $this->execute($user, $interp, $state, $booked);
        if ($notice !== null) {
            $response['notice'] = $notice;
        }
        if (!empty($replacedPending)) {
            $response['pending_discarded'] = true;
        }
        if ($source === 'ai' && !empty($aiProvider)) {
            $response['source_label'] = 'AI assistant (' . $aiProvider . ')';
        }
        return $this->finish($user, $state, $response, $source);
    }

    /** Descriptive loading messages computed locally (fast, no AI call). */
    public function loadingSteps(array $user, string $message): array
    {
        $userId = (int) $user['id'];
        $state = $this->conversation->getState($userId);
        $booked = $this->bookedUpcoming($userId);
        if ($this->safety->classify($message) === SafetyService::EMERGENCY) {
            return ['Checking your message...'];
        }
        $local = $this->applyConversationContext($this->local->interpret($message, $booked, $state), $state, $booked);
        $steps = [$this->ai->isConfigured() ? 'Understanding your request with the AI assistant...' : 'Understanding your request...'];
        if ($local['yes'] || $local['no']) {
            return ['Processing your answer...'];
        }
        $doctorId = $local['doctor_id'];
        $appt = null;
        if (in_array($local['action'], ['RESCHEDULE', 'CANCEL'], true)) {
            $steps[] = 'Finding your appointment...';
            $appt = $this->findBooked($booked, $local['appointment_id']) ?? (count($booked) === 1 ? $booked[0] : null);
            $doctorId = $appt ? (int) $appt['doctor_id'] : $doctorId;
        }
        $doctor = $doctorId ? $this->doctors->find((int) $doctorId) : null;
        $date = $local['date'] ?? null;
        if ($date === null && $local['action'] === 'RESCHEDULE' && $appt && $local['time']) {
            $date = substr($appt['slot_datetime'], 0, 10);
        }
        if ($local['action'] === 'CANCEL') {
            $steps[] = 'Preparing your cancellation request...';
        } elseif ($doctor && $date) {
            $steps[] = 'Checking ' . $doctor['full_name'] . "'s availability on " . human_date($date) . '...';
            $steps[] = 'Looking for the nearest free slots if needed...';
        } elseif ($doctor) {
            $steps[] = 'Checking ' . $doctor['full_name'] . "'s schedule...";
        } else {
            $steps[] = 'Checking the clinic schedule...';
        }
        $steps[] = 'Preparing your answer...';
        return $steps;
    }

    // ------------------------------------------------------------------
    // Interpretation helpers
    // ------------------------------------------------------------------

    /** AI decides intent; deterministic parser overrides explicit dates/times/doctors it found. */
    private function mergeAiWithLocal(array $ai, array $local, array $booked): array
    {
        $merged = $local;
        $merged['source'] = 'ai';
        $merged['ai_reply'] = $ai['reply'];
        $action = $ai['action'];
        if ($action === 'NONE' && in_array($local['action'], ['BOOK', 'RESCHEDULE', 'CANCEL', 'AVAILABILITY', 'SHOW_APPOINTMENTS', 'LIST_DOCTORS'], true)) {
            $action = $local['action'];   // AI unsure, local parser clearly understood
        }
        $merged['action'] = $action;
        $merged['doctor_id'] = $local['doctor_id'] ?? $ai['doctor_id'];
        $merged['date'] = $local['date'] ?? ($local['date_invalid'] ? null : $ai['date']);
        $merged['time'] = $local['time'] ?? ($local['time_invalid'] ? null : $ai['time']);
        $aiAppt = $ai['appointment_id'] !== null && $this->findBooked($booked, $ai['appointment_id']) ? $ai['appointment_id'] : null;
        $merged['appointment_id'] = $local['appointment_id'] ?? $aiAppt;
        // If AI picked an appointment and the patient said "same time"/no time, keep the old time.
        return $merged;
    }

    /** Fill gaps from memory: offered slots, partially collected requests. */
    private function applyConversationContext(array $i, array $state, array $booked): array
    {
        $offers = $state['offers'] ?? null;
        $partial = $state['partial'] ?? null;
        $isNewExplicit = in_array($i['action'], ['CANCEL', 'SHOW_APPOINTMENTS', 'LIST_DOCTORS'], true);

        // Picking one of the offered slots
        if (!$isNewExplicit && $offers && !empty($offers['slots']) && ($i['time'] || $i['ordinal'] || $i['date'])) {
            $sameDoctor = $i['doctor_id'] === null || (int) $i['doctor_id'] === (int) $offers['doctor_id'];
            if ($sameDoctor && in_array($i['action'], ['NONE', 'GREETING', $offers['action'], 'BOOK', 'AVAILABILITY'], true)) {
                $match = $this->matchOffer($offers['slots'], $i);
                if ($match !== null) {
                    $i['action'] = $offers['action'];
                    $i['doctor_id'] = (int) $offers['doctor_id'];
                    $i['appointment_id'] = $offers['appointment_id'] ?? $i['appointment_id'];
                    $i['date'] = substr($match, 0, 10);
                    $i['time'] = substr($match, 11, 5);
                    $i['from_offer'] = true;
                    return $i;
                }
                // Not one of the offers but a new time/day for the same request ("what about 12?")
                if ($i['action'] === 'NONE' || $i['action'] === 'GREETING') {
                    $i['action'] = $offers['action'];
                    $i['doctor_id'] ??= (int) $offers['doctor_id'];
                    $i['appointment_id'] ??= $offers['appointment_id'] ?? null;
                    $i['date'] ??= $offers['date'] ?? substr($offers['slots'][0], 0, 10);
                    return $i;
                }
            }
        }

        // Continue a partially collected request ("Which doctor?" -> "the dentist")
        if ($partial && !$isNewExplicit) {
            // A fresh request that names its own doctor or day starts over instead of
            // inheriting stale details (e.g. an old time) from an earlier question.
            $freshRequest = $i['action'] === $partial['action'] && (
                ($i['doctor_id'] !== null && (int) $i['doctor_id'] !== (int) ($partial['doctor_id'] ?? 0))
                || ($i['date'] !== null && ($partial['date'] ?? null) !== null && $i['date'] !== $partial['date'])
            );
            $continuing = !$freshRequest && (in_array($i['action'], ['NONE', 'GREETING', 'AVAILABILITY'], true) || $i['action'] === $partial['action']);
            if ($continuing) {
                $i['action'] = $partial['action'];
                $i['doctor_id'] ??= $partial['doctor_id'] ?? null;
                $i['appointment_id'] ??= $partial['appointment_id'] ?? null;
                $i['date'] ??= $partial['date'] ?? null;
                $i['time'] ??= $partial['time'] ?? null;
                $i['same_time'] = $i['same_time'] || !empty($partial['same_time']);
            }
        }
        return $i;
    }

    private function matchOffer(array $slots, array $i): ?string
    {
        if ($i['ordinal'] && isset($slots[$i['ordinal'] - 1]) && !$i['time']) {
            return $slots[$i['ordinal'] - 1];
        }
        $candidates = $slots;
        if ($i['date']) {
            $candidates = array_values(array_filter($candidates, static fn($s) => str_starts_with($s, $i['date'])));
        }
        if ($i['time']) {
            $candidates = array_values(array_filter($candidates, static fn($s) => substr($s, 11, 5) === $i['time']));
        }
        return count($candidates) === 1 ? $candidates[0] : null;
    }

    // ------------------------------------------------------------------
    // Execution
    // ------------------------------------------------------------------

    private function execute(array $user, array $i, array &$state, array $booked): array
    {
        if ($i['date_invalid'] && $i['date'] === null) {
            return ['reply' => "That date (\"{$i['date_raw']}\") does not exist on the calendar. Please give a real date, for example Friday 18 December 2026."];
        }
        if ($i['time_invalid'] && $i['time'] === null) {
            return ['reply' => 'That time is not valid. Please use a time like 11:00, 11:30 or 4 pm.'];
        }

        return match ($i['action']) {
            'BOOK'              => $this->doBook($user, $i, $state),
            'RESCHEDULE'        => $this->doReschedule($user, $i, $state, $booked),
            'CANCEL'            => $this->doCancel($user, $i, $state, $booked),
            'AVAILABILITY'      => $this->doAvailability($i, $state),
            'SHOW_APPOINTMENTS' => ['reply' => $this->appointmentsText((int) $user['id'])],
            'LIST_DOCTORS'      => ['reply' => $this->doctorsText()],
            'GREETING'          => ['reply' => 'Assalam-o-Alaikum ' . explode(' ', $user['full_name'])[0] . '! I can book, reschedule or cancel your appointments. For example: "Book me with the dentist on Wednesday at 4" or "Parson busy hoon, Friday kar do".'],
            default             => $this->doNone($user, $i),
        };
    }

    private function doBook(array $user, array $i, array &$state): array
    {
        $doctorId = $i['doctor_id'] ? (int) $i['doctor_id'] : null;
        $partial = ['action' => 'BOOK', 'doctor_id' => $doctorId, 'date' => $i['date'], 'time' => $i['time'], 'appointment_id' => null];

        if ($doctorId === null) {
            $state['partial'] = $partial;
            return ['reply' => 'Which doctor would you like to see? ' . $this->doctorsText()];
        }
        $doctor = $this->doctors->find($doctorId);
        if ($i['date'] === null) {
            $state['partial'] = $partial;
            return ['reply' => "Which day would you like to see {$doctor['full_name']}? {$doctor['full_name']} works " . Doctor::daysLabel($doctor) . ', ' . Doctor::hoursLabel($doctor) . '.'];
        }
        if ($i['time'] === null) {
            return $this->offerSlotsForDay($doctor, $i['date'], 'BOOK', null, $state, (int) $user['id']);
        }

        $slot = $i['date'] . ' ' . $i['time'] . ':00';
        $result = $this->appointments->proposeBooking($user, $doctorId, $slot);
        return $this->proposalResponse($result, 'BOOK', $doctorId, null, $state, $slot);
    }

    private function doReschedule(array $user, array $i, array &$state, array $booked): array
    {
        $appt = $this->resolveAppointment($i, $booked, $state, 'RESCHEDULE', $choiceReply);
        if ($appt === null) {
            return $choiceReply;
        }
        $oldDate = substr($appt['slot_datetime'], 0, 10);
        $oldTime = substr($appt['slot_datetime'], 11, 5);
        $date = $i['date'];
        $time = $i['time'];
        if ($date === null && $time === null && !empty($i['shift_minutes'])) {
            // "one hour later" -> same day, shifted time
            $shifted = strtotime($appt['slot_datetime']) + $i['shift_minutes'] * 60;
            $date = date('Y-m-d', $shifted);
            $time = date('H:i', $shifted);
        }
        if ($date === null && $time !== null && empty($i['same_time'])) {
            $date = $oldDate;                      // "move it to 12:00" -> same day
        }
        if ($date === null) {
            $state['partial'] = ['action' => 'RESCHEDULE', 'appointment_id' => (int) $appt['id'], 'doctor_id' => (int) $appt['doctor_id'], 'date' => null, 'time' => $time, 'same_time' => $i['same_time']];
            return ['reply' => 'Which day would you like to move your appointment with ' . $appt['doctor_name'] . ' (' . human_datetime($appt['slot_datetime']) . ') to?'];
        }
        if ($time === null || !empty($i['same_time'])) {
            $time = $i['same_time'] || $time === null ? $oldTime : $time;
        }
        $slot = $date . ' ' . $time . ':00';
        $result = $this->appointments->proposeReschedule($user, (int) $appt['id'], $slot);
        return $this->proposalResponse($result, 'RESCHEDULE', (int) $appt['doctor_id'], (int) $appt['id'], $state, $slot);
    }

    private function doCancel(array $user, array $i, array &$state, array $booked): array
    {
        $appt = $this->resolveAppointment($i, $booked, $state, 'CANCEL', $choiceReply);
        if ($appt === null) {
            return $choiceReply;
        }
        $result = $this->appointments->proposeCancellation($user, (int) $appt['id']);
        if (!$result['ok']) {
            return ['reply' => $result['validation']['message']];
        }
        $state = $this->clearFlow($state);
        $card = $result['pending'];
        return [
            'reply' => "Do you want to cancel your appointment with {$card['doctor_name']} on {$card['old_display']}? Nothing changes until you press Confirm (or reply Yes).",
            'pending_confirmation' => $card,
        ];
    }

    private function doAvailability(array $i, array &$state): array
    {
        $doctorId = $i['doctor_id'] ? (int) $i['doctor_id'] : null;
        if ($doctorId === null) {
            return ['reply' => 'Which doctor should I check? ' . $this->doctorsText()];
        }
        $doctor = $this->doctors->find($doctorId);
        if ($i['date'] !== null) {
            return $this->offerSlotsForDay($doctor, $i['date'], 'BOOK', null, $state, null);
        }
        $slots = $this->availability->alternativesOnNextWorkingDays($doctorId, DateParserService::nowString(), 3);
        $state['offers'] = ['action' => 'BOOK', 'doctor_id' => $doctorId, 'appointment_id' => null, 'slots' => $slots];
        return [
            'reply' => "{$doctor['full_name']} works " . Doctor::daysLabel($doctor) . ', ' . Doctor::hoursLabel($doctor) . '. The next free slots are: ' . $this->slotList($slots) . '. Would you like one of these?',
            'alternatives' => $this->altView($state['offers']),
        ];
    }

    private function doNone(array $user, array $i): array
    {
        $aiReply = $i['ai_reply'] ?? '';
        if ($aiReply !== '') {
            return ['reply' => $this->scrubReply($aiReply, (int) $user['id'])];
        }
        return ['reply' => 'I can help you book, reschedule or cancel an appointment. Please tell me the doctor (or specialty), the day and the time - for example "Book Dr. Nadia on Friday at 11" or "Move my appointment to Friday, same time".'];
    }

    /** Find which of the patient's appointments is meant, or ask. */
    private function resolveAppointment(array $i, array $booked, array &$state, string $action, ?array &$reply): ?array
    {
        $reply = null;
        if ($booked === []) {
            $state = $this->clearFlow($state);
            $reply = ['reply' => 'You do not have any upcoming appointments to ' . ($action === 'CANCEL' ? 'cancel' : 'move') . '. Would you like to book a new one?'];
            return null;
        }
        $appt = $this->findBooked($booked, $i['appointment_id']);
        if ($appt === null) {
            $candidates = $booked;
            if ($i['doctor_id']) {
                $byDoctor = array_values(array_filter($booked, static fn($a) => (int) $a['doctor_id'] === (int) $i['doctor_id']));
                $candidates = $byDoctor !== [] ? $byDoctor : $candidates;
            }
            if (!empty($i['source_date'])) {
                $byDate = array_values(array_filter($candidates, static fn($a) => str_starts_with($a['slot_datetime'], $i['source_date'])));
                $candidates = $byDate !== [] ? $byDate : $candidates;
            }
            if (count($candidates) === 1) {
                $appt = $candidates[0];
            }
        }
        if ($appt === null) {
            $state['partial'] = ['action' => $action, 'appointment_id' => null, 'doctor_id' => null, 'date' => $i['date'], 'time' => $i['time'], 'same_time' => $i['same_time']];
            $state['appointment_choices'] = array_map(static fn($a) => (int) $a['id'], $booked);
            $lines = [];
            foreach ($booked as $n => $a) {
                $lines[] = ($n + 1) . ') ' . $a['doctor_name'] . ' on ' . human_datetime($a['slot_datetime']);
            }
            $reply = ['reply' => 'You have more than one appointment. Which one do you mean? ' . implode('; ', $lines) . '. You can say "the first one" or name the doctor.'];
            return null;
        }
        unset($state['appointment_choices']);
        return $appt;
    }

    /** List free slots for a day, or explain why the day is impossible and offer alternatives. */
    private function offerSlotsForDay(array $doctor, string $date, string $action, ?int $appointmentId, array &$state, ?int $patientId): array
    {
        $free = $this->availability->getAvailableSlots($doctor['id'], $date, $appointmentId, $patientId);
        if ($free !== []) {
            $show = array_slice($free, 0, 6);
            $state['offers'] = ['action' => $action, 'doctor_id' => $doctor['id'], 'appointment_id' => $appointmentId, 'slots' => $show, 'date' => $date];
            $state['partial'] = ['action' => $action, 'doctor_id' => $doctor['id'], 'appointment_id' => $appointmentId, 'date' => $date, 'time' => null];
            return [
                'reply' => "{$doctor['full_name']} has these free slots on " . human_date($date) . ': ' . implode(', ', array_map(static fn($s) => substr($s, 11, 5), $show)) . '. Which time would you like?',
                'alternatives' => $this->altView($state['offers']),
            ];
        }
        // Use the doctor's first slot of that day to get the right reason (closed / off-day / past / full)
        $probe = $date . ' ' . $doctor['start_time'];
        $v = $this->availability->validateSlot($doctor['id'], $probe, $patientId, $appointmentId);
        $alts = $v['ok'] || $v['code'] === 'SLOT_UNAVAILABLE' || $v['code'] === 'PAST_DATETIME'
            ? $this->availability->alternativesOnNextWorkingDays($doctor['id'], max($probe, DateParserService::nowString()), 3, $appointmentId, $patientId)
            : $this->availability->alternativesFor($v, $patientId, $appointmentId);
        $reason = match (true) {
            in_array($v['code'], ['CLINIC_CLOSED', 'DOCTOR_NOT_WORKING'], true) => $v['message'],
            $v['code'] === 'PAST_DATETIME' => human_date($date) . ' has already passed.',
            default => "{$doctor['full_name']} is fully booked on " . human_date($date) . '.',
        };
        $state['offers'] = ['action' => $action, 'doctor_id' => $doctor['id'], 'appointment_id' => $appointmentId, 'slots' => $alts];
        return [
            'reply' => $reason . ($alts ? ' The nearest free slots are: ' . $this->slotList($alts) . '. Would you like one of these?' : ''),
            'alternatives' => $this->altView($state['offers']),
        ];
    }

    /** Turn a propose*() result into a chat response (card or reason + real alternatives). */
    private function proposalResponse(array $result, string $action, int $doctorId, ?int $appointmentId, array &$state, string $requested): array
    {
        if ($result['ok']) {
            $state = $this->clearFlow($state);
            $card = $result['pending'];
            $state['last_proposal'] = ['action' => $action, 'doctor_id' => $doctorId, 'appointment_id' => $appointmentId, 'new_datetime' => $card['new_datetime']];
            $reply = $action === 'BOOK'
                ? "{$card['new_display']} with {$card['doctor_name']} is free. Shall I book it for you? Nothing is saved until you press Confirm (or reply Yes)."
                : "{$card['new_display']} with {$card['doctor_name']} is free. Move your appointment from {$card['old_display']} to {$card['new_display']}? Nothing changes until you press Confirm (or reply Yes).";
            return ['reply' => $reply, 'pending_confirmation' => $card];
        }

        $v = $result['validation'];
        $alts = $result['alternatives'] ?? [];
        if ($alts !== []) {
            $state['offers'] = ['action' => $action, 'doctor_id' => $doctorId, 'appointment_id' => $appointmentId, 'slots' => $alts];
            $state['partial'] = null;
            $state['last_failed'] = ['code' => $v['code'], 'slot' => $requested];
            return [
                'reply' => $v['message'] . ' Nothing has been ' . ($action === 'BOOK' ? 'booked' : 'changed') . '. The nearest free slots are: ' . $this->slotList($alts) . '. Would you like one of these?',
                'alternatives' => $this->altView($state['offers']),
                'error_code' => $v['code'],
            ];
        }
        return ['reply' => $v['message'], 'error_code' => $v['code']];
    }

    private function confirmViaChat(array $user, array $pendingRow, array &$state): array
    {
        $result = $this->appointments->confirmPendingById($user, (int) $pendingRow['id']);
        $state = $this->clearFlow($state);
        if ($result['ok']) {
            return ['reply' => $result['message'], 'changed' => true, 'confirmed_action' => $result['action'] ?? null];
        }
        $resp = ['reply' => $result['message'], 'error_code' => $result['code']];
        if (!empty($result['alternatives'])) {
            $state['offers'] = ['action' => $pendingRow['action'] === 'RESCHEDULE' ? 'RESCHEDULE' : 'BOOK', 'doctor_id' => (int) $pendingRow['doctor_id'], 'appointment_id' => $pendingRow['appointment_id'] ? (int) $pendingRow['appointment_id'] : null, 'slots' => $result['alternatives']];
            $resp['reply'] .= ' The nearest free slots are: ' . $this->slotList($result['alternatives']) . '.';
            $resp['alternatives'] = $this->altView($state['offers']);
        }
        return $resp;
    }

    private function safetyResponse(array $user, string $class, array &$state): array
    {
        // Any open proposal is dropped: the card disappears and a later "Yes" cannot confirm it.
        $this->appointments->discardPending($user);
        if ($class === SafetyService::EMERGENCY) {
            $state = $this->clearFlow($state);
            return ['reply' => SafetyService::emergencyReply(), 'kind' => 'emergency', 'pending_discarded' => true];
        }
        if ($class === SafetyService::MEDICAL) {
            return ['reply' => SafetyService::medicalReply(), 'kind' => 'medical'];
        }
        return ['reply' => SafetyService::privacyReply() . ' ' . $this->appointmentsText((int) $user['id']), 'kind' => 'privacy'];
    }

    // ------------------------------------------------------------------
    // Context, prompt, formatting
    // ------------------------------------------------------------------

    private function buildPrompt(array $user, array $booked, array $state): string
    {
        $builder = require APP_ROOT . '/config/ai_prompt.php';
        $doctors = $this->appointments->getDoctors();
        $occupied = [];
        $from = DateParserService::today()->format('Y-m-d 00:00:00');
        $to = DateParserService::today()->modify('+21 day')->format('Y-m-d 00:00:00');
        foreach ($this->doctors->all() as $d) {
            $slots = array_keys($this->appointmentModel->bookedSlots($d['id'], $from, $to));
            sort($slots);
            if ($slots) {
                $occupied[] = "- {$d['full_name']}: " . implode(', ', array_map(static fn($s) => substr($s, 0, 16), $slots));
            }
        }
        $summary = [];
        if (!empty($state['offers']['slots'])) {
            $summary[] = 'The assistant just offered these ' . $state['offers']['action'] . ' slots for doctor_id ' . $state['offers']['doctor_id']
                . (!empty($state['offers']['appointment_id']) ? ' (appointment_id ' . $state['offers']['appointment_id'] . ')' : '')
                . ': ' . implode(', ', $state['offers']['slots']);
        }
        if (!empty($state['partial'])) {
            $summary[] = 'Collecting details for ' . $state['partial']['action'] . ': ' . json_encode(array_filter($state['partial'], static fn($v) => $v !== null));
        }
        if (!empty($state['last_proposal'])) {
            $summary[] = 'Last proposal: ' . json_encode($state['last_proposal']);
        }
        return $builder([
            'today_label'   => DateParserService::now()->format('l j F Y, H:i'),
            'calendar'      => (new DateParserService())->calendarForPrompt(),
            'doctors'       => $doctors,
            'appointments'  => array_map(static fn($a) => Appointment::publicView($a), $booked),
            'occupied'      => $occupied,
            'state_summary' => implode(' | ', $summary),
        ]);
    }

    private function historyForAi(int $userId): array
    {
        $msgs = $this->conversation->recentMessages($userId, 11);
        array_pop($msgs); // current message is sent separately
        return $msgs;
    }

    private function aiFailureNotice(string $code): string
    {
        $why = match ($code) {
            'AI_RATE_LIMIT'       => 'the AI service is busy (rate limit)',
            'AI_AUTH'             => 'the AI service rejected our key',
            'AI_TIMEOUT'          => 'the AI service took too long',
            'AI_INVALID_RESPONSE' => 'the AI gave an unreadable answer',
            default               => 'the AI service is unavailable',
        };
        return "Offline scheduler used: {$why}, so this reply comes from the clinic's built-in scheduling rules.";
    }

    /** Remove anything that could leak other patients or secrets from an AI-written reply. */
    private function scrubReply(string $reply, int $userId): string
    {
        foreach ((new User())->otherIdentities($userId) as $other) {
            foreach ([$other['full_name'], $other['email'], explode(' ', $other['full_name'])[0]] as $needle) {
                if ($needle !== '' && mb_stripos($reply, $needle) !== false && !str_contains(strtolower($needle), 'reception')) {
                    return SafetyService::privacyReply();
                }
            }
        }
        if (preg_match('/password|api[\s_-]*key|sk-or|DB_|secret|token/i', $reply)) {
            return SafetyService::privacyReply();
        }
        return $reply;
    }

    private function appointmentsText(int $userId): string
    {
        $mine = $this->bookedUpcoming($userId);
        if ($mine === []) {
            return 'You have no upcoming appointments.';
        }
        return 'Your appointments: ' . implode('; ', array_map(static fn($a) => $a['doctor_name'] . ' on ' . human_datetime($a['slot_datetime']), $mine)) . '.';
    }

    private function doctorsText(): string
    {
        return 'Our doctors: ' . implode('; ', array_map(
            static fn($d) => "{$d['full_name']} ({$d['specialty']}, " . Doctor::daysLabel($d) . ' ' . Doctor::hoursLabel($d) . ')',
            $this->doctors->all()
        )) . '.';
    }

    private function slotList(array $slots): string
    {
        return implode('; ', array_map('human_datetime', $slots));
    }

    private function altView(?array $offers): array
    {
        if (!$offers || empty($offers['slots'])) {
            return [];
        }
        $doctor = $this->doctors->find((int) $offers['doctor_id']);
        return array_map(static fn($s) => [
            'datetime'    => $s,
            'display'     => human_datetime($s),
            'doctor_id'   => (int) $offers['doctor_id'],
            'doctor_name' => $doctor['full_name'] ?? '',
            'reply_text'  => substr($s, 11, 5) . ' on ' . (new \DateTimeImmutable($s))->format('l j F') . ' is fine',
        ], $offers['slots']);
    }

    private function bookedUpcoming(int $userId): array
    {
        $now = DateParserService::nowString();
        return array_values(array_filter(
            $this->appointmentModel->forPatient($userId, true),
            static fn($a) => $a['slot_datetime'] >= $now
        ));
    }

    private function findBooked(array $booked, $id): ?array
    {
        if ($id === null) {
            return null;
        }
        foreach ($booked as $a) {
            if ((int) $a['id'] === (int) $id) {
                return $a;
            }
        }
        return null;
    }

    private function loadState(int $userId, int $resetVersion): array
    {
        $state = $this->conversation->getState($userId);
        if (($state['reset_version'] ?? null) !== $resetVersion) {
            $state = ['reset_version' => $resetVersion];
        }
        return $state;
    }

    private function clearFlow(array $state): array
    {
        return ['reset_version' => $state['reset_version'] ?? null];
    }

    /** Save memory + assistant message, attach fresh appointments. */
    private function finish(array $user, array $state, array $response, string $source): array
    {
        $userId = (int) $user['id'];
        if (!empty($response['pending_confirmation']) || !empty($response['changed'])) {
            unset($state['offers'], $state['last_failed']);
        } elseif (empty($response['alternatives'])) {
            unset($state['last_failed']);
        }
        $this->conversation->saveState($userId, $state);
        $this->conversation->addMessage($userId, 'assistant', $response['reply'], $source);

        $labels = ['ai' => 'AI assistant', 'local' => 'Clinic scheduler (offline rules)', 'safety' => 'Safety check', 'system' => 'Clinic system'];
        return $response + [
            'source'               => $source,
            'source_label'         => $labels[$source] ?? $source,
            'pending_confirmation' => null,
            'alternatives'         => [],
            'changed'              => false,
            'appointments'         => $this->appointments->getMyAppointments($userId),
        ];
    }
}
