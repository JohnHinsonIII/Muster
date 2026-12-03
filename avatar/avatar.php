<?php
/**
 * Muster avatar interviewer (optional module).
 * Included once from index.php. Adds API actions (av*), two GET routes (portraits and transcript downloads)
 * and one script tag. Delete the avatar/ folder and Muster runs exactly as before.
 */
declare(strict_types=1);
if (!function_exists('db')) { http_response_code(403); exit; }   // never run on its own

const AVATAR_VERSION = '1.0.0';
define('AVATAR_DIR', __DIR__);

require __DIR__ . '/lib/FieldMapper.php';
require __DIR__ . '/lib/InterviewPlanner.php';
require __DIR__ . '/lib/DocSearch.php';
require __DIR__ . '/lib/ContextBuilder.php';
require __DIR__ . '/lib/TranscriptStore.php';
require __DIR__ . '/lib/VoiceAccess.php';
require __DIR__ . '/lib/AiClient.php';
require __DIR__ . '/lib/PdfWriter.php';
require __DIR__ . '/api/handlers.php';
require __DIR__ . '/admin/handlers.php';

function avatar_config(): array { static $c = null; return $c ??= require __DIR__ . '/config/config.php'; }

/** Secrets live outside the web root. Returns [] when none are configured. */
function avatar_secrets(): array {
    static $s = null; if ($s !== null) return $s;
    $s = [];
    foreach ([getenv('MUSTER_SECRETS') ?: '', dataDir() . '/secrets.php', dirname(dirname(__DIR__)) . '/muster-secrets.php'] as $f) {
        if ($f !== '' && is_file($f)) { $v = require $f; if (is_array($v)) { $s = $v; break; } }
    }
    $s += ['anthropic_key' => '', 'anthropic_model' => 'claude-sonnet-5-5', 'anthropic_base' => 'https://api.anthropic.com',
        'elevenlabs_key' => '', 'elevenlabs_model' => 'eleven_flash_v2_5', 'elevenlabs_base' => 'https://api.elevenlabs.io', 'elevenlabs_voices' => []];
    return $s;
}

