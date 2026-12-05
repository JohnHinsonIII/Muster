<?php
declare(strict_types=1);
/**
 * Drafts training items for one section, with Claude when allowed or with built-in rules otherwise.
 * Every AI item must be supported by the section text: its quote must appear in the section, or most of its
 * key words must. Unsupported items are dropped and counted, so a reviewer never sees them.
 */
final class Drafter {
    private const VERBS = ['check','verify','confirm','inspect','record','log','report','rotate','review','open','close','select','enter','submit','test','scan','apply','install','update','remove','replace','escalate','notify','document','measure','calibrate','clean','lock','label','sign','assign','create','configure','restart','back','run','complete','attach','send','wear','use','ensure','call','ask','approve','deploy','monitor','compare'];

    /** @return array{items:list<array>,skill:string,mode:string,dropped:int} */
    public static function draft(array $pkg, array $section, array $project, string $clientName): array {
        $useAi = $pkg['mode'] === 'claude' && $pkg['blocked'] === '' && CuratorAi::ready();
        if ($useAi) {
            $r = CuratorAi::draft(self::prompt($pkg, $section, $project, $clientName));
            if ($r) { $v = self::validate($r, $section, json_decode($pkg['skills'], true) ?: []); if ($v) return $v + ['mode' => 'claude']; }
        }
        return self::scripted($section) + ['mode' => 'scripted'];
    }

    private static function prompt(array $pkg, array $s, array $project, string $client): string {
        $C = curator_config(); $sk = [];
        foreach (json_decode($pkg['skills'], true) ?: [] as $x) $sk[] = $x['id'] . ': ' . $x['name'] . ($x['dom'] ? ' — ' . $x['dom'] : '');
        $tpl = (string)file_get_contents(is_file(dataDir() . '/curator/curator.md') ? dataDir() . '/curator/curator.md' : CURATOR_DIR . '/prompts/curator.md');
        return strtr($tpl, ['{{project}}' => $project['name'], '{{client}}' => $client, '{{document}}' => $pkg['source_name'], '{{section_number}}' => (string)($s['i'] + 1),
            '{{section_total}}' => (string)count(json_decode($pkg['sections'], true) ?: []), '{{heading}}' => $s['heading'], '{{skills}}' => $sk ? implode("\n", $sk) : '(none yet)',
            '{{text}}' => mb_substr($s['text'], 0, 7000), '{{max_facts}}' => (string)$C['max_facts'], '{{max_checks}}' => (string)$C['max_checks'],
            '{{max_misconceptions}}' => (string)$C['max_misconceptions'], '{{max_tasks}}' => (string)$C['max_tasks']]);
    }

    private static function norm(string $t): string { return trim(preg_replace('/\s+/u', ' ', mb_strtolower(str_replace(['“', '”', '’', '‘', '–', '—'], ['"', '"', "'", "'", '-', '-'], $t)))); }
    /** Is this text supported by the source section? */
    public static function supported(string $text, string $quote, string $source): bool {
        $src = self::norm($source);
        if ($quote !== '' && mb_strlen($quote) >= 12 && str_contains($src, self::norm($quote))) return true;
        $words = array_unique(SkillMatcher::words($text)); if (count($words) < 2) return $quote !== '' && str_contains($src, self::norm($quote));
        $hit = 0; foreach ($words as $w) if (str_contains($src, $w)) $hit++;
        return $hit / count($words) >= (float)curator_config()['support_min'];
    }

