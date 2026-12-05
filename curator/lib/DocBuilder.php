<?php
declare(strict_types=1);
/**
 * Builds the formatted training document for a package from its approved items: a Word file (.docx, written with
 * ZipArchive: real headings, bulleted lists and a footer) and a PDF. Both list where each item came from.
 */
final class DocBuilder {
    /** Lines in reading order, shared by both formats: [style, text]. */
    public static function lines(array $pkg, array $byLesson, string $projectName, callable $skillName): array {
        $L = [['title', $pkg['title']], ['sub', 'Training document for ' . $projectName . ' · curated from “' . $pkg['source_name'] . '” · ' . date('j F Y')],
              ['meta', 'Drafted by Muster Content Curator (' . ($pkg['mode'] === 'claude' ? 'Claude-assisted' : 'built-in rules') . ') and approved by a reviewer. Every item cites the source page or section it came from.'], ['rule', '']];
        $n = 0;
        foreach ($byLesson as $g) {
            $n++; $sec = $g['section']; $where = $sec['page'] ? 'page ' . $sec['page'] : 'section ' . ($sec['i'] + 1);
            $L[] = ['h1', $n . '. ' . $g['lesson']['title']];
            $L[] = ['meta', 'Skill: ' . ($g['skill'] !== '' ? $skillName($g['skill']) : 'not mapped') . ' · Source: ' . $where . ' (' . $sec['heading'] . ')'];
            $L[] = ['p', $g['lesson']['body']];
            if ($g['facts']) { $L[] = ['h2', 'Key facts']; foreach ($g['facts'] as $f) $L[] = ['item', $f['prompt'] . ' — ' . $f['answer']]; }
            if ($g['checks']) { $L[] = ['h2', 'Check your understanding']; foreach ($g['checks'] as $i => $c) {
                $L[] = ['item', ($i + 1) . '. ' . $c['q']]; foreach ($c['opts'] as $k => $o) $L[] = ['note', chr(65 + $k) . ') ' . $o]; } }
            if ($g['misconceptions']) { $L[] = ['h2', 'Common misconceptions']; foreach ($g['misconceptions'] as $m) $L[] = ['item', 'Not true: ' . rtrim($m['claim'], '. ') . '. Actually: ' . $m['correction']]; }
            if ($g['tasks']) { $L[] = ['h2', 'Practice']; foreach ($g['tasks'] as $t) $L[] = ['item', $t['task']]; }
        }
        $keys = [];
        foreach ($byLesson as $gi => $g) foreach ($g['checks'] as $i => $c) $keys[] = ($gi + 1) . '.' . ($i + 1) . ' ' . chr(65 + $c['a']);
        if ($keys) { $L[] = ['h1', 'Answer key']; $L[] = ['p', implode('   ', $keys)]; }
        return $L;
    }

    public static function pdf(array $lines, string $footer): string { return CuratorPdf::render($lines, $footer); }

