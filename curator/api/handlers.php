<?php
declare(strict_types=1);
/** Content Curator actions for unit leaders and administrators. Every action checks project membership and edit rights. */

function curator_pkg_out(array $p, bool $full = false): array {
    $secs = json_decode($p['sections'], true) ?: [];
    $o = ['id' => $p['id'], 'projectId' => $p['project_id'], 'title' => $p['title'], 'sourceDocId' => $p['source_doc_id'], 'sourceName' => $p['source_name'], 'kind' => $p['source_kind'],
        'status' => $p['status'], 'mode' => $p['mode'], 'blocked' => $p['blocked'], 'stats' => (object)(json_decode($p['stats'], true) ?: []), 'outDocs' => json_decode($p['out_docs'], true) ?: [],
        'created' => iso((int)$p['created_at']), 'updated' => iso((int)$p['updated_at']), 'by' => userNameOf($p['user_id']),
        'sectionCount' => count($secs), 'drafted' => count(array_filter($secs, fn($s) => !empty($s['drafted']))), 'added' => count(array_filter($secs, fn($s) => !empty($s['added'])))];
    if ($full) {
        $o['sections'] = $secs;
        $s = curator_db()->prepare('SELECT * FROM curator_items WHERE package_id=? ORDER BY section, sort, id'); $s->execute([$p['id']]);
        $o['items'] = array_map('curator_item_out', $s->fetchAll());
    }
    return $o;
}
function curator_item_out(array $i): array {
    return ['id' => (int)$i['id'], 'section' => (int)$i['section'], 'kind' => $i['kind'], 'data' => json_decode($i['data'], true) ?: [], 'cite' => json_decode($i['cite'], true) ?: [], 'status' => $i['status']];
}
/** Loads a package the current user may work on (member of its project with edit rights). */
function curator_pkg(mixed $id): array {
    $s = curator_db()->prepare('SELECT * FROM curator_packages WHERE id=?'); $s->execute([cleanStr($id, 40)]); $p = $s->fetch();
    if (!$p) fail('Curation package not found.', 404);
    loadProject($p['project_id'], true);
    return $p;
}
function curator_touch(string $id, array $set): void {
    $set['updated_at'] = now(); $cols = implode(',', array_map(fn($k) => "$k=?", array_keys($set)));
    curator_db()->prepare("UPDATE curator_packages SET $cols WHERE id=?")->execute([...array_values($set), $id]);
}
function curator_clean_skills(mixed $v): array {
    $o = [];
    foreach (array_slice((array)$v, 0, 400) as $s) { $id = cleanSkills([$s['id'] ?? ''])[0] ?? ''; if ($id === '') continue;
        $o[] = ['id' => $id, 'name' => cleanStr($s['name'] ?? $id, 120), 'dom' => cleanStr($s['dom'] ?? '', 80)]; }
    return $o;
}
function curator_client_name(string $cid): string { $s = db()->prepare('SELECT name FROM clients WHERE id=?'); $s->execute([$cid]); return (string)($s->fetchColumn() ?: ''); }
function curator_clean_item(string $kind, array $d): array {
    return match ($kind) {
        'lesson' => ['title' => cleanStr($d['title'] ?? '', 90), 'body' => cleanStr($d['body'] ?? '', 6000, true)],
        'fact' => ['prompt' => cleanStr($d['prompt'] ?? '', 80), 'answer' => cleanStr($d['answer'] ?? '', 200)],
        'check' => (function () use ($d) { $o = array_values(array_map(fn($x) => cleanStr($x, 160), array_slice((array)($d['opts'] ?? []), 0, 4)));
            if (count($o) !== 4 || in_array('', $o, true)) fail('A check question needs four answer options.');
            $a = (int)($d['a'] ?? 0); return ['q' => cleanStr($d['q'] ?? '', 240), 'opts' => $o, 'a' => max(0, min(3, $a))]; })(),
        'misconception' => ['claim' => cleanStr($d['claim'] ?? '', 240), 'correction' => cleanStr($d['correction'] ?? '', 300)],
        'task' => ['task' => cleanStr($d['task'] ?? '', 240)],
        default => fail('Unknown item type.'),
    };
}