    private static function validate(array $r, array $s, array $skills): ?array {
        $C = curator_config(); $src = $s['heading'] . "\n" . $s['text']; $items = []; $dropped = 0; $sort = 0;
        $cite = fn(string $q) => ['section' => $s['i'], 'page' => $s['page'], 'quote' => mb_substr(trim($q), 0, 300)];
        $title = cleanStr($r['title'] ?? '', 90); $body = trim(cleanStr($r['body'] ?? '', 3000, true));
        if ($title === '' || $body === '') return null;
        if (!self::supported($body, '', $src)) {   // the summary drifted from the source: use the source's own wording and heading instead
            $own = self::scripted($s)['items'][0]['data']; $title = $own['title']; $body = $own['body']; $dropped++; $drift = true;
        }
        $items[] = ['kind' => 'lesson', 'data' => ['title' => $title, 'body' => $body], 'cite' => $cite(''), 'sort' => $sort++];
        foreach (array_slice((array)($r['facts'] ?? []), 0, (int)$C['max_facts']) as $f) {
            $p = cleanStr($f['prompt'] ?? '', 80); $a = cleanStr($f['answer'] ?? '', 200); $q = cleanStr($f['quote'] ?? '', 400);
            if ($p === '' || $a === '') continue;
            if (!self::supported($p . ' ' . $a, $q, $src)) { $dropped++; continue; }
            $items[] = ['kind' => 'fact', 'data' => ['prompt' => $p, 'answer' => $a], 'cite' => $cite($q), 'sort' => $sort++];
        }
        foreach (array_slice((array)($r['check'] ?? []), 0, (int)$C['max_checks']) as $c) {
            $q = cleanStr($c['q'] ?? '', 240); $opts = array_values(array_filter(array_map(fn($o) => cleanStr($o, 160), (array)($c['options'] ?? [])), fn($o) => $o !== ''));
            $ai = (int)($c['answer_index'] ?? -1); $quote = cleanStr($c['quote'] ?? '', 400);
            if ($q === '' || count($opts) !== 4 || count(array_unique($opts)) !== 4 || $ai < 0 || $ai > 3) { $dropped++; continue; }
            if (!self::supported($q . ' ' . $opts[$ai], $quote, $src)) { $dropped++; continue; }
            $items[] = ['kind' => 'check', 'data' => ['q' => $q, 'opts' => $opts, 'a' => $ai], 'cite' => $cite($quote), 'sort' => $sort++];
        }
        foreach (array_slice((array)($r['misconceptions'] ?? []), 0, (int)$C['max_misconceptions']) as $m) {
            $claim = cleanStr($m['claim'] ?? '', 240); $cor = cleanStr($m['correction'] ?? '', 300); $quote = cleanStr($m['quote'] ?? '', 400);
            if ($claim === '' || $cor === '') continue;
            if (!self::supported($cor, $quote, $src)) { $dropped++; continue; }
            $items[] = ['kind' => 'misconception', 'data' => ['claim' => $claim, 'correction' => $cor], 'cite' => $cite($quote), 'sort' => $sort++];
        }
        foreach (array_slice((array)($r['tasks'] ?? []), 0, (int)$C['max_tasks']) as $t) {
            $task = cleanStr($t['task'] ?? '', 240); $quote = cleanStr($t['quote'] ?? '', 400);
            if ($task === '') continue;
            if (!self::supported($task, $quote, $src)) { $dropped++; continue; }
            $items[] = ['kind' => 'task', 'data' => ['task' => $task], 'cite' => $cite($quote), 'sort' => $sort++];
        }
        $sid = (string)($r['skill_id'] ?? ''); if (!empty($drift) || !in_array($sid, array_column($skills, 'id'), true)) $sid = '';
        return ['items' => $items, 'skill' => $sid, 'dropped' => $dropped];
    }

    /** Splits a "myth" or "common mistake" sentence into the wrong belief and what the source says instead. */
    private static function misconception(string $l): array {
        if (preg_match('/\b(?:myth|misconception)\s*:\s*(.+?[.!?])\s+(.+)$/iu', $l, $m)) return [trim($m[1], ' .'), trim($m[2])];
        if (preg_match('/\bcommon mistake is\s+(.+?)\s*[;,]\s*(.+)$/iu', $l, $m)) return [mb_strtoupper(mb_substr($m[1], 0, 1)) . mb_substr(rtrim($m[1], '.'), 1), 'This is a mistake: ' . rtrim($m[2], '.') . '.'];
        if (preg_match('/\bcommon mistake is\s+(.+?)[.!?]\s*(.*)$/iu', $l, $m)) return [mb_strtoupper(mb_substr($m[1], 0, 1)) . mb_substr($m[1], 1), $m[2] !== '' ? $m[2] : 'The source names this as a common mistake.'];
        return [$l, 'See the section text for the correct practice.'];
    }

