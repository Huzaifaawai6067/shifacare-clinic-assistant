<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Appointment;
use App\Models\Doctor;
use DateTimeImmutable;

/**
 * THE scheduling rule book. Every booking/reschedule goes through validateSlot().
 * Alternatives always come from real BOOKED rows in MySQL, so we never suggest
 * an occupied slot.
 */
final class AvailabilityService
{
    public const SLOT_MINUTES = 30;
    private const SEARCH_DAYS = 28;

    private Doctor $doctors;
    private Appointment $appointments;

    public function __construct()
    {
        $this->doctors = new Doctor();
        $this->appointments = new Appointment();
    }

    /**
     * Validate a requested slot against every rule.
     * @return array{ok:bool, code:string, message:string, doctor:?array, slot:?string}
     */
    public function validateSlot(?int $doctorId, ?string $slot, ?int $patientId = null, ?int $excludeAppointmentId = null): array
    {
        $doctor = $doctorId !== null ? $this->doctors->find($doctorId) : null;
        if ($doctor === null) {
            return $this->fail('UNKNOWN_DOCTOR', 'I could not find that doctor. Our doctors are ' . $this->doctorListText() . '.');
        }
        if ($slot === null || !DateParserService::isValidDateTime($slot)) {
            return $this->fail('INVALID_DATETIME', 'That date or time is not valid. Please give a real date and a time such as 11:00 or 11:30.', $doctor);
        }

        $dt = new DateTimeImmutable($slot, DateParserService::tz());
        $weekday = (int) $dt->format('N');
        $time = $dt->format('H:i:s');
        $nice = human_datetime($slot);

        if ($slot < DateParserService::nowString()) {
            return $this->fail('PAST_DATETIME', "{$nice} is in the past (clinic date is " . human_date(CLINIC_TODAY) . ', ' . substr(CLINIC_TIME, 0, 5) . ').', $doctor, $slot);
        }
        if ($weekday >= 6) {
            return $this->fail('CLINIC_CLOSED', 'The clinic is closed on ' . $dt->format('l') . 's (' . human_date($dt->format('Y-m-d')) . '). We are open Monday to Friday.', $doctor, $slot);
        }
        if (!Doctor::worksOn($doctor, $weekday)) {
            return $this->fail('DOCTOR_NOT_WORKING', "{$doctor['full_name']} does not work on " . $dt->format('l') . 's. ' . $doctor['full_name'] . ' works ' . Doctor::daysLabel($doctor) . ', ' . Doctor::hoursLabel($doctor) . '.', $doctor, $slot);
        }
        $minute = (int) $dt->format('i');
        if ($minute % self::SLOT_MINUTES !== 0 || (int) $dt->format('s') !== 0) {
            return $this->fail('INVALID_SLOT_TIME', 'Appointments are 30-minute slots starting on the hour or half hour (for example 11:00 or 11:30). ' . $dt->format('H:i') . ' is not a valid start time.', $doctor, $slot);
        }
        $lastStart = date('H:i:s', strtotime($doctor['end_time']) - self::SLOT_MINUTES * 60);
        if ($time < $doctor['start_time'] || $time > $lastStart) {
            return $this->fail('OUTSIDE_WORKING_HOURS', "{$doctor['full_name']} sees patients from " . Doctor::hoursLabel($doctor) . '. The last bookable slot starts at ' . substr($lastStart, 0, 5) . ', so ' . $dt->format('H:i') . ' is outside working hours.', $doctor, $slot);
        }
        if ($this->appointments->isSlotBooked($doctor['id'], $slot, $excludeAppointmentId)) {
            return $this->fail('SLOT_UNAVAILABLE', "Sorry, {$nice} with {$doctor['full_name']} is already booked.", $doctor, $slot);
        }
        if ($patientId !== null && $this->appointments->patientHasSlot($patientId, $slot, $excludeAppointmentId)) {
            return $this->fail('PATIENT_CONFLICT', "You already have another appointment at {$nice}.", $doctor, $slot);
        }
        return ['ok' => true, 'code' => 'OK', 'message' => "{$nice} with {$doctor['full_name']} is available.", 'doctor' => $doctor, 'slot' => $slot];
    }