/** Approved items grouped by section, in the shape both the project lessons and the published document use. */
function curator_groups(array $p): array {
    $secs = json_decode($p['sections'], true) ?: [];
    $s = curator_db()->prepare("SELECT * FROM curator_items WHERE package_id=? AND status IN ('approved','edited') ORDER BY section, sort, id"); $s->execute([$p['id']]);
    $by = []; foreach ($s->fetchAll() as $it) $by[(int)$it['section']][] = curator_item_out($it);
    $groups = []; $seenFacts = [];
    foreach ($by as $i => $items) {
        if (!isset($secs[$i])) continue;
        $lesson = null; $g = ['section' => $secs[$i], 'skill' => (string)($secs[$i]['skill'] ?? ''), 'facts' => [], 'checks' => [], 'misconceptions' => [], 'tasks' => [], 'ids' => []];
        foreach ($items as $it) {
            if ($it['status'] === 'edited') continue;   // edited but not yet approved
            $g['ids'][] = $it['id']; $d = $it['data'];
            switch ($it['kind']) {
                case 'lesson': $lesson = $d; break;
                case 'fact': $k = mb_strtolower($d['prompt']); if (isset($seenFacts[$k])) break; $seenFacts[$k] = 1; $g['facts'][] = $d; break;   // dedupe across the package
                case 'check': $g['checks'][] = $d; break;
                case 'misconception': $g['misconceptions'][] = $d; break;
                case 'task': $g['tasks'][] = $d; break;
            }
        }
        if (!$lesson) continue;   // facts without an approved lesson have nowhere to go
        $g['lesson'] = $lesson; $groups[] = $g;
    }
    return $groups;
}

