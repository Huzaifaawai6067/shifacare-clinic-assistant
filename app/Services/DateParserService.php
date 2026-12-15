<?php
declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;

/**
 * All date/time logic lives here. Every relative word ("tomorrow", "kal",
 * "parson", "Friday", "next Monday") is computed from the FIXED clinic date
 * (CLINIC_TODAY / CLINIC_TIME), never from the real server clock.
 */
final class DateParserService
{
    private const WEEKDAYS = [
        // English
        'monday' => 1, 'mon' => 1, 'tuesday' => 2, 'tues' => 2, 'tue' => 2, 'wednesday' => 3, 'wed' => 3,
        'thursday' => 4, 'thurs' => 4, 'thur' => 4, 'thu' => 4, 'friday' => 5, 'fri' => 5,
        'saturday' => 6, 'sat' => 6, 'sunday' => 7, 'sun' => 7,
        // Roman Urdu
        'peer' => 1, 'pir' => 1, 'somwar' => 1, 'mangal' => 2, 'mangalwar' => 2, 'budh' => 3, 'budhwar' => 3,
        'jumeraat' => 4, 'jumerat' => 4, 'jumairat' => 4, 'jumeraat' => 4, 'jumarat' => 4,
        'juma' => 5, 'jumma' => 5, 'jummah' => 5, 'jumah' => 5,
        'hafta' => 6, 'hafte' => 6, 'haftay' => 6, 'sanichar' => 6, 'itwar' => 7, 'itwaar' => 7, 'itvaar' => 7,
    ];

    private const MONTHS = [
        'january' => 1, 'jan' => 1, 'february' => 2, 'feb' => 2, 'march' => 3, 'mar' => 3, 'april' => 4, 'apr' => 4,
        'may' => 5, 'june' => 6, 'jun' => 6, 'july' => 7, 'jul' => 7, 'august' => 8, 'aug' => 8,
        'september' => 9, 'sept' => 9, 'sep' => 9, 'october' => 10, 'oct' => 10, 'november' => 11, 'nov' => 11,
        'december' => 12, 'dec' => 12,
    ];

    public static function tz(): DateTimeZone
    {
        return new DateTimeZone(CLINIC_TIMEZONE);
    }

