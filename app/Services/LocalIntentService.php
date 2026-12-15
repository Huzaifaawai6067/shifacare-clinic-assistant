<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Doctor;

/**
 * Deterministic English + Roman Urdu understanding.
 * Used (1) as the fallback when the AI is unavailable, (2) to cross-check the
 * dates/times the AI returns, (3) to detect plain Yes/No safely, and
 * (4) to build the descriptive loading messages before the AI answers.
 * It only extracts meaning - it never books anything.
 */
final class LocalIntentService
{
    private DateParserService $dates;
    private Doctor $doctors;

    private const DOCTOR_KEYWORDS = [
        1 => ['nadia', 'rehman', 'general physician', 'physician', 'gp', 'general doctor', 'family doctor', 'general practitioner'],
        2 => ['kashif', 'mir', 'dentist', 'dental', 'teeth', 'tooth', 'daant', 'dant', 'daanton', 'danton', 'dentist ki', 'dentists'],
        3 => ['amna', 'farooq', 'paediatrician', 'pediatrician', 'paeds', 'peds', 'child', 'children', 'kid', 'kids', 'baby', 'bacha', 'bachay', 'bache', 'bachi', 'bachon', 'bachey', 'son', 'daughter', 'beta', 'beti'],
    ];

    private const YES_WORDS = ['yes', 'yeah', 'yea', 'yep', 'yup', 'ya', 'y', 'ok', 'okay', 'okk', 'k', 'sure', 'confirm', 'confirmed',
        'please', 'pls', 'plz', 'go', 'ahead', 'do', 'it', 'haan', 'han', 'haa', 'ha', 'hanji', 'ji', 'jee', 'theek', 'thik', 'thek', 'hai', 'he',
        'done', 'correct', 'right', 'sahi', 'kar', 'karo', 'kardo', 'kr', 'krdo', 'book', 'perfect', 'great', 'alright', 'fine', 'good',
        'thats', 'that', 'is', 'works', 'proceed', 'absolutely', 'definitely', 'zaroor', 'bilkul', 'chalo', 'chalega', 'sounds', 'g'];

    private const NO_WORDS = ['no', 'nope', 'nah', 'nahi', 'nahin', 'nai', 'na', 'nhi', 'rehne', 'rehnay', 'rahne', 'rehene', 'do', 'leave', 'it',
        'cancel', 'dont', 'don\'t', 'never', 'mind', 'nevermind', 'mat', 'karo', 'stop', 'not', 'now', 'thanks', 'thank', 'you', 'wait',
        'abhi', 'ruko', 'forget', 'skip', 'please', 'pls', 'ji', 'that', 'this', 'one', 'keep', 'as', 'is', 'chhor', 'chor', 'do', 'den',
        'dein', 'thats', 'okay', 'ok', 'fine', 'mujhe', 'nahi', 'chahiye', 'change', 'the', 'old'];

    public function __construct()
    {
        $this->dates = new DateParserService();
        $this->doctors = new Doctor();
    }

