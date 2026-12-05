<?php
declare(strict_types=1);
/** Suggests the project skill a section teaches, by weighted keyword overlap (heading words count three times). */
final class SkillMatcher {
    private const STOP = ['the','and','for','with','that','this','from','your','you','are','was','how','what','when','who','why','into','about','will','can','all','any','not','use','using','skills','skill','management','basics','general','overview','introduction','section','page','step','steps'];
    public static function words(string $t): array {
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}&\-]{2,}/u', mb_strtolower($t), $m);
        return array_values(array_filter($m[0], fn($w) => !in_array($w, self::STOP, true)));
    }
    private static function stem(string $w): string { if (mb_strlen($w) <= 4) return $w; $s = preg_replace('/(ations|ation|ings|ing|ions|ion|ed|es|s)$/', '', $w) ?: $w; return rtrim($s, 'e') ?: $s; }
    /** @return array{skill:string,match:int} match is 0–100 */
    public static function best(array $skills, string $heading, string $text): array {
        $bag = [];
        foreach (self::words($heading) as $w) $bag[self::stem($w)] = ($bag[self::stem($w)] ?? 0) + 3;
        foreach (array_slice(self::words($text), 0, 1500) as $w) $bag[self::stem($w)] = ($bag[self::stem($w)] ?? 0) + 1;
        $bestId = ''; $best = 0.0;
        foreach ($skills as $s) {
            $sw = array_unique(array_map([self::class, 'stem'], self::words($s['name'] . ' ' . ($s['dom'] ?? '') . ' ' . str_replace(['-', '_'], ' ', $s['id']))));
            if (!$sw) continue; $hit = 0.0; $found = 0;
            foreach ($sw as $w) if (isset($bag[$w])) { $hit += min(12, $bag[$w]); $found++; }
            $score = $found ? ($found / count($sw)) * min(1.0, $hit / 6) : 0.0;
            if ($score > $best) { $best = $score; $bestId = $s['id']; }
        }
        return $best >= 0.25 ? ['skill' => $bestId, 'match' => (int)round(min(1.0, $best) * 100)] : ['skill' => '', 'match' => 0];
    }
}
