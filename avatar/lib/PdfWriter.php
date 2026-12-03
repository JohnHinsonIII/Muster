<?php
declare(strict_types=1);
/** A small, dependency-free PDF writer for transcripts (Helvetica, US Letter, automatic wrapping and pages). */
final class PdfWriter {
    private const W = 612, H = 792, M = 54;
    public static function document(string $title, array $lines): string {
        $pages = []; $ops = ''; $y = self::H - self::M;
        $newPage = function () use (&$pages, &$ops, &$y) { if ($ops !== '') $pages[] = $ops; $ops = ''; $y = self::H - self::M; };
        $put = function (string $font, float $size, string $text, float $lead, float $indent = 0, string $rgb = '0.06 0.08 0.09') use (&$ops, &$y, $newPage) {
            $maxW = self::W - 2 * self::M - $indent; $words = preg_split('/\s+/', self::enc($text)) ?: [''];
            $line = '';
            $emit = function (string $l) use (&$ops, &$y, $newPage, $font, $size, $lead, $indent, $rgb) {
                if ($y - $lead < self::M) $newPage();
                $y -= $lead; $ops .= "BT $rgb rg /$font $size Tf " . (self::M + $indent) . " $y Td (" . self::esc($l) . ") Tj ET\n"; };
            foreach ($words as $w) { $try = $line === '' ? $w : "$line $w"; if (self::width($try, $size, $font === 'F2') > $maxW && $line !== '') { $emit($line); $line = $w; } else $line = $try; }
            $emit($line);
        };
        $put('F2', 18, $title, 24); $y -= 6;
        foreach ($lines as [$st, $t]) match ($st) {
            'meta' => $put('F1', 10, $t, 14, 0, '0.36 0.40 0.45'),
            'h' => (function () use (&$y, $put, $t) { $y -= 8; $put('F2', 13, $t, 18); })(),
            'who' => (function () use (&$y, $put, $t) { $y -= 4; $put('F2', 10.5, $t, 15); })(),
            'note' => $put('F1', 9.5, $t, 13, 14, '0.36 0.40 0.45'),
            'gap' => $y -= 6,
            default => $put('F1', 10.5, $t, 14.5, 14),
        };
        $newPage();
        // assemble objects: 1 catalog, 2 pages, 3 font regular, 4 font bold, then page/content pairs
        $objs = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
        $kids = []; $n = 5; $total = count($pages);
        foreach ($pages as $i => $c) {
            $c .= 'BT 0.36 0.40 0.45 rg /F1 8.5 Tf ' . self::M . ' 30 Td (' . self::esc(self::enc('Muster · avatar interview transcript · page ' . ($i + 1) . ' of ' . $total)) . ") Tj ET\n";
            $objs[$n] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::W . ' ' . self::H . '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($n + 1) . ' 0 R >>';
            $objs[$n + 1] = '<< /Length ' . strlen($c) . " >>\nstream\n" . $c . "endstream";
            $kids[] = "$n 0 R"; $n += 2;
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $total . ' >>';
        ksort($objs); $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $xref = [];
        foreach ($objs as $k => $o) { $xref[$k] = strlen($out); $out .= "$k 0 obj\n$o\nendobj\n"; }
        $x = strlen($out); $out .= "xref\n0 " . ($n) . "\n0000000000 65535 f \n";
        for ($k = 1; $k < $n; $k++) $out .= sprintf("%010d 00000 n \n", $xref[$k]);
        return $out . "trailer\n<< /Size $n /Root 1 0 R >>\nstartxref\n$x\n%%EOF";
    }
    private static function enc(string $s): string { $r = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $s); return $r === false ? preg_replace('/[^\x20-\x7E]/', '?', $s) : $r; }
    private static function esc(string $s): string { return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $s); }
    private static function width(string $s, float $size, bool $bold): float { return strlen($s) * $size * ($bold ? .56 : .51); }
}