    /** Built-in rules: the section itself becomes the lesson; definitions become key facts; imperative steps become practice tasks. */
    public static function scripted(array $s): array {
        $C = curator_config(); $items = []; $sort = 0; $lines = array_values(array_filter(array_map('trim', explode("\n", $s['text']))));
        $cite = fn(string $q) => ['section' => $s['i'], 'page' => $s['page'], 'quote' => mb_substr($q, 0, 300)];
        $body = ''; foreach ($lines as $l) { if (mb_strlen($body) + mb_strlen($l) > 1600) break; $body .= ($body === '' ? '' : "\n") . $l; }
        $title = preg_replace('/ \(continued\)$/', '', $s['heading']);
        if (preg_match('/\p{Ll}/u', $title) === 0) $title = mb_convert_case(mb_strtolower($title), MB_CASE_TITLE);   // ALL CAPS headings read better in title case
        $items[] = ['kind' => 'lesson', 'data' => ['title' => mb_substr($title, 0, 90), 'body' => $body], 'cite' => $cite(''), 'sort' => $sort++];
        $facts = [];
        foreach ($lines as $l) {
            $l2 = preg_replace('/^•\s*/u', '', $l);
            if (preg_match('/\b(myth|misconception|common mistake)\b/i', $l2)) continue;
            if (preg_match('/^([\p{L}][\p{L}\p{N} \/&\-\(\)]{1,48}?)\s*(?::|–|—|\s-\s)\s*(.{8,200})$/u', $l2, $m) && str_word_count($m[1]) <= 6) $facts[] = [trim($m[1]), rtrim(trim($m[2]), '.'), $l2];
            elseif (preg_match_all('/(?:^|[.!?]\s+)(?:An?\s+|The\s+)?([A-Z][\p{L}\-]*(?:\s+[\p{L}\-]+){0,3})\s+(?:is|are|means|refers to)\s+([^.!?]{8,180})[.!?]/u', $l2, $mm, PREG_SET_ORDER))
                foreach ($mm as $m) $facts[] = [trim($m[1]), trim($m[2]), trim($m[0], ' .')];
            if (count($facts) >= (int)$C['max_facts']) break;
        }
        // table and spreadsheet rows: first cell is the cue, the rest is the answer (the first row is usually the header)
        $rows = array_values(array_filter($lines, fn($l) => substr_count($l, ' | ') >= 1 && !str_starts_with($l, '•')));
        foreach (array_slice($rows, count($rows) > 2 ? 1 : 0) as $l) { if (count($facts) >= (int)$C['max_facts']) break;
            $cells = array_map('trim', explode(' | ', $l)); $p = array_shift($cells); $a = implode(' — ', $cells);
            if (mb_strlen($p) >= 2 && mb_strlen($p) <= 60 && mb_strlen($a) >= 2) $facts[] = [$p, $a, $l]; }
        $seen = [];
        foreach ($facts as [$p, $a, $q]) { $p = preg_replace('/^(a|an|the)\s+/i', '', $p); $p = mb_strtoupper(mb_substr($p, 0, 1)) . mb_substr($p, 1); $k = mb_strtolower($p); if (isset($seen[$k])) continue; $seen[$k] = 1;
            $items[] = ['kind' => 'fact', 'data' => ['prompt' => mb_substr($p, 0, 80), 'answer' => mb_substr($a, 0, 200)], 'cite' => $cite($q), 'sort' => $sort++]; }
        $n = 0;
        foreach ($lines as $l) {
            $l2 = preg_replace('/^•\s*/u', '', $l); $first = mb_strtolower(strtok($l2, " ,:") ?: '');
            if (preg_match('/\b(myth|misconception|common mistake|contrary to|is not true|incorrectly believe|outdated)\b/i', $l2)) {
                [$claim, $cor] = self::misconception($l2);
                $items[] = ['kind' => 'misconception', 'data' => ['claim' => mb_substr($claim, 0, 240), 'correction' => mb_substr($cor, 0, 300)], 'cite' => $cite($l2), 'sort' => $sort++];
                continue;
            }
            if ($n < (int)$C['max_tasks'] && !str_contains($l2, ' | ') && in_array($first, self::VERBS, true) && str_word_count($l2) >= 3) {
                $items[] = ['kind' => 'task', 'data' => ['task' => 'Show that you can ' . lcfirst(rtrim($l2, '.')) . '.'], 'cite' => $cite($l2), 'sort' => $sort++]; $n++;
            }
        }
        return ['items' => $items, 'skill' => '', 'dropped' => 0];
    }
}