    /**
     * @param array $appointments patient's BOOKED appointments (rows)
     * @return array interpretation (see ChatService for the shape)
     */
    public function interpret(string $message, array $appointments = [], array $state = []): array
    {
        $t = DateParserService::normalize($message);
        $words = $this->words($t);

        $doctorId = $this->detectDoctor($t);
        $doctor = $doctorId ? $this->doctors->find($doctorId) : null;

        $dates = $this->dates->findDates($message);
        $validDates = array_values(array_filter($dates, static fn($d) => $d['date'] !== null));
        $dateInvalid = $dates !== [] && $validDates === [];

        // Choose which doctor to use for AM/PM resolution
        $contextDoctor = $doctor;
        if ($contextDoctor === null && !empty($state['partial']['doctor_id'])) {
            $contextDoctor = $this->doctors->find((int) $state['partial']['doctor_id']);
        }
        if ($contextDoctor === null && count($appointments) === 1) {
            $contextDoctor = $this->doctors->find((int) $appointments[0]['doctor_id']);
        }
        $time = $this->dates->findTime($message, $contextDoctor);

        $result = [
            'action'         => 'NONE',
            'doctor_id'      => $doctorId,
            'appointment_id' => null,
            'date'           => null,
            'source_date'    => null,
            'time'           => $time['time'] ?? null,
            'time_invalid'   => (bool) ($time['invalid'] ?? false),
            'time_ambiguous' => (bool) ($time['ambiguous'] ?? false),
            'date_invalid'   => $dateInvalid,
            'date_raw'       => $dates[0]['raw'] ?? null,
            'same_time'      => (bool) preg_match('/\bsame\s+time\b|\bsame\s+slot\b|\bwahi\s+(time|waqt)\b|\bussi\s+(time|waqt)\b|\busi\s+(time|waqt)\b|\bsame\s+waqt\b/', $t),
            'ordinal'        => $this->detectOrdinal($t),
            'shift_minutes'  => $this->detectShift($t),
            'yes'            => $this->onlyWords($words, self::YES_WORDS) && $time === null && $dates === [] && !in_array('no', $words, true),
            'no'             => $this->onlyWords($words, self::NO_WORDS) && $time === null && $dates === [] && $this->hasNegative($words),
            'source'         => 'local',
        ];

        // Dates: when two dates are given ("busy parson, move to Friday"), the one matching
        // an existing appointment is the source and the other is the target.
        $apptDates = array_map(static fn($a) => substr($a['slot_datetime'], 0, 10), $appointments);
        if (count($validDates) >= 2) {
            $source = null;
            foreach ($validDates as $d) {
                if (in_array($d['date'], $apptDates, true)) {
                    $source = $d['date'];
                    break;
                }
            }
            $target = null;
            for ($i = count($validDates) - 1; $i >= 0; $i--) {
                if ($validDates[$i]['date'] !== $source) {
                    $target = $validDates[$i]['date'];
                    break;
                }
            }
            $result['source_date'] = $source;
            $result['date'] = $target ?? end($validDates)['date'];
        } elseif (count($validDates) === 1) {
            $only = $validDates[0]['date'];
            // "I'm busy on Thursday" / "my Thursday appointment" -> that is the source, not the target
            if ($this->isSourceDateMention($t, $validDates[0]['raw']) && in_array($only, $apptDates, true)) {
                $result['source_date'] = $only;
            } else {
                $result['date'] = $only;
            }
        }

        $result['appointment_id'] = $this->detectAppointment($t, $appointments, $doctorId, $result['source_date'], $state);
        $result['action'] = $this->detectAction($t, $result, $appointments);
        return $result;
    }

    public function detectDoctor(string $t): ?int
    {
        $best = null;
        $bestPos = PHP_INT_MAX;
        foreach (self::DOCTOR_KEYWORDS as $id => $keywords) {
            foreach ($keywords as $kw) {
                if (preg_match('/\b' . preg_quote($kw, '/') . '\b/', $t, $m, PREG_OFFSET_CAPTURE) && $m[0][1] < $bestPos) {
                    $best = $id;
                    $bestPos = $m[0][1];
                }
            }
        }
        return $best;
    }

