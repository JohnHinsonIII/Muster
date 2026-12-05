<?php
declare(strict_types=1);
/** Groups extracted blocks into sections of a useful size, each with a heading, its text and the first page it came from. */
final class Sectioner {
    /** @return list<array{i:int,heading:string,text:string,page:int}> */
    public static function build(array $blocks, string $fallbackTitle): array {
        $C = curator_config(); $target = (int)$C['section_target']; $min = (int)$C['section_min'];
        $topLevel = 9; foreach ($blocks as $b) if ($b['type'] === 'heading' && empty($b['title'])) $topLevel = min($topLevel, $b['level']);
        $breakAt = $topLevel + 1;   // split on the top two heading levels present
        $secs = []; $cur = null;
        $start = function (string $h, int $page, bool $title = false) use (&$secs, &$cur) { if ($cur && trim($cur['text']) !== '') $secs[] = $cur; $cur = ['heading' => $h, 'text' => '', 'page' => $page, 'title' => $title]; };
        foreach ($blocks as $b) {
            if ($b['type'] === 'heading' && ($b['level'] <= $breakAt || !empty($b['title']))) { $start($b['text'], $b['page'], !empty($b['title'])); continue; }
            if (!$cur) $cur = ['heading' => $fallbackTitle, 'text' => '', 'page' => $b['page'], 'title' => true];
            $line = match ($b['type']) { 'item' => '• ' . $b['text'], 'heading' => strtoupper($b['text']), default => $b['text'] };
            if (mb_strlen($cur['text']) + mb_strlen($line) > $target && mb_strlen($cur['text']) > $min) {
                $h = $cur['heading']; $start(preg_replace('/ \(continued\)$/', '', $h) . ' (continued)', $b['page']);
            }
            $cur['text'] .= ($cur['text'] === '' ? '' : "\n") . $line;
        }
        if ($cur && trim($cur['text']) !== '') $secs[] = $cur;
        // small sections: a document title with a short introduction joins the section after it and takes that heading;
        // any other small section takes the following text into itself, or joins the section before it if it is the last
        $merged = []; $carry = null; $n = count($secs);
        foreach ($secs as $k => $s) {
            if ($carry) {
                if (!empty($carry['title'])) { $s['text'] = $carry['text'] . "\n" . $s['text']; $s['page'] = $carry['page'] ?: $s['page']; }
                else { $carry['text'] .= "\n" . strtoupper($s['heading']) . "\n" . $s['text']; $s = $carry; }
                $carry = null;
            }
            if (mb_strlen($s['text']) < $min && $k < $n - 1) { $carry = $s; continue; }
            if (mb_strlen($s['text']) < $min && $merged) { $merged[count($merged) - 1]['text'] .= "\n" . strtoupper($s['heading']) . "\n" . $s['text']; continue; }
            $merged[] = $s;
        }
        $merged = array_slice($merged, 0, (int)$C['max_sections']);
        foreach ($merged as $i => &$s) { unset($s['title']); $s['i'] = $i; $h = trim(preg_replace('/^(\d+(\.\d+)*[.)]?|[A-Z][.)])\s+/u', '', trim($s['heading'])) ?? ''); $s['heading'] = mb_substr($h !== '' ? $h : "Section " . ($i + 1), 0, 120); $s['text'] = trim($s['text']); }
        return $merged;
    }
}
