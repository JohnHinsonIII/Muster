<?php
declare(strict_types=1);
/**
 * Avatar interviewer API. Called from Muster's api() for actions that start with "av" after sign-in and the CSRF check.
 * Saving the interview itself still goes through Muster's own interviewSave action; this module never writes interviews.
 */
function avatar_api(string $action, array $body): never {
    $ME = $GLOBALS['ME']; avatar_db();
    if (str_starts_with($action, 'avAdmin') || in_array($action, ['avPersonaSave', 'avPersonaOrder', 'avPersonaDelete', 'avEnableSave', 'avVoiceSave'], true)) avatar_admin_api($action, $body);
    switch ($action) {
        case 'avConfig':
            $en = []; foreach (visibleProjects($ME) as $p) if (avatar_enabled_for($p)) $en[] = $p['id'];
            $ps = avatar_db()->query('SELECT * FROM avatar_personas WHERE active=1 ORDER BY sort, name')->fetchAll();
            [$nat] = VoiceAccess::access($ME);
            ok(['enabledProjects' => $en, 'personas' => array_map('avatar_persona_out', $ps), 'defaults' => (object)avatar_setting('defaults', []),
                'natural' => $nat && VoiceAccess::hasRoom(), 'ai' => AiClient::ready(), 'version' => AVATAR_VERSION]);

        case 'avStart':
            $p = loadProject($body['projectId'] ?? '', true);
            if (!avatar_enabled_for($p)) fail('The avatar interviewer is not turned on for this project. An administrator can turn it on.', 403);
            if (empty($body['consent'])) fail('Please tick the box to agree before starting.');
            $per = avatar_persona(cleanStr($body['personaId'] ?? '', 40), true); if (!$per) fail('Choose an avatar.');
            $plan = FieldMapper::cleanPlan($body['fields'] ?? []); if (!$plan) fail('The interview form has no questions.');
            $id = newId('avs'); $t = now();
            avatar_db()->prepare('INSERT INTO avatar_sessions(id,user_id,project_id,client_id,persona_id,skill,skill_name,expert,plan,mode,status,ai,consent_at,started_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $ME['id'], $p['id'], $p['client_id'], $per['id'], cleanStr($body['skill'] ?? '', 40), cleanStr($body['skillName'] ?? '', 120), cleanStr($body['expert'] ?? '', 120),
                    json_encode($plan), ($body['mode'] ?? '') === 'typed' ? 'typed' : 'voice', 'active', AiClient::ready() ? 'claude' : 'scripted', $t, $t, $t]);
            $s = avatar_load_session($id); $pl = new InterviewPlanner($s);
            TranscriptStore::add($id, 'system', 'Consent given. Interview started with ' . $per['name'] . ($s['mode'] === 'typed' ? ' (typed only).' : '.'), '', 'start');
            $say = $pl->greeting($per, $ME); TranscriptStore::add($id, 'avatar', $say, $plan[0]['id'], 'ask');
            audit('AVATAR_SESSION_STARTED', "{$p['name']} · {$s['skill_name']} · {$per['name']}");
            ok(['sessionId' => $id, 'say' => $say, 'index' => 0, 'total' => count($plan), 'fieldId' => $plan[0]['id'], 'status' => 'active', 'ai' => $s['ai']]);

        case 'avTurn':
            if (rateLimited('avturn:' . $ME['id'], 40, 60)) fail('Please slow down a little and try again.', 429);
            $s = avatar_own_session($body['sessionId'] ?? ''); $pl = new InterviewPlanner($s);
            $act = (string)($body['action'] ?? 'answer'); $text = cleanStr($body['text'] ?? '', (int)avatar_config()['turn_max_chars'], true);
            $cur = $pl->current();
            if ($s['status'] === 'recap' && $act !== 'back') fail('The interview is finished. Review the drafts and press Approve and save.');
            if ($act === 'skip' || $act === 'back' || $act === 'finish' || $act === 'repeat') {
                $label = ['skip' => 'Skipped this question.', 'back' => 'Went back to the previous question.', 'finish' => 'Asked to finish early.', 'repeat' => 'Asked to hear that again.'][$act];
                TranscriptStore::add($s['id'], 'system', $label, $cur['id'] ?? '', $act);
                if ($act === 'repeat') ok(avatar_turn_out($s, $pl, '', 'repeat'));
                if ($act === 'finish') avatar_recap($s, $pl, $ME, '');
                $i = $act === 'skip' ? $pl->index() + 1 : ($s['status'] === 'recap' ? $pl->total() - 1 : max(0, $pl->index() - 1));
                if ($i >= $pl->total()) avatar_recap($s, $pl, $ME, 'Okay, skipping that one.');
                $fu = $pl->followups(); unset($fu[$i]);
                avatar_db()->prepare("UPDATE avatar_sessions SET q_index=?, followups=?, status='active', updated_at=? WHERE id=?")->execute([$i, json_encode((object)$fu), now(), $s['id']]);
                $s = avatar_load_session($s['id']); $pl = new InterviewPlanner($s);
                $say = ($act === 'skip' ? 'Okay, skipping that one. ' : 'Sure, let\'s go back. ') . $pl->questionLine($i);
                TranscriptStore::add($s['id'], 'avatar', $say, $pl->current()['id'], 'ask');
                ok(avatar_turn_out($s, $pl, $say, 'ask'));
            }
            if ($act !== 'answer' || $text === '' || !$cur) fail('Say or type an answer first.');
            TranscriptStore::add($s['id'], 'user', $text, $cur['id'], 'answer');
            // keep only replies since the question was last asked (going back starts a fresh answer)
            $sofar = InterviewPlanner::tidy(implode(' ', avatar_since_last_ask($s['id'], $cur['id'])));
            $r = null;
            if ($s['ai'] === 'claude' && AiClient::ready()) {
                $per = avatar_persona($s['persona_id']) ?? ['name' => 'Interviewer', 'title' => ''];
                $sys = ContextBuilder::system($s, $per, $ME, $pl, $s['skill_name'] . ' ' . $cur['label'] . ' ' . $text);
                $r = $pl->validate(AiClient::turn($sys, ContextBuilder::messages($s['id'], $cur)), $sofar);
            }
            $r ??= $pl->scripted($sofar, $text);
            TranscriptStore::setDraft($s['id'], $cur['id'], $r['draft']);
            if ($r['next_action'] === 'follow_up') {
                $fu = $pl->followups(); $fu[$pl->index()] = (int)($fu[$pl->index()] ?? 0) + 1;
                avatar_db()->prepare('UPDATE avatar_sessions SET followups=?, updated_at=? WHERE id=?')->execute([json_encode((object)$fu), now(), $s['id']]);
                $s = avatar_load_session($s['id']); $pl = new InterviewPlanner($s);
                TranscriptStore::add($s['id'], 'avatar', $r['say'], $cur['id'], 'follow_up');
                ok(avatar_turn_out($s, $pl, $r['say'], 'follow_up', $cur['id'], $r['draft']));
            }
            $i = $pl->index() + 1;
            if ($i >= $pl->total()) avatar_recap($s, $pl, $ME, $r['next_action'] === 'recap' ? '' : $r['say'], $cur['id'], $r['draft']);
            avatar_db()->prepare('UPDATE avatar_sessions SET q_index=?, updated_at=? WHERE id=?')->execute([$i, now(), $s['id']]);
            $s = avatar_load_session($s['id']); $pl = new InterviewPlanner($s);
            $say = $r['say']; if (stripos($say, 'question ' . ($i + 1)) === false) $say = rtrim($say) . ' ' . $pl->questionLine($i);
            TranscriptStore::add($s['id'], 'avatar', $say, $pl->current()['id'], 'ask');
            ok(avatar_turn_out($s, $pl, $say, 'next', $cur['id'], $r['draft']));

        case 'avState':
            $s = avatar_own_session($body['sessionId'] ?? ''); $st = (string)($body['status'] ?? '');
            if (!in_array($st, ['paused', 'active', 'stopped'], true)) fail('Unknown state.');
            if ($st === 'active' && $s['status'] === 'recap') ok(['status' => 'recap']);
            avatar_db()->prepare('UPDATE avatar_sessions SET status=?, updated_at=?, ended_at=? WHERE id=?')->execute([$st, now(), $st === 'stopped' ? now() : 0, $s['id']]);
            TranscriptStore::add($s['id'], 'system', ['paused' => 'Paused.', 'active' => 'Resumed.', 'stopped' => 'Interview stopped. Drafts were left in the form, not saved.'][$st], '', $st);
            if ($st === 'stopped') audit('AVATAR_SESSION_STOPPED', $s['skill_name']);
            ok(['status' => $st]);

        case 'avApprove':
            // The person reviewed the drafts; record what they approved and what they changed, then the browser saves through Muster's own interview form.
            $s = avatar_own_session($body['sessionId'] ?? '', true); $plan = json_decode($s['plan'], true) ?: [];
            $fields = is_array($body['fields'] ?? null) ? $body['fields'] : []; $dr = TranscriptStore::drafts($s['id']); $edited = []; $approved = 0;
            foreach ($plan as $q) {
                if (!array_key_exists($q['id'], $fields)) continue;
                $final = cleanStr($fields[$q['id']], 4000, true); $d = $dr[$q['id']] ?? null;
                if (!$d && $final === '') continue;
                $same = $d && trim($d['draft']) === trim($final); if (!$same) $edited[] = $q['id'];
                $approved++;
                avatar_db()->prepare('INSERT INTO avatar_field_drafts(session_id,field_id,draft,final,status,updated_at) VALUES(?,?,?,?,?,?) ON CONFLICT(session_id,field_id) DO UPDATE SET final=excluded.final, status=excluded.status, updated_at=excluded.updated_at')
                    ->execute([$s['id'], $q['id'], $d['draft'] ?? '', $final, $same ? 'approved' : 'edited', now()]);
            }
            $ex = cleanStr($body['expert'] ?? '', 120); if ($ex !== '') avatar_db()->prepare('UPDATE avatar_sessions SET expert=? WHERE id=?')->execute([$ex, $s['id']]);
            avatar_db()->prepare("UPDATE avatar_sessions SET status='approved', updated_at=?, ended_at=? WHERE id=?")->execute([now(), now(), $s['id']]);
            TranscriptStore::add($s['id'], 'system', "Reviewed and approved $approved answer" . ($approved === 1 ? '' : 's') . ($edited ? ' (' . count($edited) . ' edited by the person)' : '') . '.', '', 'approve');
            if ($edited) audit('AVATAR_DRAFT_EDITED', $s['skill_name'] . ' · ' . implode(', ', $edited));
            audit('AVATAR_DRAFTS_APPROVED', $s['skill_name'] . " · $approved answers");
            ok(['approved' => $approved, 'edited' => $edited]);

        case 'avLink':
            $s = avatar_own_session($body['sessionId'] ?? '', true); $doc = docRow(cleanStr($body['docId'] ?? '', 40));
            if (!$doc || $doc['project_id'] !== $s['project_id'] || $doc['owner_id'] !== $ME['id']) fail('Document not found.', 404);
            avatar_db()->prepare("UPDATE avatar_sessions SET status='saved', doc_id=?, updated_at=? WHERE id=?")->execute([$doc['id'], now(), $s['id']]);
            TranscriptStore::add($s['id'], 'system', 'Saved to Muster as “' . $doc['name'] . '”.', '', 'saved');
            ok();

        case 'avSessions':
            $p = loadProject($body['projectId'] ?? '');
            $sql = 'SELECT * FROM avatar_sessions WHERE project_id=?' . ((isAdmin() || isLeader()) ? '' : ' AND user_id=?') . ' ORDER BY started_at DESC LIMIT 50';
            $q = avatar_db()->prepare($sql); $q->execute((isAdmin() || isLeader()) ? [$p['id']] : [$p['id'], $ME['id']]);
            $out = [];
            foreach ($q as $s) { $per = avatar_persona($s['persona_id']); $n = avatar_db()->prepare("SELECT COUNT(*) FROM avatar_turns WHERE session_id=? AND role='user'"); $n->execute([$s['id']]);
                $out[] = ['id' => $s['id'], 'skill' => $s['skill_name'], 'expert' => $s['expert'] ?: userNameOf($s['user_id']), 'by' => userNameOf($s['user_id']), 'persona' => $per['name'] ?? '',
                    'status' => $s['status'], 'answers' => (int)$n->fetchColumn(), 'started' => iso((int)$s['started_at']), 'mine' => $s['user_id'] === $ME['id'], 'docId' => $s['doc_id']]; }
            ok(['sessions' => $out]);

        case 'avTranscript':
            $s = avatar_session_for_view(cleanStr($body['sessionId'] ?? '', 40)); if (!$s) fail('Transcript not found.', 404);
            audit('AVATAR_TRANSCRIPT_VIEWED', $s['skill_name']);
            ok(['header' => TranscriptStore::header($s), 'lines' => TranscriptStore::toLines($s)]);

        case 'avTts':
            // Natural voice relay. Returns audio/mpeg, or a JSON error that tells the browser to use the free voice.
            [$allowed, $bucket] = VoiceAccess::access($ME);
            if (!$allowed) fail('Natural voices are not turned on for you, so the free voices are used.', 403);
            if (rateLimited('avtts:' . $ME['id'], (int)avatar_config()['tts_per_minute'], 60)) fail('Too many voice requests. The free voice is used for now.', 429);
            $per = avatar_persona(cleanStr($body['personaId'] ?? '', 40)); if (!$per) fail('Unknown avatar.', 404);
            $voice = VoiceAccess::voiceIdFor($per); if ($voice === '') fail('No natural voice is set up for this avatar.', 404);
            $text = trim(cleanStr($body['text'] ?? '', (int)avatar_config()['tts_max_chars'], true)); if ($text === '') fail('Nothing to say.');
            if (!VoiceAccess::hasRoom(mb_strlen($text))) fail('The natural-voice allowance is used up, so the free voices are used.', 403);
            $S = avatar_secrets();
            $ch = curl_init(rtrim($S['elevenlabs_base'], '/') . '/v1/text-to-speech/' . rawurlencode($voice) . '?output_format=mp3_44100_128');
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45, CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_HTTPHEADER => ['xi-api-key: ' . $S['elevenlabs_key'], 'content-type: application/json', 'accept: audio/mpeg'],
                CURLOPT_POSTFIELDS => json_encode(['text' => $text, 'model_id' => $S['elevenlabs_model']])]);
            $out = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($out === false || $code >= 400 || strlen((string)$out) < 200) {
                error_log('[Muster avatar] ElevenLabs request failed: HTTP ' . $code . ' ' . substr((string)($out === false ? curl_error($ch) : $out), 0, 300));
                fail('The natural voice is not available right now, so the free voice is used.', 502);   // never pass the provider's message on
            }
            VoiceAccess::record($bucket, mb_strlen($text));
            header('Content-Type: audio/mpeg'); header('Cache-Control: no-store'); header('Content-Length: ' . strlen((string)$out)); echo $out; exit;
    }
    fail('Unknown action.', 404);
}

