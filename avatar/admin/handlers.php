<?php
declare(strict_types=1);
/** Administrator actions: avatars (add, edit, reorder, deactivate, upload portraits), where the module is on, and natural voices. */
function avatar_admin_api(string $action, array $body): never {
    requireAdmin(); $d = avatar_db();
    switch ($action) {
        case 'avAdmin':
            $users = array_map(fn($u) => ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role']], $d->query('SELECT id,name,role FROM users WHERE disabled=0 ORDER BY name')->fetchAll());
            $S = avatar_secrets();
            ok(['personas' => array_map(fn($p) => avatar_persona_out($p, true), $d->query('SELECT * FROM avatar_personas ORDER BY sort, name')->fetchAll()),
                'clients' => $d->query('SELECT id,name FROM clients ORDER BY created_at')->fetchAll(),
                'projects' => array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'clientId' => $p['client_id']], $d->query('SELECT id,name,client_id FROM projects ORDER BY created_at')->fetchAll()),
                'clientOn' => (object)avatar_setting('clients', []), 'projectMode' => (object)avatar_setting('projects', []), 'defaults' => (object)avatar_setting('defaults', []),
                'voice' => VoiceAccess::settings(), 'codes' => array_map(fn($c) => ['code' => $c['code'], 'label' => $c['label'], 'active' => (bool)$c['active'], 'users' => json_decode($c['users'], true) ?: []], VoiceAccess::codes()),
                'usage' => (object)VoiceAccess::usage(), 'usedToday' => VoiceAccess::used(date('Y-m-d')), 'usedMonth' => VoiceAccess::used(date('Y-m') . '-%'),
                'users' => $users,
                'status' => ['ai' => AiClient::ready(), 'model' => $S['anthropic_key'] !== '' ? $S['anthropic_model'] : '', 'natural' => VoiceAccess::configured(),
                    'secretsHint' => 'secrets.php in the Muster data folder (' . dataDir() . '), or the file named by MUSTER_SECRETS']]);

        case 'avPersonaSave':
            $id = cleanStr($body['id'] ?? '', 40); $old = $id !== '' ? avatar_persona($id) : null;
            if ($id !== '' && !$old) fail('Avatar not found.', 404);
            $name = cleanStr($body['name'] ?? '', 40); if ($name === '') fail('Give the avatar a name.');
            $gender = ($body['gender'] ?? '') === 'm' ? 'm' : 'f';
            $vk = strtolower(cleanStr($body['voiceKey'] ?? '', 40)); if ($vk !== '' && !preg_match('/^[a-z0-9_\-]+$/', $vk)) fail('The voice key may use letters, numbers, dashes and underscores.');
            $row = ['name' => $name, 'gender' => $gender, 'title' => cleanStr($body['title'] ?? '', 80), 'greeting' => cleanStr($body['greeting'] ?? '', 600, true),
                'voice_key' => $vk, 'browser_voice' => cleanStr($body['browserVoice'] ?? '', 120), 'active' => !empty($body['active']) ? 1 : 0];
            if (!$old) { $id = preg_replace('/[^a-z0-9]+/', '-', strtolower($name)) ?: 'avatar'; if (avatar_persona($id)) $id .= '-' . bin2hex(random_bytes(3)); }
            $files = [];
            foreach (['portrait' => 'portrait', 'cutout' => 'cutout'] as $k => $col) {
                if (!empty($body[$k])) { $files[$col] = avatar_save_image((string)$body[$k]); if ($old && $old[$col]) @unlink(avatar_files_dir() . '/' . basename($old[$col])); }
                elseif (!empty($body['clear_' . $k]) && $old) { $files[$col] = ''; if ($old[$col]) @unlink(avatar_files_dir() . '/' . basename($old[$col])); }
            }
            if (array_key_exists('landmarks', $body)) $files['landmarks'] = avatar_clean_landmarks($body['landmarks']);
            $row += $files;
            if ($old) {
                $sets = implode(',', array_map(fn($k) => "$k=?", array_keys($row)));
                $d->prepare("UPDATE avatar_personas SET $sets, updated_at=? WHERE id=?")->execute([...array_values($row), now(), $id]);
            } else {
                if (empty($files['portrait']) && empty($files['cutout'])) fail('Upload a portrait for the new avatar.');
                $row += ['portrait' => '', 'cutout' => '', 'landmarks' => ''];
                $sort = (int)$d->query('SELECT COALESCE(MAX(sort),0)+1 FROM avatar_personas')->fetchColumn();
                $cols = array_keys($row);
                $d->prepare('INSERT INTO avatar_personas(id,' . implode(',', $cols) . ',sort,created_at,updated_at) VALUES(?,' . implode(',', array_fill(0, count($cols), '?')) . ',?,?,?)')
                    ->execute([$id, ...array_values($row), $sort, now(), now()]);
            }
            audit('AVATAR_PERSONA_SAVED', $name . ($row['active'] ? '' : ' (inactive)'));
            ok(['persona' => avatar_persona_out(avatar_persona($id), true)]);

        case 'avPersonaOrder':
            $ids = array_values(array_filter(array_map(fn($x) => cleanStr($x, 40), (array)($body['ids'] ?? []))));
            $u = $d->prepare('UPDATE avatar_personas SET sort=? WHERE id=?'); foreach ($ids as $i => $id) $u->execute([$i, $id]);
            audit('AVATAR_PERSONAS_REORDERED', implode(', ', $ids)); ok();

        case 'avPersonaDelete':
            $p = avatar_persona(cleanStr($body['id'] ?? '', 40)); if (!$p) fail('Avatar not found.', 404);
            if ($p['builtin'] !== '') fail('Built-in avatars can be turned off but not deleted.');
            foreach (['portrait', 'cutout'] as $c) if ($p[$c]) @unlink(avatar_files_dir() . '/' . basename($p[$c]));
            $d->prepare('DELETE FROM avatar_personas WHERE id=?')->execute([$p['id']]); audit('AVATAR_PERSONA_DELETED', $p['name']); ok();

        case 'avEnableSave':
            $cl = []; foreach ((array)($body['clients'] ?? []) as $cid => $on) if ($on && preg_match('/^[A-Za-z0-9_]{1,40}$/', (string)$cid)) $cl[$cid] = 1;
            $pm = []; foreach ((array)($body['projects'] ?? []) as $pid => $m) if (in_array($m, ['on', 'off'], true) && preg_match('/^[A-Za-z0-9_]{1,40}$/', (string)$pid)) $pm[$pid] = $m;
            $df = []; foreach ((array)($body['defaults'] ?? []) as $cid => $pid) { $pid = cleanStr($pid, 40); if ($pid !== '' && avatar_persona($pid)) $df[(string)$cid] = $pid; }
            avatar_set('clients', $cl); avatar_set('projects', $pm); avatar_set('defaults', $df);
            audit('AVATAR_SETTINGS_CHANGED', count($cl) . ' clients on, ' . count($pm) . ' project overrides'); ok();

        case 'avVoiceSave':
            $mode = ($body['mode'] ?? '') === 'all' ? 'all' : 'off';
            avatar_set('voice', ['mode' => $mode, 'daily' => max(0, min(10000000, (int)($body['daily'] ?? 0))), 'monthly' => max(0, min(100000000, (int)($body['monthly'] ?? 0)))]);
            $valid = array_column($d->query('SELECT id FROM users')->fetchAll(), 'id');
            $d->exec('DELETE FROM avatar_voice_codes'); $ins = $d->prepare('INSERT INTO avatar_voice_codes(code,label,active,users,created_at) VALUES(?,?,?,?,?)'); $seen = [];
            foreach ((array)($body['codes'] ?? []) as $i => $c) {
                $code = strtoupper(cleanStr($c['code'] ?? '', 32)); if (!preg_match('/^[A-Z0-9_\-]{3,32}$/', $code) || isset($seen[$code])) continue; $seen[$code] = 1;
                $users = array_values(array_intersect(array_map('strval', (array)($c['users'] ?? [])), $valid));
                $ins->execute([$code, cleanStr($c['label'] ?? '', 160), !empty($c['active']) ? 1 : 0, json_encode($users), now() + $i]);
            }
            audit('AVATAR_VOICES_CHANGED', ($mode === 'all' ? 'Everyone' : 'Nobody') . ' · ' . count($seen) . ' codes'); ok();
    }
    fail('Unknown action.', 404);
}