function avatar_db(): PDO {
    static $ready = false; $d = db(); if ($ready) return $d;
    $d->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS avatar_personas (id TEXT PRIMARY KEY, name TEXT NOT NULL, gender TEXT NOT NULL DEFAULT 'f', title TEXT NOT NULL DEFAULT '',
      greeting TEXT NOT NULL DEFAULT '', voice_key TEXT NOT NULL DEFAULT '', browser_voice TEXT NOT NULL DEFAULT '', builtin TEXT NOT NULL DEFAULT '',
      portrait TEXT NOT NULL DEFAULT '', cutout TEXT NOT NULL DEFAULT '', landmarks TEXT NOT NULL DEFAULT '', sort INTEGER NOT NULL DEFAULT 0,
      active INTEGER NOT NULL DEFAULT 1, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS avatar_sessions (id TEXT PRIMARY KEY, user_id TEXT NOT NULL, project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
      client_id TEXT NOT NULL, persona_id TEXT NOT NULL, skill TEXT NOT NULL DEFAULT '', skill_name TEXT NOT NULL DEFAULT '', expert TEXT NOT NULL DEFAULT '',
      plan TEXT NOT NULL DEFAULT '[]', mode TEXT NOT NULL DEFAULT 'voice', status TEXT NOT NULL DEFAULT 'active', q_index INTEGER NOT NULL DEFAULT 0,
      followups TEXT NOT NULL DEFAULT '{}', ai TEXT NOT NULL DEFAULT 'scripted', consent_at INTEGER NOT NULL, started_at INTEGER NOT NULL,
      updated_at INTEGER NOT NULL, ended_at INTEGER NOT NULL DEFAULT 0, doc_id TEXT NOT NULL DEFAULT '');
    CREATE TABLE IF NOT EXISTS avatar_turns (id INTEGER PRIMARY KEY AUTOINCREMENT, session_id TEXT NOT NULL REFERENCES avatar_sessions(id) ON DELETE CASCADE,
      role TEXT NOT NULL, text TEXT NOT NULL, field_id TEXT NOT NULL DEFAULT '', action TEXT NOT NULL DEFAULT '', ts INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS avatar_field_drafts (session_id TEXT NOT NULL REFERENCES avatar_sessions(id) ON DELETE CASCADE, field_id TEXT NOT NULL,
      draft TEXT NOT NULL DEFAULT '', final TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'drafted', updated_at INTEGER NOT NULL, PRIMARY KEY(session_id, field_id));
    CREATE TABLE IF NOT EXISTS avatar_voice_codes (code TEXT PRIMARY KEY, label TEXT NOT NULL DEFAULT '', active INTEGER NOT NULL DEFAULT 1, users TEXT NOT NULL DEFAULT '[]', created_at INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS avatar_tts_usage (day TEXT NOT NULL, code TEXT NOT NULL, chars INTEGER NOT NULL DEFAULT 0, lines INTEGER NOT NULL DEFAULT 0, PRIMARY KEY(day, code));
    CREATE INDEX IF NOT EXISTS ix_av_sessions_project ON avatar_sessions(project_id);
    CREATE INDEX IF NOT EXISTS ix_av_turns_session ON avatar_turns(session_id);
    SQL);
    if ((int)$d->query('SELECT COUNT(*) FROM avatar_personas')->fetchColumn() === 0) {
        $ins = $d->prepare('INSERT INTO avatar_personas(id,name,gender,title,voice_key,builtin,sort,active,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)');
        foreach (avatar_config()['seed_personas'] as $i => $p)
            $ins->execute([$p['id'], $p['name'], $p['gender'], $p['title'], $p['id'], $p['id'], $i, $p['active'], now(), now()]);
    }
    $ready = true; return $d;
}

/** Module settings are stored as JSON in Muster's settings table. */
function avatar_setting(string $k, mixed $def): mixed { $v = settings()['avatar_' . $k] ?? null; if ($v === null) return $def; $j = json_decode((string)$v, true); return $j ?? $def; }
function avatar_set(string $k, mixed $v): void { setSetting('avatar_' . $k, json_encode($v)); }

function avatar_enabled_for(array $project): bool {
    $clients = avatar_setting('clients', []); $projects = avatar_setting('projects', []);
    $pv = $projects[$project['id']] ?? 'inherit';
    if ($pv === 'off') return false;
    return !empty($clients[$project['client_id']]) || $pv === 'on';
}

function avatar_persona(string $id, bool $activeOnly = false): ?array {
    $s = avatar_db()->prepare('SELECT * FROM avatar_personas WHERE id=?' . ($activeOnly ? ' AND active=1' : '')); $s->execute([$id]); return $s->fetch() ?: null;
}

/** What the browser may know about an avatar: no voice IDs, no file paths. */
function avatar_persona_out(array $p, bool $admin = false): array {
    $v = (string)$p['updated_at'];
    $hasUp = $p['cutout'] !== '' || $p['portrait'] !== '';
    $o = ['id' => $p['id'], 'name' => $p['name'], 'gender' => $p['gender'], 'title' => $p['title'], 'greeting' => $p['greeting'],
        'browserVoice' => $p['browser_voice'], 'active' => (bool)$p['active'], 'sort' => (int)$p['sort'],
        'image' => $hasUp ? '?avimg=' . rawurlencode($p['id']) . '&k=' . ($p['cutout'] !== '' ? 'cut' : 'flat') . '&v=' . $v
                          : ($p['builtin'] !== '' ? 'avatar/portraits/' . $p['builtin'] . '.webp?v=' . AVATAR_VERSION : ''),
        'thumb' => $p['portrait'] !== '' ? '?avimg=' . rawurlencode($p['id']) . '&k=flat&v=' . $v
                          : ($p['cutout'] !== '' ? '?avimg=' . rawurlencode($p['id']) . '&k=cut&v=' . $v : ($p['builtin'] !== '' ? 'avatar/portraits/' . $p['builtin'] . '.jpg?v=' . AVATAR_VERSION : '')),
        'cutout' => $p['cutout'] !== '' || ($p['builtin'] !== '' && !$hasUp),
        'landmarks' => $hasUp ? ($p['landmarks'] !== '' ? '?avimg=' . rawurlencode($p['id']) . '&k=lm&v=' . $v : '')
                          : ($p['builtin'] !== '' ? 'avatar/portraits/' . $p['builtin'] . '.json?v=' . AVATAR_VERSION : '')];
    if ($admin) { $o['voiceKey'] = $p['voice_key']; $o['naturalVoice'] = VoiceAccess::voiceIdFor($p) !== ''; $o['builtin'] = $p['builtin']; }
    return $o;
}

function avatar_script_tag(string $nonce): string {
    $v = rawurlencode(APP_VERSION . '-' . AVATAR_VERSION);
    return '<script nonce="' . htmlspecialchars($nonce, ENT_QUOTES) . '" src="avatar/assets/js/loader.js?v=' . $v . '" defer></script>';
}

function avatar_files_dir(): string { $d = dataDir() . '/avatar'; if (!is_dir($d)) @mkdir($d, 0700, true); return $d; }

// ─────────────────────────────────────────── GET routes: uploaded portraits and transcript downloads
function avatar_get_routes(): void {
    if (isset($_GET['avimg'])) {
        $ME = currentUser(); if (!$ME) { http_response_code(404); exit; } $GLOBALS['ME'] = $ME;
        $p = avatar_persona(cleanStr($_GET['avimg'], 40)); $k = (string)($_GET['k'] ?? 'flat');
        if (!$p) { http_response_code(404); exit; }
        if ($k === 'lm') { header('Content-Type: application/json'); header('Cache-Control: private, max-age=86400'); echo $p['landmarks'] ?: 'null'; exit; }
        $f = $k === 'cut' ? $p['cutout'] : $p['portrait'];
        $path = avatar_files_dir() . '/' . basename($f);
        if ($f === '' || !preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $f) || !is_file($path)) { http_response_code(404); exit; }
        $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($f, PATHINFO_EXTENSION)];
        header('Content-Type: ' . $mime); header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, max-age=86400');
        header("Content-Security-Policy: default-src 'none'"); header('Content-Length: ' . filesize($path)); readfile($path); exit;
    }
    if (isset($_GET['avfm'])) {
        // Face finder helper for the admin portrait upload. MediaPipe's loader evaluates code, so it runs in this small
        // same-origin frame with its own policy instead of loosening the policy of the main Muster page.
        $ME = currentUser(); if (!$ME || !isAdmin($ME)) { http_response_code(404); exit; }
        $n = base64_encode(random_bytes(16)); $v = rawurlencode(AVATAR_VERSION);
        header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-$n' 'unsafe-eval' 'wasm-unsafe-eval'; img-src 'self' data: blob:; connect-src 'self'; worker-src 'self' blob:; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
        header('X-Frame-Options: SAMEORIGIN'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: no-store'); header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html><head><meta charset="utf-8"><title>Face finder</title></head><body><script nonce="' . $n . '" src="avatar/vendor/face_mesh.js?v=' . $v . '"></script><script nonce="' . $n . '">'
            . 'let fm=null;const ready=()=>fm||(fm=(async()=>{const f=new FaceMesh({locateFile:n=>"avatar/vendor/"+n});f.setOptions({maxNumFaces:1,refineLandmarks:false,minDetectionConfidence:.3,minTrackingConfidence:.3});await f.initialize();return f})());'
            . 'addEventListener("message",async e=>{if(e.origin!==location.origin||!e.data||!e.data.bitmap)return;const {id,bitmap}=e.data;let lm=null;'
            . 'try{const f=await ready();const c=document.createElement("canvas");c.width=bitmap.width;c.height=bitmap.height;c.getContext("2d").drawImage(bitmap,0,0);'
            . 'lm=await new Promise(res=>{const t=setTimeout(()=>res(null),15000);f.onResults(r=>{clearTimeout(t);const L=r.multiFaceLandmarks&&r.multiFaceLandmarks[0];res(L?L.map(p=>[p.x,p.y]):null)});f.send({image:c}).catch(()=>res(null))})}catch(err){console.warn(err)}'
            . 'parent.postMessage({id,lm},location.origin)});parent.postMessage({ready:1},location.origin);</script></body></html>';
        exit;
    }
    if (isset($_GET['avdl'])) {
        $ME = currentUser(); if (!$ME) { header('Location: ./'); exit; } $GLOBALS['ME'] = $ME;
        $s = avatar_session_for_view(cleanStr($_GET['avdl'], 40));
        if (!$s) { http_response_code(404); exit('Not found.'); }
        $fmt = ($_GET['fmt'] ?? 'txt') === 'pdf' ? 'pdf' : 'txt';
        audit('AVATAR_TRANSCRIPT_DOWNLOADED', $s['skill_name'] . ' · ' . strtoupper($fmt));
        $name = 'Avatar interview - ' . preg_replace('/[^A-Za-z0-9 ._-]+/', '', $s['skill_name'] ?: 'session') . ' - ' . date('Y-m-d', (int)$s['started_at']);
        header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
        if ($fmt === 'txt') { header('Content-Type: text/plain; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $name . '.txt"'); echo TranscriptStore::toText($s); exit; }
        header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . $name . '.pdf"');
        echo PdfWriter::document('Avatar interview transcript', TranscriptStore::toLines($s)); exit;
    }
}

/** A session the signed-in user may read: their own, or any on a project they lead, or any as an admin. */
function avatar_session_for_view(string $id): ?array {
    $q = avatar_db()->prepare('SELECT * FROM avatar_sessions WHERE id=?'); $q->execute([$id]); $s = $q->fetch();
    if (!$s) return null;
    $me = $GLOBALS['ME'];
    if ($s['user_id'] === $me['id'] || isAdmin($me)) return $s;
    if (isLeader($me) && isMember($s['project_id'], $me)) return $s;
    return null;
}

avatar_get_routes();
