<?php
declare(strict_types=1);
/**
 * Checks document text before anything is sent to an AI service. Social Security numbers, payment card numbers,
 * CUI or classification markings stop AI use for the whole package; drafting then runs locally with built-in rules.
 */
final class SafetyScreen {
    /** @return string '' when clear, else a short reason that names the page or section */
    public static function check(array $sections): string {
        foreach ($sections as $s) {
            $t = $s['heading'] . "\n" . $s['text']; $where = $s['page'] ? 'page ' . $s['page'] : 'section ' . ($s['i'] + 1);
            if (preg_match('/\b(TOP\s+SECRET|SECRET\s*\/\/|\/\/\s*NOFORN|CONFIDENTIAL\s*\/\/|NOFORN|ORCON)\b/', $t)) return "a classification marking on $where";
            if (preg_match('/\b(CUI|CONTROLLED UNCLASSIFIED INFORMATION|FOUO|FOR OFFICIAL USE ONLY)\b/', $t)) return "a CUI or FOUO marking on $where";
            if (preg_match('/\b(?!000|666|9\d\d)\d{3}-(?!00)\d{2}-(?!0000)\d{4}\b/', $t)) return "what looks like a Social Security number on $where";
            if (preg_match_all('/\b(?:\d[ -]?){13,19}\b/', $t, $m)) foreach ($m[0] as $c) if (self::luhn(preg_replace('/\D/', '', $c))) return "what looks like a payment card number on $where";
        }
        return '';
    }
    private static function luhn(string $n): bool {
        if (strlen($n) < 13 || strlen($n) > 19) return false; $sum = 0; $alt = false;
        for ($i = strlen($n) - 1; $i >= 0; $i--) { $d = (int)$n[$i]; if ($alt) { $d *= 2; if ($d > 9) $d -= 9; } $sum += $d; $alt = !$alt; }
        return $sum % 10 === 0;
    }
}
