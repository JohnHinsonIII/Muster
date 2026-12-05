<?php
declare(strict_types=1);
/**
 * Reads text and simple structure from a stored document.
 * Word, PowerPoint and Excel files are ZIP archives of XML, read with PHP's ZipArchive. Text, Markdown and CSV are read
 * directly. PDF text is read in the browser (pdf.js) and sent as pages, because shared hosts have no PDF tools.
 * Output: a list of blocks ['type' => heading|para|item|row, 'level' => int, 'text' => string, 'page' => int].
 */
final class Extractor {
    public static function ext(string $name): string { return strtolower(pathinfo($name, PATHINFO_EXTENSION)); }
    public static function zipReady(): bool { return class_exists('ZipArchive'); }

    /** @return list<array{type:string,level:int,text:string,page:int}> */
    public static function fromFile(string $path, string $ext): array {
        return match ($ext) {
            'docx' => self::docx($path), 'pptx' => self::pptx($path), 'xlsx' => self::xlsx($path),
            'txt', 'md', 'csv' => self::plain(self::readText($path), $ext),
            default => throw new RuntimeException('This file type cannot be curated.'),
        };
    }
    /** Pages of text sent by the browser for a PDF: [['n' => 1, 'text' => '...'], ...] */
    public static function fromPages(array $pages): array {
        $out = []; $max = (int)curator_config()['max_pdf_pages'];
        foreach (array_slice($pages, 0, $max) as $i => $pg) {
            $n = max(1, (int)($pg['n'] ?? $i + 1)); $t = cleanStr($pg['text'] ?? '', 20000, true);
            foreach (self::plain($t, 'txt', $n) as $b) $out[] = $b;
        }
        return $out;
    }
    private static function readText(string $path): string {
        $t = (string)file_get_contents($path, false, null, 0, 2000000);
        if (str_starts_with($t, "\xEF\xBB\xBF")) $t = substr($t, 3);
        if (!mb_check_encoding($t, 'UTF-8')) $t = mb_convert_encoding($t, 'UTF-8', 'Windows-1252');
        return $t;
    }
    private static function zip(string $path): ZipArchive {
        if (!self::zipReady()) throw new RuntimeException('This server cannot open Office files (the PHP zip extension is missing). Save the file as PDF or text and try again.');
        $z = new ZipArchive(); if ($z->open($path) !== true) throw new RuntimeException('The file could not be opened. It may be damaged or password-protected.');
        return $z;
    }
    private static function xml(string $s): ?SimpleXMLElement {
        if ($s === '') return null;
        $prev = libxml_use_internal_errors(true); $x = simplexml_load_string($s, 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT); libxml_use_internal_errors($prev);
        return $x === false ? null : $x;
    }
    private static function dom(string $s): ?DOMXPath {
        if ($s === '') return null; $doc = new DOMDocument(); $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($s, LIBXML_NONET | LIBXML_COMPACT); libxml_use_internal_errors($prev); if (!$ok) return null;
        $x = new DOMXPath($doc);
        foreach (['w' => 'http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'p' => 'http://schemas.openxmlformats.org/presentationml/2006/main', 'a' => 'http://schemas.openxmlformats.org/drawingml/2006/main'] as $k => $u) $x->registerNamespace($k, $u);
        return $x;
    }
    private static function texts(DOMXPath $x, string $q, DOMNode $ctx): string { $o = ''; foreach ($x->query($q, $ctx) as $n) $o .= $n->textContent; return trim($o); }
    private static function docx(string $path): array {
        $z = self::zip($path); $doc = (string)$z->getFromName('word/document.xml'); $styles = (string)$z->getFromName('word/styles.xml'); $z->close();
        $x = self::dom($doc); if (!$x) throw new RuntimeException('The Word file has no readable text.');
        $names = [];   // style id -> heading level from the style's name ("heading 1", "Title")
        if ($sx = self::dom($styles)) foreach ($sx->query('//w:style') as $st) {
            $id = $st->getAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'styleId');
            $nm = strtolower((string)($sx->query('w:name/@w:val', $st)->item(0)?->nodeValue ?? ''));
            if (preg_match('/^heading\s*(\d)/', $nm, $m)) $names[$id] = (int)$m[1]; elseif ($nm === 'title') $names[$id] = -1;
        }
        $out = [];
        foreach ($x->query('//w:body/*') as $el) {
            if ($el->localName === 'tbl') {
                foreach ($x->query('.//w:tr', $el) as $tr) { $cells = [];
                    foreach ($x->query('./w:tc', $tr) as $tc) $cells[] = self::texts($x, './/w:t', $tc);
                    $line = trim(implode(' | ', array_filter($cells, fn($c) => $c !== ''))); if ($line !== '') $out[] = ['type' => 'row', 'level' => 0, 'text' => $line, 'page' => 0]; }
                continue;
            }
            if ($el->localName !== 'p') continue;
            $text = self::texts($x, './/w:t', $el); if ($text === '') continue;
            $style = (string)($x->query('./w:pPr/w:pStyle/@w:val', $el)->item(0)?->nodeValue ?? ''); $lvl = $names[$style] ?? 0;
            if (!$lvl && preg_match('/^heading(\d)$/i', $style, $m)) $lvl = (int)$m[1];
            if (!$lvl && strcasecmp($style, 'Title') === 0) $lvl = -1;
            if ($lvl === -1) { $out[] = ['type' => 'heading', 'level' => 0, 'text' => $text, 'page' => 0, 'title' => true]; continue; }
            $isList = $x->query('./w:pPr/w:numPr', $el)->length > 0 || stripos($style, 'list') !== false;
            $out[] = $lvl ? ['type' => 'heading', 'level' => $lvl, 'text' => $text, 'page' => 0] : ['type' => $isList ? 'item' : 'para', 'level' => 0, 'text' => $text, 'page' => 0];
        }
        return $out;
    }
    private static function pptx(string $path): array {
        $z = self::zip($path); $slides = [];
        for ($i = 0; $i < $z->numFiles; $i++) { $n = $z->getNameIndex($i); if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $n, $m)) $slides[(int)$m[1]] = $n; }
        ksort($slides); $out = [];
        foreach ($slides as $num => $name) {
            $x = self::dom((string)$z->getFromName($name)); if (!$x) continue;
            $title = ''; $paras = [];
            foreach ($x->query('//p:sp') as $sp) {
                $type = (string)($x->query('.//p:nvPr/p:ph/@type', $sp)->item(0)?->nodeValue ?? '');
                foreach ($x->query('.//a:p', $sp) as $ap) { $t = self::texts($x, './/a:t', $ap); if ($t === '') continue;
                    if (($type === 'title' || $type === 'ctrTitle') && $title === '') $title = $t; else $paras[] = $t; }
            }
            $out[] = ['type' => 'heading', 'level' => 2, 'text' => $title !== '' ? $title : "Slide $num", 'page' => $num];
            foreach ($paras as $t) $out[] = ['type' => 'item', 'level' => 0, 'text' => $t, 'page' => $num];
        }
        $z->close(); return $out;
    }
    private static function xlsx(string $path): array {
        $z = self::zip($path); $shared = [];
        if ($sx = self::xml((string)$z->getFromName('xl/sharedStrings.xml'))) foreach ($sx->si as $si) $shared[] = trim(implode('', array_map('strval', $si->xpath('.//*[local-name()="t"]') ?: [])));
        $names = []; if ($wb = self::xml((string)$z->getFromName('xl/workbook.xml'))) foreach ($wb->xpath('//*[local-name()="sheet"]') ?: [] as $i => $s) $names[$i + 1] = (string)$s['name'];
        $out = []; $rows = 0;
        for ($k = 1; $k <= 50; $k++) {
            $x = self::xml((string)$z->getFromName("xl/worksheets/sheet$k.xml")); if (!$x) continue;
            $out[] = ['type' => 'heading', 'level' => 2, 'text' => $names[$k] ?? "Sheet $k", 'page' => $k];
            foreach ($x->xpath('//*[local-name()="row"]') ?: [] as $r) {
                $cells = [];
                foreach ($r->xpath('./*[local-name()="c"]') ?: [] as $c) { $v = (string)($c->xpath('./*[local-name()="v"]')[0] ?? ''); $t = (string)$c['t'];
                    if ($t === 's') $v = $shared[(int)$v] ?? ''; elseif ($t === 'inlineStr') $v = trim(implode('', array_map('strval', $c->xpath('.//*[local-name()="t"]') ?: [])));
                    if (trim($v) !== '') $cells[] = trim($v); }
                if ($cells) { $out[] = ['type' => 'row', 'level' => 0, 'text' => implode(' | ', $cells), 'page' => $k]; if (++$rows > 3000) break 2; }
            }
        }
        $z->close(); return $out;
    }
    /** Plain text and Markdown: headings from "#", numbered or ALL-CAPS short lines; list items from bullets and numbers. */
    public static function plain(string $t, string $ext, int $page = 0): array {
        $t = str_replace(["\r\n", "\r", "\f"], "\n", $t); $out = []; $para = [];
        $flush = function () use (&$para, &$out, $page) { if ($para) { $out[] = ['type' => 'para', 'level' => 0, 'text' => trim(preg_replace('/\s+/', ' ', implode(' ', $para))), 'page' => $page]; $para = []; } };
        foreach (explode("\n", $t) as $line) {
            $l = trim($line);
            if ($l === '') { $flush(); continue; }
            if ($ext === 'csv') { $flush(); $out[] = ['type' => 'row', 'level' => 0, 'text' => implode(' | ', array_map('trim', str_getcsv($l))), 'page' => $page]; continue; }
            if (preg_match('/^(#{1,6})\s+(.+)$/', $l, $m)) { $flush(); $out[] = ['type' => 'heading', 'level' => strlen($m[1]), 'text' => trim($m[2], " #"), 'page' => $page]; continue; }
            if (preg_match('/^([-*•▪◦·]|\d{1,2}[.)]|[a-z][.)])\s+(.+)$/u', $l, $m)) { $flush(); $out[] = ['type' => 'item', 'level' => 0, 'text' => $m[2], 'page' => $page]; continue; }
            if (self::looksLikeHeading($l)) { $flush(); $out[] = ['type' => 'heading', 'level' => preg_match('/^\d+\.\d/', $l) ? 3 : 2, 'text' => preg_replace('/^((\d+\.)+\d*|section\s+\d+[:.]?)\s*/i', '', $l) ?: $l, 'page' => $page]; continue; }
            $para[] = $l;
        }
        $flush(); return $out;
    }
    private static function looksLikeHeading(string $l): bool {
        $len = mb_strlen($l); if ($len < 3 || $len > 80 || preg_match('/[.,;:]$/', $l) && !preg_match('/:$/', $l)) return false;
        if (preg_match('/^((\d+\.)+\d*|section\s+\d+)\s+\S/i', $l)) return true;
        $letters = preg_replace('/[^\p{L}]/u', '', $l);
        if ($letters !== '' && mb_strtoupper($letters) === $letters && mb_strlen($letters) >= 4) return true;   // ALL CAPS
        return (bool)preg_match('/:$/', $l) && $len <= 60;
    }
}