    private function detectAction(string $t, array $r, array $appointments): string
    {
        $hasAppointmentWord = (bool) preg_match('/\b(appointment|appointments|appt|booking|meri|mera|my|apni|apna)\b/', $t);

        $hardCancel = (bool) preg_match('/\b(cancel|cancell?ed|cancle|khatam|khtm|radd|don\'?t\s+need|do\s+not\s+need|no\s+longer\s+need|nahi\s+chahiye)\b/', $t);
        // "parso nahi aa sakta" alone = cancel; with a new day ("agle peer ko kar do") = reschedule
        $softCancel = (bool) preg_match('/\b(nahi\s+aa\s+(sakta|sakti|sakon|sakun)|nahi\s+aana|can\'?t\s+come|cannot\s+come)\b/', $t);
        if ($softCancel && !$hardCancel && $r['date'] !== null) {
            return 'RESCHEDULE';
        }
        if (($hardCancel || $softCancel) && !$r['no']) {
            if ($hasAppointmentWord || $r['appointment_id'] !== null || $r['doctor_id'] !== null || $r['source_date'] !== null || $r['date'] !== null) {
                return 'CANCEL';
            }
        }
        if (preg_match('/\b(re-?schedule|move|moved|shift|change|postpone|prepone|push|delay|badal|badlo|badal\s+do|tabdeel|aage|peeche|pichay|another\s+day|different\s+(day|time)|busy|masroof|nahi\s+aa\s+paunga)\b/', $t)) {
            return 'RESCHEDULE';
        }
        if (preg_match('/^(what|which)\s+(are|is)\s+my\s+(appointments?|bookings?)|^(my|meri)\s+(appointments?|bookings?)\s*\??$|\b(my|meri|mera|mere)\s+(appointments?|bookings?)\b.{0,15}\b(show|kya\s+hai|kab|list|dikhao|batao)\b|\b(show|list|view|dikhao|batao)\b.{0,15}\b(my|meri|mere)\s+(appointments?|bookings?)\b|\bwhen\s+is\s+my\b|\bdo\s+i\s+have\b.{0,20}\bappointment/', $t)) {
            return 'SHOW_APPOINTMENTS';
        }
        if (preg_match('/\b(book|booking|appointment\s+(chahiye|chahye|lena|leni|lagao|laga\s+do|fix|book)|need\s+(an?\s+)?appointment|want\s+(an?\s+)?appointment|schedule|see\s+(a\s+|the\s+)?(doctor|dr|dentist|physician)|check\s*-?up|milna|dikhana|laga\s+do|fix\s+(an?\s+)?appointment|reserve)\b/', $t)) {
            return 'BOOK';
        }
        if (preg_match('/\b(available|availability|free|slots?|khali|timings?|open\s+slots?|when\s+is\s+(dr|doctor))\b/', $t) && $r['time'] === null) {
            return 'AVAILABILITY';
        }
        if (preg_match('/\b(which|what|kaun|kon|konse|kaunse)\b.{0,20}\b(doctors?|specialists?)\b|\bdoctors?\s+list\b|\blist\s+(of\s+)?doctors\b/', $t)) {
            return 'LIST_DOCTORS';
        }
        if (preg_match('/^(hi|hello|hey|salam|salaam|assalam|aoa|assalamualaikum|asalam\s*o\s*alaikum|good\s+(morning|afternoon|evening))\b/', $t)) {
            return 'GREETING';
        }
        // "Dentist on Tuesday at 4" - a doctor plus a day/time is a booking request
        if ($r['doctor_id'] !== null && ($r['date'] !== null || $r['time'] !== null) && $appointments === [] ) {
            return 'BOOK';
        }
        if ($r['doctor_id'] !== null && ($r['date'] !== null || $r['time'] !== null) && !$hasAppointmentWord) {
            return 'BOOK';
        }
        // "Friday kar do" / "meri appointment juma ko ho sakti hai?" with an existing appointment
        $doctorMatchesOwn = $r['doctor_id'] === null || in_array((int) $r['doctor_id'], array_map(static fn($a) => (int) $a['doctor_id'], $appointments), true);
        if ($appointments !== [] && $doctorMatchesOwn && ($r['date'] !== null || $r['same_time'])
            && (preg_match('/\b(kar\s*do|kardo|kr\s*do|krdo|kar\s+dein|kar\s+den|instead|rather|ho\s+sakti|ho\s+sakta|possible)\b/', $t) || $hasAppointmentWord)) {
            return 'RESCHEDULE';
        }
        // A day/time with no doctor and no appointment to move: a new booking (we will ask for the doctor)
        if ($r['doctor_id'] === null && $appointments === [] && $r['date'] !== null && $r['time'] !== null) {
            return 'BOOK';
        }
        return 'NONE';
    }

    /** True if the single date in the message describes when the patient is NOT available. */
    private function isSourceDateMention(string $t, string $raw): bool
    {
        $raw = preg_quote($raw, '/');
        return (bool) preg_match('/\b(busy|masroof|not\s+free|can\'?t\s+come|cannot\s+come|nahi\s+aa)\b.{0,25}' . $raw . '|' . $raw . '.{0,25}\b(busy|masroof|nahi\s+aa|not\s+free)\b|\b(my|meri|mera)\s+' . $raw . '\s+(appointment|booking)/', $t);
    }