    public static function docx(array $lines, string $footer): string {
        if (!class_exists('ZipArchive')) throw new RuntimeException('This server cannot write Word files (the PHP zip extension is missing). Publish as PDF instead.');
        $x = fn(string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $run = fn(string $t, string $rpr = '') => '<w:r>' . ($rpr ? "<w:rPr>$rpr</w:rPr>" : '') . '<w:t xml:space="preserve">' . $x($t) . '</w:t></w:r>';
        $para = fn(string $style, string $runs, string $extra = '') => '<w:p><w:pPr><w:pStyle w:val="' . $style . '"/>' . $extra . '</w:pPr>' . $runs . '</w:p>';
        $body = '';
        foreach ($lines as [$st, $t]) {
            $body .= match ($st) {
                'title' => $para('Title', $run($t)), 'sub' => $para('Subtitle', $run($t)), 'meta' => $para('Meta', $run($t)),
                'h1' => $para('Heading1', $run($t)), 'h2' => $para('Heading2', $run($t)),
                'item' => $para('ListParagraph', $run($t), '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>'),
                'note' => $para('Note', $run($t)),
                'rule' => '<w:p><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="6" w:space="1" w:color="D5DAE1"/></w:pBdr></w:pPr></w:p>',
                'gap' => '<w:p/>',
                default => implode('', array_map(fn($p) => $para('Normal', $run($p)), array_filter(preg_split('/\n+/', $t), fn($p) => trim($p) !== ''))),
            };
        }
        $W = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $doc = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document ' . $W . '><w:body>' . $body
             . '<w:sectPr><w:footerReference w:type="default" r:id="rIdFooter"/><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:top="1260" w:right="1260" w:bottom="1260" w:left="1260" w:header="720" w:footer="600" w:gutter="0"/></w:sectPr></w:body></w:document>';
        $footerXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:ftr ' . $W . '><w:p><w:pPr><w:pStyle w:val="Meta"/></w:pPr>' . $run($footer . ' · page ')
             . '<w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText xml:space="preserve"> PAGE </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:t>1</w:t></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r></w:p></w:ftr>';
        $font = '<w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:cs="Arial"/>';
        $style = fn(string $id, string $name, string $ppr, string $rpr, bool $heading = false, int $outline = -1) =>
            '<w:style w:type="paragraph" w:styleId="' . $id . '"><w:name w:val="' . $name . '"/><w:basedOn w:val="Normal"/><w:qFormat/><w:pPr>' . $ppr . ($heading ? '<w:keepNext/>' : '') . ($outline >= 0 ? '<w:outlineLvl w:val="' . $outline . '"/>' : '') . '</w:pPr><w:rPr>' . $font . $rpr . '</w:rPr></w:style>';
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles ' . $W . '><w:docDefaults><w:rPrDefault><w:rPr>' . $font . '<w:sz w:val="22"/><w:szCs w:val="22"/><w:lang w:val="en-US"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="276" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/><w:rPr>' . $font . '<w:color w:val="111827"/></w:rPr></w:style>'
            . $style('Title', 'Title', '<w:spacing w:before="0" w:after="80"/>', '<w:b/><w:color w:val="14213D"/><w:sz w:val="44"/>', true)
            . $style('Subtitle', 'Subtitle', '<w:spacing w:before="0" w:after="80"/>', '<w:color w:val="5B6573"/><w:sz w:val="22"/>')
            . $style('Heading1', 'heading 1', '<w:spacing w:before="360" w:after="120"/>', '<w:b/><w:color w:val="14213D"/><w:sz w:val="32"/>', true, 0)
            . $style('Heading2', 'heading 2', '<w:spacing w:before="200" w:after="80"/>', '<w:b/><w:color w:val="14213D"/><w:sz w:val="25"/>', true, 1)
            . $style('Meta', 'Meta', '<w:spacing w:before="0" w:after="100"/>', '<w:color w:val="5B6573"/><w:sz w:val="19"/>')
            . $style('Note', 'Note', '<w:ind w:left="1080"/><w:spacing w:before="0" w:after="40"/>', '<w:color w:val="374151"/><w:sz w:val="20"/>')
            . $style('ListParagraph', 'List Paragraph', '<w:ind w:left="720" w:hanging="360"/><w:spacing w:before="0" w:after="60"/>', '')
            . '</w:styles>';
        $numbering = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:numbering ' . $W . '><w:abstractNum w:abstractNumId="0"><w:multiLevelType w:val="singleLevel"/><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="bullet"/><w:lvlText w:val="•"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="720" w:hanging="360"/></w:pPr></w:lvl></w:abstractNum><w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num></w:numbering>';
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '<Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/><Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>';
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>';
        $drels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/><Relationship Id="rIdNum" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering" Target="numbering.xml"/><Relationship Id="rIdFooter" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/></Relationships>';
        $title = ''; foreach ($lines as [$st, $t]) if ($st === 'title') { $title = $t; break; }
        $core = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>' . $x($title) . '</dc:title><dc:creator>Muster Content Curator</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>';
        $tmp = tempnam(sys_get_temp_dir(), 'cux'); $z = new ZipArchive(); $z->open($tmp, ZipArchive::OVERWRITE);
        foreach (['[Content_Types].xml' => $ct, '_rels/.rels' => $rels, 'word/document.xml' => $doc, 'word/styles.xml' => $styles, 'word/numbering.xml' => $numbering,
                  'word/footer1.xml' => $footerXml, 'word/_rels/document.xml.rels' => $drels, 'docProps/core.xml' => $core] as $n => $c) $z->addFromString($n, $c);
        $z->close(); $bin = (string)file_get_contents($tmp); @unlink($tmp); return $bin;
    }
}