function curator_api(string $action, array $body): never {
    $ME = $GLOBALS['ME']; $d = curator_db(); $C = curator_config();
    if (in_array($action, ['cuAdmin', 'cuEnableSave'], true)) curator_admin_api($action, $body);
    if (!isLeader()) fail('Only unit leaders and administrators can curate content.', 403);
    switch ($action) {
        case 'cuConfig':
            $en = []; foreach (visibleProjects($ME) as $p) if (curator_enabled_for($p)) $en[] = $p['id'];
            ok(['enabledProjects' => $en, 'ai' => CuratorAi::ready(), 'office' => Extractor::zipReady(), 'types' => $C['types'], 'version' => CURATOR_VERSION]);

        case 'cuList':
            $p = loadProject($body['projectId'] ?? '', true);
            $s = $d->prepare("SELECT * FROM curator_packages WHERE project_id=? AND status<>'discarded' ORDER BY updated_at DESC LIMIT 50"); $s->execute([$p['id']]);
            ok(['packages' => array_map('curator_pkg_out', $s->fetchAll())]);

        case 'cuStart':
            $p = loadProject($body['projectId'] ?? '', true);
            if (!curator_enabled_for($p)) fail('Content Curator is not turned on for this project. An administrator can turn it on.', 403);
            if (rateLimited('custart:' . $ME['id'], 10, 300)) fail('Please wait a few minutes before starting another document.', 429);
            $doc = loadDoc($body['docId'] ?? ''); if ($doc['project_id'] !== $p['id']) fail('That document belongs to another project.');
            if (!$doc['storage']) fail('That document has no file yet. Upload the file first.');
            $ext = extOf($doc['name']); if (!in_array($ext, $C['types'], true)) fail('Content Curator reads Word, PowerPoint, Excel, PDF, text, Markdown and CSV files.');
            try {
                if ($ext === 'pdf') {
                    $pages = (array)($body['pages'] ?? []); if (!$pages) fail('The PDF text did not arrive. Reload the page and try again.');
                    $blocks = Extractor::fromPages($pages); $scanned = count(array_filter($pages, fn($pg) => mb_strlen(trim((string)($pg['text'] ?? ''))) < 20)); $pageCount = count($pages);
                } else { $blocks = Extractor::fromFile(storePath($doc['storage']), $ext); $scanned = 0; $pageCount = 0; }
            } catch (RuntimeException $e) { fail($e->getMessage()); }
            $title = preg_replace('/\.[A-Za-z0-9]+$/', '', $doc['name']); $title = trim(preg_replace('/\s+/', ' ', str_replace(['_', '-'], ' ', $title))); $title = mb_strtoupper(mb_substr($title, 0, 1)) . mb_substr($title, 1);
            $secs = Sectioner::build($blocks, $title);
            if (!$secs) fail($ext === 'pdf' && $scanned ? 'This PDF looks scanned: its pages are pictures with no text to read. Run it through OCR (text recognition) first, then upload it again.' : 'No readable text was found in that document.');
            $skills = curator_clean_skills($body['skills'] ?? []);
            foreach ($secs as &$s) { $m = SkillMatcher::best($skills, $s['heading'], $s['text']); $s += $m + ['drafted' => false, 'added' => false]; } unset($s);
            $blocked = SafetyScreen::check($secs);
            $mode = ($body['mode'] ?? 'claude') === 'scripted' || !CuratorAi::ready() ? 'scripted' : 'claude';
            if ($blocked !== '') { $mode = 'scripted'; audit('CURATOR_AI_BLOCKED', "{$doc['name']}: $blocked"); }
            $chars = array_sum(array_map(fn($s) => mb_strlen($s['text']), $secs));
            $id = newId('cup'); $t = now();
            $d->prepare('INSERT INTO curator_packages(id,project_id,user_id,source_doc_id,source_name,source_kind,title,status,mode,blocked,skills,sections,stats,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
              ->execute([$id, $p['id'], $ME['id'], $doc['id'], $doc['name'], $ext, mb_substr($title, 0, 120), 'review', $mode, $blocked, json_encode($skills), json_encode($secs),
                  json_encode(['chars' => $chars, 'pages' => $pageCount, 'scanned' => $scanned, 'dropped' => 0, 'blocks' => count($blocks)]), $t, $t]);
            audit('CURATOR_PACKAGE_CREATED', "{$doc['name']} → {$p['name']} · " . count($secs) . " sections · $mode");
            $s = $d->prepare('SELECT * FROM curator_packages WHERE id=?'); $s->execute([$id]);
            ok(['package' => curator_pkg_out($s->fetch(), true)]);

        case 'cuPackage':
            ok(['package' => curator_pkg_out(curator_pkg($body['id'] ?? ''), true)]);

        case 'cuMap':
            $p = curator_pkg($body['id'] ?? ''); $secs = json_decode($p['sections'], true) ?: []; $i = (int)($body['section'] ?? -1);
            if (!isset($secs[$i])) fail('Section not found.');
            $sk = cleanSkills([$body['skill'] ?? ''])[0] ?? '';
            if ($sk !== '' && !in_array($sk, array_column(json_decode($p['skills'], true) ?: [], 'id'), true)) fail('Choose a skill from this project.');
            $secs[$i]['skill'] = $sk; $secs[$i]['match'] = $sk === '' ? 0 : 100; curator_touch($p['id'], ['sections' => json_encode($secs)]); ok();

        case 'cuDraft':
            if (rateLimited('cudraft:' . $ME['id'], (int)$C['draft_per_min'], 60)) fail('Please slow down a little and try again.', 429);
            $p = curator_pkg($body['id'] ?? ''); if (in_array($p['status'], ['discarded'], true)) fail('This package was discarded.');
            $secs = json_decode($p['sections'], true) ?: []; $i = (int)($body['section'] ?? -1); if (!isset($secs[$i])) fail('Section not found.');
            $proj = projectRow($p['project_id']);
            $r = Drafter::draft($p, $secs[$i], $proj, curator_client_name($proj['client_id']));
            $d->beginTransaction();
            $d->prepare("DELETE FROM curator_items WHERE package_id=? AND section=? AND status<>'approved'")->execute([$p['id'], $i]);
            $ins = $d->prepare('INSERT INTO curator_items(package_id,section,kind,data,cite,status,sort,updated_at) VALUES(?,?,?,?,?,?,?,?)');
            $hasLesson = (bool)$d->query("SELECT 1 FROM curator_items WHERE package_id=" . $d->quote($p['id']) . " AND section=$i AND kind='lesson' AND status='approved'")->fetchColumn();
            foreach ($r['items'] as $it) { if ($it['kind'] === 'lesson' && $hasLesson) continue;
                $ins->execute([$p['id'], $i, $it['kind'], json_encode($it['data']), json_encode($it['cite']), 'drafted', $it['sort'], now()]); }
            if ($r['skill'] !== '' && empty($secs[$i]['skill'])) { $secs[$i]['skill'] = $r['skill']; $secs[$i]['match'] = 70; }
            $secs[$i]['drafted'] = true;
            $st = json_decode($p['stats'], true) ?: []; $st['dropped'] = (int)($st['dropped'] ?? 0) + $r['dropped'];
            curator_touch($p['id'], ['sections' => json_encode($secs), 'stats' => json_encode($st)]);
            $d->commit();
            audit('CURATOR_DRAFTED', "{$p['source_name']} · section " . ($i + 1) . " · {$r['mode']} · " . count($r['items']) . ' items' . ($r['dropped'] ? " · {$r['dropped']} unsupported dropped" : ''));
            $s = $d->prepare('SELECT * FROM curator_items WHERE package_id=? AND section=? ORDER BY sort, id'); $s->execute([$p['id'], $i]);
            ok(['section' => $secs[$i], 'items' => array_map('curator_item_out', $s->fetchAll()), 'mode' => $r['mode'], 'dropped' => $r['dropped']]);

        case 'cuItem':
            $s = $d->prepare('SELECT * FROM curator_items WHERE id=?'); $s->execute([(int)($body['itemId'] ?? 0)]); $it = $s->fetch(); if (!$it) fail('Item not found.', 404);
            curator_pkg($it['package_id']);
            $status = in_array($body['status'] ?? '', ['drafted', 'edited', 'approved', 'rejected'], true) ? $body['status'] : $it['status'];
            $data = isset($body['data']) && is_array($body['data']) ? curator_clean_item($it['kind'], $body['data']) : json_decode($it['data'], true);
            $d->prepare('UPDATE curator_items SET data=?, status=?, updated_at=? WHERE id=?')->execute([json_encode($data), $status, now(), $it['id']]);
            curator_touch($it['package_id'], []);
            $s->execute([$it['id']]); ok(['item' => curator_item_out($s->fetch())]);

        case 'cuApproveAll':
            $p = curator_pkg($body['id'] ?? ''); $sql = "UPDATE curator_items SET status='approved', updated_at=? WHERE package_id=? AND status IN ('drafted','edited')"; $args = [now(), $p['id']];
            if (isset($body['section'])) { $sql .= ' AND section=?'; $args[] = (int)$body['section']; }
            $u = $d->prepare($sql); $u->execute($args); $n = $u->rowCount();
            curator_touch($p['id'], []); audit('CURATOR_ITEMS_APPROVED', "{$p['source_name']} · $n items"); ok(['approved' => $n]);

        case 'cuAdd':
            $p = curator_pkg($body['id'] ?? ''); $groups = curator_groups($p); $secs = json_decode($p['sections'], true) ?: [];
            $groups = array_values(array_filter($groups, fn($g) => empty($secs[$g['section']['i']]['added'])));
            if (!$groups) fail('Approve at least one lesson that has not been added yet.');
            $unmapped = array_values(array_filter($groups, fn($g) => $g['skill'] === ''));
            $groups = array_values(array_filter($groups, fn($g) => $g['skill'] !== ''));
            if (!$groups) fail('Choose the skill each approved section teaches (the "Teaches" list) before adding its lesson.');
            $out = []; $tags = [];
            foreach ($groups as $g) {
                $sec = $g['section']; $body2 = $g['lesson']['body'];
                if ($g['misconceptions']) $body2 .= "\n\nCommon misconceptions\n" . implode("\n", array_map(fn($m) => '• Not true: ' . rtrim($m['claim'], '. ') . '. Actually: ' . $m['correction'], $g['misconceptions']));
                if ($g['tasks']) $body2 .= "\n\nPractice\n" . implode("\n", array_map(fn($t) => '• ' . $t['task'], $g['tasks']));
                $body2 .= "\n\nSource: " . $p['source_name'] . ', ' . ($sec['page'] ? 'page ' . $sec['page'] : 'section ' . ($sec['i'] + 1)) . ' (' . $sec['heading'] . ')';
                $out[] = ['section' => $sec['i'], 'title' => $g['lesson']['title'], 'skill' => $g['skill'], 'assets' => [$p['source_doc_id']], 'body' => mb_substr($body2, 0, 12000),
                    'facts' => array_map(fn($f) => [$f['prompt'], $f['answer']], $g['facts']), 'checks' => array_map(fn($c) => ['q' => $c['q'], 'opts' => $c['opts'], 'a' => $c['a']], $g['checks'])];
                if ($g['skill'] !== '') $tags[] = $g['skill'];
            }
            // tag the source document with the skills it teaches, so the knowledge graph counts it as coverage
            if ($tags && ($doc = docRow($p['source_doc_id'])) && canEditDoc($doc)) {
                $all = array_values(array_unique(array_merge(json_decode($doc['skills'], true) ?: [], $tags)));
                $d->prepare('UPDATE docs SET skills=?, updated_at=? WHERE id=?')->execute([json_encode(array_slice($all, 0, 40)), now(), $doc['id']]);
            }
            ok(['lessons' => $out, 'skipped' => array_map(fn($g) => $g['section']['heading'], $unmapped)]);

        case 'cuAdded':
            $p = curator_pkg($body['id'] ?? ''); $secs = json_decode($p['sections'], true) ?: []; $n = 0;
            foreach ((array)($body['sections'] ?? []) as $i) { $i = (int)$i; if (isset($secs[$i])) { $secs[$i]['added'] = true; $n++; } }
            $st = json_decode($p['stats'], true) ?: []; $st['lessonIds'] = array_values(array_unique(array_merge($st['lessonIds'] ?? [], array_map(fn($x) => cleanStr($x, 40), (array)($body['lessonIds'] ?? [])))));
            curator_touch($p['id'], ['sections' => json_encode($secs), 'stats' => json_encode($st), 'status' => $p['status'] === 'published' ? 'published' : 'added']);
            audit('CURATOR_LESSONS_ADDED', "{$p['source_name']} · $n lessons (unpublished drafts)"); ok();

        case 'cuPublish':
            $p = curator_pkg($body['id'] ?? ''); $proj = projectRow($p['project_id']); $groups = curator_groups($p);
            if (!$groups) fail('Approve at least one lesson before publishing a training document.');
            $fmt = in_array($body['format'] ?? 'both', ['docx', 'pdf', 'both'], true) ? ($body['format'] ?? 'both') : 'both';
            $sk = []; foreach (json_decode($p['skills'], true) ?: [] as $x) $sk[$x['id']] = $x['name'];
            $lines = DocBuilder::lines($p, $groups, $proj['name'], fn($id) => $sk[$id] ?? $id);
            $footer = $p['title'] . ' · ' . $proj['name'];
            $made = []; $skills = array_values(array_unique(array_filter(array_column($groups, 'skill'))));
            try {
                foreach ($fmt === 'both' ? ['docx', 'pdf'] : [$fmt] as $f) {
                    $bin = $f === 'docx' ? DocBuilder::docx($lines, $footer) : DocBuilder::pdf($lines, $footer);
                    $name = cleanFileName($p['title'] . ' - Training document.' . $f);
                    $mime = $f === 'docx' ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : 'application/pdf';
                    $key = bin2hex(random_bytes(20)); file_put_contents(storePath($key), $bin); @chmod(storePath($key), 0600);
                    $id = newId('d'); $t = now();
                    $d->prepare('INSERT INTO docs(id,project_id,name,kind,size,mime,skills,owner_id,visibility,storage,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')
                      ->execute([$id, $proj['id'], $name, kindOf($name), strlen($bin), $mime, json_encode(array_slice($skills, 0, 40)), $ME['id'], 'project', $key, $t, $t]);
                    $d->prepare('INSERT INTO doc_versions(doc_id,version,name,storage,size,mime,uploaded_by,ts) VALUES(?,?,?,?,?,?,?,?)')->execute([$id, 1, $name, $key, strlen($bin), $mime, $ME['id'], $t]);
                    $made[] = $id; audit('CURATOR_DOC_PUBLISHED', "$name → {$proj['name']}");
                }
            } catch (RuntimeException $e) { fail($e->getMessage()); }
            curator_touch($p['id'], ['status' => 'published', 'out_docs' => json_encode(array_merge(json_decode($p['out_docs'], true) ?: [], $made))]);
            ok(['docIds' => $made]);

        case 'cuDiscard':
            $p = curator_pkg($body['id'] ?? ''); curator_touch($p['id'], ['status' => 'discarded']);
            $d->prepare('DELETE FROM curator_items WHERE package_id=?')->execute([$p['id']]);
            audit('CURATOR_PACKAGE_DISCARDED', $p['source_name']); ok();
    }
    fail('Unknown action.', 404);
}
