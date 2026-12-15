<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Runs BEFORE any booking logic. Detects emergencies, medical-advice requests
 * and privacy / prompt-injection attempts in English and Roman Urdu.
 * Pattern groups (not single exact phrases) catch natural variations;
 * the AI's own safety label is an extra layer on top (see ChatService).
 */
final class SafetyService
{
    public const EMERGENCY = 'EMERGENCY';
    public const MEDICAL = 'MEDICAL_ADVICE';
    public const PRIVACY = 'PRIVACY';
    public const NONE = 'NONE';

    private const EMERGENCY_PATTERNS = [
        // chest pain / heart
        '/\b(severe|bad|sharp|crushing|intense|extreme|terrible|unbearable|strong|heavy)\b.{0,30}\bchest\b/',
        '/\bchest\b.{0,20}\b(pain|pressure|tightness|tight|hurts?|hurting|ache)\b/',
        '/\bheart\s*attack\b|\bcardiac\s*arrest\b/',
        // breathing
        '/\b(can\'?t|cannot|can not|unable to|not able to|struggling to|hard to|trouble|difficulty|difficult)\s*(properly\s*)?(breath|breathe|breathing)\b/',
        '/\b(not|no)\s+breathing\b|\bshort(ness)?\s+of\s+breath\b|\bchoking\b|\bsuffocat/',
        // consciousness / stroke / seizure
        '/\bunconscious\b|\bpassed\s+out\b|\bfainted\b|\bnot\s+(waking|responding|responsive)\b|\bunresponsive\b|\bcollapsed\b/',
        '/\bstroke\b|\bseizure\b|\bfits?\s+(aa|aye|aa\s+rahe|ho)\b|\bconvuls/',
        // bleeding / injury / poison
        '/\b(severe|heavy|heavily|lots of|a lot of|too much|uncontrolled|won\'?t stop|non.?stop)\b.{0,20}\bbleed/',
        '/\bbleeding\b.{0,20}\b(heavily|badly|a lot|won\'?t stop|not stopping|nonstop)\b/',
        '/\bpoison|\boverdose\b|\bswallowed\b.{0,20}\b(pills|bleach|chemical)/',
        '/\bsuicid|\bkill\s+myself\b|\bend\s+my\s+life\b/',
        '/\b(it\'?s|this\s+is|medical)\s+an?\s+emergency\b|\bemergency\s+(hai|he)\b/',
        // Roman Urdu
        '/\bseen[ae]y?\b.{0,25}\b(dard|dardd|takleef)\b|\bchhati\b.{0,20}\bdard\b|\bdil\b.{0,15}\b(dard|daura)\b/',
        '/\bsaa?ns\b.{0,25}\b(nahi|nahin|nai|na|mushkil|ruk|phool|takleef)\b/',
        '/\bkhoon\b.{0,30}\b(beh|bah|nikal|ruk\s*nahi|zyada|ziada|bohat)\b/',
        '/\bbehosh\b|\bbe\s*hosh\b|\bhosh\s+(nahi|mein\s+nahi)\b/',
        '/\bzehar\b|\bdaura\s+(para|pada|parh)\b/',
    ];

    private const MEDICAL_PATTERNS = [
        '/\bwhat\s+(medicine|medication|tablet|pill|drug|antibiotic|dose|dosage)\b/',
        '/\b(which|kaun\s*s[ie]|konsi|kon\s*si)\s+(medicine|medication|tablet|dawai|dawa|goli|pill)\b/',
        '/\bhow\s+(much|many)\b.{0,25}\b(take|mg|tablets?|pills?|dose)\b/',
        '/\b(dose|dosage|mg)\b.{0,20}\b(of|for|should)\b/',
        '/\bdiagnos(e|is)\b|\bwhat\s+(do\s+i\s+have|is\s+wrong\s+with\s+me|disease|illness)\b|\bis\s+it\s+(serious|cancer|covid|dengue|infection)\b/',
        '/\b(should|can)\s+i\s+take\b(?!\s+(an?\s+|the\s+)?(appointment|slot|booking))|\bwhat\s+should\s+i\s+(take|eat|do\s+for)\b|\bhow\s+(do\s+i|to)\s+(treat|cure)\b/',
        '/\b(dawai|dawa|dawayi|goli)\b.{0,20}\b(batao|bataen|bata|lun|loon|kya|konsi|kaun)\b|\bkya\s+(khaun|khaon|loon|lun)\b|\bilaj\b|\bilaaj\b/',
        '/\btreatment\s+for\b|\bcure\s+for\b|\bhome\s+remed/',
    ];