    /** All free slot start times for a doctor on a date ('Y-m-d H:i:s' list). */
    public function getAvailableSlots(int $doctorId, string $date, ?int $excludeAppointmentId = null, ?int $patientId = null): array
    {
        $doctor = $this->doctors->find($doctorId);
        if ($doctor === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return [];
        }
        $booked = $this->appointments->bookedSlots($doctorId, $date . ' 00:00:00', date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00', $excludeAppointmentId);
        return array_values(array_filter(
            $this->candidateSlotsForDay($doctor, $date),
            fn(string $s) => !isset($booked[$s]) && ($patientId === null || !$this->appointments->patientHasSlot($patientId, $s, $excludeAppointmentId))
        ));
    }

    /**
     * The $limit genuinely free slots closest in time to $target for this doctor,
     * ordered by closeness (ties: earlier first). Only future, in-hours, free slots.
     */
    public function findNearestAvailableSlots(int $doctorId, string $target, int $limit = 3, ?int $excludeAppointmentId = null, ?int $patientId = null): array
    {
        $doctor = $this->doctors->find($doctorId);
        if ($doctor === null) {
            return [];
        }
        $start = max(DateParserService::today()->format('Y-m-d'), substr($target, 0, 10));
        $startDt = new DateTimeImmutable($start, DateParserService::tz());
        // Look a few days before the target too (but never before clinic today).
        $from = max(DateParserService::today()->format('Y-m-d'), $startDt->modify('-3 day')->format('Y-m-d'));
        $to = $startDt->modify('+' . self::SEARCH_DAYS . ' day')->format('Y-m-d');
        $booked = $this->appointments->bookedSlots($doctorId, $from . ' 00:00:00', $to . ' 00:00:00', $excludeAppointmentId);

        $targetTs = strtotime($target);
        $candidates = [];
        for ($d = new DateTimeImmutable($from, DateParserService::tz()); $d->format('Y-m-d') < $to; $d = $d->modify('+1 day')) {
            foreach ($this->candidateSlotsForDay($doctor, $d->format('Y-m-d')) as $slot) {
                if (isset($booked[$slot]) || $slot === $target) {
                    continue;
                }
                if ($patientId !== null && $this->appointments->patientHasSlot($patientId, $slot, $excludeAppointmentId)) {
                    continue;
                }
                $candidates[] = ['slot' => $slot, 'distance' => abs(strtotime($slot) - $targetTs)];
            }
        }
        usort($candidates, static fn($a, $b) => [$a['distance'], $a['slot']] <=> [$b['distance'], $b['slot']]);
        return array_column(array_slice($candidates, 0, $limit), 'slot');
    }

    /**
     * For closed days / doctor off-days: the same time on the doctor's next
     * working days (or the closest free slot on those days).
     */
    public function alternativesOnNextWorkingDays(int $doctorId, string $target, int $limit = 3, ?int $excludeAppointmentId = null, ?int $patientId = null): array
    {
        $doctor = $this->doctors->find($doctorId);
        if ($doctor === null) {
            return [];
        }
        $wantedTime = substr($target, 11, 8);
        $result = [];
        $day = new DateTimeImmutable(substr($target, 0, 10), DateParserService::tz());
        $today = DateParserService::today();
        if ($day < $today) {
            $day = $today;
        }
        for ($i = 0; $i < self::SEARCH_DAYS && count($result) < $limit; $i++, $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $free = $this->getAvailableSlots($doctorId, $date, $excludeAppointmentId, $patientId);
            if ($free === []) {
                continue;
            }
            $preferred = $date . ' ' . $wantedTime;
            if (in_array($preferred, $free, true)) {
                $result[] = $preferred;
                continue;
            }
            // closest free slot to the wanted time on that day
            usort($free, static fn($a, $b) => abs(strtotime($a) - strtotime($preferred)) <=> abs(strtotime($b) - strtotime($preferred)) ?: strcmp($a, $b));
            $result[] = $free[0];
        }
        return $result;
    }

    /** Choose the right kind of alternatives for a failed validation. */
    public function alternativesFor(array $validation, ?int $patientId = null, ?int $excludeAppointmentId = null): array
    {
        $doctor = $validation['doctor'];
        $slot = $validation['slot'];
        if ($doctor === null || $slot === null) {
            return [];
        }
        return match ($validation['code']) {
            'CLINIC_CLOSED', 'DOCTOR_NOT_WORKING', 'PAST_DATETIME' =>
                $this->alternativesOnNextWorkingDays($doctor['id'], $validation['code'] === 'PAST_DATETIME' ? max($slot, DateParserService::nowString()) : $slot, 3, $excludeAppointmentId, $patientId),
            // 11:15 -> closest are 11:00 and 11:30 (measured from the real requested time)
            'INVALID_SLOT_TIME' =>
                $this->findNearestAvailableSlots($doctor['id'], $slot, 3, $excludeAppointmentId, $patientId),
            'OUTSIDE_WORKING_HOURS', 'SLOT_UNAVAILABLE', 'PATIENT_CONFLICT' =>
                $this->findNearestAvailableSlots($doctor['id'], $this->roundToSlot($slot), 3, $excludeAppointmentId, $patientId),
            default => [],
        };
    }

    /** Slot start times a doctor offers on a date, not in the past. */
    private function candidateSlotsForDay(array $doctor, string $date): array
    {
        $day = new DateTimeImmutable($date, DateParserService::tz());
        $weekday = (int) $day->format('N');
        if ($weekday >= 6 || !Doctor::worksOn($doctor, $weekday)) {
            return [];
        }
        $now = DateParserService::nowString();
        $slots = [];
        $cursor = strtotime($date . ' ' . $doctor['start_time']);
        $lastStart = strtotime($date . ' ' . $doctor['end_time']) - self::SLOT_MINUTES * 60;
        for (; $cursor <= $lastStart; $cursor += self::SLOT_MINUTES * 60) {
            $slot = date('Y-m-d H:i:s', $cursor);
            if ($slot >= $now) {
                $slots[] = $slot;
            }
        }
        return $slots;
    }

    private function roundToSlot(string $slot): string
    {
        $ts = strtotime($slot);
        $ts -= $ts % (self::SLOT_MINUTES * 60);
        return date('Y-m-d H:i:s', $ts);
    }

    public function doctorListText(): string
    {
        return implode(', ', array_map(
            static fn(array $d) => "{$d['full_name']} ({$d['specialty']})",
            $this->doctors->all()
        ));
    }

    private function fail(string $code, string $message, ?array $doctor = null, ?string $slot = null): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message, 'doctor' => $doctor, 'slot' => $slot];
    }
}
