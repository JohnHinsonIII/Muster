<?php
declare(strict_types=1);
/**
 * Keyword search over the documents of ONE project that the signed-in user may view.
 * Reads text from TXT, MD, CSV and DOCX files plus saved interview notes. Other clients' and projects' files are never read.
 */
final class DocSearch {
    private const STOP = ['the','and','for','that','with','this','what','when','your','you','are','was','how','who','why','from','have','has','but','not','they',
        'their','them','into','about','would','could','should','there','here','then','than','its','our','out','all','any','can','did','does','done','just','like','more','most','some','such','very','will','one','two','new','people'];

    /** @return list<array{doc:string,text:string}> */
    public static function search(string $projectId, string $query, int $n = 3): array {
        $terms = self::terms($query); if (!$terms) return [];
        $s = db()->prepare('SELECT * FROM docs WHERE project_id=? ORDER BY updated_at DESC LIMIT ' . (int)avatar_config()['doc_max_files']); $s->execute([$projectId]);
        $hits = [];
        foreach ($s->fetchAll() as $d) {
            if (!canViewDoc($d)) continue;
            $text = self::docText($d); if ($text === '') continue;
            foreach (self::chunks($text) as $c) {
                $low = mb_strtolower($c); $score = 0;
                foreach ($terms as $t) $score += substr_count($low, $t) * (mb_strlen($t) > 6 ? 2 : 1);
                if ($score > 0) $hits[] = ['score' => $score, 'doc' => $d['name'], 'text' => $c];
            }
        }
        usort($hits, fn($a, $b) => $b['score'] <=> $a['score']);
        return array_map(fn($h) => ['doc' => $h['doc'], 'text' => $h['text']], array_slice($hits, 0, $n));
    }
    private static function terms(string $q): array {
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\-]{2,}/u', mb_strtolower($q), $m);
        return array_values(array_unique(array_filter($m[0], fn($w) => !in_array($w, self::STOP, true))));
    }
    private static function chunks(string $t, int $size = 520): array {
        $t = trim(preg_replace('/\s+/u', ' ', $t) ?? ''); $out = [];
        for ($i = 0, $len = mb_strlen($t); $i < $len && count($out) < 400; $i += $size - 80) $out[] = mb_substr($t, $i, $size);
        return $out;
    }
    public static function docText(array $d): string {
        $parts = [];
        foreach (json_decode($d['notes'] ?: '[]', true) ?: [] as $n) if (!empty($n['a'])) $parts[] = ($n['q'] ?? '') . ' ' . $n['a'];
        if ($d['storage']) {
            $ext = extOf($d['name']);
            $cache = avatar_files_dir() . '/cache-' . $d['storage'] . '.txt';
            if (is_file($cache)) $parts[] = (string)file_get_contents($cache);
            elseif (in_array($ext, ['txt', 'md', 'csv', 'docx'], true)) {
                $path = storePath($d['storage']); $t = '';
                if (is_file($path) && filesize($path) < 8 * 1048576) {
                    if ($ext === 'docx') $t = self::docx($path);
                    else $t = (string)file_get_contents($path, false, null, 0, 400000);
                    if (!mb_check_encoding($t, 'UTF-8')) $t = mb_convert_encoding($t, 'UTF-8', 'Windows-1252');
                }
                $t = mb_substr($t, 0, 200000); @file_put_contents($cache, $t, LOCK_EX); $parts[] = $t;
            }
        }
        return implode("\n", $parts);
    }
    private static function docx(string $path): string {
        if (!class_exists('ZipArchive')) return '';
        $z = new ZipArchive(); if ($z->open($path) !== true) return '';
        $x = (string)$z->getFromName('word/document.xml'); $z->close();
        $x = preg_replace('/<\/w:p>/', "\n", $x) ?? ''; return html_entity_decode(strip_tags($x), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