    private function detectAppointment(string $t, array $appointments, ?int $doctorId, ?string $sourceDate, array $state): ?int
    {
        if ($appointments === []) {
            return null;
        }
        if (preg_match('/\b(?:appointment|appt|booking)\s*(?:#|no\.?|number)?\s*(\d{1,6})\b|#(\d{1,6})\b/', $t, $m)) {
            $id = (int) ($m[1] !== '' ? $m[1] : $m[2]);
            foreach ($appointments as $a) {
                if ((int) $a['id'] === $id) {
                    return $id;
                }
            }
        }
        $matches = $appointments;
        if ($doctorId !== null) {
            $matches = array_values(array_filter($matches, static fn($a) => (int) $a['doctor_id'] === $doctorId));
        }
        if ($sourceDate !== null) {
            $byDate = array_values(array_filter($matches, static fn($a) => str_starts_with($a['slot_datetime'], $sourceDate)));
            if ($byDate !== []) {
                $matches = $byDate;
            }
        }
        // Answer to "which appointment?" using first/second
        if (!empty($state['appointment_choices']) && ($ord = $this->detectOrdinal($t)) !== null) {
            $choice = $state['appointment_choices'][$ord - 1] ?? null;
            if ($choice !== null) {
                return (int) $choice;
            }
        }
        if (count($matches) === 1 && ($doctorId !== null || $sourceDate !== null || count($appointments) === 1)) {
            return (int) $matches[0]['id'];
        }
        return null;
    }

    /** "one hour later" -> +60, "half an hour earlier" -> -30, "aadha ghanta pehle" -> -30 */
    private function detectShift(string $t): ?int
    {
        $num = ['one' => 1, 'an' => 1, 'a' => 1, 'ek' => 1, 'two' => 2, 'do' => 2, 'three' => 3, 'teen' => 3];
        if (preg_match('/\b(half\s+an?|aadha|adha)\s+(hour|ghanta|ghante)\s+(later|after|baad|bad|earlier|before|pehle|pehlay)\b/', $t, $m)) {
            return in_array($m[3], ['earlier', 'before', 'pehle', 'pehlay'], true) ? -30 : 30;
        }
        if (preg_match('/\b(\d|one|an|a|ek|two|do|three|teen)\s+(hours?|ghant[ae])\s+(later|after|baad|bad|earlier|before|pehle|pehlay)\b/', $t, $m)) {
            $h = ctype_digit($m[1]) ? (int) $m[1] : $num[$m[1]];
            return (in_array($m[3], ['earlier', 'before', 'pehle', 'pehlay'], true) ? -60 : 60) * $h;
        }
        return null;
    }

    public function detectOrdinal(string $t): ?int
    {
        $map = [
            1 => '/\b(first|1st|pehla|pehli|pehle|pahla|pahli|option\s*1|number\s*1|no\.?\s*1|#1)\b/',
            2 => '/\b(second|2nd|doosra|dusra|doosri|dusri|option\s*2|number\s*2|no\.?\s*2|#2)\b/',
            3 => '/\b(third|3rd|teesra|tisra|teesri|tisri|option\s*3|number\s*3|no\.?\s*3|#3|last\s+one)\b/',
        ];
        foreach ($map as $n => $p) {
            if (preg_match($p, $t)) {
                return $n;
            }
        }
        return null;
    }

    /** @return list<string> */
    private function words(string $t): array
    {
        $clean = preg_replace('/[^a-z0-9\'\s]/', ' ', $t) ?? $t;
        return array_values(array_filter(explode(' ', str_replace("'", '', $clean)), static fn($w) => $w !== ''));
    }

    private function onlyWords(array $words, array $allowed): bool
    {
        if ($words === [] || count($words) > 6) {
            return false;
        }
        $allowed = array_map(static fn($w) => str_replace("'", '', $w), $allowed);
        foreach ($words as $w) {
            if (!in_array($w, $allowed, true)) {
                return false;
            }
        }
        return true;
    }

    private function hasNegative(array $words): bool
    {
        return (bool) array_intersect($words, ['no', 'nope', 'nah', 'nahi', 'nahin', 'nai', 'na', 'nhi', 'rehne', 'rehnay', 'rahne', 'rehene', 'cancel', 'dont', 'never', 'nevermind', 'mat', 'stop', 'leave', 'forget', 'skip', 'chhor', 'chor', 'wait', 'ruko', 'keep']);
    }
}