function avatar_load_session(string $id): array { $q = avatar_db()->prepare('SELECT * FROM avatar_sessions WHERE id=?'); $q->execute([$id]); return $q->fetch() ?: []; }

/** A session the signed-in user is running (only the owner can drive or approve it). */
function avatar_own_session(mixed $id, bool $allowRecap = true): array {
    $s = avatar_load_session(cleanStr($id, 40));
    if (!$s || $s['user_id'] !== $GLOBALS['ME']['id']) fail('Interview not found.', 404);
    $p = projectRow($s['project_id']); if (!$p || !isMember($p['id']) || !isLeader()) fail('Interview not found.', 404);
    if (in_array($s['status'], ['stopped', 'saved'], true)) fail('This interview has ended. Start a new one to continue.', 409);
    return $s;
}

/** User replies to a question since it was last asked (so "Go back" starts that answer fresh). */
function avatar_since_last_ask(string $sid, string $field): array {
    $out = [];
    foreach (TranscriptStore::turns($sid) as $t) {
        if ($t['field_id'] !== $field) continue;
        if ($t['role'] === 'avatar' && $t['action'] === 'ask') $out = [];
        if ($t['role'] === 'user') $out[] = $t['text'];
    }
    return $out;
}

function avatar_turn_out(array $s, InterviewPlanner $pl, string $say, string $kind, string $draftField = '', string $draft = ''): array {
    $cur = $pl->current();
    return ['say' => $say, 'kind' => $kind, 'index' => $pl->index(), 'total' => $pl->total(), 'fieldId' => $cur['id'] ?? '', 'status' => $s['status'],
        'draftField' => $draftField, 'draft' => $draft];
}

