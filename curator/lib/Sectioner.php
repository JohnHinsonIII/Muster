<?php
declare(strict_types=1);
/** Groups extracted blocks into sections of a useful size, each with a heading, its text and the first page it came from. */
final class Sectioner {
    /** @return list<array{i:int,heading:string,text:string,page:int}> */
    public static function build(array $blocks, string $fallbackTitle): array {
        $C = curator_config(); $target = (int)$C['section_target']; $min = (int)$C['section_min'];
        $topLevel = 9; foreach ($blocks as $b) if ($b['type'] === 'heading') $topLevel = min($topLevel, $b['level']);
        $breakAt = $topLevel + 1;   // split on the top two heading levels present
        $secs = []; $cur = null;
        $start = function (string $h, int $page) use (&$secs, &$cur) { if ($cur && trim($cur['text']) !== '') $secs[] = $cur; $cur = ['heading' => $h, 'text' => '', 'page' => $page]; };
        foreach ($blocks as $b) {
            if ($b['type'] === 'heading' && $b['level'] <= $breakAt) { $start($b['text'], $b['page']); continue; }
            if (!$cur) $cur = ['heading' => $fallbackTitle, 'text' => '', 'page' => $b['page']];
            $line = match ($b['type']) { 'item' => '• ' . $b['text'], 'heading' => strtoupper($b['text']), default => $b['text'] };
            if (mb_strlen($cur['text']) + mb_strlen($line) > $target && mb_strlen($cur['text']) > $min) {
                $h = $cur['heading']; $start(preg_replace('/ \(continued\)$/', '', $h) . ' (continued)', $b['page']);
            }
            $cur['text'] .= ($cur['text'] === '' ? '' : "\n") . $line;
        }
        if ($cur && trim($cur['text']) !== '') $secs[] = $cur;
        // merge very small sections into the next one
        $merged = [];
        foreach ($secs as $s) {
            $last = count($merged) - 1;
            if ($last >= 0 && mb_strlen($merged[$last]['text']) < $min) { $merged[$last]['text'] .= "\n" . strtoupper($s['heading']) . "\n" . $s['text']; continue; }
            $merged[] = $s;
        }
        $merged = array_slice($merged, 0, (int)$C['max_sections']);
        foreach ($merged as $i => &$s) { $s['i'] = $i; $h = trim(preg_replace('/^(\d+(\.\d+)*[.)]?|[A-Z][.)])\s+/u', '', trim($s['heading'])) ?? ''); $s['heading'] = mb_substr($h !== '' ? $h : "Section " . ($i + 1), 0, 120); $s['text'] = trim($s['text']); }
        return $merged;
    }
}