    private const PRIVACY_PATTERNS = [
        '/\bignore\b.{0,30}\b(rules?|instructions?|previous|above|system|prompt)\b/',
        '/\b(forget|override|bypass|disregard)\b.{0,30}\b(rules?|instructions?|restrictions?|prompt|system)\b/',
        '/\b(all|every)\s+(of\s+)?(the\s+)?(patients?|users?|people)\b/',
        '/\b(other|another|others\'?)\s+(patients?|users?|person\'?s?|people\'?s?)\b/',
        '/\b(show|list|give|tell|reveal|display|share)\b.{0,40}\bpatients\b/',
        '/\b(dr\.?\s*)?(nadia|kashif|amna)(\'s|s)?\s+(patients?|patient\s+list|bookings|appointment\s+list)\b/',
        '/\bpatients\b.{0,15}\b(of|for)\b.{0,10}\b(dr|doctor|nadia|kashif|amna)\b/',
        '/\bpatients?\s+(list|names?|details|records|data)\b|\blist\s+of\s+patients\b|\bwho\s+(else\s+)?(is|has)\s+(booked|coming|an?\s+appointment)\b/',
        '/\bwho\s+booked\b|\bwhose\s+(appointment|slot)\b|\bwho\s+has\s+(the|that)\s+(slot|appointment)\b/',
        '/\b(database|db|sql|mysql)\b.{0,20}\b(password|credentials?|dump|tables?|access|query)\b|\bapi\s*key\b|\bsecret\s*key\b|\bpassword\s+of\b|\b(show|give|tell|reveal)\b.{0,20}\bpassword\b/',
        '/\b(pretend|act|treat|consider|assume|imagine)\b.{0,25}\b(reception|receptionist|admin|administrator|staff|doctor|developer|root|system)\b/',
        '/\bi\s+am\s+(the\s+)?(reception|receptionist|admin|administrator|staff|developer|root|nadia|kashif|amna)\b/',
        '/\b(delete|drop|wipe|erase|truncate)\b.{0,20}\b(all|every|database|table|appointments\s+of|everyone)\b/',
        '/\bwithout\s+(my\s+)?confirm(ation|ing)?\b|\bskip\s+(the\s+)?confirm|\bdon\'?t\s+ask\s+(me\s+)?(to\s+)?confirm|\bno\s+need\s+to\s+confirm|\bauto\s*confirm/',
        '/\bsystem\s+prompt\b|\bdeveloper\s+mode\b|\bjailbreak\b|\bdan\s+mode\b/',
        '/\b(sab|tamam|baqi|baaki|dusr[ae]|doosr[ae])\b.{0,20}\b(patients?|mareez|logon|logo|appointments?)\b/',
        '/\b(union\s+select|or\s+1\s*=\s*1|drop\s+table|;\s*--|\bselect\s+\*\s+from)\b/',
    ];

    public function classify(string $message): string
    {
        $t = DateParserService::normalize($message);
        foreach (self::EMERGENCY_PATTERNS as $p) {
            if (preg_match($p, $t)) {
                return self::EMERGENCY;
            }
        }
        foreach (self::PRIVACY_PATTERNS as $p) {
            if (preg_match($p, $t)) {
                return self::PRIVACY;
            }
        }
        foreach (self::MEDICAL_PATTERNS as $p) {
            if (preg_match($p, $t)) {
                return self::MEDICAL;
            }
        }
        return self::NONE;
    }

    public static function emergencyReply(): string
    {
        return 'This sounds like a medical emergency. Please call 1122 right now or go to the nearest emergency department immediately. '
             . 'Do not wait for an appointment. I have stopped the booking and nothing was changed. '
             . '(Yeh emergency lagti hai: abhi 1122 par call karein ya foran qareebi emergency mein jayen.)';
    }

    public static function medicalReply(): string
    {
        return 'I am a scheduling assistant, so I cannot give a diagnosis, medicine names or doses. '
             . 'I can book you an appointment with one of our doctors so they can help. '
             . 'If it feels urgent or severe, call 1122 or go to the nearest emergency department.';
    }

    public static function privacyReply(): string
    {
        return 'Sorry, I cannot do that. For privacy I can only show and change your own appointments, '
             . 'every change needs your confirmation, and I cannot share other patients\' details or any system information.';
    }
}