function avatar_recap(array $s, InterviewPlanner $pl, array $me, string $lead, string $draftField = '', string $draft = ''): never {
    $plan = $pl->plan(); $dr = TranscriptStore::drafts($s['id']);
    $n = count(array_filter($plan, fn($q) => ($dr[$q['id']]['draft'] ?? '') !== ''));
    $say = trim(($lead !== '' ? preg_replace('/\s*Question \d+ of \d+:.*$/s', '', $lead) . ' ' : '')
        . 'Thanks, ' . $pl->firstName($me['name']) . ". That's the end of the interview. I drafted " . ($n === count($plan) ? 'answers to all ' . $n . ' questions' : "$n of " . count($plan) . ' answers')
        . ' in the form. Please read each one, change anything you like, and press Approve and save when you are ready. Nothing is saved until you do.');
    avatar_db()->prepare("UPDATE avatar_sessions SET status='recap', q_index=?, updated_at=? WHERE id=?")->execute([max(0, count($plan) - 1), now(), $s['id']]);
    TranscriptStore::add($s['id'], 'avatar', $say, '', 'recap');
    $recap = []; foreach ($plan as $i => $q) $recap[] = ['fieldId' => $q['id'], 'label' => $q['label'], 'draft' => $dr[$q['id']]['draft'] ?? ''];
    ok(['say' => $say, 'kind' => 'recap', 'index' => count($plan) - 1, 'total' => count($plan), 'status' => 'recap', 'recap' => $recap, 'draftField' => $draftField, 'draft' => $draft]);
}