    /** Clinic "today" at 00:00. */
    public static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable(CLINIC_TODAY . ' 00:00:00', self::tz());
    }

    /** Clinic "now" (fixed demo moment). */
    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(CLINIC_TODAY . ' ' . CLINIC_TIME, self::tz());
    }

    public static function nowString(): string
    {
        return self::now()->format('Y-m-d H:i:s');
    }

    /** Lower-case, normalise quotes and spacing. */
    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = str_replace(["\u{2019}", "\u{2018}", '`'], "'", $text);
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        return trim($text);
    }

    /**
     * Find every date mentioned, in order of appearance.
     * @return list<array{date:?string, pos:int, kind:string, raw:string}>
     *         kind = relative|weekday|next_weekday|explicit|invalid
     */
    public function findDates(string $text): array
    {
        $t = ' ' . self::normalize($text) . ' ';
        $found = [];
        $today = self::today();

        $mask = static function (string &$subject, int $pos, int $len): void {
            $subject = substr_replace($subject, str_repeat(' ', $len), $pos, $len);
        };

        // Explicit ISO date 2026-12-18
        if (preg_match_all('/\b(\d{4})-(\d{1,2})-(\d{1,2})\b/', $t, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $found[] = $this->explicit((int) $hit[1][0], (int) $hit[2][0], (int) $hit[3][0], $hit[0][1], $hit[0][0], true);
                $mask($t, $hit[0][1], strlen($hit[0][0]));
            }
        }

        $monthAlt = implode('|', array_map('preg_quote', array_keys(self::MONTHS)));
        // 18 December / 18th of Dec / 18 dec 2026
        if (preg_match_all('/\b(\d{1,2})(?:st|nd|rd|th)?\s*(?:of\s+)?(' . $monthAlt . ')\b\.?(?:,?\s*(\d{4}))?/', $t, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $year = isset($hit[3]) && $hit[3][0] !== '' ? (int) $hit[3][0] : null;
                $found[] = $this->explicit($year, self::MONTHS[$hit[2][0]], (int) $hit[1][0], $hit[0][1], $hit[0][0], $year !== null);
                $mask($t, $hit[0][1], strlen($hit[0][0]));
            }
        }
        // December 18 / Dec 18th, 2026
        if (preg_match_all('/\b(' . $monthAlt . ')\.?\s+(\d{1,2})(?:st|nd|rd|th)?\b(?:,?\s*(\d{4}))?/', $t, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $year = isset($hit[3]) && $hit[3][0] !== '' ? (int) $hit[3][0] : null;
                $found[] = $this->explicit($year, self::MONTHS[$hit[1][0]], (int) $hit[2][0], $hit[0][1], $hit[0][0], $year !== null);
                $mask($t, $hit[0][1], strlen($hit[0][0]));
            }
        }
        // 18/12 or 18/12/2026 (day/month, Pakistani format)
        if (preg_match_all('#\b(\d{1,2})/(\d{1,2})(?:/(\d{2,4}))?\b#', $t, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $year = isset($hit[3]) && $hit[3][0] !== '' ? (int) $hit[3][0] : null;
                if ($year !== null && $year < 100) {
                    $year += 2000;
                }
                $found[] = $this->explicit($year, (int) $hit[2][0], (int) $hit[1][0], $hit[0][1], $hit[0][0], $year !== null);
                $mask($t, $hit[0][1], strlen($hit[0][0]));
            }
        }

        // Relative words. Longest phrases first, masking as we go.
        $relative = [
            '/\b(?:the\s+)?day\s+after\s+tomorrow\b|\bday-after-tomorrow\b|\bparson\b|\bparso\b|\bparsoon\b|\bparsun\b|\bparsonh\b/' => 2,
            '/\btomorrow\b|\btomorow\b|\btommorow\b|\btmrw\b|\btmr\b|\bkal\b|\bkl\b/' => 1,
            '/\btoday\b|\btonight\b|\baaj\b|\baj\b/' => 0,
        ];
        foreach ($relative as $pattern => $offset) {
            if (preg_match_all($pattern, $t, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as $hit) {
                    $found[] = ['date' => $today->modify("+{$offset} day")->format('Y-m-d'), 'pos' => $hit[1], 'kind' => 'relative', 'raw' => trim($hit[0])];
                    $mask($t, $hit[1], strlen($hit[0]));
                }
            }
        }

        // Weekdays, optionally preceded by next/agle/agla/this/coming
        $dayAlt = implode('|', array_map('preg_quote', array_keys(self::WEEKDAYS)));
        if (preg_match_all('/\b(?:(next|agle|agla|agli|this|coming|is)\s+)?(' . $dayAlt . ')\b/', $t, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $word = $hit[2][0];
                // "hafta" also means "week": skip "agla hafta"/"next hafta" and "hafte mein"
                if (in_array($word, ['hafta', 'hafte', 'haftay'], true) && (($hit[1][0] ?? '') !== '' || preg_match('/' . $word . '\s+(?:mein|me|bad|baad)/', substr($t, $hit[0][1], 30)))) {
                    continue;
                }
                $isNext = in_array($hit[1][0] ?? '', ['next', 'agle', 'agla', 'agli'], true);
                $found[] = [
                    'date' => $this->weekdayDate(self::WEEKDAYS[$word], $isNext)->format('Y-m-d'),
                    'pos'  => $hit[0][1],
                    'kind' => $isNext ? 'next_weekday' : 'weekday',
                    'raw'  => trim($hit[0][0]),
                ];
            }
        }

        usort($found, static fn(array $a, array $b) => $a['pos'] <=> $b['pos']);
        return $found;
    }

    /**
     * Upcoming weekday. Plain "Friday" = the coming Friday (today counts if it is that day).
     * "next Monday" = first Monday strictly after today (15 Dec -> Mon 21, next Tuesday -> Tue 22).
     */
    public function weekdayDate(int $isoWeekday, bool $strictlyAfterToday): DateTimeImmutable
    {
        $today = self::today();
        $current = (int) $today->format('N');
        $diff = ($isoWeekday - $current + 7) % 7;
        if ($diff === 0 && $strictlyAfterToday) {
            $diff = 7;
        }
        return $today->modify("+{$diff} day");
    }

    private function explicit(?int $year, int $month, int $day, int $pos, string $raw, bool $yearGiven): array
    {
        $today = self::today();
        $year ??= (int) $today->format('Y');
        if ($month < 1 || $month > 12 || $day < 1 || !checkdate($month, $day, $year)) {
            return ['date' => null, 'pos' => $pos, 'kind' => 'invalid', 'raw' => trim($raw)];
        }
        $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
        // Without a year, a date more than ~2 months in the past means next year (e.g. "5 Jan").
        if (!$yearGiven && $date < $today->modify('-60 day')->format('Y-m-d')) {
            $date = sprintf('%04d-%02d-%02d', $year + 1, $month, $day);
        }
        return ['date' => $date, 'pos' => $pos, 'kind' => 'explicit', 'raw' => trim($raw)];
    }

    /**
     * Find a time. Returns ['time' => 'HH:MM', 'ambiguous' => bool, 'raw' => string]
     * or null. 'ambiguous' means no am/pm was given; resolveHour() then uses the
     * doctor's working hours to pick 4 -> 16:00 for the dentist, 11 -> 11:00 for Dr. Nadia.
     */
    public function findTime(string $text, ?array $doctor = null): ?array
    {
        $t = ' ' . self::normalize($text) . ' ';
        // Remove dates so "18/12" or "2026-12-18" are not read as times.
        $t = preg_replace('#\b\d{4}-\d{1,2}-\d{1,2}\b|\b\d{1,2}/\d{1,2}(?:/\d{2,4})?\b#', ' ', $t) ?? $t;
        $monthAlt = implode('|', array_map('preg_quote', array_keys(self::MONTHS)));
        $t = preg_replace('/\b\d{1,2}(?:st|nd|rd|th)?\s*(?:of\s+)?(?:' . $monthAlt . ')\b|\b(?:' . $monthAlt . ')\.?\s+\d{1,2}(?:st|nd|rd|th)?\b/', ' ', $t) ?? $t;

        $meridiem = null;
        if (preg_match('/\b(pm|p\.m\.?|evening|afternoon|shaam|sham|dopahar|dopehar|raat)\b/', $t)) {
            $meridiem = 'pm';
        } elseif (preg_match('/\b(am|a\.m\.?|morning|subah|subha|savere)\b/', $t)) {
            $meridiem = 'am';
        }

        $hour = null;
        $minute = 0;
        $raw = '';

        if (preg_match('/\b(noon|midday)\b/', $t, $m)) {
            [$hour, $minute, $raw, $meridiem] = [12, 0, $m[0], 'pm'];
        } elseif (preg_match('/\b(\d{1,2})[:.](\d{2})\s*(am|pm|a\.m\.?|p\.m\.?)?/', $t, $m)) {
            $hour = (int) $m[1];
            $minute = (int) $m[2];
            $raw = $m[0];
            if (!empty($m[3])) {
                $meridiem = str_starts_with($m[3], 'p') ? 'pm' : 'am';
            }
        } elseif (preg_match('/\b(\d{1,2})\s*(am|pm|a\.m\.?|p\.m\.?)/', $t, $m)) {
            $hour = (int) $m[1];
            $raw = $m[0];
            $meridiem = str_starts_with($m[2], 'p') ? 'pm' : 'am';
        } elseif (preg_match('/\b(saade|saadhe|sade|sarhe|sare|saray)\s+(\d{1,2})\b/', $t, $m)) {
            $hour = (int) $m[2];
            $minute = 30;
            $raw = $m[0];
        } elseif (preg_match('/\b(sawa|sava)\s+(\d{1,2})\b/', $t, $m)) {
            $hour = (int) $m[2];
            $minute = 15;
            $raw = $m[0];
        } elseif (preg_match('/\b(paune|pone|pauney)\s+(\d{1,2})\b/', $t, $m)) {
            $hour = (int) $m[2] - 1;
            $minute = 45;
            $raw = $m[0];
        } elseif (preg_match('/\b(dhai|dhaai|arhai)\b/', $t, $m)) {
            [$hour, $minute, $raw] = [2, 30, $m[0]];
        } elseif (preg_match('/\b(dedh|derh|daidh)\b/', $t, $m)) {
            [$hour, $minute, $raw] = [1, 30, $m[0]];
        } elseif (preg_match('/\b(?:at|@|by|around)\s+(\d{1,2})\b(?!\s*(?:st|nd|rd|th|days?|weeks?))/', $t, $m)
               || preg_match('/\b(\d{1,2})\s*(?:baje|bje|bjay|bajay|o\'?clock|oclock)\b/', $t, $m)) {
            $hour = (int) $m[1];
            $raw = $m[0];
        } elseif (preg_match('/\b(?:monday|tuesday|wednesday|thursday|friday|mon|tue|wed|thu|fri|today|tomorrow|kal|aaj|parson|juma|jumma|jumeraat|budh|mangal|peer)\s+(?:ko\s+|at\s+)?(\d{1,2})\b(?!\s*(?:st|nd|rd|th|days?|weeks?|minutes?|mins?|hours?))/', $t, $m)) {
            // "Friday 12", "kal 11"
            $hour = (int) $m[1];
            $raw = $m[0];
        } elseif (preg_match('/^\s*(\d{1,2})\s*(?:(?:is|sounds|theek|thik|ok|okay|fine|works|chalega|sahi)\b.*)?$/', $t, $m)) {
            // A bare number reply such as "11" or "11 theek hai"
            $hour = (int) $m[1];
            $raw = $m[0];
        }

        if ($hour === null) {
            return null;
        }
        if ($hour > 23 || $minute > 59) {
            return ['time' => null, 'ambiguous' => false, 'raw' => trim($raw), 'invalid' => true];
        }

        $ambiguous = false;
        if ($meridiem === 'pm' && $hour < 12) {
            $hour += 12;
        } elseif ($meridiem === 'am' && $hour === 12) {
            $hour = 0;
        } elseif ($meridiem === null && $hour <= 12) {
            $ambiguous = true;
            $hour = $this->resolveHour($hour, $minute, $doctor);
        }

        return ['time' => sprintf('%02d:%02d', $hour, $minute), 'ambiguous' => $ambiguous, 'raw' => trim($raw)];
    }

    /** Pick AM/PM for an hour given without am/pm, using the doctor's hours when known. */
    public function resolveHour(int $hour, int $minute, ?array $doctor): int
    {
        if ($hour === 12) {
            return 12;
        }
        if ($doctor !== null) {
            $start = (int) substr($doctor['start_time'], 0, 2);
            $end = (int) substr($doctor['end_time'], 0, 2);
            foreach ([$hour, $hour + 12] as $candidate) {
                if ($candidate >= $start && $candidate < $end) {
                    return $candidate;
                }
            }
        }
        // Clinic hours are 10:00-18:00, so 1-7 almost always means afternoon.
        return $hour <= 7 ? $hour + 12 : $hour;
    }

    /** Validate a 'Y-m-d H:i:s' string strictly (rejects 2026-02-30). */
    public static function isValidDateTime(string $value): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $value, $m)) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) $m[4] < 24 && (int) $m[5] < 60 && (int) $m[6] < 60;
    }

    /** Calendar the AI receives so it never has to compute dates itself. */
    public function calendarForPrompt(int $days = 21): array
    {
        $rows = [];
        $today = self::today();
        for ($i = 0; $i < $days; $i++) {
            $d = $today->modify("+{$i} day");
            $label = match ($i) {
                0 => ' (today / aaj)',
                1 => ' (tomorrow / kal)',
                2 => ' (day after tomorrow / parson)',
                default => '',
            };
            $rows[] = $d->format('Y-m-d l') . $label . (in_array((int) $d->format('N'), [6, 7], true) ? ' - CLINIC CLOSED' : '');
        }
        return $rows;
    }
}
