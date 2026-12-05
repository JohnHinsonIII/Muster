<?php
declare(strict_types=1);
/** Small dependency-free PDF writer for curated training documents (Helvetica, US Letter, wrapping, page numbers). */
final class CuratorPdf {
    private const W = 612, H = 792, M = 60;
    /** @param list<array{0:string,1:string}> $lines [style, text]: title, sub, h1, h2, p, item, meta, note, gap, rule */
    public static function render(array $lines, string $footer): string {
        $pages = []; $ops = ''; $y = self::H - self::M;
        $newPage = function () use (&$pages, &$ops, &$y) { if ($ops !== '') $pages[] = $ops; $ops = ''; $y = self::H - self::M; };
        $put = function (string $font, float $size, string $text, float $lead, float $indent = 0, string $rgb = '0.06 0.08 0.10', float $before = 0) use (&$ops, &$y, $newPage) {
            $y -= $before; $maxW = self::W - 2 * self::M - $indent; $words = preg_split('/\s+/', self::enc($text)) ?: [''];
            $line = ''; $bold = $font === 'F2';
            $emit = function (string $l) use (&$ops, &$y, $newPage, $font, $size, $lead, $indent, $rgb) {
                if ($y - $lead < self::M) $newPage(); $y -= $lead;
                $ops .= "BT $rgb rg /$font $size Tf " . (self::M + $indent) . ' ' . round($y, 2) . ' Td (' . self::esc($l) . ") Tj ET\n"; };
            foreach ($words as $w) { $try = $line === '' ? $w : "$line $w"; if (self::width($try, $size, $bold) > $maxW && $line !== '') { $emit($line); $line = $w; } else $line = $try; }
            $emit($line);
        };
        foreach ($lines as [$st, $t]) {
            switch ($st) {
                case 'title': $put('F2', 22, $t, 28, 0, '0.08 0.13 0.24'); break;
                case 'sub': $put('F1', 11, $t, 15, 0, '0.36 0.40 0.45', 4); break;
                case 'h1': if ($y < self::M + 160) $newPage(); $put('F2', 16, $t, 22, 0, '0.08 0.13 0.24', 18); break;
                case 'h2': if ($y < self::M + 90) $newPage(); $put('F2', 12.5, $t, 18, 0, '0.08 0.13 0.24', 8); break;
                case 'item': $put('F1', 10.5, '- ' . $t, 14.5, 12); break;
                case 'meta': $put('F1', 10, $t, 14, 0, '0.36 0.40 0.45'); break;
                case 'note': $put('F1', 9.5, $t, 13, 12, '0.36 0.40 0.45'); break;
                case 'gap': $y -= 8; break;
                case 'rule': $y -= 6; $ops .= '0.85 0.87 0.9 RG 0.8 w ' . self::M . ' ' . round($y, 2) . ' m ' . (self::W - self::M) . ' ' . round($y, 2) . " l S\n"; $y -= 6; break;
                default: foreach (preg_split('/\n+/', $t) as $para) if (trim($para) !== '') $put('F1', 10.5, $para, 14.5, 0, '0.06 0.08 0.10', 2);
            }
        }
        $newPage(); $total = count($pages);
        $objs = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>', 4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
        $kids = []; $n = 5;
        foreach ($pages as $i => $c) {
            $c .= 'BT 0.36 0.40 0.45 rg /F1 8.5 Tf ' . self::M . ' 32 Td (' . self::esc(self::enc($footer . ' · page ' . ($i + 1) . ' of ' . $total)) . ") Tj ET\n";
            $objs[$n] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::W . ' ' . self::H . '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($n + 1) . ' 0 R >>';
            $objs[$n + 1] = '<< /Length ' . strlen($c) . " >>\nstream\n" . $c . 'endstream'; $kids[] = "$n 0 R"; $n += 2;
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $total . ' >>';
        ksort($objs); $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $xref = [];
        foreach ($objs as $k => $o) { $xref[$k] = strlen($out); $out .= "$k 0 obj\n$o\nendobj\n"; }
        $x = strlen($out); $out .= "xref\n0 $n\n0000000000 65535 f \n";
        for ($k = 1; $k < $n; $k++) $out .= sprintf("%010d 00000 n \n", $xref[$k]);
        return $out . "trailer\n<< /Size $n /Root 1 0 R >>\nstartxref\n$x\n%%EOF";
    }
    private static function enc(string $s): string { $r = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $s); return $r === false ? preg_replace('/[^\x20-\x7E]/', '?', $s) : $r; }
    private static function esc(string $s): string { return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $s); }
    private static function width(string $s, float $size, bool $bold): float { return strlen($s) * $size * ($bold ? .58 : .53); }
}