/** Store an uploaded image (data URL) in the data folder under a random name. Only JPEG, PNG and WebP are accepted. */
function avatar_save_image(string $dataUrl): string {
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $dataUrl, $m)) fail('Use a JPEG, PNG or WebP image.');
    $bin = base64_decode(substr($dataUrl, strpos($dataUrl, ',') + 1), true);
    if ($bin === false || strlen($bin) > (int)avatar_config()['upload_max_mb'] * 1048576) fail('That image is too large. Use one under ' . avatar_config()['upload_max_mb'] . ' MB.');
    $info = @getimagesizefromstring($bin);
    $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? '';
    if ($ext === '' || ($info[0] ?? 0) < 120 || ($info[1] ?? 0) < 120) fail('That file is not a usable portrait image (at least 120 × 120 pixels).');
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (file_put_contents(avatar_files_dir() . '/' . $name, $bin, LOCK_EX) === false) fail('Could not store the image on the server.', 500);
    return $name;
}
function avatar_clean_landmarks(mixed $lm): string {
    if (!is_array($lm) || count($lm) !== 468) return '';
    $o = []; foreach ($lm as $p) { if (!is_array($p) || count($p) < 2) return ''; $x = (float)$p[0]; $y = (float)$p[1]; if ($x < -0.2 || $x > 1.2 || $y < -0.2 || $y > 1.2) return ''; $o[] = [round($x, 4), round($y, 4)]; }
    return json_encode($o);
}
