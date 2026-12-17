<?php
/**
 * ═══════════════════════════════════════════════════════════════════
 *  Muster — Human Readiness Platform  v2.8.3 (PHP + SQLite)
 *  Multi-client readiness programs, document sharing, e-mail notices,
 *  and user role management in ONE file.
 *  Developed by John H. Hinson III, PhD · NexaBridge AI
 *
 *  DEPLOY: put this index.php (and .htaccess) in a web folder such as
 *  public_html/ and open it in a browser. The first visit runs setup and
 *  creates the first administrator.
 *
 *  DATA: everything lives in one data folder:
 *     muster.db      SQLite database (users, clients, projects, documents,
 *                    sharing, notifications, mail log, audit trail)
 *     files/         uploaded documents under random names
 *     .app-key       key that encrypts the SMTP password (back it up)
 *  By default the folder is created OUTSIDE the web root, next to it
 *  (../muster-data), so Git deployments and web visitors never touch it.
 *  If that is not writable it falls back to ./data, locked by .htaccess.
 *  Override with the MUSTER_DATA_DIR environment variable.
 *
 *  Page assets (HTML, CSS, JavaScript) are stored after __halt_compiler()
 *  at the end of this file, so PHP never parses them.
 * ═══════════════════════════════════════════════════════════════════
 */
declare(strict_types=1);

if (PHP_VERSION_ID < 80100 || !extension_loaded('pdo_sqlite')) {
    http_response_code(500); header('Content-Type: text/plain; charset=utf-8');
    echo "Muster requires PHP 8.1+ with the pdo_sqlite extension. In hPanel open Advanced > PHP Configuration and choose PHP 8.1 or newer.";
    exit;
}

const APP_NAME = 'Muster';
const APP_VERSION = '2.8.3';
const ROLES = ['admin' => 'Admin', 'leader' => 'Unit leader', 'learner' => 'Learner'];
const BLOCKED_EXT = ['php','php3','php4','php5','php7','php8','phtml','phar','pht','phps','cgi','pl','py','rb','sh','bash','exe','dll','com','bat','cmd','msi','vbs','vbe','js','jse','mjs','wsf','wsh','ps1','psm1','scr','jar','htaccess','htpasswd','asp','aspx','jsp','shtml','svg','html','htm','xhtml','hta'];
const INLINE_MIME = ['application/pdf','image/png','image/jpeg','image/gif','image/webp','text/plain','video/mp4','audio/mpeg'];

// ─────────────────────────────────────────── basics
function dataDir(): string {
    static $d = null; if ($d !== null) return $d;
    $env = getenv('MUSTER_DATA_DIR');
    if ($env) $d = rtrim($env, '/');
    else {
        $parent = dirname(__DIR__); $outside = $parent . '/muster-data';
        $d = ((is_dir($outside) && is_writable($outside)) || (!is_dir($outside) && $parent !== '/' && is_writable($parent))) ? $outside : __DIR__ . '/data';
    }
    foreach ([$d, "$d/files"] as $x) if (!is_dir($x)) @mkdir($x, 0700, true);
    if (str_starts_with(realpath($d) ?: $d, realpath(__DIR__) ?: __DIR__)) {
        if (!is_file("$d/.htaccess")) @file_put_contents("$d/.htaccess", "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        if (!is_file("$d/index.html")) @file_put_contents("$d/index.html", '');
    }
    return $d;
}
function isHttps(): bool { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') || (($_SERVER['SERVER_PORT'] ?? '') == '443'); }
function clientIp(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64); }
function newId(string $p): string { return $p . '_' . bin2hex(random_bytes(10)); }
function now(): int { return time(); }
function iso(int $t): string { return $t ? gmdate('Y-m-d\TH:i:s\Z', $t) : ''; }
function cleanStr(mixed $v, int $max = 255, bool $multi = false): string {
    $s = is_scalar($v) ? (string)$v : '';
    $s = preg_replace($multi ? '/[^\P{C}\n\t]/u' : '/\p{C}/u', '', $s) ?? '';
    return mb_substr(trim($s), 0, $max);
}
function jsonOut(array $d, int $code = 200): never {
    http_response_code($code); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
}
function ok(array $d = []): never { jsonOut(['ok' => true] + $d); }
function fail(string $m, int $code = 400, array $x = []): never { jsonOut(['ok' => false, 'error' => $m] + $x, $code); }

function db(): PDO {
    static $pdo = null; if ($pdo) return $pdo;
    $pdo = new PDO('sqlite:' . dataDir() . '/muster.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000;');
    $pdo->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS users (id TEXT PRIMARY KEY, username TEXT NOT NULL UNIQUE COLLATE NOCASE, name TEXT NOT NULL, email TEXT NOT NULL DEFAULT '',
      role TEXT NOT NULL DEFAULT 'learner', pw_hash TEXT NOT NULL DEFAULT '', disabled INTEGER NOT NULL DEFAULT 0, email_notices INTEGER NOT NULL DEFAULT 1,
      toured INTEGER NOT NULL DEFAULT 0, failed INTEGER NOT NULL DEFAULT 0, lock_until INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL, last_login INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE IF NOT EXISTS tokens (token_hash TEXT PRIMARY KEY, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, kind TEXT NOT NULL, expires_at INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE IF NOT EXISTS clients (id TEXT PRIMARY KEY, name TEXT NOT NULL, created_at INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS projects (id TEXT PRIMARY KEY, client_id TEXT NOT NULL REFERENCES clients(id) ON DELETE CASCADE, name TEXT NOT NULL, tpl TEXT NOT NULL,
      state TEXT NOT NULL DEFAULT '{}', version INTEGER NOT NULL DEFAULT 1, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, updated_by TEXT NOT NULL DEFAULT '');
    CREATE TABLE IF NOT EXISTS members (project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, PRIMARY KEY(project_id,user_id));
    CREATE TABLE IF NOT EXISTS quiz_results (user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE, skill TEXT NOT NULL,
      ans INTEGER, k INTEGER NOT NULL, c INTEGER NOT NULL, ts INTEGER NOT NULL, PRIMARY KEY(user_id,project_id,skill));
    CREATE TABLE IF NOT EXISTS lesson_done (user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE, lesson_id TEXT NOT NULL,
      score INTEGER NOT NULL, ts INTEGER NOT NULL, PRIMARY KEY(user_id,project_id,lesson_id));
    CREATE TABLE IF NOT EXISTS docs (id TEXT PRIMARY KEY, project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE, name TEXT NOT NULL, kind TEXT NOT NULL, size INTEGER NOT NULL DEFAULT 0,
      mime TEXT NOT NULL DEFAULT '', skills TEXT NOT NULL DEFAULT '[]', owner_id TEXT NOT NULL DEFAULT '', visibility TEXT NOT NULL DEFAULT 'project', storage TEXT,
      version INTEGER NOT NULL DEFAULT 1, notes TEXT NOT NULL DEFAULT '[]', expert TEXT NOT NULL DEFAULT '', sample INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS doc_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, doc_id TEXT NOT NULL REFERENCES docs(id) ON DELETE CASCADE, version INTEGER NOT NULL, name TEXT NOT NULL,
      storage TEXT NOT NULL, size INTEGER NOT NULL, mime TEXT NOT NULL, uploaded_by TEXT NOT NULL, ts INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS doc_shares (doc_id TEXT NOT NULL REFERENCES docs(id) ON DELETE CASCADE, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, perm TEXT NOT NULL DEFAULT 'view',
      by_id TEXT NOT NULL, ts INTEGER NOT NULL, PRIMARY KEY(doc_id,user_id));
    CREATE TABLE IF NOT EXISTS links (id TEXT PRIMARY KEY, doc_id TEXT NOT NULL REFERENCES docs(id) ON DELETE CASCADE, token_hash TEXT NOT NULL UNIQUE, expires_at INTEGER NOT NULL,
      pw_hash TEXT NOT NULL DEFAULT '', max_dl INTEGER NOT NULL DEFAULT 0, downloads INTEGER NOT NULL DEFAULT 0, revoked INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT '',
      sent_to TEXT NOT NULL DEFAULT '', created_by TEXT NOT NULL, created_at INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS comments (id TEXT PRIMARY KEY, doc_id TEXT NOT NULL REFERENCES docs(id) ON DELETE CASCADE, user_id TEXT NOT NULL, body TEXT NOT NULL, ts INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, text TEXT NOT NULL, link TEXT NOT NULL DEFAULT '', is_read INTEGER NOT NULL DEFAULT 0, ts INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS mail_log (id INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL, kind TEXT NOT NULL, to_list TEXT NOT NULL, subject TEXT NOT NULL, status TEXT NOT NULL, error TEXT NOT NULL DEFAULT '');
    CREATE TABLE IF NOT EXISTS audit (id INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL, user_id TEXT NOT NULL DEFAULT '', user_name TEXT NOT NULL DEFAULT '', event TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '', ip TEXT NOT NULL DEFAULT '');
    CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '');
    CREATE TABLE IF NOT EXISTS ratelimit (k TEXT NOT NULL, ts INTEGER NOT NULL);
    CREATE INDEX IF NOT EXISTS ix_docs_project ON docs(project_id);
    CREATE INDEX IF NOT EXISTS ix_notif_user ON notifications(user_id, is_read);
    CREATE INDEX IF NOT EXISTS ix_rl ON ratelimit(k, ts);
    SQL);
    if (!in_array('theme', array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name'), true)) $pdo->exec("ALTER TABLE users ADD COLUMN theme TEXT NOT NULL DEFAULT ''");
    return $pdo;
}

// ─────────────────────────────────────────── settings & crypto
const SETTING_DEFAULTS = ['sso' => 'Okta', 'il' => 'IL4', 'mfa' => '1', 'mobile' => '1', 'maxUploadMB' => '50', 'linkMaxDays' => '30', 'appUrl' => '',
    'mailEnabled' => '0', 'mailFrom' => '', 'mailFromName' => 'Muster', 'smtpHost' => '', 'smtpPort' => '587', 'smtpSecure' => 'tls', 'smtpVerify' => '1', 'smtpUser' => '', 'smtpPassEnc' => '',
    'notifyUploads' => '1', 'notifyLessons' => '1', 'notifyRemediation' => '1'];
function settings(bool $fresh = false): array {
    static $c = null; if ($c !== null && !$fresh) return $c;
    $c = SETTING_DEFAULTS; foreach (db()->query('SELECT key,value FROM settings') as $r) $c[$r['key']] = $r['value'];
    return $c;
}
function setSetting(string $k, string $v): void { db()->prepare('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value')->execute([$k, $v]); settings(true); }
function appKey(): string {
    $f = dataDir() . '/.app-key';
    if (!is_file($f)) { file_put_contents($f, base64_encode(random_bytes(32)), LOCK_EX); @chmod($f, 0600); }
    return base64_decode(trim((string)file_get_contents($f)));
}
function encryptStr(string $p): string {
    if ($p === '' || !function_exists('openssl_encrypt')) return $p === '' ? '' : 'plain:' . base64_encode($p);
    $iv = random_bytes(12); $tag = ''; $c = openssl_encrypt($p, 'aes-256-gcm', appKey(), OPENSSL_RAW_DATA, $iv, $tag);
    return 'gcm:' . base64_encode($iv . $tag . $c);
}
function decryptStr(string $b): string {
    if ($b === '') return '';
    if (str_starts_with($b, 'plain:')) return (string)base64_decode(substr($b, 6));
    $r = base64_decode(substr($b, 4)); $p = openssl_decrypt(substr($r, 28), 'aes-256-gcm', appKey(), OPENSSL_RAW_DATA, substr($r, 0, 12), substr($r, 12, 16));
    return $p === false ? '' : $p;
}

// ─────────────────────────────────────────── session, csrf, security headers
function startSession(): void {
    session_name('MUSTERSID');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => isHttps(), 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    if (!empty($_SESSION['uid']) && (now() - (int)($_SESSION['seen'] ?? 0)) > 8 * 3600) { $_SESSION = []; session_regenerate_id(true); }
    $_SESSION['seen'] = now();
}
function csrfToken(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32)); return $_SESSION['csrf']; }
function csrfOk(): bool { $t = $_SERVER['HTTP_X_CSRF'] ?? ($_POST['csrf'] ?? ''); return is_string($t) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $t); }
function securityHeaders(string $nonce = ''): void {
    header('X-Content-Type-Options: nosniff'); header('X-Frame-Options: DENY'); header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(self), geolocation=()');   // the optional avatar interviewer listens through the microphone
    if (isHttps()) header('Strict-Transport-Security: max-age=31536000');
    if ($nonce) header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-$nonce'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data: blob:; media-src 'self' blob:; connect-src 'self'; worker-src 'self' blob:; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
}
function rateLimited(string $k, int $max, int $win): bool {
    $d = db(); $d->prepare('DELETE FROM ratelimit WHERE ts<?')->execute([now() - 86400]);
    $s = $d->prepare('SELECT COUNT(*) FROM ratelimit WHERE k=? AND ts>?'); $s->execute([$k, now() - $win]);
    if ((int)$s->fetchColumn() >= $max) return true;
    $d->prepare('INSERT INTO ratelimit(k,ts) VALUES(?,?)')->execute([$k, now()]); return false;
}
function audit(string $event, string $detail = ''): void {
    $me = $GLOBALS['ME'] ?? null;
    db()->prepare('INSERT INTO audit(ts,user_id,user_name,event,detail,ip) VALUES(?,?,?,?,?,?)')->execute([now(), $me['id'] ?? '', $me['name'] ?? '', $event, mb_substr($detail, 0, 500), clientIp()]);
}

// ─────────────────────────────────────────── users & permissions
function fetchUser(string $id): ?array { $s = db()->prepare('SELECT * FROM users WHERE id=?'); $s->execute([$id]); return $s->fetch() ?: null; }
function publicUser(array $u): array { return ['id' => $u['id'], 'username' => $u['username'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'], 'disabled' => (bool)$u['disabled'],
    'emailNotices' => (bool)$u['email_notices'], 'toured' => (bool)$u['toured'], 'theme' => (string)($u['theme'] ?? ''), 'lastLogin' => iso((int)$u['last_login']), 'createdAt' => iso((int)$u['created_at'])]; }
function currentUser(): ?array {
    if (empty($_SESSION['uid'])) return null;
    $u = fetchUser((string)$_SESSION['uid']);
    if (!$u || $u['disabled']) { $_SESSION = []; return null; }
    return $u;
}
function isAdmin(?array $u = null): bool { $u ??= $GLOBALS['ME']; return ($u['role'] ?? '') === 'admin'; }
function isLeader(?array $u = null): bool { $u ??= $GLOBALS['ME']; return in_array($u['role'] ?? '', ['admin', 'leader'], true); }
function requireAdmin(): void { if (!isAdmin()) { audit('ACCESS_DENIED', 'admin action'); fail('Only administrators can do that.', 403); } }
function isMember(string $pid, ?array $u = null): bool {
    $u ??= $GLOBALS['ME']; if (isAdmin($u)) return true;
    $s = db()->prepare('SELECT 1 FROM members WHERE project_id=? AND user_id=?'); $s->execute([$pid, $u['id']]); return (bool)$s->fetchColumn();
}
function projectRow(string $id): ?array { $s = db()->prepare('SELECT * FROM projects WHERE id=?'); $s->execute([$id]); return $s->fetch() ?: null; }
function loadProject(mixed $id, bool $edit = false): array {
    $p = projectRow(cleanStr($id, 40)); if (!$p || !isMember($p['id'])) fail('Project not found.', 404);
    if ($edit && !isLeader()) fail('Your role cannot change this project.', 403);
    return $p;
}
function passwordProblem(string $pw): string {
    if (mb_strlen($pw) < 10) return 'Use at least 10 characters.';
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/[0-9\W]/', $pw)) return 'Mix letters with numbers or symbols.';
    return '';
}
function hashPw(string $pw): string { return password_hash($pw, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT); }
function tempPassword(): string { $a = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789'; $s = ''; for ($i = 0; $i < 14; $i++) $s .= $a[random_int(0, strlen($a) - 1)]; return $s . random_int(10, 99) . '!'; }
function makeToken(string $uid, string $kind, int $ttl): string {
    $t = bin2hex(random_bytes(24)); db()->prepare('DELETE FROM tokens WHERE user_id=? AND kind=?')->execute([$uid, $kind]);
    db()->prepare('INSERT INTO tokens(token_hash,user_id,kind,expires_at) VALUES(?,?,?,?)')->execute([hash('sha256', $t), $uid, $kind, now() + $ttl]); return $t;
}
function appBaseUrl(): string {
    $u = trim((string)settings()['appUrl']); if ($u !== '') return rtrim($u, '/') . '/';
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return (isHttps() ? 'https' : 'http') . '://' . $host . $path . '/';
}

// ─────────────────────────────────────────── documents
function docRow(string $id): ?array { $s = db()->prepare('SELECT * FROM docs WHERE id=?'); $s->execute([$id]); return $s->fetch() ?: null; }
function docShare(string $did, string $uid): string { $s = db()->prepare('SELECT perm FROM doc_shares WHERE doc_id=? AND user_id=?'); $s->execute([$did, $uid]); return (string)($s->fetchColumn() ?: ''); }
function canViewDoc(array $d, ?array $u = null): bool {
    $u ??= $GLOBALS['ME']; if (isAdmin($u) || $d['owner_id'] === $u['id']) return true;
    if (docShare($d['id'], $u['id']) !== '') return true;
    return isMember($d['project_id'], $u) && ($d['visibility'] === 'project' || isLeader($u));
}
function canEditDoc(array $d, ?array $u = null): bool {
    $u ??= $GLOBALS['ME']; if (isAdmin($u) || $d['owner_id'] === $u['id']) return true;
    if (docShare($d['id'], $u['id']) === 'edit') return true;
    return isLeader($u) && isMember($d['project_id'], $u);
}
function loadDoc(mixed $id, bool $edit = false): array {
    $d = docRow(cleanStr($id, 40)); if (!$d || !canViewDoc($d)) fail('Document not found.', 404);
    if ($edit && !canEditDoc($d)) fail('You can view this document but not change it.', 403);
    return $d;
}
function userNameOf(string $id): string { static $c = []; if (!isset($c[$id])) { $u = $id ? fetchUser($id) : null; $c[$id] = $u ? $u['name'] : ($id ? 'Former user' : ''); } return $c[$id]; }
function docOut(array $d): array {
    $s = db()->prepare('SELECT COUNT(*) FROM doc_shares WHERE doc_id=?'); $s->execute([$d['id']]); $sh = (int)$s->fetchColumn();
    $s = db()->prepare('SELECT COUNT(*) FROM links WHERE doc_id=? AND revoked=0 AND expires_at>?'); $s->execute([$d['id'], now()]); $ln = (int)$s->fetchColumn();
    $s = db()->prepare('SELECT COUNT(*) FROM comments WHERE doc_id=?'); $s->execute([$d['id']]); $cm = (int)$s->fetchColumn();
    return ['id' => $d['id'], 'projectId' => $d['project_id'], 'name' => $d['name'], 'kind' => $d['kind'], 'size' => round((int)$d['size'] / 1048576, 1), 'bytes' => (int)$d['size'],
        'mime' => $d['mime'], 'skills' => json_decode($d['skills'], true) ?: [], 'ownerId' => $d['owner_id'], 'owner' => userNameOf($d['owner_id']), 'visibility' => $d['visibility'],
        'hasFile' => (bool)$d['storage'], 'version' => (int)$d['version'], 'notes' => json_decode($d['notes'], true) ?: [], 'expert' => $d['expert'], 'sample' => (bool)$d['sample'],
        'added' => date('M j', (int)$d['created_at']), 'updatedAt' => iso((int)$d['updated_at']), 'shares' => $sh, 'links' => $ln, 'comments' => $cm,
        'canEdit' => canEditDoc($d), 'inline' => in_array($d['mime'], INLINE_MIME, true)];
}
function extOf(string $n): string { $p = strrpos($n, '.'); return $p === false ? '' : strtolower(substr($n, $p + 1, 12)); }
function blockedName(string $n): bool { foreach (explode('.', strtolower($n)) as $i => $part) if ($i > 0 && in_array($part, BLOCKED_EXT, true)) return true; return false; }
function kindOf(string $n): string {
    $e = extOf($n);
    return match (true) { $e === 'pdf' => 'PDF', in_array($e, ['ppt', 'pptx', 'key', 'odp']) => 'PPT', in_array($e, ['doc', 'docx', 'odt', 'rtf', 'txt', 'md']) => 'Document',
        in_array($e, ['xls', 'xlsx', 'csv', 'ods']) => 'Spreadsheet', in_array($e, ['mp4', 'mov', 'm4v', 'webm', 'avi']) => 'Video', in_array($e, ['mp3', 'wav', 'm4a']) => 'Audio',
        in_array($e, ['png', 'jpg', 'jpeg', 'gif', 'webp']) => 'Image', in_array($e, ['zip', '7z']) => 'Archive', default => 'File' };
}
function cleanFileName(string $n): string { $n = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/', '_', basename($n)) ?? 'file'; $n = trim($n, " .\t"); return mb_substr($n !== '' ? $n : 'file', 0, 180); }
function storePath(string $key): string { if (!preg_match('/^[a-f0-9]{40}$/', $key)) throw new RuntimeException('bad key'); return dataDir() . '/files/' . $key . '.bin'; }
function cleanSkills(mixed $v): array { $o = []; foreach ((array)$v as $s) { $s = cleanStr($s, 40); if ($s !== '' && preg_match('/^[A-Za-z0-9_\-]+$/', $s)) $o[] = $s; } return array_values(array_unique(array_slice($o, 0, 30))); }
function projectMembers(string $pid, string $role = ''): array {
    $sql = 'SELECT u.* FROM users u JOIN members m ON m.user_id=u.id WHERE m.project_id=? AND u.disabled=0' . ($role ? ' AND u.role=?' : '');
    $s = db()->prepare($sql); $s->execute($role ? [$pid, $role] : [$pid]); return $s->fetchAll();
}
function admins(): array { return db()->query("SELECT * FROM users WHERE role='admin' AND disabled=0")->fetchAll(); }

// ─────────────────────────────────────────── e-mail
function mailReady(): bool { $S = settings(); return $S['mailEnabled'] === '1' && filter_var($S['mailFrom'], FILTER_VALIDATE_EMAIL) !== false; }
function cleanEmails(mixed $list, int $max = 50): array {
    if (is_string($list)) $list = preg_split('/[\s,;]+/', $list) ?: [];
    $o = []; foreach ((array)$list as $e) { $e = strtolower(trim(cleanStr($e, 254))); if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n<>"]/', $e)) $o[$e] = true; if (count($o) >= $max) break; }
    return array_keys($o);
}
function headerSafe(string $s): string { return trim(preg_replace('/[\r\n\t]+/', ' ', $s) ?? ''); }
function mimeHeader(string $s): string { return preg_match('/[^\x20-\x7E]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s; }
function mailHtml(string $title, string $intro, array $rows, string $url, string $label): string {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); $tr = '';
    foreach ($rows as $r) $tr .= '<tr><td style="padding:7px 10px;border-bottom:1px solid #e3e6ea;color:#5b6672;white-space:nowrap;vertical-align:top">' . $e($r[0]) . '</td><td style="padding:7px 10px;border-bottom:1px solid #e3e6ea">' . nl2br($e($r[1])) . '</td></tr>';
    return '<!doctype html><html><body style="margin:0;background:#f6f7f9;font-family:Segoe UI,Arial,Helvetica,sans-serif;color:#101418">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="background:#fff;border:1px solid #e3e6ea;border-radius:12px;overflow:hidden">'
        . '<tr><td style="background:#101418;color:#fff;padding:16px 20px;font-size:19px;font-weight:bold">Muster <span style="color:#ffd84a;font-weight:normal;font-size:13px">Human readiness platform</span></td></tr>'
        . '<tr><td style="padding:20px"><h2 style="margin:0 0 10px;font-size:19px">' . $e($title) . '</h2><div style="font-size:15px;line-height:1.5">' . $intro . '</div>'
        . ($tr ? '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;font-size:14px;margin-top:12px">' . $tr . '</table>' : '')
        . ($url ? '<p style="margin:20px 0 4px"><a href="' . $e($url) . '" style="background:#101418;color:#fff;text-decoration:none;padding:11px 18px;border-radius:8px;display:inline-block;font-weight:bold">' . $e($label) . '</a></p>' : '')
        . '</td></tr><tr><td style="padding:12px 20px;background:#f6f7f9;font-size:11px;color:#5b6672">You receive this because of your Muster notification settings. Change them under My account.</td></tr>'
        . '</table></td></tr></table></body></html>';
}
function sendMail(array $to, array $bcc, string $subject, string $text, string $html, string $kind = 'notice'): string {
    $S = settings(); $from = (string)$S['mailFrom']; $fromName = headerSafe((string)$S['mailFromName']) ?: APP_NAME;
    $all = array_values(array_unique(array_merge($to, $bcc)));
    if (!$all) return 'No recipients.';
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) $err = 'The From address is not set (Email & notifications).';
    else {
        $subject = headerSafe($subject); $b = 'mus_' . bin2hex(random_bytes(10)); $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
        $headers = ['Date: ' . date('r'), 'From: ' . mimeHeader($fromName) . " <$from>", 'To: ' . ($to ? implode(', ', $to) : 'undisclosed-recipients:;'), 'Subject: ' . mimeHeader($subject),
            'Message-ID: <' . bin2hex(random_bytes(12)) . "@$domain>", 'MIME-Version: 1.0', "Content-Type: multipart/alternative; boundary=\"$b\"", 'X-Mailer: Muster', 'Auto-Submitted: auto-generated'];
        $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
            . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--\r\n";
        $host = trim((string)$S['smtpHost']);
        if ($host === '') {
            $hdr = array_values(array_filter($headers, fn($h) => !str_starts_with($h, 'To: ') && !str_starts_with($h, 'Subject: ')));
            if ($bcc) $hdr[] = 'Bcc: ' . implode(', ', $bcc);
            $err = @mail($to ? implode(', ', $to) : $from, mimeHeader($subject), $body, implode("\r\n", $hdr), '-f' . $from) ? '' : 'PHP mail() failed. Add SMTP settings under Email & notifications.';
        } else $err = smtpSend($host, (int)$S['smtpPort'], (string)$S['smtpSecure'], (string)$S['smtpUser'], decryptStr((string)$S['smtpPassEnc']), $S['smtpVerify'] === '1', $from, $all, implode("\r\n", $headers) . "\r\n\r\n" . $body);
    }
    db()->prepare('INSERT INTO mail_log(ts,kind,to_list,subject,status,error) VALUES(?,?,?,?,?,?)')->execute([now(), $kind, implode(', ', array_slice($all, 0, 100)), mb_substr($subject, 0, 300), $err === '' ? 'sent' : 'failed', mb_substr($err, 0, 500)]);
    db()->exec('DELETE FROM mail_log WHERE id NOT IN (SELECT id FROM mail_log ORDER BY id DESC LIMIT 3000)');
    return $err;
}
/** Minimal SMTP client: STARTTLS (587) or implicit TLS (465), AUTH LOGIN, no libraries. */
function smtpSend(string $host, int $port, string $secure, string $user, string $pass, bool $verify, string $from, array $rcpts, string $data): string {
    $ctx = stream_context_create(['ssl' => ['verify_peer' => $verify, 'verify_peer_name' => $verify, 'allow_self_signed' => !$verify, 'SNI_enabled' => true, 'peer_name' => $host]]);
    $sock = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$sock) return "Cannot connect to $host:$port ($errstr)";
    stream_set_timeout($sock, 20);
    $read = function () use ($sock): string { $r = ''; while (($l = fgets($sock, 2048)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $r; };
    $cmd = function (string $c, array $okc, string $label = '') use ($sock, $read): string {
        if ($c !== '') fwrite($sock, $c . "\r\n"); $r = $read();
        if (!in_array(substr($r, 0, 3), $okc, true)) throw new RuntimeException(($label ?: (strtok($c, ' ') ?: 'Connect')) . ' failed: ' . trim($r));
        return $r;
    };
    try {
        $cmd('', ['220'], 'Connect');
        $ehlo = 'EHLO ' . (preg_replace('/[^A-Za-z0-9.\-]/', '', (string)($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost');
        $cap = $cmd($ehlo, ['250']);
        if ($secure === 'tls') {
            if (stripos($cap, 'STARTTLS') === false) throw new RuntimeException('Server does not offer STARTTLS');
            $cmd('STARTTLS', ['220']);
            if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0))) throw new RuntimeException('TLS negotiation failed');
            $cmd($ehlo, ['250']);
        }
        if ($user !== '') { $cmd('AUTH LOGIN', ['334']); $cmd(base64_encode($user), ['334'], 'Authentication (user name)'); $cmd(base64_encode($pass), ['235'], 'Authentication (password)'); }
        $cmd("MAIL FROM:<$from>", ['250']);
        foreach ($rcpts as $r) $cmd("RCPT TO:<$r>", ['250', '251']);
        $cmd('DATA', ['354']);
        $cmd(preg_replace('/^\./m', '..', $data) . "\r\n.", ['250'], 'Message delivery');
        @fwrite($sock, "QUIT\r\n"); fclose($sock); return '';
    } catch (Throwable $e) { @fclose($sock); return $e->getMessage(); }
}
/** In-app notice for each user, plus one e-mail (BCC) to those who want e-mail notices. */
function notifyUsers(array $users, string $text, string $link, string $subject = '', array $rows = [], string $kind = 'notice'): void {
    $me = $GLOBALS['ME'] ?? null; $emails = [];
    foreach ($users as $u) {
        if (!$u || $u['disabled'] || ($me && $u['id'] === $me['id'])) continue;
        db()->prepare('INSERT INTO notifications(user_id,text,link,ts) VALUES(?,?,?,?)')->execute([$u['id'], mb_substr($text, 0, 500), $link, now()]);
        if ($u['email_notices'] && filter_var($u['email'], FILTER_VALIDATE_EMAIL)) $emails[] = strtolower($u['email']);
    }
    $emails = array_values(array_unique($emails));
    if (!$emails || !mailReady()) return;
    $url = appBaseUrl() . ($link !== '' ? '#' . $link : '');
    $subject = $subject ?: 'Muster: ' . mb_substr($text, 0, 90);
    try { sendMail(count($emails) === 1 ? $emails : [], count($emails) === 1 ? [] : $emails, $subject, $text . "\n\nOpen Muster: $url", mailHtml($subject, htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), $rows, $url, 'Open in Muster'), $kind); }
    catch (Throwable $e) { error_log('[Muster] mail: ' . $e->getMessage()); }
}
function sendAccountEmail(array $u, string $kind): string {
    if (!mailReady()) return 'E-mail is not set up yet.';
    if (!filter_var($u['email'], FILTER_VALIDATE_EMAIL)) return 'This user has no valid e-mail address.';
    $invite = $kind === 'invite'; $t = makeToken($u['id'], $invite ? 'invite' : 'reset', $invite ? 72 * 3600 : 3600);
    $url = appBaseUrl() . '?reset=' . $t;
    $title = $invite ? 'You have been invited to Muster' : 'Reset your Muster password';
    $intro = $invite ? 'An administrator created a Muster account for you. Choose your password to sign in. This link works for 72 hours.' : 'Someone asked to reset the password for your Muster account. If it was you, choose a new password. This link works for 1 hour. If it was not you, ignore this e-mail.';
    return sendMail([strtolower($u['email'])], [], $title, "$intro\n\n$url\n\nUser name: {$u['username']}", mailHtml($title, htmlspecialchars($intro, ENT_QUOTES, 'UTF-8'), [['User name', $u['username']]], $url, $invite ? 'Set my password' : 'Choose a new password'), $kind);
}

// ─────────────────────────────────────────── project state
function decodeState(array $p): array { $s = json_decode($p['state'], true); return is_array($s) ? $s : []; }
function cleanState(mixed $st): array {
    if (!is_array($st)) fail('Invalid project data.');
    $out = [];
    foreach (['custom', 'outcomes', 'lessons', 'ivs', 'signoffs'] as $k) $out[$k] = $st[$k] ?? ($k === 'custom' ? null : []);
    if ($out['custom'] !== null && !is_array($out['custom'])) $out['custom'] = null;
    foreach (['outcomes', 'lessons', 'ivs'] as $k) if (!is_array($out[$k]) || !array_is_list($out[$k])) $out[$k] = [];
    if (!is_array($out['signoffs'])) $out['signoffs'] = [];
    if (strlen(json_encode($out)) > 1500000) fail('Project data is too large.');
    return $out;
}
function projectOut(array $p, string $uid): array {
    $st = decodeState($p);
    $q = db()->prepare('SELECT skill,ans,k,c FROM quiz_results WHERE user_id=? AND project_id=?'); $q->execute([$uid, $p['id']]);
    $quiz = []; foreach ($q as $r) $quiz[$r['skill']] = ['ans' => $r['ans'] === null ? null : (int)$r['ans'], 'k' => (int)$r['k'], 'c' => (int)$r['c']];
    $q = db()->prepare('SELECT lesson_id,score FROM lesson_done WHERE user_id=? AND project_id=?'); $q->execute([$uid, $p['id']]);
    $done = []; foreach ($q as $r) $done[$r['lesson_id']] = (int)$r['score'];
    $d = db()->prepare('SELECT * FROM docs WHERE project_id=? ORDER BY created_at'); $d->execute([$p['id']]);
    $assets = []; foreach ($d->fetchAll() as $r) if (canViewDoc($r)) $assets[] = docOut($r);
    $c = db()->prepare('SELECT lesson_id, COUNT(*) n FROM lesson_done WHERE project_id=? GROUP BY lesson_id'); $c->execute([$p['id']]); $cnt = [];
    foreach ($c as $r) $cnt[$r['lesson_id']] = (int)$r['n'];
    $lessons = $st['lessons'] ?? [];
    foreach ($lessons as &$l) if (is_array($l)) $l['completions'] = (int)($l['completions'] ?? 0) + ($cnt[$l['id'] ?? ''] ?? 0);
    unset($l);
    $m = db()->prepare('SELECT user_id FROM members WHERE project_id=?'); $m->execute([$p['id']]);
    return ['id' => $p['id'], 'clientId' => $p['client_id'], 'name' => $p['name'], 'tpl' => $p['tpl'], 'version' => (int)$p['version'],
        'custom' => $st['custom'] ?? null, 'outcomes' => $st['outcomes'] ?? [], 'lessons' => $lessons, 'ivs' => $st['ivs'] ?? [], 'signoffs' => (object)($st['signoffs'] ?? []),
        'quiz' => (object)$quiz, 'done' => (object)$done, 'assets' => $assets, 'members' => $m->fetchAll(PDO::FETCH_COLUMN)];
}
function visibleProjects(array $u): array {
    if (isAdmin($u)) return db()->query('SELECT * FROM projects ORDER BY created_at')->fetchAll();
    $s = db()->prepare('SELECT p.* FROM projects p JOIN members m ON m.project_id=p.id WHERE m.user_id=? ORDER BY p.created_at'); $s->execute([$u['id']]); return $s->fetchAll();
}
function insertDocMeta(string $pid, array $a, string $owner, bool $sample): array {
    $id = newId('d'); $t = now();
    db()->prepare('INSERT INTO docs(id,project_id,name,kind,size,skills,owner_id,visibility,notes,expert,sample,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id, $pid, cleanFileName(cleanStr($a['name'] ?? 'Untitled', 180)), cleanStr($a['kind'] ?? 'File', 30), (int)round(((float)($a['size'] ?? 0)) * 1048576), json_encode(cleanSkills($a['skills'] ?? [])),
            $owner, 'project', json_encode(array_slice(array_map(fn($n) => ['q' => cleanStr($n['q'] ?? '', 300), 'a' => cleanStr($n['a'] ?? '', 4000, true)], is_array($a['notes'] ?? null) ? $a['notes'] : []), 0, 10)),
            cleanStr($a['expert'] ?? '', 120), $sample ? 1 : 0, $t, $t]);
    return ['old' => (string)($a['id'] ?? ''), 'new' => $id];
}

// ─────────────────────────────────────────── API
function api(string $action): never {
    $isUpload = $action === 'upload';
    $body = $isUpload ? $_POST : (json_decode((string)file_get_contents('php://input'), true) ?: []);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required.', 405);
    $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($isUpload && $len > 0 && !$_POST && !$_FILES) fail('The upload is larger than this server accepts (post_max_size ' . ini_get('post_max_size') . '). Send fewer or smaller files.', 413);
    if (!csrfOk()) fail('Your session expired. Reload the page.', 419);
    $d = db(); $hasUsers = (int)$d->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;

    // ── public actions
    switch ($action) {
        case 'status':
            $u = currentUser();
            ok(['setup' => !$hasUsers, 'signedIn' => (bool)$u, 'csrf' => csrfToken(), 'mailReady' => mailReady()]);
        case 'setup':
            if ($hasUsers) fail('Setup is already complete.');
            $name = cleanStr($body['name'] ?? '', 100); $email = cleanEmails($body['email'] ?? '')[0] ?? ''; $un = cleanStr($body['username'] ?? '', 60); $pw = (string)($body['password'] ?? '');
            if ($name === '' || !preg_match('/^[A-Za-z0-9._@\-]{3,60}$/', $un)) fail('Enter your name and a user name of 3 or more letters, numbers, dots or dashes.');
            if ($e = passwordProblem($pw)) fail($e);
            $id = newId('u'); $d->prepare('INSERT INTO users(id,username,name,email,role,pw_hash,created_at,last_login) VALUES(?,?,?,?,?,?,?,?)')->execute([$id, $un, $name, $email, 'admin', hashPw($pw), now(), now()]);
            session_regenerate_id(true); $_SESSION['uid'] = $id; $GLOBALS['ME'] = fetchUser($id); audit('SETUP', 'First administrator created');
            ok(['csrf' => csrfToken()]);
        case 'login':
            $un = cleanStr($body['username'] ?? '', 254); $pw = (string)($body['password'] ?? '');
            if (rateLimited('login:' . clientIp(), 20, 900)) fail('Too many sign-in attempts. Wait 15 minutes and try again.', 429);
            $s = $d->prepare('SELECT * FROM users WHERE username=? COLLATE NOCASE OR (email<>\'\' AND email=? COLLATE NOCASE) LIMIT 1'); $s->execute([$un, $un]); $u = $s->fetch();
            if ($u && (int)$u['lock_until'] > now()) fail('This account is locked for a few minutes after several failed sign-ins.', 423);
            if (!$u || $u['disabled'] || $u['pw_hash'] === '' || !password_verify($pw, $u['pw_hash'])) {
                if ($u) { $f = (int)$u['failed'] + 1; $d->prepare('UPDATE users SET failed=?, lock_until=? WHERE id=?')->execute([$f >= 8 ? 0 : $f, $f >= 8 ? now() + 900 : 0, $u['id']]); }
                $GLOBALS['ME'] = null; audit('LOGIN_FAILED', $un); fail('The user name or password is not correct.', 401);
            }
            if (password_needs_rehash($u['pw_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT)) $d->prepare('UPDATE users SET pw_hash=? WHERE id=?')->execute([hashPw($pw), $u['id']]);
            $d->prepare('UPDATE users SET failed=0, lock_until=0, last_login=? WHERE id=?')->execute([now(), $u['id']]);
            session_regenerate_id(true); $_SESSION['uid'] = $u['id']; unset($_SESSION['csrf']); $GLOBALS['ME'] = $u; audit('LOGIN', 'Signed in');
            ok(['csrf' => csrfToken()]);
        case 'forgot':
            $em = cleanStr($body['username'] ?? '', 254);
            if (!rateLimited('forgot:' . clientIp(), 5, 900)) {
                $s = $d->prepare('SELECT * FROM users WHERE (username=? COLLATE NOCASE OR email=? COLLATE NOCASE) AND disabled=0 LIMIT 1'); $s->execute([$em, $em]);
                if ($u = $s->fetch()) { $GLOBALS['ME'] = null; sendAccountEmail($u, 'reset'); }
            }
            ok(['message' => mailReady() ? 'If that account exists, a reset link is on its way. Check your e-mail.' : 'E-mail is not set up on this server. Ask your administrator to reset your password.']);
        case 'reset':
            $t = (string)($body['token'] ?? ''); $pw = (string)($body['password'] ?? '');
            $s = $d->prepare('SELECT * FROM tokens WHERE token_hash=? AND used=0 AND expires_at>?'); $s->execute([hash('sha256', $t), now()]); $tok = $s->fetch();
            if (!$tok) fail('This link has expired or was already used. Ask for a new one.');
            if ($e = passwordProblem($pw)) fail($e);
            $d->prepare('UPDATE users SET pw_hash=?, failed=0, lock_until=0 WHERE id=?')->execute([hashPw($pw), $tok['user_id']]);
            $d->prepare('UPDATE tokens SET used=1 WHERE token_hash=?')->execute([$tok['token_hash']]);
            $GLOBALS['ME'] = fetchUser($tok['user_id']); audit('PASSWORD_SET', $tok['kind']);
            ok(['message' => 'Your password is set. You can sign in now.']);
    }

    // ── signed-in actions
    $ME = currentUser(); if (!$ME) fail('Please sign in.', 401);
    $GLOBALS['ME'] = $ME;
    switch ($action) {
        case 'logout': audit('LOGOUT'); $_SESSION = []; session_regenerate_id(true); ok();
        case 'bootstrap':
            $projects = array_map(fn($p) => projectOut($p, $ME['id']), visibleProjects($ME));
            $cids = array_unique(array_column($projects, 'clientId'));
            $clients = isAdmin() ? $d->query('SELECT id,name FROM clients ORDER BY created_at')->fetchAll()
                : array_values(array_filter($d->query('SELECT id,name FROM clients ORDER BY created_at')->fetchAll(), fn($c) => in_array($c['id'], $cids, true)));
            $sw = $d->prepare('SELECT d.* FROM docs d JOIN doc_shares s ON s.doc_id=d.id WHERE s.user_id=? ORDER BY d.updated_at DESC'); $sw->execute([$ME['id']]);
            $shared = array_map('docOut', $sw->fetchAll());
            $pids = array_column($projects, 'id'); $shared = array_values(array_filter($shared, fn($x) => !in_array($x['projectId'], $pids, true)));
            $S = settings();
            $n = $d->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0'); $n->execute([$ME['id']]);
            ok(['me' => publicUser($ME), 'csrf' => csrfToken(), 'clients' => $clients, 'projects' => $projects, 'sharedWithMe' => $shared, 'unread' => (int)$n->fetchColumn(),
                'settings' => ['sso' => $S['sso'], 'il' => $S['il'], 'mfa' => $S['mfa'] === '1', 'mobile' => $S['mobile'] === '1', 'maxUploadMB' => (int)$S['maxUploadMB'], 'linkMaxDays' => (int)$S['linkMaxDays'],
                    'mailReady' => mailReady(), 'dataDir' => isAdmin() ? dataDir() : '', 'version' => APP_VERSION]]);
        case 'directory':
            $pid = cleanStr($body['projectId'] ?? '', 40);
            $rows = isLeader() ? $d->query("SELECT * FROM users WHERE disabled=0 ORDER BY name")->fetchAll() : ($pid && isMember($pid) ? projectMembers($pid) : []);
            ok(['users' => array_map(fn($u) => ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role'], 'email' => isLeader() ? $u['email'] : ''], $rows)]);
        case 'saveProject':
            $p = loadProject($body['id'] ?? '', true);
            if ((int)($body['version'] ?? 0) !== (int)$p['version']) jsonOut(['ok' => false, 'error' => 'Someone else changed this project. Your view has been refreshed.', 'conflict' => true, 'project' => projectOut($p, $ME['id'])], 409);
            $old = decodeState($p); $new = cleanState($body['state'] ?? null);
            $base = []; foreach ($old['lessons'] ?? [] as $l) $base[$l['id'] ?? ''] = (int)($l['completions'] ?? 0);
            foreach ($new['lessons'] as &$l) { if (is_array($l)) $l['completions'] = $base[$l['id'] ?? ''] ?? 0; } unset($l);
            $d->prepare('UPDATE projects SET state=?, version=version+1, updated_at=?, updated_by=? WHERE id=?')->execute([json_encode($new, JSON_UNESCAPED_UNICODE), now(), $ME['name'], $p['id']]);
            projectEvents($p, $old, $new);
            ok(['version' => (int)$p['version'] + 1]);
        case 'saveQuiz':
            $p = loadProject($body['projectId'] ?? ''); $t = now();
            foreach ((array)($body['results'] ?? []) as $skill => $r) {
                $skill = cleanStr($skill, 40); if ($skill === '' || !is_array($r)) continue;
                $d->prepare('INSERT INTO quiz_results(user_id,project_id,skill,ans,k,c,ts) VALUES(?,?,?,?,?,?,?) ON CONFLICT(user_id,project_id,skill) DO UPDATE SET ans=excluded.ans,k=excluded.k,c=excluded.c,ts=excluded.ts')
                    ->execute([$ME['id'], $p['id'], $skill, isset($r['ans']) && $r['ans'] !== null ? (int)$r['ans'] : null, max(0, min(100, (int)($r['k'] ?? 0))), max(0, min(100, (int)($r['c'] ?? 0))), $t]);
            }
            if (!empty($body['lessonId'])) {
                $lid = cleanStr($body['lessonId'], 40);
                $d->prepare('INSERT INTO lesson_done(user_id,project_id,lesson_id,score,ts) VALUES(?,?,?,?,?) ON CONFLICT(user_id,project_id,lesson_id) DO UPDATE SET score=excluded.score, ts=excluded.ts')
                    ->execute([$ME['id'], $p['id'], $lid, max(0, min(100, (int)($body['score'] ?? 0))), $t]);
                audit('LESSON_COMPLETED', $p['name'] . ' · ' . $lid);
            } else audit('CHECK_COMPLETED', $p['name']);
            ok();
        case 'setPref':
            if (array_key_exists('toured', $body)) $d->prepare('UPDATE users SET toured=? WHERE id=?')->execute([$body['toured'] ? 1 : 0, $ME['id']]);
            if (isset($body['theme']) && is_array($body['theme'])) {
                $mode = in_array($body['theme']['mode'] ?? '', ['light', 'dark', 'system'], true) ? $body['theme']['mode'] : 'light';
                $pal = in_array($body['theme']['palette'] ?? '', ['classic', 'ocean', 'forest', 'plum', 'sunrise', 'slate'], true) ? $body['theme']['palette'] : 'classic';
                $d->prepare('UPDATE users SET theme=? WHERE id=?')->execute([json_encode(['mode' => $mode, 'palette' => $pal]), $ME['id']]);
            }
            ok();
        case 'account':
            $name = cleanStr($body['name'] ?? $ME['name'], 100); $em = trim((string)($body['email'] ?? ''));
            if ($name === '') fail('Enter your name.');
            if ($em !== '' && !cleanEmails($em)) fail('Enter a valid e-mail address.');
            $d->prepare('UPDATE users SET name=?, email=?, email_notices=? WHERE id=?')->execute([$name, cleanEmails($em)[0] ?? '', !empty($body['emailNotices']) ? 1 : 0, $ME['id']]);
            if (!empty($body['newPassword'])) {
                if (!password_verify((string)($body['currentPassword'] ?? ''), $ME['pw_hash'])) fail('Your current password is not correct.');
                if ($e = passwordProblem((string)$body['newPassword'])) fail($e);
                $d->prepare('UPDATE users SET pw_hash=? WHERE id=?')->execute([hashPw((string)$body['newPassword']), $ME['id']]); audit('PASSWORD_CHANGED');
            }
            audit('ACCOUNT_UPDATED'); ok(['me' => publicUser(fetchUser($ME['id']))]);
        case 'notifications':
            $s = $d->prepare('SELECT id,text,link,is_read,ts FROM notifications WHERE user_id=? ORDER BY id DESC LIMIT 50'); $s->execute([$ME['id']]);
            ok(['items' => array_map(fn($r) => ['id' => (int)$r['id'], 'text' => $r['text'], 'link' => $r['link'], 'read' => (bool)$r['is_read'], 'at' => iso((int)$r['ts'])], $s->fetchAll())]);
        case 'readNotifications':
            $d->prepare('UPDATE notifications SET is_read=1 WHERE user_id=?')->execute([$ME['id']]); ok();

        // ── documents
        case 'docs':
            $p = loadProject($body['projectId'] ?? ''); $s = $d->prepare('SELECT * FROM docs WHERE project_id=? ORDER BY created_at'); $s->execute([$p['id']]);
            ok(['docs' => array_values(array_map('docOut', array_filter($s->fetchAll(), 'canViewDoc')))]);
        case 'upload':
            $p = loadProject($body['projectId'] ?? ''); $max = (int)settings()['maxUploadMB'] * 1048576;
            $skills = cleanSkills(explode(',', (string)($body['skills'] ?? ''))); $vis = ($body['visibility'] ?? '') === 'private' ? 'private' : 'project';
            $replace = cleanStr($body['replaceId'] ?? '', 40); $target = $replace ? loadDoc($replace, true) : null;
            if ($target && $target['project_id'] !== $p['id']) fail('Document belongs to another project.');
            $files = $_FILES['files'] ?? null; if (!$files || !is_array($files['name'])) fail('Choose one or more files.');
            $made = []; $errors = [];
            foreach ($files['name'] as $i => $raw) {
                $name = cleanFileName((string)$raw);
                if ((int)$files['error'][$i] !== UPLOAD_ERR_OK) { $errors[] = "$name: upload failed (code {$files['error'][$i]}; the file may exceed the server limit)."; continue; }
                if (blockedName($name)) { $errors[] = "$name: this file type is not allowed."; continue; }
                if ((int)$files['size'][$i] > $max) { $errors[] = "$name: larger than " . settings()['maxUploadMB'] . ' MB.'; continue; }
                $key = bin2hex(random_bytes(20)); if (!move_uploaded_file($files['tmp_name'][$i], storePath($key))) { $errors[] = "$name: could not be stored."; continue; }
                @chmod(storePath($key), 0600);
                $mime = (function_exists('finfo_open') ? (new finfo(FILEINFO_MIME_TYPE))->file(storePath($key)) : '') ?: 'application/octet-stream';
                $size = (int)$files['size'][$i]; $t = now();
                if ($target) {
                    $v = (int)$target['version'] + ($target['storage'] ? 1 : 0);
                    $d->prepare('UPDATE docs SET name=?, kind=?, size=?, mime=?, storage=?, version=?, sample=0, updated_at=? WHERE id=?')->execute([$name, kindOf($name), $size, $mime, $key, $v, $t, $target['id']]);
                    $d->prepare('INSERT INTO doc_versions(doc_id,version,name,storage,size,mime,uploaded_by,ts) VALUES(?,?,?,?,?,?,?,?)')->execute([$target['id'], $v, $name, $key, $size, $mime, $ME['id'], $t]);
                    audit('DOC_VERSION', "$name v$v"); $made[] = $target['id'];
                    notifyUsers(docAudience($target), "{$ME['name']} uploaded version $v of “{$name}”", 'documents/' . $p['id'] . '/' . $target['id'], '', [['Project', $p['name']], ['Document', $name]], 'upload');
                    break;
                }
                $id = newId('d');
                $d->prepare('INSERT INTO docs(id,project_id,name,kind,size,mime,skills,owner_id,visibility,storage,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id, $p['id'], $name, kindOf($name), $size, $mime, json_encode($skills), $ME['id'], $vis, $key, $t, $t]);
                $d->prepare('INSERT INTO doc_versions(doc_id,version,name,storage,size,mime,uploaded_by,ts) VALUES(?,?,?,?,?,?,?,?)')->execute([$id, 1, $name, $key, $size, $mime, $ME['id'], $t]);
                audit('DOC_UPLOADED', "$name → {$p['name']}"); $made[] = $id;
            }
            $newOnes = $target ? [] : $made;
            if ($newOnes && $vis === 'project' && settings()['notifyUploads'] === '1') {
                $names = array_map(fn($i) => docRow($i)['name'], $newOnes);
                notifyUsers(projectMembers($p['id']), $ME['name'] . ' added ' . (count($names) === 1 ? '“' . $names[0] . '”' : count($names) . ' documents') . ' to ' . $p['name'], 'documents/' . $p['id'] . (count($newOnes) === 1 ? '/' . $newOnes[0] : ''), '', [['Project', $p['name']], ['Documents', implode("\n", $names)]], 'upload');
            }
            ok(['ids' => $made, 'errors' => $errors]);
        case 'docUpdate':
            $doc = loadDoc($body['id'] ?? '', true); $sets = []; $vals = [];
            if (isset($body['name'])) { $n = cleanFileName(cleanStr($body['name'], 180)); if (blockedName($n)) fail('That file name is not allowed.'); $sets[] = 'name=?'; $vals[] = $n; }
            if (isset($body['skills'])) { $sets[] = 'skills=?'; $vals[] = json_encode(cleanSkills($body['skills'])); }
            if (isset($body['visibility'])) { $sets[] = 'visibility=?'; $vals[] = $body['visibility'] === 'private' ? 'private' : 'project'; }
            if ($sets) { $vals[] = now(); $vals[] = $doc['id']; $d->prepare('UPDATE docs SET ' . implode(',', $sets) . ', updated_at=? WHERE id=?')->execute($vals); audit('DOC_UPDATED', $doc['name']); }
            ok(['doc' => docOut(docRow($doc['id']))]);
        case 'docDelete':
            $doc = loadDoc($body['id'] ?? '', true);
            if (!(isAdmin() || $doc['owner_id'] === $ME['id'] || (isLeader() && isMember($doc['project_id'])))) fail('Only the owner or a project leader can delete this document.', 403);
            $s = $d->prepare('SELECT storage FROM doc_versions WHERE doc_id=?'); $s->execute([$doc['id']]);
            foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $k) @unlink(storePath($k));
            $d->prepare('DELETE FROM docs WHERE id=?')->execute([$doc['id']]); audit('DOC_DELETED', $doc['name']); ok();
        case 'docDetail':
            $doc = loadDoc($body['id'] ?? '');
            $v = $d->prepare('SELECT id,version,name,size,uploaded_by,ts FROM doc_versions WHERE doc_id=? ORDER BY version DESC'); $v->execute([$doc['id']]);
            $sh = $d->prepare('SELECT s.user_id,s.perm,s.ts,u.name,u.email FROM doc_shares s JOIN users u ON u.id=s.user_id WHERE s.doc_id=? ORDER BY u.name'); $sh->execute([$doc['id']]);
            $ln = $d->prepare('SELECT id,expires_at,pw_hash,max_dl,downloads,revoked,note,sent_to,created_by,created_at FROM links WHERE doc_id=? ORDER BY created_at DESC'); $ln->execute([$doc['id']]);
            $cm = $d->prepare('SELECT id,user_id,body,ts FROM comments WHERE doc_id=? ORDER BY ts'); $cm->execute([$doc['id']]);
            ok(['doc' => docOut($doc), 'versions' => array_map(fn($r) => ['id' => (int)$r['id'], 'version' => (int)$r['version'], 'name' => $r['name'], 'size' => (int)$r['size'], 'by' => userNameOf($r['uploaded_by']), 'at' => iso((int)$r['ts'])], $v->fetchAll()),
                'shares' => array_map(fn($r) => ['userId' => $r['user_id'], 'name' => $r['name'], 'email' => isLeader() ? $r['email'] : '', 'perm' => $r['perm'], 'at' => iso((int)$r['ts'])], $sh->fetchAll()),
                'links' => canEditDoc($doc) ? array_map(fn($r) => ['id' => $r['id'], 'expires' => iso((int)$r['expires_at']), 'password' => $r['pw_hash'] !== '', 'maxDl' => (int)$r['max_dl'], 'downloads' => (int)$r['downloads'],
                    'status' => $r['revoked'] ? 'Revoked' : ((int)$r['expires_at'] < now() ? 'Expired' : ((int)$r['max_dl'] && (int)$r['downloads'] >= (int)$r['max_dl'] ? 'Used up' : 'Active')),
                    'note' => $r['note'], 'sentTo' => $r['sent_to'], 'by' => userNameOf($r['created_by']), 'at' => iso((int)$r['created_at'])], $ln->fetchAll()) : [],
                'comments' => array_map(fn($r) => ['id' => $r['id'], 'by' => userNameOf($r['user_id']), 'body' => $r['body'], 'at' => iso((int)$r['ts'])], $cm->fetchAll())]);
        case 'shareAdd':
            $doc = loadDoc($body['id'] ?? '', true); $perm = ($body['perm'] ?? '') === 'edit' ? 'edit' : 'view'; $added = [];
            foreach ((array)($body['userIds'] ?? []) as $uid) {
                $u = fetchUser(cleanStr($uid, 40)); if (!$u || $u['disabled'] || $u['id'] === $doc['owner_id']) continue;
                $d->prepare('INSERT INTO doc_shares(doc_id,user_id,perm,by_id,ts) VALUES(?,?,?,?,?) ON CONFLICT(doc_id,user_id) DO UPDATE SET perm=excluded.perm, by_id=excluded.by_id, ts=excluded.ts')->execute([$doc['id'], $u['id'], $perm, $ME['id'], now()]);
                $added[] = $u; audit('DOC_SHARED', "{$doc['name']} → {$u['name']} ($perm)");
            }
            $msg = cleanStr($body['message'] ?? '', 1000, true); $p = projectRow($doc['project_id']);
            if ($added) notifyUsers($added, "{$ME['name']} shared “{$doc['name']}” with you" . ($perm === 'edit' ? ' (can edit)' : ''), 'documents/' . $doc['project_id'] . '/' . $doc['id'],
                "{$ME['name']} shared a document with you", array_filter([['Document', $doc['name']], ['Project', $p['name'] ?? ''], ['Access', $perm === 'edit' ? 'Can view and edit' : 'Can view'], $msg !== '' ? ['Message', $msg] : null]), 'share');
            ok(['added' => count($added)]);
        case 'shareRemove':
            $doc = loadDoc($body['id'] ?? '', true); $uid = cleanStr($body['userId'] ?? '', 40);
            $d->prepare('DELETE FROM doc_shares WHERE doc_id=? AND user_id=?')->execute([$doc['id'], $uid]); audit('DOC_UNSHARED', $doc['name'] . ' · ' . userNameOf($uid)); ok();
        case 'linkCreate':
            $doc = loadDoc($body['id'] ?? '', true); if (!$doc['storage']) fail('This is a sample record with no file attached. Upload a file first.');
            $days = max(1, min((int)settings()['linkMaxDays'], (int)($body['days'] ?? 7))); $pw = (string)($body['password'] ?? '');
            if ($pw !== '' && mb_strlen($pw) < 6) fail('Use a link password of at least 6 characters.');
            $emails = cleanEmails($body['emails'] ?? ''); $note = cleanStr($body['note'] ?? '', 500, true);
            $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '='); $id = newId('l');
            $d->prepare('INSERT INTO links(id,doc_id,token_hash,expires_at,pw_hash,max_dl,note,sent_to,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $doc['id'], hash('sha256', $token), now() + $days * 86400, $pw !== '' ? hashPw($pw) : '', max(0, min(1000, (int)($body['maxDl'] ?? 0))), $note, implode(', ', $emails), $ME['id'], now()]);
            $url = appBaseUrl() . '?s=' . $token; audit('LINK_CREATED', "{$doc['name']} · {$days} days" . ($emails ? ' · sent to ' . implode(', ', $emails) : ''));
            $mailErr = '';
            if ($emails) {
                if (!mailReady()) $mailErr = 'Link created, but e-mail is not set up, so it was not sent. Copy the link instead.';
                else {
                    $intro = htmlspecialchars("{$ME['name']} shared a document with you through Muster.", ENT_QUOTES, 'UTF-8') . ($note !== '' ? '<p style="margin:10px 0 0;padding:10px;background:#f6f7f9;border-radius:8px">“' . nl2br(htmlspecialchars($note, ENT_QUOTES, 'UTF-8')) . '”</p>' : '');
                    $rows = [['Document', $doc['name']], ['Link expires', date('M j, Y', now() + $days * 86400)]]; if ($pw !== '') $rows[] = ['Password', 'Required. The sender will give it to you separately.'];
                    $mailErr = sendMail([], $emails, "{$ME['name']} shared “{$doc['name']}” with you", "{$ME['name']} shared “{$doc['name']}” with you.\n" . ($note ? "\n$note\n" : '') . "\nOpen: $url\nExpires: " . date('M j, Y', now() + $days * 86400), mailHtml('A document was shared with you', $intro, $rows, $url, 'Open the document'), 'link');
                    if ($mailErr !== '') $mailErr = 'Link created, but the e-mail could not be sent: ' . $mailErr;
                }
            }
            ok(['url' => $url, 'mailError' => $mailErr]);
        case 'linkRevoke':
            $s = $d->prepare('SELECT * FROM links WHERE id=?'); $s->execute([cleanStr($body['linkId'] ?? '', 40)]); $l = $s->fetch(); if (!$l) fail('Link not found.', 404);
            $doc = loadDoc($l['doc_id'], true); $d->prepare('UPDATE links SET revoked=1 WHERE id=?')->execute([$l['id']]); audit('LINK_REVOKED', $doc['name']); ok();
        case 'commentAdd':
            $doc = loadDoc($body['id'] ?? ''); $txt = cleanStr($body['body'] ?? '', 2000, true); if ($txt === '') fail('Write a comment first.');
            $d->prepare('INSERT INTO comments(id,doc_id,user_id,body,ts) VALUES(?,?,?,?,?)')->execute([newId('c'), $doc['id'], $ME['id'], $txt, now()]); audit('COMMENT_ADDED', $doc['name']);
            $aud = array_filter(array_merge([fetchUser($doc['owner_id'])], docAudience($doc, true)));
            notifyUsers($aud, "{$ME['name']} commented on “{$doc['name']}”: " . mb_substr($txt, 0, 140), 'documents/' . $doc['project_id'] . '/' . $doc['id'], '', [['Document', $doc['name']], ['Comment', $txt]], 'comment');
            ok();
        case 'interviewSave':
            $p = loadProject($body['projectId'] ?? '', true);
            $r = insertDocMeta($p['id'], ['name' => 'Interview: ' . cleanStr($body['skillName'] ?? 'skill', 80), 'kind' => 'SME interview', 'skills' => [$body['skill'] ?? ''], 'notes' => $body['notes'] ?? [], 'expert' => $body['expert'] ?? ''], $ME['id'], false);
            audit('INTERVIEW_SAVED', $p['name']); ok(['id' => $r['new']]);

        // ── administration
        case 'users':
            if (!isLeader()) fail('Not allowed.', 403);
            $rows = $d->query('SELECT * FROM users ORDER BY disabled, name')->fetchAll(); $m = $d->query('SELECT project_id,user_id FROM members')->fetchAll(); $map = [];
            foreach ($m as $r) $map[$r['user_id']][] = $r['project_id'];
            ok(['users' => array_map(fn($u) => publicUser($u) + ['projects' => $map[$u['id']] ?? [], 'hasPassword' => $u['pw_hash'] !== ''], $rows), 'mailReady' => mailReady()]);
        case 'userSave':
            requireAdmin(); $id = cleanStr($body['id'] ?? '', 40); $u = $id ? fetchUser($id) : null; if ($id && !$u) fail('User not found.', 404);
            $name = cleanStr($body['name'] ?? '', 100); $email = cleanEmails($body['email'] ?? '')[0] ?? ''; $role = array_key_exists($body['role'] ?? '', ROLES) ? $body['role'] : 'learner';
            $un = cleanStr($body['username'] ?? ($u['username'] ?? ''), 60); $disabled = !empty($body['disabled']) ? 1 : 0;
            if ($name === '') fail('Enter a name.');
            if (!preg_match('/^[A-Za-z0-9._@\-]{3,60}$/', $un)) fail('User names need 3–60 letters, numbers, dots, dashes or @.');
            $dupe = $d->prepare('SELECT id FROM users WHERE username=? COLLATE NOCASE AND id<>?'); $dupe->execute([$un, $id]); if ($dupe->fetchColumn()) fail('That user name is taken.');
            if ($u && $u['id'] === $ME['id'] && ($role !== 'admin' || $disabled)) fail('You cannot remove your own administrator access.');
            if ($u && $u['role'] === 'admin' && ($role !== 'admin' || $disabled)) { $c = $d->prepare("SELECT COUNT(*) FROM users WHERE role='admin' AND disabled=0 AND id<>?"); $c->execute([$u['id']]); if (!(int)$c->fetchColumn()) fail('Keep at least one active administrator.'); }
            $temp = ''; $mailMsg = '';
            if (!$u) {
                $id = newId('u'); $invite = !empty($body['invite']) && $email !== '';
                if (!$invite || !mailReady()) $temp = tempPassword();
                $d->prepare('INSERT INTO users(id,username,name,email,role,pw_hash,disabled,created_at) VALUES(?,?,?,?,?,?,?,?)')->execute([$id, $un, $name, $email, $role, $temp !== '' ? hashPw($temp) : '', $disabled, now()]);
                audit('USER_CREATED', "$name ($role)");
                if ($invite) { $err = sendAccountEmail(fetchUser($id), 'invite'); $mailMsg = $err === '' ? "Invitation sent to $email." : "Invitation not sent: $err"; }
            } else {
                $d->prepare('UPDATE users SET username=?, name=?, email=?, role=?, disabled=? WHERE id=?')->execute([$un, $name, $email, $role, $disabled, $id]);
                if ($u['role'] !== $role) { audit('ROLE_CHANGED', "$name: {$u['role']} → $role"); notifyUsers([fetchUser($id)], "Your Muster role is now " . ROLES[$role] . '.', 'dashboard', 'Your Muster role changed', [['New role', ROLES[$role]], ['Changed by', $ME['name']]], 'account'); }
                if ($u['disabled'] != $disabled) audit($disabled ? 'USER_DISABLED' : 'USER_ENABLED', $name);
                audit('USER_UPDATED', $name);
            }
            if (isset($body['projects']) && is_array($body['projects'])) {
                $before = $d->prepare('SELECT project_id FROM members WHERE user_id=?'); $before->execute([$id]); $before = $before->fetchAll(PDO::FETCH_COLUMN);
                $want = array_values(array_filter(array_map(fn($x) => cleanStr($x, 40), $body['projects']), fn($x) => (bool)projectRow($x)));
                $d->prepare('DELETE FROM members WHERE user_id=?')->execute([$id]);
                foreach ($want as $pid) $d->prepare('INSERT OR IGNORE INTO members(project_id,user_id) VALUES(?,?)')->execute([$pid, $id]);
                $new = array_diff($want, $before);
                if ($new && $u) { $names = array_map(fn($x) => projectRow($x)['name'], $new); notifyUsers([fetchUser($id)], 'You were added to ' . implode(', ', $names) . '.', 'dashboard', 'You were added to a Muster project', [['Projects', implode("\n", $names)]], 'account'); }
                if ($new || array_diff($before, $want)) audit('MEMBERS_CHANGED', $name . ': ' . count($want) . ' projects');
            }
            ok(['id' => $id, 'tempPassword' => $temp, 'mailMessage' => $mailMsg]);
        case 'userResetPw':
            requireAdmin(); $u = fetchUser(cleanStr($body['id'] ?? '', 40)); if (!$u) fail('User not found.', 404);
            if (!empty($body['email'])) { $err = sendAccountEmail($u, 'reset'); if ($err) fail($err); audit('RESET_LINK_SENT', $u['name']); ok(['message' => "Reset link sent to {$u['email']}."]); }
            $temp = tempPassword(); $d->prepare('UPDATE users SET pw_hash=?, failed=0, lock_until=0 WHERE id=?')->execute([hashPw($temp), $u['id']]); audit('PASSWORD_RESET', $u['name']);
            ok(['tempPassword' => $temp]);
        case 'clientSave':
            requireAdmin(); $name = cleanStr($body['name'] ?? '', 120); if ($name === '') fail('Enter a client name.');
            $id = cleanStr($body['id'] ?? '', 40);
            if ($id !== '') {
                $s = $d->prepare('SELECT name FROM clients WHERE id=?'); $s->execute([$id]); $old = $s->fetchColumn(); if ($old === false) fail('Client not found.', 404);
                $d->prepare('UPDATE clients SET name=? WHERE id=?')->execute([$name, $id]); audit('CLIENT_RENAMED', "$old → $name"); ok(['id' => $id]);
            }
            $id = newId('c'); $d->prepare('INSERT INTO clients(id,name,created_at) VALUES(?,?,?)')->execute([$id, $name, now()]); audit('CLIENT_CREATED', $name); ok(['id' => $id]);
        case 'clientDelete':
            requireAdmin(); $id = cleanStr($body['id'] ?? '', 40);
            $keys = $d->prepare('SELECT v.storage FROM doc_versions v JOIN docs dd ON dd.id=v.doc_id JOIN projects p ON p.id=dd.project_id WHERE p.client_id=?'); $keys->execute([$id]);
            foreach ($keys->fetchAll(PDO::FETCH_COLUMN) as $k) @unlink(storePath($k));
            $s = $d->prepare('SELECT name FROM clients WHERE id=?'); $s->execute([$id]); $n = (string)$s->fetchColumn();
            $d->prepare('DELETE FROM clients WHERE id=?')->execute([$id]); audit('CLIENT_DELETED', $n); ok();
        case 'projectCreate':
            requireAdmin(); $cid = cleanStr($body['clientId'] ?? '', 40); $s = $d->prepare('SELECT 1 FROM clients WHERE id=?'); $s->execute([$cid]); if (!$s->fetchColumn()) fail('Choose a client.');
            $name = cleanStr($body['name'] ?? '', 120); $tpl = cleanStr($body['tpl'] ?? '', 30); if ($name === '' || !preg_match('/^[a-z]+$/', $tpl)) fail('Enter a project name and template.');
            $id = newId('p'); $st = cleanState($body['state'] ?? []);
            $d->beginTransaction();
            $d->prepare('INSERT INTO projects(id,client_id,name,tpl,state,created_at,updated_at,updated_by) VALUES(?,?,?,?,?,?,?,?)')->execute([$id, $cid, $name, $tpl, '{}', now(), now(), $ME['name']]);
            $map = []; foreach (array_slice((array)($body['assets'] ?? []), 0, 50) as $a) if (is_array($a)) { $r = insertDocMeta($id, $a, $ME['id'], true); $map[$r['old']] = $r['new']; }
            foreach ($st['lessons'] as &$l) if (isset($l['assets']) && is_array($l['assets'])) $l['assets'] = array_values(array_filter(array_map(fn($x) => $map[$x] ?? null, $l['assets'])));
            unset($l);
            $d->prepare('UPDATE projects SET state=? WHERE id=?')->execute([json_encode($st, JSON_UNESCAPED_UNICODE), $id]);
            $d->commit(); audit('PROJECT_CREATED', $name); ok(['id' => $id]);
        case 'projectUpdate':
            requireAdmin(); $p = loadProject($body['id'] ?? ''); $sets = []; $vals = []; $log = [];
            if (isset($body['name'])) { $n = cleanStr($body['name'], 120); if ($n === '') fail('Enter a project name.'); if ($n !== $p['name']) { $sets[] = 'name=?'; $vals[] = $n; $log[] = "renamed to $n"; } }
            if (isset($body['clientId']) && $body['clientId'] !== $p['client_id']) {
                $cid = cleanStr($body['clientId'], 40); $s = $d->prepare('SELECT name FROM clients WHERE id=?'); $s->execute([$cid]); $cn = $s->fetchColumn(); if ($cn === false) fail('Choose a client.');
                $sets[] = 'client_id=?'; $vals[] = $cid; $log[] = "moved to $cn";
            }
            if ($sets) { $vals[] = now(); $vals[] = $p['id']; $d->prepare('UPDATE projects SET ' . implode(',', $sets) . ', updated_at=? WHERE id=?')->execute($vals); audit('PROJECT_UPDATED', $p['name'] . ': ' . implode(', ', $log)); }
            ok();
        case 'projectDelete':
            requireAdmin(); $p = loadProject($body['id'] ?? '');
            $keys = $d->prepare('SELECT v.storage FROM doc_versions v JOIN docs dd ON dd.id=v.doc_id WHERE dd.project_id=?'); $keys->execute([$p['id']]);
            foreach ($keys->fetchAll(PDO::FETCH_COLUMN) as $k) @unlink(storePath($k));
            $d->prepare('DELETE FROM projects WHERE id=?')->execute([$p['id']]); audit('PROJECT_DELETED', $p['name']); ok();
        case 'membersSave':
            requireAdmin(); $p = loadProject($body['id'] ?? ''); $want = array_values(array_filter(array_map(fn($x) => cleanStr($x, 40), (array)($body['userIds'] ?? []))));
            $before = $d->prepare('SELECT user_id FROM members WHERE project_id=?'); $before->execute([$p['id']]); $before = $before->fetchAll(PDO::FETCH_COLUMN);
            $d->prepare('DELETE FROM members WHERE project_id=?')->execute([$p['id']]);
            foreach ($want as $uid) if (fetchUser($uid)) $d->prepare('INSERT OR IGNORE INTO members(project_id,user_id) VALUES(?,?)')->execute([$p['id'], $uid]);
            $added = array_map('fetchUser', array_diff($want, $before));
            if ($added) notifyUsers($added, "You were added to {$p['name']}.", 'dashboard', 'You were added to a Muster project', [['Project', $p['name']], ['Added by', $ME['name']]], 'account');
            audit('MEMBERS_CHANGED', $p['name'] . ': ' . count($want) . ' members'); ok();
        case 'settingsSave':
            requireAdmin();
            foreach (['sso' => 60, 'il' => 6, 'appUrl' => 300] as $k => $len) if (isset($body[$k])) setSetting($k, cleanStr($body[$k], $len));
            foreach (['mfa', 'mobile', 'notifyUploads', 'notifyLessons', 'notifyRemediation'] as $k) if (isset($body[$k])) setSetting($k, $body[$k] ? '1' : '0');
            if (isset($body['maxUploadMB'])) setSetting('maxUploadMB', (string)max(1, min(2048, (int)$body['maxUploadMB'])));
            if (isset($body['linkMaxDays'])) setSetting('linkMaxDays', (string)max(1, min(365, (int)$body['linkMaxDays'])));
            audit('SETTINGS_CHANGED'); ok();
        case 'mailGet':
            requireAdmin(); $S = settings(); $log = $d->query('SELECT ts,kind,to_list,subject,status,error FROM mail_log ORDER BY id DESC LIMIT 100')->fetchAll();
            ok(['mail' => ['mailEnabled' => $S['mailEnabled'] === '1', 'mailFrom' => $S['mailFrom'], 'mailFromName' => $S['mailFromName'], 'smtpHost' => $S['smtpHost'], 'smtpPort' => (int)$S['smtpPort'],
                'smtpSecure' => $S['smtpSecure'], 'smtpVerify' => $S['smtpVerify'] === '1', 'smtpUser' => $S['smtpUser'], 'smtpPassSet' => $S['smtpPassEnc'] !== '', 'appUrl' => $S['appUrl'], 'detectedUrl' => appBaseUrl(),
                'notifyUploads' => $S['notifyUploads'] === '1', 'notifyLessons' => $S['notifyLessons'] === '1', 'notifyRemediation' => $S['notifyRemediation'] === '1', 'ready' => mailReady()],
                'log' => array_map(fn($r) => ['at' => iso((int)$r['ts']), 'kind' => $r['kind'], 'to' => $r['to_list'], 'subject' => $r['subject'], 'status' => $r['status'], 'error' => $r['error']], $log)]);
        case 'mailSave':
            requireAdmin();
            setSetting('mailEnabled', !empty($body['mailEnabled']) ? '1' : '0');
            $from = trim((string)($body['mailFrom'] ?? '')); if ($from !== '' && !cleanEmails($from)) fail('Enter a valid From address.'); setSetting('mailFrom', cleanEmails($from)[0] ?? '');
            setSetting('mailFromName', headerSafe(cleanStr($body['mailFromName'] ?? 'Muster', 80)));
            setSetting('smtpHost', preg_replace('/[^A-Za-z0-9.\-]/', '', (string)($body['smtpHost'] ?? '')) ?? '');
            setSetting('smtpPort', (string)max(1, min(65535, (int)($body['smtpPort'] ?? 587))));
            setSetting('smtpSecure', in_array($body['smtpSecure'] ?? '', ['tls', 'ssl', 'none'], true) ? $body['smtpSecure'] : 'tls');
            setSetting('smtpVerify', !empty($body['smtpVerify']) ? '1' : '0');
            setSetting('smtpUser', cleanStr($body['smtpUser'] ?? '', 200));
            if (!empty($body['clearPass'])) setSetting('smtpPassEnc', ''); elseif (($body['smtpPass'] ?? '') !== '') setSetting('smtpPassEnc', encryptStr((string)$body['smtpPass']));
            if (isset($body['appUrl'])) { $au = cleanStr($body['appUrl'], 300); if ($au !== '' && !preg_match('#^https?://#', $au)) fail('The app address must start with https://'); setSetting('appUrl', $au); }
            foreach (['notifyUploads', 'notifyLessons', 'notifyRemediation'] as $k) if (isset($body[$k])) setSetting($k, $body[$k] ? '1' : '0');
            audit('MAIL_SETTINGS_CHANGED'); ok(['ready' => mailReady()]);
        case 'mailTest':
            requireAdmin(); $to = cleanEmails($body['to'] ?? $ME['email'])[0] ?? ''; if ($to === '') fail('Enter an address to send the test to.');
            if (settings()['mailFrom'] === '') fail('Save a From address first.');
            $err = sendMail([$to], [], 'Muster test e-mail', "This is a test message from Muster. If you can read it, e-mail is working.", mailHtml('E-mail is working', 'This is a test message from Muster. If you can read it, notifications will reach your users.', [['Sent by', $ME['name']], ['Server', settings()['smtpHost'] ?: 'PHP mail()']], appBaseUrl(), 'Open Muster'), 'test');
            audit('MAIL_TEST', $to . ($err ? ' failed' : ' sent'));
            if ($err) fail($err); ok(['message' => "Test e-mail sent to $to."]);
        case 'audit':
            requireAdmin(); $rows = $d->query('SELECT ts,user_name,event,detail,ip FROM audit ORDER BY id DESC LIMIT 300')->fetchAll();
            ok(['items' => array_map(fn($r) => ['at' => iso((int)$r['ts']), 'user' => $r['user_name'], 'event' => $r['event'], 'detail' => $r['detail'], 'ip' => $r['ip']], $rows)]);
    }
    if (preg_match('/^av[A-Z]/', $action) && function_exists('avatar_api')) avatar_api($action, $body);   // optional avatar interviewer module
    if (preg_match('/^cu[A-Z]/', $action) && function_exists('curator_api')) curator_api($action, $body);   // optional content curator module
    fail('Unknown action.', 404);
}
function docAudience(array $doc, bool $sharesOnly = false): array {
    $s = db()->prepare('SELECT u.* FROM users u JOIN doc_shares s ON s.user_id=u.id WHERE s.doc_id=?'); $s->execute([$doc['id']]); $out = $s->fetchAll();
    if (!$sharesOnly && $doc['visibility'] === 'project') $out = array_merge($out, projectMembers($doc['project_id']));
    $seen = []; return array_values(array_filter($out, function ($u) use (&$seen) { if (isset($seen[$u['id']])) return false; return $seen[$u['id']] = true; }));
}
/** Server-side change detection: e-mails remediation and lesson events. */
function projectEvents(array $p, array $old, array $new): void {
    $S = settings(); $ME = $GLOBALS['ME'];
    $oldIv = []; foreach ($old['ivs'] ?? [] as $i) if (isset($i['id'])) $oldIv[$i['id']] = $i['status'] ?? '';
    $leaders = projectMembers($p['id'], 'leader'); if (!$leaders) $leaders = admins();
    $skillName = function ($sid) use ($new) { foreach (($new['custom']['skills'] ?? []) as $s) if (($s['id'] ?? '') === $sid) return $s['name']; return $sid; };
    foreach ($new['ivs'] as $i) {
        $id = $i['id'] ?? ''; $st = $i['status'] ?? ''; $label = cleanStr($i['unit'] ?? '', 80) . ' · ' . cleanStr($i['skillName'] ?? $skillName($i['skill'] ?? ''), 80);
        if (!isset($oldIv[$id])) { audit('REMEDIATION_ASSIGNED', "{$p['name']}: $label");
            if ($S['notifyRemediation'] === '1') notifyUsers($leaders, "{$ME['name']} assigned a remediation in {$p['name']}: $label", 'intervene', '', [['Project', $p['name']], ['Gap', $label], ['Due', cleanStr($i['due'] ?? '', 30)]], 'remediation'); }
        elseif ($oldIv[$id] !== 'done' && $st === 'done') { audit('REMEDIATION_COMPLETED', "{$p['name']}: $label");
            if ($S['notifyRemediation'] === '1') notifyUsers($leaders, "Remediation completed in {$p['name']}: $label" . (isset($i['gain']) ? ' (+' . (int)$i['gain'] . ' pts)' : ''), 'intervene', '', [['Project', $p['name']], ['Gap', $label]], 'remediation'); }
    }
    $oldPub = []; foreach ($old['lessons'] ?? [] as $l) if (!empty($l['published'])) $oldPub[$l['id'] ?? ''] = true;
    foreach ($new['lessons'] as $l) if (!empty($l['published']) && !isset($oldPub[$l['id'] ?? ''])) {
        $t = cleanStr($l['title'] ?? 'A lesson', 160); audit('LESSON_PUBLISHED', "{$p['name']}: $t");
        if ($S['notifyLessons'] === '1') notifyUsers(projectMembers($p['id'], 'learner'), "New lesson in {$p['name']}: $t", 'courses', 'New Muster lesson: ' . $t, [['Project', $p['name']], ['Lesson', $t]], 'lesson');
    }
}

// ─────────────────────────────────────────── downloads & public links
function sendFile(string $key, string $name, string $mime, bool $inline): never {
    $path = storePath($key); if (!is_file($path)) { http_response_code(404); exit('File missing.'); }
    $inline = $inline && in_array($mime, INLINE_MIME, true);
    header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream')); header('Content-Length: ' . filesize($path));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $name) . "\"; filename*=UTF-8''" . rawurlencode($name));
    header('X-Content-Type-Options: nosniff'); header("Content-Security-Policy: sandbox; default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'"); header('Cache-Control: private, no-store');
    while (ob_get_level()) ob_end_clean(); readfile($path); exit;
}
function handleDownload(): never {
    $ME = currentUser(); if (!$ME) { header('Location: ./'); exit; } $GLOBALS['ME'] = $ME;
    $d = docRow(cleanStr($_GET['dl'] ?? '', 40)); if (!$d || !canViewDoc($d)) { http_response_code(404); exit('Not found.'); }
    if (isset($_GET['v'])) { $s = db()->prepare('SELECT * FROM doc_versions WHERE doc_id=? AND id=?'); $s->execute([$d['id'], (int)$_GET['v']]); $v = $s->fetch(); if (!$v) { http_response_code(404); exit('Not found.'); } audit('DOC_DOWNLOADED', "{$d['name']} v{$v['version']}"); sendFile($v['storage'], $v['name'], $v['mime'], false); }
    if (!$d['storage']) { http_response_code(404); exit('This sample record has no file attached.'); }
    audit(isset($_GET['inline']) ? 'DOC_VIEWED' : 'DOC_DOWNLOADED', $d['name']); sendFile($d['storage'], $d['name'], $d['mime'], isset($_GET['inline']));
}
function publicPage(string $title, string $body): never {
    $nonce = base64_encode(random_bytes(12)); securityHeaders($nonce); header('Content-Type: text/html; charset=utf-8'); header('X-Robots-Tag: noindex');
    $e = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . $e($title) . ' · Muster</title><style>'
        . 'body{margin:0;background:#f6f7f9;font:16px/1.5 system-ui,Segoe UI,Arial,sans-serif;color:#101418}.w{max-width:520px;margin:8vh auto;padding:0 16px}.c{background:#fff;border:1px solid #e3e6ea;border-radius:14px;padding:26px}'
        . '.b{display:flex;gap:10px;align-items:center;font-weight:800;font-size:20px;margin-bottom:18px}.b i{width:28px;height:28px;border-radius:7px;background:#101418;display:inline-block;box-shadow:inset 0 -9px 0 #ffd84a}h1{font-size:24px;margin:0 0 8px;letter-spacing:-.01em}'
        . '.m{color:#5b6672;font-size:14px}.btn{display:inline-block;background:#101418;color:#fff;border:0;border-radius:9px;padding:11px 18px;font-weight:700;font-size:15px;text-decoration:none;cursor:pointer}'
        . 'input{font:inherit;border:1px solid #cfd5dc;border-radius:9px;padding:10px 12px;width:100%;box-sizing:border-box;margin:6px 0 12px}.err{color:#d93a3f;font-weight:600}.note{background:#f6f7f9;border-radius:9px;padding:10px 12px;margin:12px 0}'
        . '</style></head><body><div class="w"><div class="c"><div class="b"><i></i>Muster</div>' . $body . '</div><p class="m" style="text-align:center">Shared securely with Muster</p></div></body></html>';
    exit;
}
function handlePublicLink(): never {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); $token = (string)($_GET['s'] ?? '');
    $s = db()->prepare('SELECT * FROM links WHERE token_hash=?'); $s->execute([hash('sha256', $token)]); $l = $s->fetch();
    $d = $l ? docRow($l['doc_id']) : null;
    if (!$l || !$d || $l['revoked'] || (int)$l['expires_at'] < now() || ((int)$l['max_dl'] && (int)$l['downloads'] >= (int)$l['max_dl']) || !$d['storage'])
        publicPage('Link unavailable', '<h1>This link is no longer available</h1><p class="m">It may have expired, been switched off, or reached its download limit. Ask the person who shared it for a new link.</p>');
    $okKey = 'link_' . $l['id']; $err = '';
    if ($l['pw_hash'] !== '' && empty($_SESSION[$okKey])) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (rateLimited('linkpw:' . clientIp(), 10, 900)) $err = 'Too many attempts. Try again in 15 minutes.';
            elseif (csrfOk() && password_verify((string)($_POST['password'] ?? ''), $l['pw_hash'])) { $_SESSION[$okKey] = 1; header('Location: ?s=' . rawurlencode($token)); exit; }
            else $err = 'That password is not correct.';
        }
        publicPage('Password required', '<h1>' . $e($d['name']) . '</h1><p class="m">This shared document is protected with a password.</p>' . ($err ? '<p class="err">' . $e($err) . '</p>' : '')
            . '<form method="post"><input type="hidden" name="csrf" value="' . $e(csrfToken()) . '"><label>Password<input type="password" name="password" required autofocus></label><button class="btn" type="submit">Continue</button></form>');
    }
    if (isset($_GET['get'])) {
        db()->prepare('UPDATE links SET downloads=downloads+1 WHERE id=?')->execute([$l['id']]);
        $GLOBALS['ME'] = null; audit('LINK_DOWNLOADED', $d['name']);
        $owner = fetchUser($l['created_by']); if ($owner) { $GLOBALS['ME'] = null; notifyUsers([$owner], "Someone downloaded “{$d['name']}” from your share link", 'documents/' . $d['project_id'] . '/' . $d['id'], '', [], 'link'); }
        sendFile($d['storage'], $d['name'], $d['mime'], false);
    }
    $size = (int)$d['size']; $fs = $size < 1048576 ? round($size / 1024, 1) . ' KB' : round($size / 1048576, 1) . ' MB';
    publicPage($d['name'], '<h1>' . $e($d['name']) . '</h1><p class="m">' . $e(kindOf($d['name'])) . ' · ' . $fs . ' · shared by ' . $e(userNameOf($l['created_by'])) . ' · link expires ' . date('M j, Y', (int)$l['expires_at']) . '</p>'
        . ($l['note'] ? '<div class="note">“' . nl2br($e($l['note'])) . '”</div>' : '') . '<p><a class="btn" href="?s=' . $e(rawurlencode($token)) . '&amp;get=1">Download</a></p>');
}

// ─────────────────────────────────────────── router
startSession();
// Optional modules. The avatar interviewer lives in avatar/ and adds its own API actions, pages and one script tag.
if (is_file(__DIR__ . '/avatar/avatar.php')) require __DIR__ . '/avatar/avatar.php';
if (is_file(__DIR__ . '/curator/curator.php')) require __DIR__ . '/curator/curator.php';
if (isset($_GET['api'])) { securityHeaders(); try { api(preg_replace('/[^A-Za-z]/', '', (string)$_GET['api'])); } catch (Throwable $e) { error_log('[Muster] ' . $e->getMessage()); fail('Something went wrong on the server. ' . ($e instanceof PDOException ? 'Database error.' : ''), 500); } }
if (isset($_GET['dl'])) handleDownload();
if (isset($_GET['s'])) handlePublicLink();
$nonce = base64_encode(random_bytes(16)); securityHeaders($nonce); header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
// Locate the page by its marker in the file as it is now, so a cached compile of an older
// version (for example right after a deploy) can never serve a mismatched slice of the file.
$raw = (string)file_get_contents(__FILE__);
$mark = "\n__halt_" . "compiler();";
$at = strrpos($raw, $mark);
$page = $at === false ? '' : substr($raw, $at + strlen($mark));
echo str_replace(['{{NONCE}}', '{{CSRF}}', '{{MODULES}}'], [$nonce, csrfToken(), (function_exists('avatar_script_tag') ? avatar_script_tag($nonce) : '') . (function_exists('curator_script_tag') ? curator_script_tag($nonce) : '')], $page);
exit;
__halt_compiler();<!doctype html>
<html lang="en" data-theme="light" data-palette="classic"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="csrf" content="{{CSRF}}">
<meta name="robots" content="noindex">
<title>Muster Readiness Platform</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
/* VOICE work: a readiness command console for training leaders across many client programs
   IDEA a unit readiness board: rows of units, columns of skills, every cell a pass rate
   PICTURE the live readiness heatmap plus a knowledge-vs-confidence quadrant of every person
   COLOUR white, ink #101418, yellow slab #ffd84a behind the key figure, slate; status red/amber/teal
   TYPE Manrope 800 display + Manrope text
   LAYOUT header with client/project switcher, sidebar nav grouped by engine step, main content; below 1024px the sidebar is a slide-out menu and the header stays on one line; page layouts follow the width they actually have */
:root{color-scheme:light dark;--bg:light-dark(#ffffff,#101418);--panel:light-dark(#f6f7f9,#171c22);--ink:light-dark(#101418,#eef1f4);--slate:light-dark(#5b6672,#9aa5b1);--line:light-dark(#e3e6ea,#2a313a);--yel:#ffd84a;--red:light-dark(#d93a3f,#ff6b6f);--amb:light-dark(#c98500,#f5b83d);--teal:light-dark(#0f8f80,#3fd0bd);--blue:light-dark(#3557d4,#7f9cff);--grey:light-dark(#8a939c,#6d7782);--redbg:light-dark(#fde8e8,#3a1d20);--ambbg:light-dark(#fff3d6,#3a2f14);--tealbg:light-dark(#dcf5f1,#123631)}
:root{--red-ink:light-dark(#a8262b,#ff8a8d);--teal-ink:light-dark(#08665b,#3fd0bd);--amb-ink:light-dark(#7a5000,#f5b83d)}
:root[data-theme=light]{color-scheme:light}:root[data-theme=dark]{color-scheme:dark}
*{box-sizing:border-box;min-width:0}
html,body{height:100%}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 Manrope,system-ui,sans-serif;overflow-x:clip}
button,select,input,textarea{font:inherit;color:inherit}
.app{display:grid;grid-template-columns:240px minmax(0,1fr);grid-template-rows:auto minmax(0,1fr);height:100%}
header{grid-column:1/-1;display:flex;flex-wrap:nowrap;min-width:0;align-items:center;gap:10px 14px;padding:12px max(2vw,16px,env(safe-area-inset-right,0px)) 12px max(2vw,16px,env(safe-area-inset-left,0px));padding-top:calc(12px + env(safe-area-inset-top,0px));border-bottom:1px solid var(--line)}
.brand{display:flex;align-items:center;gap:10px;font-weight:800;font-size:20px;letter-spacing:-.02em;margin-right:auto}
.brand svg{width:30px;height:30px}
.brand small{font-weight:600;font-size:13px;color:var(--slate);letter-spacing:0}
.ctl{display:flex;align-items:center;gap:6px;font-size:13px;color:var(--slate)}
header>*{flex:none}header .ctl{flex:0 1 auto;min-width:0}header .ctl select{min-width:72px;max-width:260px;text-overflow:ellipsis}
select,input[type=text],textarea{background:var(--bg);border:1px solid var(--line);border-radius:8px;padding:7px 10px;font-size:14px;min-height:38px}
textarea{width:100%;min-height:90px;resize:vertical;line-height:1.45}
.btn{border:1px solid var(--line);background:var(--bg);border-radius:8px;padding:7px 12px;font-weight:700;font-size:13.5px;cursor:pointer;min-height:36px;text-decoration:none;display:inline-flex;align-items:center;gap:6px}
.btn:hover{border-color:var(--ink)}
.btn.pri{background:var(--pri);color:var(--on-pri);border-color:var(--pri)}
.btn.sm{padding:4px 9px;min-height:30px;font-size:12.5px}
.btn.warn{color:var(--red-ink)}
#side{border-right:1px solid var(--line);display:flex;flex-direction:column;min-height:0;min-width:0}
.sidehead,.navbtn{display:none}
#sideCtx{display:grid;gap:10px;padding:12px 14px;border-bottom:1px solid var(--line)}#sideCtx[hidden]{display:none}#sideCtx .ctl{display:grid;gap:4px;font-weight:700}#sideCtx select{width:100%}
nav{padding:12px 12px;display:flex;flex-direction:column;gap:2px;overflow:auto;flex:1;min-height:0}
nav .sec{font-size:12px;color:var(--slate);font-weight:700;padding:12px 12px 4px}
nav a{display:flex;gap:10px;align-items:center;padding:8px 12px;border-radius:8px;color:var(--slate);text-decoration:none;font-weight:700;font-size:14px}
nav a:hover{color:var(--ink);background:var(--panel)}
nav a.on{background:var(--pri);color:var(--on-pri)}
nav .step{font-size:11.5px;font-weight:800;width:20px;height:20px;border-radius:50%;display:grid;place-items:center;border:1.5px solid currentColor;flex:none}
nav .step.ic{border:0;font-size:14px}
nav .foot{margin-top:auto;font-size:12px;color:var(--slate);padding:12px;line-height:1.45}
main{overflow:auto;padding:22px max(3vw,16px,env(safe-area-inset-right,0px)) 40px max(3vw,16px,env(safe-area-inset-left,0px))}
h1{font-size:clamp(26px,3.2vw,38px);line-height:1.08;letter-spacing:-.02em;margin:0 0 6px;font-weight:800;max-width:30ch}
h2{font-size:18px;margin:0 0 4px;letter-spacing:-.01em}
h3{font-size:15px;margin:0 0 6px}
.sub{color:var(--slate);margin:0 0 18px;max-width:72ch}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(10em,1fr));gap:10px;margin-bottom:16px}
.kpi{border:1px solid var(--line);border-radius:10px;padding:12px 14px}
.kpi b{display:block;font-size:30px;font-weight:800;letter-spacing:-.02em;line-height:1.1;white-space:nowrap}
.kpi span{font-size:13px;color:var(--slate)}
.kpi.hero{background:var(--hero);border-color:var(--hero);color:var(--on-hero)}
.kpi.hero span{color:var(--on-hero);opacity:.78}
.grid2{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);gap:16px;align-items:start}
.grid2e{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:16px;align-items:start}
.card{border:1px solid var(--line);border-radius:12px;padding:16px;background:var(--bg)}
.card+.card{margin-top:16px}
.grid2>.card+.card,.grid2e>.card+.card{margin-top:0}
.mt{margin-top:16px}
.hint{font-size:13px;color:var(--slate);margin:0 0 12px}
.scroll{overflow-x:auto}
.heat{display:grid;gap:4px;font-size:12.5px;min-width:560px}
.heat .h{font-weight:700;color:var(--slate);font-size:12px;line-height:1.2;padding:4px 6px 4px 2px;display:flex;align-items:flex-end;overflow-wrap:break-word}
.heat .u{font-weight:700;padding:8px 6px 8px 0;display:flex;align-items:center;white-space:nowrap}
.cell{border-radius:5px;padding:9px 4px;text-align:center;font-weight:800;cursor:pointer;border:0;font-size:12.5px;font-variant-numeric:tabular-nums}
.cell.na{background:var(--panel);color:var(--grey);cursor:default;font-weight:600}
.lo{background:var(--redbg);color:light-dark(#a8262b,#ff8a8d)}.mid{background:var(--ambbg);color:light-dark(#7a5000,#f5b83d)}.hi{background:var(--tealbg);color:light-dark(#08665b,#3fd0bd)}
.legend{display:flex;flex-wrap:wrap;gap:14px;font-size:12.5px;color:var(--slate);margin-top:10px}
.legend i{display:inline-block;width:11px;height:11px;border-radius:3px;margin-right:5px;vertical-align:-1px}
.fig{position:relative;min-height:320px}
.fig>svg{position:absolute;inset:0;width:100%;height:100%}
svg text{paint-order:stroke;stroke:var(--bg);stroke-width:4px;font-family:Manrope,sans-serif}
.bars .row{display:grid;grid-template-columns:max-content minmax(0,1fr) 3.2em;gap:10px;align-items:center;padding:5px 0;font-size:14px}
.bars .track{height:12px;border-radius:6px;background:var(--panel);overflow:hidden}
.bars .fill{height:100%;border-radius:6px}
.bars .v{font-weight:800;text-align:right;font-variant-numeric:tabular-nums}
table{border-collapse:collapse;width:100%;font-size:14px}
th{text-align:left;font-size:12.5px;color:var(--slate);font-weight:700;padding:8px 8px;border-bottom:1px solid var(--line);white-space:nowrap}
td{padding:9px 8px;border-bottom:1px solid var(--line);vertical-align:middle}
.num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
.pill{display:inline-flex;align-items:center;gap:5px;font-size:12px;font-weight:700;padding:3px 8px;border-radius:99px;white-space:nowrap}
.q-mastery{background:var(--tealbg);color:var(--teal-ink)}.q-doubt{background:light-dark(#e6ebff,#1d2546);color:var(--blue)}.q-mis{background:var(--redbg);color:var(--red-ink)}.q-un{background:var(--panel);color:var(--slate)}
.dots{display:flex;gap:4px;flex-wrap:wrap}
.dot{width:14px;height:14px;border-radius:4px}
.lvl{display:inline-flex;border:1px solid var(--line);border-radius:7px;overflow:hidden}
.lvl button{border:0;background:transparent;padding:4px 8px;font-size:12.5px;font-weight:700;cursor:pointer;color:var(--slate)}
.lvl button.on{background:var(--pri);color:var(--on-pri)}
.chips{display:flex;flex-wrap:wrap;gap:6px}
.chip{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--line);border-radius:99px;padding:3px 10px;font-size:13px;font-weight:600}
.chip.x{padding-right:4px}
.chip button{border:0;background:var(--panel);border-radius:50%;width:20px;height:20px;cursor:pointer;font-size:12px;line-height:1}
.chip.warn{border-color:var(--red);color:var(--red-ink)}
.board{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.col{background:var(--panel);border-radius:10px;padding:10px;min-height:120px}
.col h3{font-size:13px;margin:2px 4px 10px;color:var(--slate);display:flex;justify-content:space-between}
.iv{background:var(--bg);border:1px solid var(--line);border-radius:8px;padding:10px;margin-bottom:8px;font-size:13.5px}
.iv b{display:block;font-size:14px}
.iv .meta{color:var(--slate);font-size:12.5px;margin:3px 0 8px}
.gain{color:var(--teal-ink);font-weight:800}
.quiz{max-width:660px}
.qtext{font-size:20px;font-weight:800;letter-spacing:-.01em;line-height:1.3;margin:6px 0 14px}
.opt{display:block;width:100%;text-align:left;border:1.5px solid var(--line);background:var(--bg);border-radius:10px;padding:12px 14px;margin-bottom:8px;cursor:pointer;font-weight:600;font-size:15px}
.opt:hover{border-color:var(--ink)}
.opt.sel{border-color:var(--ink);background:var(--panel)}
.conf{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px}
.progress{height:6px;background:var(--panel);border-radius:3px;overflow:hidden;margin-bottom:6px}
.progress div{height:100%;background:var(--pri)}
.matrix td,.matrix th{text-align:center}.matrix td:first-child,.matrix th:first-child{text-align:left}
.ok{color:var(--teal-ink);font-weight:800}.no{color:var(--grey)}
.badges{display:flex;flex-wrap:wrap;gap:8px}
.badge{border:1.5px solid var(--line);border-radius:9px;padding:8px 12px;font-weight:800;cursor:pointer;background:var(--bg)}
.badge.on{border-color:var(--pri);background:var(--pri);color:var(--on-pri)}
.note{font-size:12.5px;color:var(--slate);margin-top:14px}
.row-form{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.stackf{display:grid;gap:10px}
.stackf label{font-size:13px;font-weight:700;color:var(--slate);display:grid;gap:4px}
.checks{display:flex;flex-wrap:wrap;gap:6px 14px;font-size:13.5px}
.empty{padding:22px;text-align:center;color:var(--slate);font-size:14px}
.pipe{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:10px;margin-bottom:16px}
.stage{border:1px solid var(--line);border-radius:12px;padding:14px;text-decoration:none;color:inherit;display:flex;flex-direction:column;gap:6px;position:relative}
.stage:hover{border-color:var(--ink)}
.stage .n{width:26px;height:26px;border-radius:50%;background:var(--pri);color:var(--on-pri);display:grid;place-items:center;font-weight:800;font-size:13px}
.stage b{font-size:15px;line-height:1.25}
.stage .big{font-size:26px;font-weight:800;letter-spacing:-.02em;line-height:1}
.stage .big small{font-size:13px;color:var(--slate);font-weight:600;letter-spacing:0}
.stage p{margin:0;font-size:12.5px;color:var(--slate);line-height:1.4}
.stage.hero{background:var(--hero);border-color:var(--hero);color:var(--on-hero)}.stage.hero p,.stage.hero .big small{color:var(--on-hero);opacity:.78}.stage.hero .n{background:var(--on-hero);color:var(--hero)}
.dist .row{display:grid;grid-template-columns:minmax(0,1fr) 3em;gap:8px;align-items:center;font-size:13px;padding:2px 0}
.dist .bar{height:20px;border-radius:4px;background:var(--panel);position:relative;overflow:hidden}
.dist .bar span{position:absolute;inset:0 auto 0 0;border-radius:4px}
.dist .bar em{position:absolute;left:8px;top:1px;font-style:normal;font-size:12.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:calc(100% - 12px)}
.qcard{border-top:1px solid var(--line);padding:14px 0}
.qcard:first-of-type{border-top:0;padding-top:4px}
.clients{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:14px}
.proj{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:8px;align-items:center;padding:9px 0;border-top:1px solid var(--line)}
.proj.cur b{color:var(--teal-ink)}
.lessonbody{white-space:pre-wrap;font-size:16px;line-height:1.6;max-width:68ch;margin:6px 0 16px}
.tlist td:not(:first-child):not(:nth-child(2)){text-align:center}
input[type=checkbox]{width:18px;height:18px;accent-color:var(--ink);vertical-align:-3px}
/* help & tour */
.about-dl{display:grid;grid-template-columns:max-content 1fr;gap:8px 18px;margin:18px 0 0}.about-dl dt{font-weight:700;color:var(--ink)}.about-dl dd{margin:0;color:var(--slate)}
.about-credit{border-top:6px solid var(--teal)}.about-name{font-size:24px;font-weight:800;color:var(--ink);margin:6px 0 2px}.about-role{font-weight:700;color:var(--teal-ink);margin:0 0 10px}
#main.w-lt560 .about-dl{grid-template-columns:minmax(0,1fr)}
.help-hero{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,1fr);gap:16px;align-items:stretch;margin-bottom:16px}
.tourcard{background:var(--hero);color:var(--on-hero);border-radius:12px;padding:20px;display:flex;flex-direction:column;gap:10px;justify-content:center}
.tourcard h2{font-size:22px}
.tourcard p{margin:0;color:var(--on-hero);opacity:.8}
.tourcard .btn.pri{background:var(--pri);color:var(--on-pri);border-color:var(--pri);align-self:flex-start;font-size:15px;padding:10px 18px}
.gs{counter-reset:gs;list-style:none;padding:0;margin:0;display:grid;gap:10px}
.gs li{counter-increment:gs;display:grid;grid-template-columns:32px minmax(0,1fr) auto;gap:12px;align-items:center;border:1px solid var(--line);border-radius:10px;padding:10px 12px}
.gs li::before{content:counter(gs);width:28px;height:28px;border-radius:50%;background:var(--pri);color:var(--on-pri);display:grid;place-items:center;font-weight:800;font-size:13px}
.gs b{display:block}.gs span{font-size:13px;color:var(--slate)}
.gloss{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:10px}
.gloss div{border:1px solid var(--line);border-radius:10px;padding:12px}
.gloss b{display:block;margin-bottom:2px}
.gloss p{margin:0;font-size:13.5px;color:var(--slate)}
.gloss p strong{color:var(--ink);font-weight:800}
details.faq{border-top:1px solid var(--line);padding:10px 0}
details.faq summary{font-weight:700;cursor:pointer}
details.faq p{margin:6px 0 0;color:var(--slate);font-size:14px;max-width:72ch}
.welcome{display:flex;flex-wrap:wrap;gap:10px 16px;align-items:center;justify-content:space-between;border:1.5px solid var(--hero);background:color-mix(in srgb,var(--hero) 28%,var(--bg));border-radius:12px;padding:12px 16px;margin-bottom:16px}
.welcome b{font-size:15px}
#tour{position:fixed;inset:0;z-index:200;pointer-events:none}
#tour .spot{position:fixed;border-radius:12px;box-shadow:0 0 0 9999px rgba(10,14,20,.62);transition:all .25s ease;pointer-events:none;outline:3px solid var(--yel)}
#tour .spot.none{width:0;height:0;left:50%;top:40%;outline:0}
#tour .tcard{position:fixed;width:min(380px,calc(100vw - 32px));background:var(--bg);color:var(--ink);border-radius:14px;padding:18px;box-shadow:0 18px 50px rgba(0,0,0,.35);pointer-events:auto;transition:top .25s ease,left .25s ease}
#tour .tcard h3{font-size:18px;margin:2px 0 6px;letter-spacing:-.01em}
#tour .tcard p{margin:0 0 14px;font-size:14.5px;color:var(--slate);line-height:1.5}
#tour .tstep{font-size:12.5px;font-weight:700;color:var(--slate)}
#tour .tbar{height:4px;background:var(--panel);border-radius:2px;overflow:hidden;margin:8px 0 10px}
#tour .tbar div{height:100%;background:var(--pri)}
#tour .tbtns{display:flex;gap:8px;align-items:center}
#tour .tbtns .sp{margin-right:auto}
@media (prefers-reduced-motion:reduce){#tour .spot,#tour .tcard{transition:none}}
@media(max-width:760px){#tour .tcard{left:16px!important;right:16px;width:auto;top:auto!important;bottom:calc(16px + env(safe-area-inset-bottom,0px))}}
/* Responsive shell. Smaller laptops and iPad landscape (1024-1439px): narrower sidebar. Below 1024px: slide-out menu, one-line header. */
@media(max-width:1439.98px){.app{grid-template-columns:200px minmax(0,1fr)}nav{padding:10px 8px}nav a{padding:7px 9px;gap:8px;font-size:13.5px}nav .sec{padding:10px 9px 4px}nav .foot{padding:10px 9px}header{gap:8px 10px}.brand small{display:none}header .ctl select{max-width:200px}}
@media(max-width:1279.98px){header .ctl .lbl{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}}
@media(max-width:1023.98px){
.app{grid-template-columns:minmax(0,1fr)}
header{gap:6px;padding-top:calc(8px + env(safe-area-inset-top,0px));padding-bottom:8px}
.navbtn{display:inline-flex;min-height:38px;min-width:40px;justify-content:center}.navbtn svg{width:20px;height:20px}
.brand{font-size:18px;gap:8px;margin-right:auto;min-width:0}.brand svg{width:26px;height:26px}
header .ctl select{max-width:28vw;padding-inline:8px 4px}
#helpBtn .hlbl,#userNm{display:none}#helpBtn,#bellBtn,#userBtn{min-height:38px;min-width:38px;justify-content:center}
#side{position:fixed;z-index:80;top:0;bottom:0;left:0;width:min(300px,86vw);background:var(--bg);border-right:1px solid var(--line);box-shadow:8px 0 32px rgba(0,0,0,.22);transform:translateX(-105%);visibility:hidden;transition:transform .22s ease,visibility 0s linear .22s;padding-top:env(safe-area-inset-top,0px);padding-left:env(safe-area-inset-left,0px)}
.app.navopen #side{transform:none;visibility:visible;transition:transform .22s ease}
.sidehead{display:flex;align-items:center;justify-content:space-between;padding:10px 14px;border-bottom:1px solid var(--line)}.sidehead button{min-width:38px;min-height:38px;font-size:20px;justify-content:center}
nav a{padding:10px 12px;font-size:14.5px}
#scrim{position:fixed;inset:0;z-index:75;background:rgba(10,14,20,.45)}
}
@media(max-width:1023.98px) and (prefers-reduced-motion:reduce){#side,.app.navopen #side{transition:none}}
/* Page layouts follow the width the page actually has (#main gets w-* classes from a ResizeObserver), not the window. */
#main.w-lt900 .pipe{grid-template-columns:repeat(3,minmax(0,1fr))}
#main.w-lt720 .grid2,#main.w-lt720 .grid2e{grid-template-columns:minmax(0,1fr)}
#main.w-lt640 .help-hero{grid-template-columns:minmax(0,1fr)}
#main.w-lt560 .board{grid-template-columns:minmax(0,1fr)}
#main.w-lt560 .pipe{grid-template-columns:repeat(2,minmax(0,1fr))}
#main.w-lt560 table{font-size:13px}#main.w-lt560 th,#main.w-lt560 td{padding:7px 4px}
#main.w-lt560 .stack thead{display:none}#main.w-lt560 .stack tr{display:grid;padding-block:8px;border-bottom:1px solid var(--line)}#main.w-lt560 .stack td{display:flex;justify-content:space-between;gap:12px;border:0;padding:3px 0}#main.w-lt560 .stack td::before{content:attr(data-l);color:var(--slate);font-size:12.5px}
@media(max-width:600px){table{font-size:13px}th,td{padding:7px 4px}.stack thead{display:none}.stack tr{display:grid;padding-block:8px;border-bottom:1px solid var(--line)}.stack td{display:flex;justify-content:space-between;gap:12px;border:0;padding:3px 0}.stack td::before{content:attr(data-l);color:var(--slate);font-size:12.5px}}
/* ---------- v2: accounts, documents, sharing, notices ---------- */
[hidden]{display:none!important}
input[type=email],input[type=password],input[type=number],input[type=search],input[type=url]{background:var(--bg);border:1px solid var(--line);border-radius:8px;padding:7px 10px;font-size:14px;min-height:38px}
.hwrap{position:relative}
.iconb{position:relative;padding:4px 9px}
.iconb svg{width:18px;height:18px}
.bdg{position:absolute;top:-7px;right:-7px;background:var(--red);color:#fff;border-radius:99px;font-size:10.5px;font-weight:800;min-width:18px;height:18px;display:grid;place-items:center;padding:0 4px}
.av{width:22px;height:22px;border-radius:50%;background:var(--hero);color:var(--on-hero);display:grid;place-items:center;font-size:10.5px;font-weight:800;flex:none}
.pop{position:absolute;right:0;top:calc(100% + 8px);z-index:150;background:var(--bg);border:1px solid var(--line);border-radius:12px;box-shadow:0 14px 40px rgba(0,0,0,.2);width:min(360px,calc(100vw - 32px));max-height:70vh;overflow:auto}
.pop.menu{width:272px;padding:6px}
.menu a,.menu button{display:block;width:100%;text-align:left;padding:9px 10px;border-radius:8px;border:0;background:none;color:var(--ink);text-decoration:none;font-weight:700;font-size:14px;cursor:pointer}
.menu a:hover,.menu button:hover{background:var(--panel)}
.mhead{padding:8px 10px 10px;border-bottom:1px solid var(--line);margin-bottom:4px;font-size:13px;color:var(--slate)}
.mhead b{display:block;color:var(--ink);font-size:14px}
.nphead{display:flex;justify-content:space-between;align-items:center;padding:12px 14px;border-bottom:1px solid var(--line)}
.nitem{display:grid;gap:2px;width:100%;text-align:left;border:0;border-bottom:1px solid var(--line);background:none;padding:10px 14px;cursor:pointer;font-size:13.5px}
.nitem:hover{background:var(--panel)}
.nitem.unread{background:color-mix(in srgb,var(--hero) 30%,var(--bg))}
.nitem small{color:var(--slate);font-size:12px}
#auth{min-height:100%;display:grid;place-items:center;padding:24px 16px;background:var(--panel)}
.authcard{width:min(460px,100%);background:var(--bg);border:1px solid var(--line);border-radius:16px;padding:28px}
.authcard .brand{margin:0 0 18px}
.authcard h1{font-size:26px}
.authcard .stackf input:not([type=checkbox]){width:100%}
.btn.big{min-height:44px;font-size:15px;justify-content:center}
.amsg{background:var(--redbg);color:var(--red-ink);border-radius:9px;padding:9px 12px;font-weight:600;font-size:14px;margin:0 0 12px}
.amsg.ok{background:var(--tealbg);color:var(--teal-ink)}
.alinks{display:flex;justify-content:space-between;gap:12px;margin-top:14px;font-size:13.5px}
.linkbtn{border:0;background:none;padding:0;color:inherit;cursor:pointer;text-align:left;font:inherit}
.linkbtn:hover b{text-decoration:underline}
.al{color:var(--blue);font-weight:700}
button.al{border:0;background:none;padding:0;cursor:pointer;font:inherit;font-weight:700}
.inl{display:flex!important;align-items:center;gap:8px;font-weight:600!important;color:var(--ink)!important}
dialog#dlg{border:0;border-radius:16px;padding:0;width:min(780px,calc(100vw - 24px));max-height:calc(100vh - 32px);overflow:auto;background:var(--bg);color:var(--ink);box-shadow:0 24px 70px rgba(0,0,0,.35)}
dialog#dlg::backdrop{background:rgba(10,14,20,.55)}
#dlgBody{padding:20px 22px 22px}
.dlghead{display:flex;justify-content:space-between;gap:12px;align-items:flex-start;margin-bottom:12px}
.dlghead h2{font-size:21px;overflow-wrap:anywhere}
.xbtn{border:1px solid var(--line);background:var(--bg);border-radius:50%;width:34px;height:34px;cursor:pointer;flex:none;font-size:14px}
.dsec{border-top:1px solid var(--line);padding:14px 0 4px;margin-top:14px}
.dsec>h3{display:flex;justify-content:space-between;gap:10px}
.row2{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:10px}
.row2 input,.row2 select{width:100%}
.stackf input:not([type=checkbox]):not([type=file]),.stackf select{max-width:100%}
.pick{border:1px solid var(--line);border-radius:10px;padding:8px 10px;max-height:210px;overflow:auto;display:grid;gap:4px;font-size:13.5px}
.pick label{display:flex;gap:8px;align-items:center;font-weight:600;color:var(--ink);font-size:13.5px}
.pickgrp{display:grid;gap:3px;padding:4px 0}
.pickgrp>b{font-size:12.5px;color:var(--slate)}
.flabel{font-size:13px;font-weight:700;color:var(--slate);margin-bottom:4px}
.linkout{display:flex;gap:8px}
.linkout input{flex:1;font-family:ui-monospace,Menlo,monospace;font-size:13px}
.cmt{padding:8px 0;border-bottom:1px solid var(--line);font-size:14px}
.cmt small{color:var(--slate)}
.cmt p{margin:2px 0 0;white-space:pre-wrap;overflow-wrap:anywhere}
.upzone{border:2px dashed var(--line);border-radius:12px;padding:22px;display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:center;text-align:center;transition:border-color .15s,background .15s}
.upzone.over{border-color:var(--ink);background:var(--panel)}
.toast{position:fixed;left:50%;bottom:calc(20px + env(safe-area-inset-bottom,0px));transform:translate(-50%,20px);background:var(--ink);color:var(--bg);padding:11px 16px;border-radius:10px;font-weight:700;font-size:14px;z-index:300;opacity:0;pointer-events:none;transition:opacity .2s,transform .2s;width:max-content;max-width:min(560px,calc(100vw - 32px))}
.toast.show{opacity:1;transform:translate(-50%,0)}
.toast.bad{background:var(--red);color:#fff}
.code{font-family:ui-monospace,Menlo,monospace;font-size:12.5px;background:var(--panel);padding:2px 6px;border-radius:5px;overflow-wrap:anywhere}
.loading{padding:40px;text-align:center;color:var(--slate)}
@media(max-width:760px){.row2{grid-template-columns:minmax(0,1fr)}#dlgBody{padding:16px}}
a.btn{color:var(--ink)}a.btn.pri{color:var(--on-pri)}
.stackf .checks label,.stackf .pick label{display:inline-flex;align-items:center;gap:6px;color:var(--ink);font-weight:600;font-size:13.5px}
/* knowledge graph (v2.2) */
#mapFig{min-height:0}
.kg text{stroke:none;paint-order:normal;font-family:Manrope,system-ui,sans-serif}
.kg .khead{font-size:11px;font-weight:800;letter-spacing:.07em;fill:var(--slate)}
.kg .kdom{font-size:11px;font-weight:800;letter-spacing:.06em;fill:var(--slate)}
.kg .kname{font-size:13.5px;font-weight:700;fill:var(--ink)}
.kg .kval{font-size:13.5px;font-weight:800;font-variant-numeric:tabular-nums}
.kg .krole{font-size:13.5px;font-weight:800;fill:var(--on-pri)}
.kg .krsub{font-size:11.5px;font-weight:600;fill:var(--on-pri);opacity:.75}
.kg .krow{fill:transparent}
.kg .sn:hover .krow,.kg .sn.on .krow{fill:var(--panel)}
.kg .lk{fill:none;opacity:.42;transition:opacity .15s}
.kg .rn,.kg .sn{transition:opacity .15s}
.kg.hl .lk{opacity:.06}.kg.hl .lk.on{opacity:.95}
.kg.hl .rn,.kg.hl .sn{opacity:.3}.kg.hl .rn.on,.kg.hl .sn.on{opacity:1}

/* ---------- themes (v2.3): Light is the default; six colour palettes ---------- */
:root{--pri:light-dark(#101418,#eef1f4);--on-pri:light-dark(#ffffff,#101418);--hero:#ffd84a;--on-hero:#101418}
:root[data-palette=ocean]{--pri:light-dark(#1d4ed8,#8ab4ff);--on-pri:light-dark(#ffffff,#0b1530);--hero:light-dark(#d6e5ff,#1c3157);--on-hero:light-dark(#0b1530,#eaf1ff)}
:root[data-palette=forest]{--pri:light-dark(#15803d,#6ee7a0);--on-pri:light-dark(#ffffff,#052e16);--hero:light-dark(#d3f3df,#163d27);--on-hero:light-dark(#052e16,#e3fbe9)}
:root[data-palette=plum]{--pri:light-dark(#6d28d9,#c4b5fd);--on-pri:light-dark(#ffffff,#1e0b3d);--hero:light-dark(#e9e1ff,#2e1f52);--on-hero:light-dark(#1e0b3d,#f1ecff)}
:root[data-palette=sunrise]{--pri:light-dark(#c2410c,#fdba74);--on-pri:light-dark(#ffffff,#2a1204);--hero:light-dark(#ffe4cf,#4a2410);--on-hero:light-dark(#2a1204,#fff1e6)}
:root[data-palette=slate]{--pri:light-dark(#334155,#cbd5e1);--on-pri:light-dark(#ffffff,#0f172a);--hero:light-dark(#e2e8f0,#273449);--on-hero:light-dark(#0f172a,#f1f5f9)}
.tp{padding:10px 10px 8px;border-top:1px solid var(--line);margin-top:4px}
.tp .flabel{margin:0 0 6px}
.seg{display:flex;border:1px solid var(--line);border-radius:9px;overflow:hidden;margin:0 0 12px}
.seg button,.menu .seg button{flex:1;display:block;width:auto;border:0;border-radius:0;background:none;padding:7px 6px;font-weight:700;font-size:12.5px;cursor:pointer;color:var(--slate);text-align:center}
.seg button+button{border-left:1px solid var(--line)}
.seg button.on,.menu .seg button.on{background:var(--pri);color:var(--on-pri)}
.sw{display:flex;flex-wrap:wrap;gap:8px}
.swb,.menu .swb{display:inline-flex;align-items:center;gap:8px;width:auto;border:2px solid var(--line);background:var(--bg);border-radius:99px;padding:3px;cursor:pointer;font-weight:700;font-size:13px;color:var(--ink)}
.menu .swb:hover{background:var(--bg);border-color:var(--slate)}
.swb span{width:24px;height:24px;border-radius:50%;display:block;box-shadow:inset 0 0 0 1px rgba(0,0,0,.12)}
.swb.on,.menu .swb.on{border-color:var(--pri);box-shadow:0 0 0 2px var(--pri)}
.tp-big{border:0;padding:0;margin:0}
.tp-big .seg{max-width:420px}
.tp-big .swb{padding:4px 14px 4px 4px}
.tp-big .seg button{padding:9px 8px;font-size:13.5px}
.menu .sw{gap:6px;flex-wrap:nowrap}
/* clients & projects management (v2.6) */
.clients{grid-template-columns:repeat(auto-fill,minmax(min(100%,470px),1fr))!important;align-items:start}
.clients .proj{gap:12px}
.clients .proj>div:first-child{flex:1 1 auto;min-width:0}
.clients .proj b{overflow-wrap:anywhere}
@media(max-width:560px){.clients .proj{grid-template-columns:minmax(0,1fr)}.clients .proj .row-form{flex-wrap:wrap!important}}
</style></head><body>
<div id="auth" hidden></div>
<div class="app" hidden>
<header>
  <button class="btn sm iconb navbtn" id="navBtn" type="button" aria-label="Open menu" aria-controls="side" aria-expanded="false"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg></button>
  <div class="brand"><svg viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="8" fill="#101418"/><rect x="6" y="18" width="4" height="8" rx="1" fill="#ffd84a"/><rect x="12" y="13" width="4" height="13" rx="1" fill="#ffd84a"/><rect x="18" y="9" width="4" height="17" rx="1" fill="#ffd84a"/><rect x="24" y="5" width="2.5" height="21" rx="1" fill="#fff"/></svg>Muster <small>Human readiness platform</small></div>
  <label class="ctl" for="cliSel"><span class="lbl">Client</span> <select id="cliSel"></select></label>
  <label class="ctl" for="prjSel"><span class="lbl">Project</span> <select id="prjSel"></select></label>
  <label class="ctl" for="roleSel" id="roleWrap"><span class="lbl">View as</span> <select id="roleSel"></select></label>
  <button class="btn sm" id="helpBtn" type="button" aria-label="Help and tour">?<span class="hlbl">&nbsp;Help</span></button>
  <div class="hwrap"><button class="btn sm iconb" id="bellBtn" type="button" aria-label="Notifications" aria-haspopup="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg><span class="bdg" id="bellN" hidden>0</span></button><div class="pop" id="notePanel" hidden></div></div>
  <div class="hwrap"><button class="btn sm" id="userBtn" type="button" aria-haspopup="true"><span class="av" id="userAv"></span><span id="userNm"></span></button><div class="pop menu" id="userMenu" hidden><div class="mhead" id="userHead"></div><a href="#account">My account</a><a href="#help">Help &amp; tour</a><button type="button" data-act="logout">Sign out</button><div class="tp" id="themeMenu"></div></div></div>
</header>
<div id="side"><div class="sidehead"><b>Menu</b><button class="btn sm" id="navClose" type="button" aria-label="Close menu">&times;</button></div><div id="sideCtx" hidden></div><nav id="nav" aria-label="Main"></nav></div>
<div id="scrim" hidden></div>
<main id="main"></main>
</div>
<div id="tour" hidden><div class="spot"></div><div class="tcard" role="dialog" aria-modal="true" aria-labelledby="tourTitle"><div class="tstep" id="tourStep"></div><div class="tbar"><div id="tourBar"></div></div><h3 id="tourTitle"></h3><p id="tourText"></p><div class="tbtns"><button class="btn sm sp" type="button" id="tourSkip">Skip tour</button><button class="btn sm" type="button" id="tourBack">Back</button><button class="btn sm pri" type="button" id="tourNext">Next</button></div></div></div>
<dialog id="dlg" aria-label="Details"><div id="dlgBody"></div></dialog>
<div class="toast" id="toast" role="status" aria-live="polite"></div>

<script nonce="{{NONCE}}">
{
const ESC=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const hash=s=>{let h=2166136261;for(const ch of String(s)){h^=ch.charCodeAt(0);h=Math.imul(h,16777619)}return h>>>0};
const clamp=v=>Math.max(3,Math.min(99,Math.round(v)));
const uid=p=>p+Date.now().toString(36)+Math.floor(Math.random()*1e4).toString(36);
const today=()=>new Date().toLocaleDateString(undefined,{month:'short',day:'numeric'});
const TARGET=[0,40,50,60,75,90];
const LVL_NAME=['','Aware','Basic','Proficient','Advanced','Expert'];
const FIRST=['Ava','Marcus','Jada','Ethan','Priya','Luis','Kendra','Omar','Grace','Tyrell','Mei','Caleb','Nadia','Andre','Sofia','Darius','Hannah','Ravi','Brooke','Isaiah','Leah','Victor','Tasha','Noah'];
const LAST=['Reyes','Okafor','Bennett','Nguyen','Patel','Carter','Brooks','Haddad','Kim','Wallace','Moreno','Price','Diaz','Foster','Hughes','Ortiz','Sullivan','Banks','Coleman','Rivera'];

const TEMPLATES={
 blank:{label:'Blank project',mission:'',units:[],instructors:[],owner:'Program owner',skills:[],roles:[],outcomes:[],assets:[],lesson:null,quiz:[]},
 defense:{label:'Defense',mission:'Combined-arms live-fire certification',units:['Alpha Co','Bravo Co','Charlie Co','HHC'],instructors:['SSG D. Morales','SFC K. Grant','SSG L. Whitfield','MSG R. Chen'],owner:'Training NCO',
  skills:[['tccc','Combat casualty care','Medical'],['medevac','9-line MEDEVAC','Medical'],['landnav','Land navigation','Movement'],['comms','Radio procedures','Comms'],['pmcs','Vehicle PMCS','Maintenance'],['weapons','Weapons qualification','Lethality'],['salute','SALUTE spot reports','Comms'],['cbrn','CBRN defense','Survivability']],
  roles:[['sl','Squad leader',{landnav:4,comms:4,salute:4,medevac:4,tccc:3,weapons:4}],['rif','Rifleman',{weapons:4,tccc:3,salute:3,landnav:3,cbrn:3}],['med','Combat medic',{tccc:5,medevac:5,comms:3,cbrn:3}],['crew','Vehicle crewman',{pmcs:4,comms:3,weapons:3,cbrn:3}]],
  outcomes:[['Pass live-fire certification with zero safety violations','Certification pass rate \u2265 95%',['weapons','tccc','comms']],['Evacuate casualties within the golden hour','9-line sent in under 5 minutes',['medevac','tccc','landnav']],['Keep 90% of vehicles mission capable','Operational readiness rate \u2265 90%',['pmcs']]],
  assets:[['First aid & TCCC handbook excerpt.pdf','PDF',2.4,['tccc','medevac']],['Land navigation refresher.pptx','PPT',8.1,['landnav']],['Radio operations walkthrough.mp4','Video',142,['comms']],['Crew PMCS checklist.pdf','PDF',0.6,['pmcs']]],
  lesson:{title:'Radio prowords that save time',skill:'comms',body:'Prowords are short standard words that replace whole sentences on the radio. Using the right one keeps the net clear and avoids confusion when transmissions are broken or rushed.\n\nLearn each proword and what it tells the other station. Practise them until they come out without thinking.',facts:[['Ends a transmission and expects a reply','Over'],['Ends a transmission; no reply expected','Out'],['Asks the station to repeat','Say again'],['Message received','Roger'],['Will comply with the instruction','Wilco']]},
  quiz:[['medevac','On a 9-line MEDEVAC request, what goes on Line 1?',['Location of the pickup site','Number of patients by precedence','Special equipment required','Method of marking the pickup site'],0],
   ['tccc','During Tactical Field Care, where should a limb tourniquet go?',['Directly over the nearest joint','2\u20133 inches above the wound, not over a joint','Below the wound, toward the hand or foot','Wherever the bleeding is easiest to reach'],1],
   ['salute','In a SALUTE spot report, the first S stands for:',['Situation','Size','Sector','Signal'],1],
   ['landnav','When reading a military grid coordinate, you read:',['Up, then right','Right, then up','Left, then down','The northing first'],1],
   ['comms','In radio procedure, \u201cOver\u201d means:',['My transmission is ended; no answer expected','My transmission is ended; I expect a response','Repeat your last transmission','Wait for further traffic'],1]]},
 life:{label:'Life sciences',mission:'Immunology launch field readiness',units:['Northeast','Southeast','Central','West'],instructors:['Dana Whitlock','Raj Mehta','Carla Jimenez','Owen Park'],owner:'Regional training lead',
  skills:[['clin','Clinical data fluency','Product'],['ae','Adverse event reporting','Compliance'],['label','On-label messaging','Compliance'],['call','HCP call planning','Selling'],['hipaa','Privacy & HIPAA','Compliance'],['sunshine','Transparency reporting','Compliance'],['objection','Objection handling','Selling'],['trials','Trial design literacy','Product']],
  roles:[['rep','Sales rep',{clin:3,ae:4,label:5,call:4,objection:4,hipaa:3}],['kam','Key account manager',{clin:4,label:5,call:4,objection:4,sunshine:4}],['msl','Medical science liaison',{clin:5,trials:5,ae:4,hipaa:4}],['ft','Field trainer',{clin:4,ae:5,label:5,objection:5,sunshine:3}]],
  outcomes:[['Compliant launch with zero promotional violations','0 off-label findings in audit',['label','ae','sunshine','hipaa']],['Credible clinical conversations with top-decile HCPs','Call quality score \u2265 4 of 5',['clin','trials','objection','call']]],
  assets:[['Phase III pivotal data deck.pptx','PPT',12.3,['clin','trials']],['Adverse event reporting SOP.pdf','PDF',1.1,['ae']],['Approved core visual aid.pdf','PDF',4.8,['label']],['Objection handling role-play.mp4','Video',96,['objection','call']]],
  lesson:{title:'Safety terms every field employee must know',skill:'ae',body:'Anyone who hears about a possible safety issue with our product has a duty to report it, even when they are unsure it is related.\n\nThese terms come up in every pharmacovigilance conversation. Know the difference so you report the right thing to the right team.',facts:[['Adverse event','Any undesirable experience associated with using a medical product'],['Off-label use','Use for an indication, dose or population not in the approved labeling'],['Pharmacovigilance','Monitoring and assessing drug safety after approval'],['Product complaint','A report about quality, packaging or performance of a product']]},
  quiz:[['ae','A physician mentions a patient had a rash after starting your product. You:',['Do nothing unless the doctor says the drug caused it','Report it to drug safety within the company\u2019s required timeline','Ask the physician to file it with the FDA instead','Note it for your next quarterly review'],1],
   ['label','A physician asks about an unapproved use of your product. You should:',['Share the latest off-label data you have','Decline to promote it and offer a Medical Information referral','Explain how other doctors are using it','Leave samples so they can try it'],1],
   ['hipaa','HIPAA primarily protects:',['Marketing materials','Protected health information','Clinical trial designs','Pricing contracts'],1],
   ['sunshine','The Sunshine Act (Open Payments) requires manufacturers to:',['Disclose list prices to patients','Report payments and transfers of value to physicians and teaching hospitals','Register every rep with the FDA','Publish all sales call notes'],1],
   ['trials','The main purpose of a Phase III trial is to:',['Find a safe starting dose in a small group','Confirm effectiveness and monitor side effects in a large population','Study the drug only in animals','Track long-term use after approval'],1]]},
 util:{label:'Utilities',mission:'Storm-season distribution crew readiness',units:['North Crew','South Crew','Substation Team','Storm Response'],instructors:['Mike Dalton','Trish Albers','Gary Fenwick','Lena Ortiz'],owner:'Safety coordinator',
  skills:[['mad','Minimum approach distance','Electrical safety'],['loto','Lockout / tagout','Electrical safety'],['ground','Testing & grounding','Electrical safety'],['downed','Downed-line response','Public safety'],['arc','Arc-flash PPE','Electrical safety'],['switching','Switching orders','Operations'],['rescue','Pole-top rescue','Emergency'],['outage','Outage restoration','Operations']],
  roles:[['jl','Journeyman lineworker',{mad:5,loto:4,ground:5,downed:4,arc:4,rescue:4,outage:4}],['al','Apprentice lineworker',{mad:4,loto:4,ground:3,downed:4,arc:3,rescue:3}],['sub','Substation technician',{loto:5,arc:5,switching:4,ground:4}],['disp','System dispatcher',{switching:5,outage:5,downed:3}]],
  outcomes:[['Zero contact injuries during storm season','0 recordable electrical contacts',['mad','ground','arc','loto']],['Restore 90% of outages within 24 hours','Restoration target met',['outage','switching','downed']]],
  assets:[['Minimum approach distance tables.pdf','PDF',0.9,['mad']],['Lockout tagout procedure v7.pdf','PDF',1.4,['loto']],['Pole-top rescue demonstration.mp4','Video',210,['rescue']],['Switching order training.pptx','PPT',6.2,['switching']]],
  lesson:{title:'Lockout / tagout in four terms',skill:'loto',body:'Most energy-isolation injuries happen when a step is skipped or misunderstood. Every crew member should be able to explain each part of the procedure in plain words.\n\nWork through the terms below, then take the quiz.',facts:[['Lockout','Placing a lock on an energy-isolating device'],['Tagout','Placing a warning tag on an energy-isolating device'],['Try / test','Verifying zero energy before work begins'],['Stored energy','Energy that remains after isolation, such as capacitors or springs']]},
  quiz:[['mad','Without approved insulating equipment, a qualified worker must:',['Stay outside the minimum approach distance for that voltage','Work within arm\u2019s reach if gloves are dry','Keep one foot on the ground at all times','Notify dispatch after contact'],0],
   ['loto','After applying your lock and tag, the next step is to:',['Begin work immediately','Verify zero energy by trying or testing','Remove the tag to keep it clean','Restore power briefly to confirm'],1],
   ['ground','Until tested and grounded, a de-energized line should be treated as:',['Safe if the breaker is open','Energized','Safe for apprentices only','Safe after 10 minutes'],1],
   ['downed','To move away from a downed line on energized ground, you should:',['Run with long strides','Shuffle with feet together, never lifting them apart','Crawl on hands and knees','Jump with both feet'],1],
   ['arc','Arc-rated clothing is rated in:',['Volts','Amps','Calories per square centimeter','Ohms'],2]]},
 freight:{label:'Logistics',mission:'Peak-season network readiness',units:['Columbus DC','Indianapolis DC','Louisville Hub','Linehaul Fleet'],instructors:['Keisha Moore','Brian Tran','Sal Romano','Amy Lindqvist'],owner:'Ops training lead',
  skills:[['fifo','Inventory rotation','Warehouse'],['bol','Shipping documents','Documentation'],['hos','Hours of service','Compliance'],['xdock','Cross-dock flow','Warehouse'],['osd','OS&D handling','Documentation'],['forklift','Forklift safety','Safety'],['hazmat','Hazmat awareness','Safety'],['scan','Scanner workflows','Systems']],
  roles:[['dock','Dock associate',{fifo:3,xdock:4,forklift:4,scan:4,osd:3}],['sup','Shift supervisor',{fifo:4,xdock:4,osd:4,hazmat:4,bol:4}],['drv','Linehaul driver',{hos:5,bol:4,hazmat:4,osd:3}],['ic','Inventory control',{fifo:5,scan:5,osd:4,bol:3}]],
  outcomes:[['Peak season with fewer than 0.5% OS&D claims','Claims rate < 0.5%',['osd','bol','scan']],['Zero hours-of-service violations','0 HOS violations',['hos','hazmat']],['Dock-to-stock in under 4 hours','Dock-to-stock < 4 h',['xdock','fifo','forklift']]],
  assets:[['Dock SOP 2026.pdf','PDF',2.2,['xdock','fifo']],['OS&D claims guide.pptx','PPT',5.4,['osd','bol']],['Hours of service quick reference.pdf','PDF',0.4,['hos']],['Forklift pre-shift inspection.mp4','Video',88,['forklift']]],
  lesson:{title:'OS&D: get the exception right at the dock',skill:'osd',body:'Exceptions noted at delivery protect the company in claims. An exception missed at the dock is very hard to prove later.\n\nKnow each type of exception and note it on the delivery receipt before the driver leaves.',facts:[['Overage','More freight delivered than shown on the bill of lading'],['Shortage','Less freight delivered than shown on the bill of lading'],['Damage','Freight that arrives broken, crushed or wet'],['Concealed damage','Damage found only after the freight is unpacked']]},
  quiz:[['fifo','FIFO inventory rotation means:',['First in, first out','Fastest item, first out','Final inventory, first order','Fill in from outbound'],0],
   ['bol','A bill of lading serves as:',['An employee timesheet','A receipt and contract between shipper and carrier','A customs tax form only','A forklift inspection record'],1],
   ['hos','Under FMCSA rules, after 10 hours off duty a property-carrying driver may drive up to:',['8 hours','10 hours','11 hours','14 hours'],2],
   ['xdock','Cross-docking means:',['Storing freight long-term in racks','Moving freight from inbound to outbound with little or no storage','Inspecting trailers at the gate','Loading two trailers at once'],1],
   ['osd','On a delivery receipt, OS&D stands for:',['Over, short and damaged','Outbound shipping and delivery','Order status and dispatch','Overnight storage and dock'],0]]},
 devsecops:{label:'DevSecOps',mission:'Secure, continuous software delivery under a continuous ATO',units:['Platform Team','Claims Modernization','Benefits Portal','Security Operations'],instructors:['Priya Natarajan','Marcus Bell','Elena Vasquez','Tom Oduya'],owner:'DevSecOps coach',
  skills:[['cicd','CI/CD pipelines','Delivery'],['sast','Static code analysis (SAST)','Security testing'],['sca','Dependency scanning (SCA)','Security testing'],['iac','Infrastructure as code','Platform'],['containers','Container security','Platform'],['secrets','Secrets management','Security'],['ato','ATO & RMF controls','Compliance'],['incident','Incident response','Operations']],
  roles:[['dev','Software developer',{cicd:3,sast:4,sca:3,secrets:4}],['dso','DevSecOps engineer',{cicd:5,iac:5,containers:4,secrets:5,sast:3,sca:4}],['isso','Security engineer (ISSO)',{ato:5,sast:4,sca:4,incident:4,containers:3}],['sre','Site reliability engineer',{cicd:4,iac:4,containers:4,incident:5}]],
  outcomes:[['Ship releases with zero critical vulnerabilities','0 critical findings at release',['sast','sca','containers']],['Maintain a continuous ATO','All controls evidenced every month',['ato','iac','secrets']],['Restore service within the incident SLA','Mean time to restore under 1 hour',['incident','cicd']]],
  assets:[['Agency secure SDLC standard.pdf','PDF',1.8,['sast','sca','secrets']],['Pipeline security gates.pptx','PPT',7.4,['cicd','sast']],['Container hardening walkthrough.mp4','Video',118,['containers']],['RMF control mapping.pdf','PDF',2.6,['ato','iac']]],
  lesson:{title:'Secrets: keep them out of code',skill:'secrets',body:'Hard-coded passwords, tokens and keys are one of the most common causes of cloud breaches. Once a secret is committed to a repository, assume it has been exposed.\n\nLearn the terms below, then take the quiz.',facts:[['Secret','A credential such as a password, token or private key'],['Secrets manager','A service that stores and issues secrets securely at runtime'],['Rotation','Replacing a secret with a new one on a schedule or after exposure'],['Least privilege','Granting only the access a task needs']]},
  quiz:[['sast','What does static application security testing (SAST) analyze?',['Source code, without running it','A running application from the outside','Network traffic between services','User login behavior'],0],
   ['secrets','You find an API key committed to a Git repository. What comes first?',['Delete the commit and move on','Revoke or rotate the key, then remove it from history','Make the repository private','Add the file to .gitignore'],1],
   ['ato','In the NIST Risk Management Framework, who accepts risk and grants an ATO?',['The system developer','The Authorizing Official','The help desk manager','The cloud vendor'],1],
   ['sca','Software composition analysis (SCA) mainly finds:',['Typos in documentation','Known vulnerabilities and license issues in third-party packages','Slow database queries','Expired TLS certificates'],1],
   ['iac','A key benefit of infrastructure as code is that environments:',['Can be reviewed, versioned and rebuilt the same way every time','No longer need patching','Need no cloud console access at all','Run applications faster'],0]]},
 helpdesk:{label:'IT service desk',mission:'First-contact resolution for agency IT support',units:['HQ Service Desk','Regional Desk East','Regional Desk West','Field Support'],instructors:['Gloria Simmons','Kevin Tran','Rachel Adeyemi','Luis Ortega'],owner:'Service desk trainer',
  skills:[['ticket','Ticket triage & priority','Service management'],['itil','Incident vs. request (ITIL)','Service management'],['adreset','Account & password resets','Identity'],['piv','PIV/CAC card support','Identity'],['phish','Phishing reporting','Security'],['remote','Remote desktop support','Technical'],['kb','Knowledge base use','Service management'],['custcomm','Customer communication','Soft skills']],
  roles:[['t1','Tier 1 technician',{ticket:4,itil:3,adreset:4,piv:3,phish:4,kb:4,custcomm:4}],['t2','Tier 2 technician',{ticket:4,itil:4,remote:5,piv:4,adreset:4,kb:3}],['lead','Service desk lead',{ticket:5,itil:5,custcomm:5,kb:4,phish:3}],['field','Field support specialist',{remote:4,piv:4,custcomm:3,phish:3}]],
  outcomes:[['Resolve 75% of contacts on first contact','First-contact resolution \u2265 75%',['ticket','adreset','kb','remote']],['Meet incident response targets','95% of priority 1 tickets answered in 15 minutes',['ticket','itil']],['Zero account takeovers through social engineering','0 unverified resets',['adreset','phish','piv']]],
  assets:[['Service desk SOP v4.pdf','PDF',1.2,['ticket','itil','kb']],['Identity verification script.pdf','PDF',0.3,['adreset']],['PIV card troubleshooting.pptx','PPT',4.1,['piv']],['Remote support tool demo.mp4','Video',64,['remote']]],
  lesson:{title:'Incident, request, problem or change?',skill:'itil',body:'Logging a ticket as the right type sends it to the right team with the right target time. Most misrouted tickets are incidents logged as requests, or the other way round.\n\nLearn the four record types, then take the quiz.',facts:[['Incident','An unplanned interruption to, or reduction in quality of, an IT service'],['Service request','A user request for something standard, such as access or a new device'],['Problem','The underlying cause of one or more incidents'],['Change','Adding, modifying or removing anything that could affect IT services']]},
  quiz:[['itil','In ITIL, an unplanned interruption to an IT service is:',['A service request','An incident','A change','A problem record'],1],
   ['adreset','Before resetting a caller\u2019s password, you must:',['Reset it right away to save time','Verify the caller\u2019s identity using the approved method','Email the new password to their manager','Ask for their old password'],1],
   ['phish','A user reports an email asking for their login details. You tell them to:',['Reply and ask if it is genuine','Report it with the phishing button or to security, and not click any links','Forward it to coworkers as a warning','Delete it and say nothing'],1],
   ['ticket','Ticket priority is usually set by combining:',['Impact and urgency','Caller\u2019s grade and time of day','Ticket age and length','Department and building'],0],
   ['piv','A PIV card is mainly used for:',['Paying for parking','Strong identity verification for building and system access','Storing personal files','Booking travel'],1]]},
 callcenter:{label:'Contact center',mission:'Accurate, courteous service to the public on every call',units:['Tier 1 Contact Team','Benefits Specialists','Spanish-Language Line','Escalations Unit'],instructors:['Denise Harper','Javier Molina','Angela Foster','Chris Whitaker'],owner:'Contact center trainer',
  skills:[['greet','Call opening & verification','Call handling'],['pii','Privacy & PII protection','Compliance'],['benefits','Benefits program knowledge','Program'],['deesc','De-escalation','Soft skills'],['crm','CRM case notes','Systems'],['plain','Plain-language explanations','Soft skills'],['access','Accessibility & relay calls','Compliance'],['escal','Escalation & warm transfer','Call handling']],
  roles:[['csr','Customer service representative',{greet:4,pii:5,benefits:3,deesc:3,crm:4,plain:4,access:3}],['senior','Senior representative',{benefits:5,deesc:5,escal:4,pii:5,plain:4}],['qa','Quality analyst',{greet:4,pii:5,crm:5,plain:4,access:4}],['supv','Team supervisor',{deesc:5,escal:5,benefits:4,crm:3}]],
  outcomes:[['Answer 80% of calls within 3 minutes','Service level 80% in 180 seconds',['greet','crm','escal']],['Customer satisfaction of 4.5 out of 5','CSAT \u2265 4.5',['deesc','plain','benefits']],['Zero privacy incidents','0 PII disclosures',['pii','greet']]],
  assets:[['Call handling guide FY27.pdf','PDF',2.0,['greet','escal']],['Identity verification & privacy.pptx','PPT',5.6,['pii','greet']],['De-escalation role-play.mp4','Video',92,['deesc']],['Benefits program FAQ.pdf','PDF',1.5,['benefits','plain']]],
  lesson:{title:'Protecting caller privacy',skill:'pii',body:'Every call involves personal information. A single disclosure to the wrong person is a privacy incident that must be reported, and it damages public trust.\n\nLearn the terms below, then take the quiz.',facts:[['PII','Information that can identify a specific person'],['Verification','Confirming a caller is who they say they are before discussing their case'],['Need to know','Sharing information only with people who require it to do their job'],['Privacy incident','Loss or unauthorized disclosure of personal information']]},
  quiz:[['pii','Which of these is personally identifiable information (PII)?',['The agency\u2019s public phone number','A caller\u2019s Social Security number','Office opening hours','A published press release'],1],
   ['deesc','A caller is shouting about a delayed payment. The best first step is to:',['Match their tone so they know you are serious','Listen, acknowledge their frustration and stay calm','Put them on hold until they calm down','Transfer them right away'],1],
   ['plain','Plain-language communication with the public means:',['Using agency acronyms so you sound official','Clear words, short sentences and the reader\u2019s point of view','Reading the regulation word for word','Avoiding written follow-up'],1],
   ['escal','A warm transfer means:',['Ending the call and asking the caller to call back','Introducing the caller and their issue to the next agent before handing over','Sending the caller to voicemail','Transferring without saying anything'],1],
   ['access','A deaf caller reaches you through a relay service. You should:',['Hang up, because relay calls are often scams','Speak directly to the caller, not the relay operator, and allow extra time','Ask them to call back with a hearing person','Only respond by email'],1]]},
 capture:{label:'Capture management',mission:'Win the right federal opportunities by shaping them before the RFP',units:['Civilian Health Capture','Citizen Services Capture','Technology & Digital Capture','Growth Strategy Office'],instructors:['Monica Reyes','David Chen','Latoya Graham','Brian Kowalski'],owner:'Capture excellence lead',
  skills:[['pipeline','Opportunity identification','Pipeline'],['qualify','Bid/no-bid qualification','Decision gates'],['custintel','Customer engagement','Customer'],['compete','Competitive assessment','Strategy'],['teaming','Teaming & partnering','Strategy'],['ptw','Price-to-win','Pricing'],['solution','Solution shaping','Solution'],['capplan','Capture planning','Decision gates']],
  roles:[['bd','BD director',{pipeline:5,qualify:4,custintel:4,teaming:4,compete:3}],['cm','Capture manager',{qualify:5,custintel:5,compete:4,teaming:4,ptw:3,solution:3,capplan:5}],['sa','Solution architect',{solution:5,custintel:3,compete:3,capplan:3}],['pa','Pricing analyst',{ptw:5,compete:3,qualify:3}]],
  outcomes:[['Raise the win rate on qualified bids','Win rate \u2265 45% on submitted proposals',['qualify','compete','capplan']],['Shape every must-win before the RFP','100% of must-wins with 3+ customer meetings before RFP release',['custintel','solution']],['Bid only what we can win','No-bid decisions made by Gate 2 on 90% of opportunities',['qualify','pipeline']]],
  assets:[['Capture management playbook.pdf','PDF',2.2,['capplan','qualify','custintel']],['Bid-no-bid decision gates.pptx','PPT',6.1,['qualify','capplan']],['Capture plan template.docx','Document',0.4,['capplan','compete','teaming']],['Price-to-win basics.mp4','Video',85,['ptw']]],
  lesson:{title:'Bid/no-bid: know when to walk away',skill:'qualify',body:'Every bid costs time, money and your best people. Qualifying early, and walking away from opportunities you cannot win, is how top capture teams raise their win rate.\n\nLearn the terms below, then take the quiz.',facts:[['Bid/no-bid decision','A formal go or no-go call on pursuing an opportunity, made at defined gates'],['Gate review','A checkpoint where leaders decide whether to keep investing in a pursuit'],['Customer intimacy','Knowing the customer\u2019s needs, hot buttons and decision makers before the RFP'],['Incumbent','The company currently performing the contract']]},
  quiz:[['qualify','When should the first bid/no-bid decision be made?',['After the RFP is released','Early in capture at the qualification gate, then revisited at each gate','The day before submission','After the award'],1],
   ['custintel','Why meet with the customer before the RFP is released?',['To understand their needs and help shape the requirement while open communication is still allowed','To ask for the evaluation scores','To get copies of competitors\u2019 proposals','It is never allowed'],0],
   ['compete','A black hat review is used to:',['Check proposal formatting','Predict competitors\u2019 strategies and solutions','Review the price only','Approve the final proposal'],1],
   ['ptw','Price-to-win (PTW) analysis estimates:',['The lowest price we could ever offer','The price most likely to win, given the customer\u2019s budget and the competition','Our profit margin only','The incumbent\u2019s salaries'],1],
   ['teaming','A prime contractor adds a teaming partner mainly to:',['Fill gaps in capability, past performance or socioeconomic status','Increase the page count','Avoid writing the proposal','Reduce the number of reviewers'],0]]},
 proposal:{label:'Proposal development',mission:'Compliant, compelling proposals delivered on time, every time',units:['Proposal Center East','Proposal Center West','Health Proposals Team','Rapid Response Team'],instructors:['Karen Whitfield','Andre Thompson','Sofia Ramirez','James Okoro'],owner:'Proposal center lead',
  skills:[['shred','RFP shred & compliance matrix','Compliance'],['outline','Outline & storyboards','Planning'],['themes','Win themes & discriminators','Persuasion'],['writing','Persuasive writing','Persuasion'],['pastperf','Past performance write-ups','Content'],['resumes','Key personnel & resumes','Content'],['review','Color team reviews','Quality'],['production','Production & submission','Delivery']],
  roles:[['pm','Proposal manager',{shred:5,outline:5,review:5,production:4,themes:4}],['writer','Volume lead / writer',{writing:5,themes:4,outline:4,pastperf:3,shred:3}],['coord','Proposal coordinator',{production:5,shred:4,resumes:3}],['reviewer','Red team reviewer',{review:5,themes:4,shred:4,writing:3}]],
  outcomes:[['Zero non-compliant submissions','0 proposals found non-compliant or late',['shred','production']],['Strengths in every evaluated factor','At least one strength per evaluation factor in debriefs',['themes','writing','pastperf']],['Hold the proposal schedule','Red team draft ready on schedule for 90% of bids',['outline','review']]],
  assets:[['Proposal development guide.pdf','PDF',2.8,['outline','review','production']],['Color team reviews explained.pptx','PPT',5.2,['review']],['Compliance matrix template.xlsx','Spreadsheet',0.2,['shred']],['Storyboarding walkthrough.mp4','Video',96,['outline','themes']]],
  lesson:{title:'Sections L and M: write to the evaluator',skill:'shred',body:'Evaluators score what Section M tells them to score, and they expect to find it where Section L told you to put it. A compliance matrix traces every requirement from the RFP to a place in your proposal.\n\nLearn the terms below, then take the quiz.',facts:[['Section L','Instructions to offerors: how to organize and format the proposal'],['Section M','Evaluation factors: how the government will score proposals'],['Compliance matrix','A table tracing every RFP requirement to where the proposal answers it'],['Discriminator','A feature of your offer that is unique, matters to the customer and can be proven']]},
  quiz:[['shred','In a Uniform Contract Format RFP, Section M describes:',['The contract clauses','How proposals will be evaluated','The statement of work','The delivery schedule only'],1],
   ['review','A Red Team review evaluates:',['A near-final draft, scored the way government evaluators would score it','The cover art','Only the price volume','The opportunity pipeline'],0],
   ['themes','A strong discriminator is:',['A claim every competitor can make','Unique to your offer, important to the customer and backed by proof','The longest paragraph in the proposal','A list of company awards'],1],
   ['production','The proposal is due at 2:00 p.m. Eastern. The safest plan is to:',['Upload at 1:58 p.m.','Submit well before the deadline and confirm receipt','Email it to the contracting officer\u2019s personal address','Ask for an extension on the due date'],1],
   ['pastperf','Past performance write-ups are most persuasive when they:',['Show relevant scope, size and complexity with measurable results','List every contract the company has ever held','Avoid naming the customer','Repeat the RFP language'],0]]},
 postaward:{label:'Post-submission & growth',mission:'Turn every submission into a win, a lesson or a growth opportunity',units:['Orals Readiness Team','Contracts & Pricing','Program Transition Office','Account Growth Team'],instructors:['Rebecca Lin','Marcus Grant','Natalie Brooks','Owen Patel'],owner:'Growth enablement lead',
  skills:[['orals','Oral presentations','Evaluation'],['clarify','Clarifications & discussions','Evaluation'],['fpr','Final proposal revisions','Evaluation'],['debrief','Debriefs','Award'],['protest','Protest awareness','Award'],['lessons','Win/loss lessons learned','Improvement'],['transition','Contract transition','Delivery'],['growth','Account growth & recompetes','Growth']],
  roles:[['growthlead','Growth lead',{growth:5,lessons:4,debrief:4,transition:3}],['presenter','Orals presenter (program manager)',{orals:5,transition:4,clarify:3}],['contracts','Contracts manager',{clarify:5,fpr:5,protest:4,debrief:4}],['propmgr','Proposal manager',{orals:4,fpr:4,lessons:5,clarify:4}]],
  outcomes:[['Strong orals on every invitation','Orals rated Good or better on 90% of presentations',['orals']],['Learn from every decision','Debrief requested and lessons logged for 100% of wins and losses',['debrief','lessons']],['Keep and grow existing accounts','Recompete win rate \u2265 90%',['growth','transition']]],
  assets:[['Debrief and protest guide.pdf','PDF',1.6,['debrief','protest']],['Orals presentation coaching.pptx','PPT',6.8,['orals']],['Lessons learned template.docx','Document',0.3,['lessons']],['Mock orals session.mp4','Video',110,['orals','clarify']]],
  lesson:{title:'Debriefs: ask on time, learn everything',skill:'debrief',body:'A debriefing is the government\u2019s explanation of how your proposal was evaluated. Win or lose, it is the best source of lessons for the next bid, and the deadlines for asking are short.\n\nLearn the terms below, then take the quiz.',facts:[['Debriefing','The government\u2019s explanation of how your proposal was evaluated'],['Strength','An aspect of a proposal that exceeds requirements in a way that benefits the government'],['Weakness','A flaw in a proposal that increases the risk of unsuccessful performance'],['Final proposal revision','The updated proposal offerors submit when discussions end']]},
  quiz:[['debrief','Under FAR 15.506, an unsuccessful offeror should request a post-award debriefing:',['Within 3 days after receiving notice of the award','Within 30 days','Only if it plans to protest','At the next industry day'],0],
   ['protest','To trigger an automatic stay of performance, a GAO protest is generally filed:',['Within 10 days of award, or within 5 days after a required debriefing','Within 90 days','Any time before the contract ends','Only after the first invoice'],0],
   ['clarify','Under FAR 15.306, discussions with offerors:',['Let offerors revise their proposals','Are the same as clarifications','Never happen in competitive procurements','Only cover formatting'],0],
   ['orals','Who should usually present in an oral presentation?',['The key personnel who will actually do the work','Only senior executives','A hired actor','Whoever is free that day'],0],
   ['growth','Planning for the recompete should start:',['On the first day of the current contract','Six weeks before the RFP','After the RFP is released','Only if the customer asks'],0]]}
};
const TASKS={tccc:'Apply a limb tourniquet in under 60 seconds',medevac:'Transmit a complete 9-line in under 5 minutes',landnav:'Find 3 of 4 points on the day course',comms:'Pass a radio net check with correct prowords',pmcs:'Complete before-operations PMCS with a supervisor',weapons:'Qualify on the assigned weapon',salute:'Send a SALUTE report from an observation lane',cbrn:'Don protective mask in 9 seconds',
 clin:'Present the pivotal data story to a manager',ae:'Log a mock adverse event in the safety system',label:'Pass a recorded on-label call review',call:'Submit a pre-call plan for 3 target HCPs',hipaa:'Complete a privacy scenario walkthrough',sunshine:'Record a meal correctly in the spend system',objection:'Handle 3 objections in a role-play',trials:'Explain the trial design to a field trainer',
 mad:'Demonstrate MAD set-up on a live-line mock-up',loto:'Perform a full lockout with try/test',ground:'Install and remove personal protective grounds',downed:'Run a downed-line public safety drill',arc:'Don arc-rated PPE for the task category',switching:'Write and execute a mock switching order',rescue:'Complete a pole-top rescue in under 4 minutes',outage:'Lead a restoration table-top exercise',
 fifo:'Rotate a location to FIFO under audit',bol:'Complete a bill of lading without errors',hos:'Run a pre-trip HOS log check',xdock:'Cross-dock an inbound trailer within SLA',osd:'Note an exception on a delivery receipt',forklift:'Pass forklift operator evaluation',hazmat:'Identify placards on 5 mock shipments',scan:'Complete a cycle count with the scanner',
 cicd:'Build a pipeline that runs tests and security gates',sast:'Triage and fix the findings from a SAST scan',sca:'Upgrade a vulnerable dependency and verify the fix',iac:'Deploy an environment from a reviewed IaC template',containers:'Harden a container image to pass the baseline scan',secrets:'Move a hard-coded secret into the secrets manager',ato:'Map a feature change to its RMF controls and evidence',incident:'Lead an incident drill through post-incident review',
 ticket:'Triage 10 tickets with correct impact and urgency',itil:'Classify 10 contacts as incident, request, problem or change',adreset:'Complete a password reset with full identity verification',piv:'Resolve a PIV card certificate issue',phish:'Walk a user through reporting a phishing email',remote:'Resolve an issue over a remote desktop session',kb:'Find and apply the right knowledge article on 5 tickets',custcomm:'Pass a recorded customer-communication review',
 greet:'Open and verify 5 calls to the quality standard',pii:'Pass a privacy scenario check with no disclosures',benefits:'Answer 10 benefits questions from the program FAQ',deesc:'De-escalate a role-played upset caller',crm:'Write 5 case notes that pass QA review',plain:'Rewrite a notice in plain language',access:'Handle a mock relay call correctly',escal:'Complete a warm transfer with a full hand-off',
 pipeline:'Qualify 3 opportunities from SAM.gov into the pipeline',qualify:'Score a live opportunity on the bid/no-bid scorecard',custintel:'Complete a customer call plan and hold one meeting',compete:'Lead a black hat session on one competitor',teaming:'Draft a teaming agreement term sheet',ptw:'Build a price-to-win estimate for one opportunity',solution:'Present a solution concept at a solution review',capplan:'Present a capture plan at Gate 2',
 shred:'Build a compliance matrix from Sections L, M and C',outline:'Storyboard one proposal section',themes:'Write three win themes with proof points',writing:'Write a 2-page section that passes Pink Team',pastperf:'Draft a past performance write-up with metrics',resumes:'Tailor a key personnel resume to the RFP',review:'Score a draft section as a Red Team reviewer',production:'Run a final compliance and production check',
 orals:'Deliver a timed mock orals with Q&A',clarify:'Draft responses to three evaluation notices',fpr:'Prepare a final proposal revision checklist',debrief:'Prepare debrief questions for a recent decision',protest:'Brief the team on protest deadlines',lessons:'Run a win/loss lessons learned session',transition:'Write a 30-60-90 day transition plan',growth:'Map growth opportunities on an existing account'};

function genQuiz(facts,seed){
  const f=(facts||[]).filter(x=>x[0]&&x[1]);if(f.length<2)return[];
  return f.map((x,i)=>{
    const others=f.filter((_,j)=>j!==i).map(y=>y[1]).sort((a,b)=>hash(seed+i+a)-hash(seed+i+b)).slice(0,3);
    const opts=[x[1],...others].sort((a,b)=>hash(seed+x[0]+a)-hash(seed+x[0]+b));
    return {q:`Which best matches \u201c${x[0]}\u201d?`,opts,a:opts.indexOf(x[1])};
  });
}
function seedProject(id,clientId,name,tk){
  const T=TEMPLATES[tk];
  const assets=T.assets.map((a,i)=>({id:'a'+i,name:a[0],kind:a[1],size:a[2],skills:a[3],added:'Nov 18',notes:''}));
  const L=T.lesson;
  return {id,clientId,name,tpl:tk,custom:tk==='blank'?{skills:[],roles:[],units:[],mission:''}:null,ivs:[],quiz:{},signoffs:{},done:{},
    outcomes:T.outcomes.map((o,i)=>({id:'o'+i,name:o[0],metric:o[1],skills:o[2]})),assets,
    lessons:L?[{id:'l0',title:L.title,skill:L.skill,assets:assets.filter(a=>a.skills.includes(L.skill)).map(a=>a.id),body:L.body,facts:L.facts,quiz:genQuiz(L.facts,id),published:true,completions:9+hash(id)%14}]:[]};
}
const fedProjects=()=>[];
let S={me:null,clients:[],projects:[],shared:[],cur:null,role:'learner',unit:null,toured:true,sso:'Okta',il:'IL4',mfa:true,mobile:true,settings:{},unread:0};
const stateOf=pr=>({custom:pr.custom,outcomes:pr.outcomes,lessons:pr.lessons,ivs:pr.ivs,signoffs:pr.signoffs});
const PREF=()=>'muster.prefs.'+(S.me?S.me.id:'');
function loadPrefs(){try{return JSON.parse(localStorage.getItem(PREF())||'{}')||{}}catch(e){return {}}}
function persistLocal(){if(!S.me)return;try{localStorage.setItem(PREF(),JSON.stringify({cur:S.cur,unit:S.unit,role:S.role}))}catch(e){}}
let saveT=null,saving=false,saveMsg='';
function save(){persistLocal();if(!S.me||S.me.role==='learner')return;clearTimeout(saveT);saveT=setTimeout(flush,500)}
function setSaveState(m,bad){saveMsg=m;const el=document.getElementById('saveState');if(el){el.textContent=m;el.style.color=bad?'var(--red)':''}}
async function flush(){
  clearTimeout(saveT);if(saving){saveT=setTimeout(flush,300);return}
  for(const pr of S.projects){const js=JSON.stringify(stateOf(pr));if(js===pr._saved)continue;saving=true;setSaveState('Saving\u2026');
    try{const j=await api('saveProject',{id:pr.id,version:pr.version,state:stateOf(pr)});pr.version=j.version;pr._saved=js;setSaveState('All changes saved')}
    catch(e){if(e.data&&e.data.conflict){Object.assign(pr,prep(e.data.project));toast(e.message,true);render()}else{setSaveState('Changes not saved',true);toast('Changes not saved: '+e.message,true)}}
    finally{saving=false}}
}
const P=()=>S.projects.find(p=>p.id===S.cur)||S.projects[0];
let quizRun=null,editLesson=null,openLesson=null;

function tpl(pr=P()){
  const T=TEMPLATES[pr.tpl]||TEMPLATES.blank;const c=pr.custom;
  return {...T,units:(c&&Array.isArray(c.units))?c.units:T.units,mission:(c&&typeof c.mission==='string')?c.mission:T.mission,skills:(c&&c.skills)||T.skills.map(([id,name,dom])=>({id,name,dom})),roles:(c&&c.roles)||T.roles.map(([id,name,req])=>({id,name,req:{...req}}))};
}
function editTpl(fn){const t=tpl();const c={skills:t.skills.map(s=>({...s})),roles:t.roles.map(r=>({...r,req:{...r.req}})),units:[...t.units],mission:t.mission||''};fn(c);P().custom=c;save();render()}
const skillName=(t,sid)=>(t.skills.find(s=>s.id===sid)||{name:sid}).name;

function quad(k,c){return k>=60?(c>=60?'mastery':'doubt'):(c>=60?'mis':'un')}
const QN={mastery:'Mastery',doubt:'Doubt',mis:'Misinformed',un:'Uninformed'};
const QC={mastery:'var(--teal)',doubt:'var(--blue)',mis:'var(--red)',un:'var(--grey)'};
const QCLS={mastery:'q-mastery',doubt:'q-doubt',mis:'q-mis',un:'q-un'};
const tone=p=>p>=80?'hi':p>=55?'mid':'lo';
const toneCol=p=>p>=80?'var(--teal)':p>=55?'var(--amb)':'var(--red)';
const toneInk=p=>p>=80?'var(--teal-ink)':p>=55?'var(--amb-ink)':'var(--red-ink)';
const checkQs=t=>t.quiz.map(q=>({skill:q[0],q:q[1],opts:q[2],a:q[3]}));

function compute(pr=P()){
  const t=tpl(pr);const ivs=pr.ivs.filter(i=>i.status==='done');const qr=pr.quiz;const SEED=pr.id;
  const people=[];
  t.units.forEach((u,ui)=>t.roles.forEach((r,ri)=>{
    const n=2+(hash(SEED+u+r.id)%2);
    for(let i=0;i<n;i++){
      const isYou=ui===0&&ri===Math.min(1,t.roles.length-1)&&i===0;
      const pid=SEED+u+r.id+i;const h=hash(pid);
      const name=isYou?(S.me?S.me.name+' (you)':'You'):FIRST[h%FIRST.length]+' '+LAST[(h>>>5)%LAST.length];
      const ability=(h%30)-12;const scores={};
      Object.keys(r.req).forEach(sid=>{
        const ub=(hash(SEED+u+sid)%46)-24;
        const n1=(hash(pid+sid)%40)-20,n2=(hash(sid+pid+'c')%56)-28;
        let k=clamp(71+ub+ability+n1),c=clamp(k+n2);
        ivs.forEach(iv=>{if(iv.unit===u&&iv.skill===sid){
          if(iv.type==='train'){k+=(100-k)*.7;c+=(100-c)*.5}
          else if(iv.type==='correct'){k+=(100-k)*.72;c+=(k-c)*.7}
          else{c+=(100-c)*.7;k+=(100-k)*.35}
          k=clamp(k);c=clamp(c)}});
        if(isYou&&qr[sid]){k=qr[sid].k;c=qr[sid].c}
        const p=clamp(.72*k+.28*c+((hash(pid+sid+'p')%10)-5));
        scores[sid]={k,c,p,q:quad(k,c),target:TARGET[r.req[sid]],met:p>=TARGET[r.req[sid]]};
      });
      const vals=Object.values(scores);
      people.push({id:pid,name,unit:u,role:r,isYou,scores,ready:vals.length?Math.round(100*vals.filter(v=>v.met).length/vals.length):100});
    }
  }));
  const used=t.skills.filter(s=>t.roles.some(r=>r.req[s.id]));
  const cell=(u,sid)=>{let tot=0,met=0;people.forEach(p=>{if((u==='all'||p.unit===u)&&p.scores[sid]){tot++;if(p.scores[sid].met)met++}});return tot?Math.round(100*met/tot):null};
  const pairs=people.flatMap(p=>Object.values(p.scores));
  const overall=pairs.length?Math.round(100*pairs.filter(v=>v.met).length/pairs.length):0;
  const unitScore=u=>{const ps=people.filter(p=>p.unit===u).flatMap(p=>Object.values(p.scores));return ps.length?Math.round(100*ps.filter(v=>v.met).length/ps.length):0};
  const gaps=[];
  t.units.forEach(u=>used.forEach(s=>{
    const ps=people.filter(p=>p.unit===u&&p.scores[s.id]);if(!ps.length)return;
    const miss=ps.filter(p=>!p.scores[s.id].met);const pct=Math.round(100*(ps.length-miss.length)/ps.length);
    if(pct>=80)return;
    const qc={mastery:0,doubt:0,mis:0,un:0};miss.forEach(p=>qc[p.scores[s.id].q]++);
    const why=qc.mis>0&&qc.mis>=qc.un*.6?'mis':(qc.un>=qc.doubt?'un':'doubt');
    gaps.push({unit:u,skill:s,pct,people:ps.length,miss:miss.length,qc,why,sev:(80-pct)*(why==='mis'?1.5:1)});
  }));
  gaps.sort((a,b)=>b.sev-a.sev);
  // simulated responses to the readiness check
  const Q=t.quiz.length?checkQs(t):pr.lessons.filter(l=>l.published&&l.quiz.length&&t.skills.some(s=>s.id===l.skill)).filter((l,i,a)=>a.findIndex(x=>x.skill===l.skill)===i).slice(0,5).map(l=>({skill:l.skill,...l.quiz[0]}));
  const resp=[];
  people.forEach(p=>Q.forEach((q,qi)=>{
    const v=p.scores[q.skill];if(!v)return;
    if(p.isYou){const r=qr[q.skill];if(r&&r.ans!=null)resp.push({p,qi,ans:r.ans,ok:r.ans===q.a,conf:r.c});return}
    if(hash(p.id+'r'+qi)%100>=91)return;
    const ok=hash(p.id+q.q)%100<v.k;
    const ans=ok?q.a:(v.q==='mis'?(q.a+1)%q.opts.length:(q.a+1+hash(p.id+qi)%(q.opts.length-1))%q.opts.length);
    resp.push({p,qi,ans,ok,conf:v.c});
  }));
  return {t,pr,people,used,cell,overall,unitScore,gaps,pairs,Q,resp};
}

const FIX={mis:{type:'correct',label:'Corrective micro-lesson + re-check',why:'Confident but wrong \u2014 the riskiest gap. Correct the misconception first.'},
  un:{type:'train',label:'Targeted training module',why:'Low knowledge and they know it. Teach the material.'},
  doubt:{type:'coach',label:'Practice reps & coaching',why:'They know it but hesitate. Build confidence with reps.'}};
const TYPE_NAME={correct:'Corrective lesson',train:'Training module',coach:'Coaching reps'};
function assignIv(unit,sid,why){
  const pr=P();if(pr.ivs.some(i=>i.unit===unit&&i.skill===sid&&i.status!=='done'))return false;
  const d=new Date();d.setDate(d.getDate()+14);
  pr.ivs.push({id:uid('i'),unit,skill:sid,skillName:skillName(tpl(pr),sid),type:FIX[why].type,owner:TEMPLATES[pr.tpl].owner,due:d.toLocaleDateString(undefined,{month:'short',day:'numeric'}),status:'planned',gain:null});save();return true;
}

/* ---------- navigation ---------- */
const PAGES={dashboard:['Readiness','\u25ce'],engine:['Readiness Engine','\u27f3'],documents:['Documents','\u25a3'],define:['Outcomes & roles','1'],knowledge:['Capture knowledge','2'],graph:['Knowledge graph','3'],content:['Create content','4'],measure:['Assess','5'],intervene:['Remediate','6'],analytics:['Analytics','\u25a4'],tasks:['Tasklists','\u2611'],courses:['My courses','\u25b6'],workspace:['Clients & projects','\u25a6'],users:['Users & roles','\u25c9'],mail:['Email & notices','\u2709'],security:['Security & access','\u26bf'],audit:['Audit log','\u2261'],account:['My account','\u25cc'],help:['Help & tour','?'],about:['About','i']};
const NAV={
 admin:[['',['about']],['Overview',['dashboard','engine','documents']],['Readiness Engine',['define','knowledge','graph','content','measure','intervene']],['Insights',['analytics','tasks']],['Administration',['workspace','users','mail','security','audit']],['Support',['help']]],
 leader:[['',['about']],['Overview',['dashboard','engine','documents']],['Readiness Engine',['define','knowledge','graph','content','measure','intervene']],['Insights',['analytics','tasks']],['Support',['help']]],
 learner:[['',['about']],['My readiness',['dashboard','courses','tasks','measure','documents']],['Support',['help']]]};
const NOPROJ=['workspace','users','mail','security','audit','account','help','about'];
const allowed=()=>NAV[S.role].flatMap(x=>x[1]).concat(['account']);
let page='dashboard';
function navHTML(){
  const pr=P();
  return NAV[S.role].map(([sec,ids])=>{ids=pr?ids:ids.filter(i=>NOPROJ.includes(i));return ids.length?(sec?`<div class="sec">${sec}</div>`:'')+ids.map(id=>{const [n,ic]=PAGES[id];const lbl=S.role==='learner'&&id==='tasks'?'My tasklist':S.role==='learner'&&id==='measure'?'Readiness check':n;
    return `<a href="#${id}" class="${page===id?'on':''}"><span class="step ${/\d/.test(ic)?'':'ic'}">${ic}</span>${lbl}</a>`}).join(''):''}).join('')+
    `<div class="foot">${pr?`${ESC(clientOf(pr).name)} \u00b7 ${ESC(pr.name)}<br>`:''}${ESC(S.me.name)} \u00b7 ${ROLE_NAME[S.me.role]}<br><span id="saveState">${ESC(saveMsg)}</span><br><span title="Application version">Muster v${ESC(S.settings.version||'')}</span></div>`;
}
const clientOf=pr=>S.clients.find(c=>c.id===pr.clientId)||{name:'\u2014'};

function heatHTML(D){
  const cols=D.used.length;
  let h=`<div class="scroll"><div class="heat" style="grid-template-columns:max-content repeat(${cols},minmax(64px,1fr))"><div class="h"></div>`;
  h+=D.used.map(s=>`<div class="h" title="${ESC(s.name)}">${ESC(s.name)}</div>`).join('');
  D.t.units.forEach(u=>{h+=`<div class="u">${ESC(u)}</div>`+D.used.map(s=>{const v=D.cell(u,s.id);return v===null?`<div class="cell na">\u2014</div>`:`<button class="cell ${tone(v)}" data-act="gap" title="${ESC(u)} \u00b7 ${ESC(s.name)}: ${v}% at target">${v}%</button>`}).join('')});
  return h+`</div></div><div class="legend"><span><i style="background:var(--tealbg);outline:1px solid var(--teal)"></i>80%+ at target</span><span><i style="background:var(--ambbg);outline:1px solid var(--amb)"></i>55\u201379%</span><span><i style="background:var(--redbg);outline:1px solid var(--red)"></i>Below 55%</span><span>Click a cell to plan remediation</span></div>`;
}

/* ---------- pages ---------- */
function pDashboard(D){
  if(S.role==='learner')return pMine(D);
  const worst=D.gaps[0];const units=D.t.units.map(u=>[u,D.unitScore(u)]).sort((a,b)=>a[1]-b[1]);
  const qc={mastery:0,doubt:0,mis:0,un:0};D.pairs.forEach(v=>qc[v.q]++);
  const open=D.pr.ivs.filter(i=>i.status!=='done').length;
  const title=worst?`${D.overall}% mission ready. ${worst.unit} on ${worst.skill.name} is the biggest gap.`:`${D.overall}% mission ready. No unit is below 80% on any skill.`;
  return `${welcomeBanner()}<h1>${ESC(title)}</h1><p class="sub">${ESC(clientOf(D.pr).name)} \u00b7 ${ESC(D.pr.name)}${D.t.mission?' \u00b7 '+ESC(D.t.mission):''} \u00b7 ${D.people.length} people across ${D.t.units.length} units.</p>
  <div class="kpis"><div class="kpi hero"><b>${D.overall}%</b><span>Skills at target proficiency</span></div>
  <div class="kpi"><b>${Math.round(100*qc.mastery/Math.max(1,D.pairs.length))}%</b><span>Mastery: right and sure</span></div>
  <div class="kpi"><b style="color:var(--red-ink)">${qc.mis}</b><span>Misinformed: sure but wrong</span></div>
  <div class="kpi"><b>${D.gaps.length}</b><span>Unit-skill gaps under 80%</span></div>
  <div class="kpi"><b>${open}</b><span>Remediations in flight</span></div></div>
  <div class="grid2"><div class="card"><h2>Readiness board</h2><p class="hint">Share of people in each unit who meet their role\u2019s target on each skill.</p>${heatHTML(D)}</div>
  <div class="card"><h2>Where the gaps come from</h2><p class="hint">Every person-skill plotted by knowledge and confidence. Red dots are confidently held misconceptions.</p><div class="fig" id="quadFig"></div></div></div>
  <div class="card mt"><h2>Readiness by unit</h2><div class="bars">${units.map(([u,v])=>`<div class="row"><span>${ESC(u)}</span><div class="track"><div class="fill" style="width:${v}%;background:${toneCol(v)}"></div></div><span class="v">${v}%</span></div>`).join('')}</div></div>`;
}

function pMine(D){
  const me=D.people.find(p=>p.isYou);const t=D.t;
  const rows=Object.entries(me.scores).map(([sid,v])=>`<tr><td data-l="Skill"><b>${ESC(skillName(t,sid))}</b></td><td class="num" data-l="Knowledge">${v.k}</td><td class="num" data-l="Confidence">${v.c}</td><td class="num" data-l="Proficiency">${v.p} / ${v.target}</td><td data-l="Status"><span class="pill ${QCLS[v.q]}">${QN[v.q]}</span> ${v.met?'<span class="ok">\u2713 ready</span>':'<span class="no">below target</span>'}</td></tr>`).join('');
  const taken=Object.values(D.pr.quiz).filter(r=>r.ans!=null).length;
  return `${welcomeBanner()}<h1>You are ${me.ready}% ready for your role as ${ESC(me.role.name)}.</h1><p class="sub">${ESC(me.unit)} \u00b7 ${ESC(D.pr.name)}. Scores on skills you have checked or studied come from your own answers.</p>
  <div class="kpis"><div class="kpi hero"><b>${me.ready}%</b><span>Of your required skills at target</span></div><div class="kpi"><b>${Object.values(me.scores).filter(v=>v.q==='mis').length}</b><span>Misinformed areas</span></div><div class="kpi"><b>${Object.keys(D.pr.done).length}</b><span>Courses completed</span></div><div class="kpi"><b>${taken}/5</b><span>Readiness check answered</span></div></div>
  <div class="card"><div class="row-form" style="justify-content:space-between;margin-bottom:8px"><h2>My readiness profile</h2><div class="row-form"><a class="btn" href="#courses">My courses</a><a class="btn pri" href="#measure">Take the readiness check</a></div></div><div class="scroll"><table class="stack"><thead><tr><th>Skill</th><th class="num">Knowledge</th><th class="num">Confidence</th><th class="num">Proficiency / target</th><th>Status</th></tr></thead><tbody>${rows}</tbody></table></div></div>`;
}

function drawQuad(D){
  const s=document.getElementById('quadFig');if(!s)return;
  const draw=()=>{const W=s.clientWidth,H=s.clientHeight;if(W<80||H<80)return;const m={l:38,r:12,t:12,b:34};const iw=W-m.l-m.r,ih=H-m.t-m.b;
    const x=v=>m.l+v/100*iw,y=v=>m.t+ih-v/100*ih;
    const pts=D.pairs.map((v,i)=>{const jx=(hash(i+'x')%7)-3,jy=(hash(i+'y')%7)-3;return `<circle cx="${(x(v.k)+jx).toFixed(1)}" cy="${(y(v.c)+jy).toFixed(1)}" r="3.4" fill="${QC[v.q]}" fill-opacity=".7"/>`}).join('');
    const qc={mastery:0,doubt:0,mis:0,un:0};D.pairs.forEach(v=>qc[v.q]++);
    const lab=(t,n,X,Y,a,col)=>`<text x="${X}" y="${Y}" text-anchor="${a}" font-size="13" font-weight="800" fill="${col}">${t} \u00b7 ${n}</text>`;
    s.innerHTML=`<svg viewBox="0 0 ${W} ${H}"><rect x="${x(60)}" y="${m.t}" width="${x(100)-x(60)}" height="${y(60)-m.t}" fill="var(--tealbg)" opacity=".55"/><rect x="${m.l}" y="${m.t}" width="${x(60)-m.l}" height="${y(60)-m.t}" fill="var(--redbg)" opacity=".55"/>
    <line x1="${x(60)}" x2="${x(60)}" y1="${m.t}" y2="${m.t+ih}" stroke="var(--line)" stroke-width="1.5"/><line x1="${m.l}" x2="${m.l+iw}" y1="${y(60)}" y2="${y(60)}" stroke="var(--line)" stroke-width="1.5"/>
    <line x1="${m.l}" x2="${m.l+iw}" y1="${m.t+ih}" y2="${m.t+ih}" stroke="var(--slate)"/><line x1="${m.l}" x2="${m.l}" y1="${m.t}" y2="${m.t+ih}" stroke="var(--slate)"/>
    ${pts}
    ${lab('Misinformed',qc.mis,m.l+6,m.t+16,'start','var(--red)')}${lab('Mastery',qc.mastery,m.l+iw-6,m.t+16,'end','var(--teal)')}${lab('Uninformed',qc.un,m.l+6,m.t+ih-8,'start','var(--slate)')}${lab('Doubt',qc.doubt,m.l+iw-6,m.t+ih-8,'end','var(--blue)')}
    <text x="${m.l+iw/2}" y="${H-8}" text-anchor="middle" font-size="13" fill="var(--slate)">Knowledge \u2192</text><text transform="translate(14 ${m.t+ih/2}) rotate(-90)" text-anchor="middle" font-size="13" fill="var(--slate)">Confidence \u2192</text></svg>`};
  const ro=new ResizeObserver(draw);ro.observe(s);
}

function pEngine(D){
  const pr=D.pr;const mapped=D.used.filter(s=>pr.assets.some(a=>a.skills.includes(s.id))||pr.lessons.some(l=>l.skill===s.id)).length;
  const comps=pr.lessons.reduce((a,l)=>a+(l.completions||0),0);
  const st=[['define',1,'Define performance outcomes',pr.outcomes.length,'outcomes','Outcomes the mission depends on, linked to role skills.'],
    ['knowledge',2,'Capture knowledge',pr.assets.length,'sources','Imported PDFs, decks and video, plus guided SME interviews.'],
    ['graph',3,'Build the knowledge graph',Math.round(100*mapped/Math.max(1,D.used.length))+'%','of skills sourced','Requirements mapped to duty-position competencies.'],
    ['content',4,'Create content',pr.lessons.filter(l=>l.published).length,'lessons live','Interactive lessons with quizzes generated from key facts.'],
    ['measure',5,'Assess learners',D.resp.length,'answers','Competency and confidence, not completion.'],
    ['intervene',6,'Remediate gaps',pr.ivs.filter(i=>i.status==='done').length+'/'+pr.ivs.length,'done','Short, targeted fixes matched to the cause of each gap.']];
  return `<h1>Readiness Engine: ${D.overall}% of required skills are at target.</h1><p class="sub">The engine ties outcomes, knowledge, content and assessment into one live readiness model for ${ESC(pr.name)}. Each step feeds the next; remediation loops back into assessment.</p>
  <div class="pipe">${st.map(([pg,n,t,v,u,d],i)=>`<a class="stage ${i===4?'hero':''}" href="#${pg}"><span class="n">${n}</span><b>${t}</b><span class="big">${v} <small>${u}</small></span><p>${d}</p></a>`).join('')}</div>
  <div class="grid2e"><div class="card"><h2>Outcomes at risk</h2><p class="hint">Readiness on the skills each outcome depends on.</p><div class="bars">${pr.outcomes.map(o=>{const vals=o.skills.map(s=>D.cell('all',s)).filter(v=>v!==null);const v=vals.length?Math.round(vals.reduce((a,b)=>a+b,0)/vals.length):0;return `<div class="row"><span style="white-space:normal;max-width:26ch">${ESC(o.name)}</span><div class="track"><div class="fill" style="width:${v}%;background:${toneCol(v)}"></div></div><span class="v">${v}%</span></div>`}).join('')||'<div class="empty">No outcomes defined yet.</div>'}</div></div>
  <div class="card"><h2>What the engine recommends next</h2>${engineNext(D,mapped)}</div></div>`;
}
function engineNext(D,mapped){
  const pr=D.pr;const out=[];
  const uncovered=D.used.filter(s=>!pr.assets.some(a=>a.skills.includes(s.id))&&!pr.lessons.some(l=>l.skill===s.id));
  if(uncovered.length)out.push([`${uncovered.length} required skills have no source material`,uncovered.slice(0,3).map(s=>s.name).join(', ')+(uncovered.length>3?'\u2026':''),'knowledge','Capture knowledge']);
  const noLesson=D.used.filter(s=>!pr.lessons.some(l=>l.published&&l.skill===s.id));
  if(noLesson.length)out.push([`${noLesson.length} skills have no published lesson`,'Turn captured material into interactive lessons.','content','Create content']);
  const mis=D.gaps.filter(g=>g.why==='mis');
  if(mis.length)out.push([`${mis.length} gaps are driven by confident misconceptions`,`Worst: ${mis[0].unit} on ${mis[0].skill.name}.`,'intervene','Remediate']);
  const notChecked=D.people.length-new Set(D.resp.map(r=>r.p.id)).size;
  if(notChecked>0)out.push([`${notChecked} people have not answered the readiness check`,'Assessment data is incomplete for them.','analytics','View analytics']);
  return out.map(([h,d,pg,b])=>`<div class="qcard"><b>${ESC(h)}</b><p class="hint" style="margin:3px 0 8px">${ESC(d)}</p><a class="btn sm" href="#${pg}">${b} \u2192</a></div>`).join('')||'<div class="empty">Every step is covered. Keep assessing to keep the model live.</div>';
}

function skillChecks(t,name,selected){return `<div class="checks">${t.skills.map(s=>`<label><input type="checkbox" name="${name}" value="${s.id}" ${selected&&selected.includes(s.id)?'checked':''}> ${ESC(s.name)}</label>`).join('')}</div>`}

function pDefine(D){
  const t=D.t;const pr=D.pr;
  const outs=pr.outcomes.map(o=>`<tr><td data-l="Outcome"><b>${ESC(o.name)}</b></td><td data-l="Measure">${ESC(o.metric)}</td><td data-l="Skills"><div class="chips">${o.skills.map(s=>`<span class="chip">${ESC(skillName(t,s))}</span>`).join('')}</div></td><td data-l=""><button class="btn sm" data-act="delout" data-id="${o.id}" type="button">Remove</button></td></tr>`).join('');
  const roleCards=t.roles.map(r=>{
    const req=Object.entries(r.req);
    const rows=req.map(([sid,l])=>{const s=t.skills.find(x=>x.id===sid);if(!s)return'';return `<tr><td data-l="Skill">${ESC(s.name)} <span class="hint" style="margin:0">\u00b7 ${ESC(s.dom)}</span></td><td data-l="Target level"><span class="lvl">${[1,2,3,4,5].map(n=>`<button type="button" class="${n===l?'on':''}" data-act="lvl" data-r="${r.id}" data-s="${sid}" data-l="${n}" title="${LVL_NAME[n]} (proficiency ${TARGET[n]})">${n}</button>`).join('')}</span></td><td class="num" data-l="Target">${TARGET[l]}</td><td data-l=""><button class="btn sm" data-act="unreq" data-r="${r.id}" data-s="${sid}" type="button">Remove</button></td></tr>`}).join('');
    const avail=t.skills.filter(s=>!r.req[s.id]);
    return `<div class="card"><div class="row-form" style="justify-content:space-between"><h2>${ESC(r.name)}</h2><span class="row-form"><span class="hint" style="margin:0">${req.length} required skills</span><button class="btn sm" data-act="delrole" data-r="${r.id}" type="button">${delArm===r.id?'Confirm remove':'Remove position'}</button></span></div>
    <div class="scroll"><table class="stack"><thead><tr><th>Skill</th><th>Target level (1\u20135)</th><th class="num">Proficiency</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>
    ${!t.skills.length?'<p class="hint">Add skills to the skill library above, then attach them here.</p>':''}${avail.length?`<div class="row-form" style="margin-top:10px"><select id="add-${r.id}" aria-label="Skill to add to ${ESC(r.name)}">${avail.map(s=>`<option value="${s.id}">${ESC(s.name)}</option>`).join('')}</select><button class="btn sm" data-act="req" data-r="${r.id}" type="button">Add requirement</button></div>`:''}</div>`}).join('');
  return `<h1>Define what ready means for ${ESC(pr.name)}.</h1><p class="sub">Start with the performance outcomes the mission depends on, then map each duty position to the skills and proficiency levels those outcomes need.</p>
  <div class="grid2e"><div class="card"><h2>Program basics</h2><p class="hint">The mission this readiness program supports.</p><form class="row-form" id="missionForm"><input type="text" id="mission" value="${ESC(t.mission||'')}" placeholder="Mission, e.g. Certify every crew for storm season" style="flex:1 1 260px" maxlength="160"><button class="btn pri" type="submit">Save</button></form></div>
  <div class="card"><h2>Teams</h2><p class="hint">${t.units.length} teams. Readiness is reported for each team (units, sites, shifts or companies).</p>
  <div class="chips" style="margin-bottom:12px">${t.units.map((u,i)=>`<span class="chip x">${ESC(u)} <button type="button" data-act="delunit" data-i="${i}" aria-label="Remove ${ESC(u)}">\u00d7</button></span>`).join('')||'<span class="chip warn">No teams yet</span>'}</div>
  <form class="row-form" id="unitForm"><input type="text" id="newUnit" placeholder="New team, e.g. Night shift" required style="flex:1 1 220px" maxlength="60"><button class="btn pri" type="submit">Add team</button></form></div></div>
  <div class="card"><h2>Performance outcomes</h2><p class="hint">The engine reports readiness against each outcome.</p>${pr.outcomes.length?`<div class="scroll"><table class="stack"><thead><tr><th>Outcome</th><th>How it\u2019s measured</th><th>Depends on</th><th></th></tr></thead><tbody>${outs}</tbody></table></div>`:'<div class="empty">No outcomes yet.</div>'}
  <form class="stackf mt" id="outForm"><div class="row-form"><input type="text" id="outName" placeholder="Outcome, e.g. Zero safety stand-downs" required style="flex:2 1 260px"><input type="text" id="outMetric" placeholder="Measure, e.g. 0 incidents" style="flex:1 1 180px"></div>${skillChecks(t,'outSkill')}<div><button class="btn pri" type="submit">Add outcome</button></div></form></div>
  <div class="card"><h2>Skill library</h2><p class="hint">${t.skills.length} skills. Add one and attach it to any role below.</p>
  <div class="chips" style="margin-bottom:12px">${t.skills.map(s=>`<span class="chip x">${ESC(s.name)} <button type="button" data-act="delskill" data-s="${s.id}" aria-label="Delete ${ESC(s.name)}">\u00d7</button></span>`).join('')}</div>
  <form class="row-form" id="skillForm"><input type="text" id="newSkill" placeholder="New skill, e.g. Night operations" required style="flex:1 1 220px"><input type="text" id="newDom" placeholder="Domain" style="flex:0 1 140px"><button class="btn pri" type="submit">Add skill</button></form></div>
  <div class="card"><h2>Duty positions</h2><p class="hint">${t.roles.length} positions. Each position lists the skills it needs and the level required.</p><form class="row-form" id="roleForm"><input type="text" id="newRole" placeholder="New position, e.g. Shift supervisor" required style="flex:1 1 240px" maxlength="60"><button class="btn pri" type="submit">Add position</button></form></div>
  ${roleCards}<p class="note">Levels: ${[1,2,3,4,5].map(n=>`${n} ${LVL_NAME[n]} (${TARGET[n]})`).join(' \u00b7 ')}.</p>`;
}

const IV_PROMPTS=['What task do you perform, and when does it matter most?','Walk through the critical steps in order.','What mistakes do new people make most often?','What do people believe that is wrong or out of date?','How do you know the job was done right?'];
function pKnowledge(D){
  const t=D.t;const pr=D.pr;
  const rows=pr.assets.map(a=>`<tr><td data-l="Source"><button class="linkbtn" type="button" data-act="docopen" data-id="${a.id}"><b>${ESC(a.name)}</b></button>${a.expert?`<div class="hint" style="margin:0">Expert: ${ESC(a.expert)}</div>`:''}</td><td data-l="Type"><span class="pill q-un">${ESC(a.kind)}</span></td><td class="num" data-l="Size">${a.size?a.size+' MB':'\u2014'}</td><td data-l="Skills"><div class="chips">${a.skills.map(s=>`<span class="chip">${ESC(skillName(t,s))}</span>`).join('')||'<span class="chip warn">Untagged</span>'}</div></td><td data-l="Added">${ESC(a.added)}</td><td data-l="">${a.kind==='SME interview'?`<button class="btn sm" data-act="draft" data-id="${a.id}" type="button">Draft lesson</button> `:''}${a.canEdit?`<button class="btn sm" data-act="delasset" data-id="${a.id}" type="button">${delArm===a.id?'Confirm remove':'Remove'}</button>`:''}</td></tr>`).join('');
  return `<h1>Capture knowledge: ${pr.assets.length} sources feed ${ESC(pr.name)}.</h1><p class="sub">Bring in existing PowerPoint, PDF and video material, or capture what your subject-matter experts know through a guided interview. Tag each source to the skills it teaches.</p>
  <div class="grid2e"><div class="card"><h2>Import training material</h2><p class="hint">PDF, PowerPoint, Word, spreadsheets, images or video, up to ${S.settings.maxUploadMB||50} MB each. Files are stored on your Muster server for this project. Open <a class="al" href="#documents">Documents</a> to share them.</p>
  <div class="stackf"><label>Tag new files with skill<select id="impSkill">${t.skills.map(s=>`<option value="${s.id}">${ESC(s.name)}</option>`).join('')}</select></label>
  <label>Choose files<input type="file" id="fileIn" multiple></label>${progHTML('imp')}</div></div>
  <div class="card"><h2>Guided SME interview</h2><p class="hint">Five prompts that pull out the steps, the common mistakes and the misconceptions an expert sees.</p>
  <form class="stackf" id="ivForm"><div class="row-form"><input type="text" id="ivExpert" placeholder="Expert\u2019s name and role" required style="flex:1 1 200px"><select id="ivSkill" aria-label="Skill this interview covers">${t.skills.map(s=>`<option value="${s.id}">${ESC(s.name)}</option>`).join('')}</select></div>
  ${IV_PROMPTS.map((q,i)=>`<label>${i+1}. ${q}<textarea id="ivA${i}" rows="2"></textarea></label>`).join('')}<div><button class="btn pri" type="submit">Save interview</button></div></form></div></div>
  <div class="card mt"><h2>Knowledge sources</h2>${pr.assets.length?`<div class="scroll"><table class="stack"><thead><tr><th>Source</th><th>Type</th><th class="num">Size</th><th>Teaches</th><th>Added</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>`:'<div class="empty">No sources yet. Import files or record an interview.</div>'}</div>`;
}

function pGraph(D){
  const t=D.t;const pr=D.pr;
  const doms=[...new Set(t.skills.map(s=>s.dom))];
  const rows=doms.map(d=>{const sk=t.skills.filter(s=>s.dom===d);return sk.map((s,i)=>{const v=D.cell('all',s.id);const src=pr.assets.filter(a=>a.skills.includes(s.id));const ls=pr.lessons.filter(l=>l.skill===s.id);const outs=pr.outcomes.filter(o=>o.skills.includes(s.id));const roles=t.roles.filter(r=>r.req[s.id]);
    return `<tr><td data-l="Domain">${i===0?`<b>${ESC(d)}</b>`:''}</td><td data-l="Skill"><b>${ESC(s.name)}</b></td><td class="num" data-l="Ready">${v===null?'<span class="no">not required</span>':`<b style="color:${toneInk(v)}">${v}%</b>`}</td><td data-l="Outcomes">${outs.length}</td><td data-l="Roles">${roles.map(r=>ESC(r.name)).join(', ')||'\u2014'}</td><td data-l="Sources"><div class="chips">${src.map(a=>`<span class="chip">${ESC(a.kind)}</span>`).join('')}${ls.map(l=>`<span class="chip">${l.published?'Lesson':'Draft'}</span>`).join('')}${roles.length&&!src.length&&!ls.length?'<span class="chip warn">No content</span>':''}</div></td></tr>`}).join('')}).join('');
  return `<h1>Knowledge graph: ${t.skills.length} skills in ${doms.length} domains.</h1><p class="sub">Every source, lesson and outcome is mapped to a taxonomy of domains and skills, and to the duty positions that need them. This is what the readiness model is built on.</p>
  <div class="card"><h2>Duty positions and the skills they need</h2><p class="hint">Each line links a duty position to a required skill. Thicker lines mean a higher target level; colour shows how many people are at target. Hover a position or skill to trace its links.</p><div class="fig" id="mapFig"></div><div class="legend"><span><i style="background:var(--teal)"></i>80%+ ready</span><span><i style="background:var(--amb)"></i>55\u201379%</span><span><i style="background:var(--red)"></i>Below 55%</span><span>Bars: share of people at target on each skill</span></div></div>
  <div class="card"><h2>Taxonomy</h2><div class="scroll"><table class="stack"><thead><tr><th>Domain</th><th>Skill</th><th class="num">Ready</th><th>Outcomes</th><th>Duty positions</th><th>Sources</th></tr></thead><tbody>${rows}</tbody></table></div></div>`;
}
function drawMap(D){
  const s=document.getElementById('mapFig');if(!s)return;
  const roles=D.t.roles;const doms=[...new Set(D.used.map(k=>k.dom))];
  const rows=[];doms.forEach(d=>{rows.push({h:d});D.used.filter(k=>k.dom===d).forEach(k=>rows.push({k,v:D.cell('all',k.id)||0,need:D.people.filter(p=>p.scores[k.id]).length}))});
  const RH=36,HH=30,TOP=40,BOT=10;
  const H=Math.max(TOP+rows.reduce((a,r)=>a+(r.h?HH:RH),0)+BOT,TOP+roles.length*58+BOT);
  s.style.minHeight=s.style.height=H+'px';
  const trunc=(t,px,cw)=>{const n=Math.max(4,Math.floor(px/cw));return t.length>n?t.slice(0,n-1)+'\u2026':t};
  const draw=()=>{
    const W=s.clientWidth;if(W<240)return;const sm=W<680;
    const padL=4,padR=4,rw=sm?Math.min(128,W*.34):Math.min(210,W*.22);
    const barW=sm?0:Math.min(150,W*.13),valW=46,lw=sm?Math.min(170,W*.36):Math.min(250,W*.22);
    const xN=W-padR-(barW?barW+14:0)-valW-lw-16,xL=xN+14,xV=xL+lw+valW,xB=xV+14;
    let y=TOP;const sp={};
    const right=rows.map(r=>{
      if(r.h){const yy=y+HH-9;y+=HH;return `<text x="${xN-7}" y="${yy}" class="kdom">${ESC(r.h.toUpperCase())}</text><line x1="${xN-7}" x2="${W-padR}" y1="${yy+6}" y2="${yy+6}" stroke="var(--line)"/>`}
      const cy=y+RH/2;y+=RH;sp[r.k.id]={y:cy,v:r.v};const c=toneCol(r.v);
      return `<g class="sn" data-s="${r.k.id}"><title>${ESC(r.k.name)}: ${r.v}% of ${r.need} people at target</title><rect x="${xN-10}" y="${cy-RH/2+2}" width="${W-padR-xN+10}" height="${RH-4}" rx="7" class="krow"/>
        <circle cx="${xN}" cy="${cy}" r="6.5" fill="${c}" stroke="var(--bg)" stroke-width="2"/>
        <text x="${xL}" y="${cy+4.5}" class="kname">${ESC(trunc(r.k.name,lw,7.3))}</text>
        <text x="${xV}" y="${cy+4.5}" text-anchor="end" class="kval" fill="${c}">${r.v}%</text>
        ${barW?`<rect x="${xB}" y="${cy-4}" width="${barW}" height="8" rx="4" fill="var(--panel)"/><rect x="${xB}" y="${cy-4}" width="${Math.max(4,barW*r.v/100)}" height="8" rx="4" fill="${c}"/>`:''}</g>`}).join('');
    const span=H-TOP-BOT,step=span/roles.length;
    const rp=roles.map((r,i)=>{const ps=D.people.filter(p=>p.role.id===r.id);const rd=ps.length?Math.round(ps.reduce((a,p)=>a+p.ready,0)/ps.length):0;return {r,y:TOP+step*(i+.5),rd,n:Object.keys(r.req).filter(k=>sp[k]).length}});
    const x1=padL+rw,x2=xN-8,xm=(x1+x2)/2;
    const links=rp.flatMap(a=>Object.entries(a.r.req).filter(([k])=>sp[k]).map(([k,l])=>`<path class="lk" data-r="${a.r.id}" data-s="${k}" d="M${x1} ${a.y.toFixed(1)}C${xm} ${a.y.toFixed(1)} ${xm} ${sp[k].y} ${x2} ${sp[k].y}" stroke="${toneCol(sp[k].v)}" stroke-width="${(1+l*.55).toFixed(2)}"/>`)).join('');
    const left=rp.map(a=>`<g class="rn" data-r="${a.r.id}"><title>${ESC(a.r.name)}: ${a.n} required skills, ${a.rd}% average readiness</title><rect x="${padL}" y="${(a.y-21).toFixed(1)}" width="${rw}" height="42" rx="10" fill="var(--pri)"/>
      <rect x="${padL+rw-6}" y="${(a.y-21).toFixed(1)}" width="6" height="42" fill="${toneCol(a.rd)}" clip-path="inset(0 round 0 10px 10px 0)"/>
      <text x="${padL+12}" y="${(a.y-3).toFixed(1)}" class="krole">${ESC(trunc(a.r.name,rw-26,7.6))}</text>
      <text x="${padL+12}" y="${(a.y+13).toFixed(1)}" class="krsub">${sm?`${a.rd}% ready`:`${a.n} skills \u00b7 ${a.rd}% ready`}</text></g>`).join('');
    const head=`<text x="${padL}" y="18" class="khead">DUTY POSITIONS</text><text x="${xN-7}" y="18" class="khead">SKILLS BY DOMAIN</text><text x="${xV}" y="18" text-anchor="end" class="khead">READY</text>${barW?`<text x="${xB}" y="18" class="khead">PEOPLE AT TARGET</text>`:''}`;
    s.innerHTML=`<svg class="kg" viewBox="0 0 ${W} ${H}" width="${W}" height="${H}" role="img" aria-label="Knowledge graph: ${roles.length} duty positions linked to ${D.used.length} required skills">${head}<g>${links}</g>${right}${left}</svg>`;
  };
  s.onmouseover=e=>{const svg=s.querySelector('svg');if(!svg)return;const g=e.target.closest('[data-r],[data-s]');svg.querySelectorAll('.on').forEach(x=>x.classList.remove('on'));
    if(!g||!g.closest('.rn,.sn')){svg.classList.remove('hl');return}
    const r=g.closest('.rn'),k=g.closest('.sn');svg.classList.add('hl');
    svg.querySelectorAll('.lk').forEach(p=>{if((r&&p.dataset.r===r.dataset.r)||(k&&p.dataset.s===k.dataset.s)){p.classList.add('on');svg.querySelector(`.sn[data-s="${p.dataset.s}"]`).classList.add('on');svg.querySelector(`.rn[data-r="${p.dataset.r}"]`).classList.add('on')}});
    (r||k).classList.add('on')};
  s.onmouseleave=()=>{const svg=s.querySelector('svg');if(svg){svg.classList.remove('hl');svg.querySelectorAll('.on').forEach(x=>x.classList.remove('on'))}};
  const ro2=new ResizeObserver(draw);ro2.observe(s);
}

function pContent(D){
  const t=D.t;const pr=D.pr;
  const list=pr.lessons.map(l=>`<tr><td data-l="Lesson"><b>${ESC(l.title)}</b></td><td data-l="Skill">${ESC(skillName(t,l.skill))}</td><td data-l="Status">${l.published?'<span class="pill q-mastery">Published</span>':'<span class="pill q-un">Draft</span>'}</td><td class="num" data-l="Questions">${(l.quiz||[]).length}</td><td class="num" data-l="Completions">${l.completions||0}</td><td data-l=""><button class="btn sm" data-act="editl" data-id="${l.id}" type="button">Edit</button></td></tr>`).join('');
  let ed='';const L=pr.lessons.find(l=>l.id===editLesson);
  if(L){ed=`<div class="card"><div class="row-form" style="justify-content:space-between"><h2>Edit lesson</h2><button class="btn sm" data-act="closel" type="button">Close</button></div>
  <form class="stackf" id="lessonForm"><label>Title<input type="text" id="lTitle" value="${ESC(L.title)}" required></label>
  <label>Skill<select id="lSkill">${t.skills.map(s=>`<option value="${s.id}" ${s.id===L.skill?'selected':''}>${ESC(s.name)}</option>`).join('')}</select></label>
  <div><div class="hint" style="margin:0 0 4px;font-weight:700">Built from sources</div><div class="checks">${pr.assets.map(a=>`<label><input type="checkbox" name="lAsset" value="${a.id}" ${L.assets.includes(a.id)?'checked':''}> ${ESC(a.name)}</label>`).join('')||'<span class="hint">No sources captured yet.</span>'}</div></div>
  <label>Lesson text<textarea id="lBody" rows="6">${ESC(L.body)}</textarea></label>
  <label>Key facts, one per line as \u201cPrompt | Answer\u201d<textarea id="lFacts" rows="5">${ESC((L.facts||[]).map(f=>f.join(' | ')).join('\n'))}</textarea></label>
  <div class="row-form"><button class="btn pri" type="submit">Save</button><button class="btn" type="button" data-act="genq">Generate quiz from key facts</button><button class="btn" type="button" data-act="publ">${L.published?'Unpublish':'Publish'}</button><button class="btn warn" type="button" data-act="dell">Delete</button></div></form>
  <h3 class="mt">Quiz preview \u00b7 ${L.quiz.length} questions</h3>${L.quiz.length?L.quiz.map((q,i)=>`<div class="qcard"><b>${i+1}. ${ESC(q.q)}</b><div class="hint" style="margin:4px 0 0">${q.opts.map((o,j)=>j===q.a?`<b class="ok">\u2713 ${ESC(o)}</b>`:ESC(o)).join(' \u00b7 ')}</div></div>`).join(''):'<p class="hint">Add at least two key facts, then generate. Each fact becomes a question; the other answers become the distractors.</p>'}
  <p class="note">Learners rate their confidence on every question, so the quiz feeds the knowledge-vs-confidence model.</p></div>`}
  const live=pr.lessons.filter(l=>l.published).length;
  return `<h1>Create content: ${live} lesson${live===1?'':'s'} live for ${ESC(pr.name)}.</h1><p class="sub">Turn captured material into short interactive lessons. Each lesson targets one skill and ends with a confidence-rated quiz built from its key facts. You keep editorial control over every word.</p>
  <div class="card"><div class="row-form" style="justify-content:space-between;margin-bottom:6px"><h2>Lessons</h2><button class="btn pri" data-act="newl" type="button">New lesson</button></div>${pr.lessons.length?`<div class="scroll"><table class="stack"><thead><tr><th>Lesson</th><th>Skill</th><th>Status</th><th class="num">Questions</th><th class="num">Completions</th><th></th></tr></thead><tbody>${list}</tbody></table></div>`:'<div class="empty">No lessons yet.</div>'}</div>${ed}`;
}

function pCourses(D){
  const pr=D.pr;const me=D.people.find(p=>p.isYou);
  const mine=pr.lessons.filter(l=>l.published);
  if(quizRun&&quizRun.src==='lesson'){const L=pr.lessons.find(l=>l.id===quizRun.lessonId);return `<h1>${ESC(L.title)}</h1><p class="sub">${ESC(skillName(D.t,L.skill))}</p><div class="card">${quizHTML(D)}</div>`}
  const L=mine.find(l=>l.id===openLesson);
  if(L)return `<h1>${ESC(L.title)}</h1><p class="sub">${ESC(skillName(D.t,L.skill))} \u00b7 ${L.quiz.length} questions</p><div class="card"><div class="lessonbody">${ESC(L.body)}</div>
  ${L.facts&&L.facts.length?`<h3>Key facts</h3><div class="scroll"><table><tbody>${L.facts.map(f=>`<tr><td><b>${ESC(f[0])}</b></td><td>${ESC(f[1])}</td></tr>`).join('')}</tbody></table></div>`:''}
  <div class="row-form mt">${L.quiz.length?`<button class="btn pri" data-act="lstart" data-id="${L.id}" type="button">Take the quiz</button>`:''}<button class="btn" data-act="lback" type="button">Back to courses</button></div></div>`;
  return `<h1>My courses</h1><p class="sub">Short lessons for your role as ${ESC(me.role.name)}. Each ends with a quiz; how sure you are counts as much as the answer.</p>
  <div class="card">${mine.length?`<div class="scroll"><table class="stack"><thead><tr><th>Lesson</th><th>Skill</th><th>For your role</th><th>Status</th><th></th></tr></thead><tbody>${mine.map(l=>`<tr><td data-l="Lesson"><b>${ESC(l.title)}</b></td><td data-l="Skill">${ESC(skillName(D.t,l.skill))}</td><td data-l="For your role">${me.scores[l.skill]?'Required':'Optional'}</td><td data-l="Status">${pr.done[l.id]!=null?`<span class="pill q-mastery">Done \u00b7 ${pr.done[l.id]}%</span>`:'<span class="pill q-un">Not started</span>'}</td><td data-l=""><button class="btn sm pri" data-act="lopen" data-id="${l.id}" type="button">${pr.done[l.id]!=null?'Review':'Start'}</button></td></tr>`).join('')}</tbody></table></div>`:'<div class="empty">No published lessons yet.</div>'}</div>`;
}

function pMeasure(D){
  const quiz=(!quizRun||quizRun.src==='check')?quizHTML(D):'';
  if(S.role==='learner')return `<h1>Readiness check</h1><p class="sub">Five questions from your program. For each one, pick an answer and then say how sure you are. Being sure and wrong is the gap leaders most need to see.</p><div class="card">${quiz}</div>`;
  const units=D.t.units;const u=units.includes(S.unit)?S.unit:units[0];
  const ps=D.people.filter(p=>p.unit===u);
  const rows=ps.map(p=>{const v=Object.entries(p.scores);const qc={mastery:0,doubt:0,mis:0,un:0};v.forEach(([,x])=>qc[x.q]++);
    return `<tr><td data-l="Name"><b>${ESC(p.name)}</b></td><td data-l="Role">${ESC(p.role.name)}</td><td class="num" data-l="Ready"><b style="color:${toneInk(p.ready)}">${p.ready}%</b></td><td data-l="Skills"><div class="dots">${v.map(([sid,x])=>`<span class="dot" style="background:${QC[x.q]}" title="${ESC(skillName(D.t,sid))}: ${QN[x.q]}, proficiency ${x.p}/${x.target}"></span>`).join('')}</div></td><td data-l="Profile">${['mis','un','doubt'].filter(q=>qc[q]).map(q=>`<span class="pill ${QCLS[q]}">${qc[q]} ${QN[q]}</span>`).join(' ')||'<span class="pill q-mastery">All mastery</span>'}</td></tr>`}).join('');
  return `<h1>Assess: ${ESC(u)} is ${D.unitScore(u)}% ready.</h1><p class="sub">Ongoing assessment of knowledge, confidence and proficiency for every person, scored against their duty position \u2014 competency, not completion.</p>
  <div class="card"><div class="row-form" style="justify-content:space-between;margin-bottom:6px"><h2>Team roster</h2><label class="ctl" for="unitSel">Unit <select id="unitSel">${units.map(x=>`<option ${x===u?'selected':''}>${ESC(x)}</option>`).join('')}</select></label></div>
  <div class="legend" style="margin:0 0 8px">${Object.keys(QN).map(q=>`<span><i style="background:${QC[q]}"></i>${QN[q]}</span>`).join('')}</div>
  <div class="scroll"><table class="stack"><thead><tr><th>Name</th><th>Role</th><th class="num">Ready</th><th>Each required skill</th><th>Gaps</th></tr></thead><tbody>${rows}</tbody></table></div></div>
  <div class="card"><h2>Readiness check</h2><p class="hint">The learner experience: answer, then rate confidence. Results update your own row in ${ESC(units[0])}.</p>${quiz}</div>`;
}

function quizHTML(D){
  if(!quizRun){
    const Q=D.Q;const res=D.pr.quiz;const done=Object.values(res).filter(r=>r.ans!=null).length;
    const summary=done?`<div class="scroll" style="margin-bottom:12px"><table class="stack"><thead><tr><th>Question</th><th>Your answer</th><th>Result</th></tr></thead><tbody>${Q.map(q=>{const r=res[q.skill];if(!r||r.ans==null)return'';return `<tr><td data-l="Question">${ESC(q.q)}</td><td data-l="Answer">${ESC(q.opts[r.ans])}${r.ans===q.a?'':`<br><span class="hint">Correct: ${ESC(q.opts[q.a])}</span>`}</td><td data-l="Result"><span class="pill ${QCLS[quad(r.k,r.c)]}">${QN[quad(r.k,r.c)]}</span></td></tr>`}).join('')}</tbody></table></div>`:'';
    return `<div class="quiz">${summary}<button class="btn pri" data-act="qstart" type="button">${done?'Retake the check':'Start the 5-question check'}</button></div>`;
  }
  const qs=quizRun.qs;const i=quizRun.i;const q=qs[i];
  const order=q.opts.map((_,j)=>j).sort((a,b)=>hash(q.q+a)-hash(q.q+b));
  return `<div class="quiz"><div class="progress"><div style="width:${i/qs.length*100}%"></div></div><div class="hint">Question ${i+1} of ${qs.length} \u00b7 ${ESC(skillName(D.t,q.skill))}</div>
  <div class="qtext">${ESC(q.q)}</div>${order.map(o=>`<button type="button" class="opt ${quizRun.sel===o?'sel':''}" data-act="qopt" data-o="${o}">${ESC(q.opts[o])}</button>`).join('')}
  ${quizRun.sel!==null?`<div class="hint" style="margin-top:12px">How sure are you?</div><div class="conf">${[['sure','I\u2019m sure'],['think','I think so'],['guess','Just guessing']].map(([k,l])=>`<button type="button" class="btn" data-act="qconf" data-c="${k}">${l}</button>`).join('')}</div>`:''}
  <div style="margin-top:14px"><button class="btn sm" data-act="qcancel" type="button">Cancel</button></div></div>`;
}

function pIntervene(D){
  const ivs=D.pr.ivs;
  const gapRows=D.gaps.slice(0,12).map((g,ix)=>{const f=FIX[g.why];const has=ivs.some(i=>i.unit===g.unit&&i.skill===g.skill.id&&i.status!=='done');
    return `<tr><td data-l="Unit"><b>${ESC(g.unit)}</b></td><td data-l="Skill">${ESC(g.skill.name)}</td><td class="num" data-l="At target"><b style="color:${toneInk(g.pct)}">${g.pct}%</b> <span class="hint">${g.people-g.miss}/${g.people}</span></td><td data-l="Why"><span class="pill ${QCLS[g.why]}">${QN[g.why]}</span><div class="hint" style="margin:3px 0 0;max-width:34ch">${f.why}</div></td><td data-l="Recommended">${f.label}</td><td data-l="">${has?'<span class="hint">Planned</span>':`<button class="btn sm pri" type="button" data-act="assign" data-ix="${ix}">Assign</button>`}</td></tr>`}).join('');
  const col=(st,title)=>{const list=ivs.filter(i=>i.status===st);return `<div class="col"><h3><span>${title}</span><span>${list.length}</span></h3>${list.map(iv=>`<div class="iv"><b>${ESC(TYPE_NAME[iv.type])}: ${ESC(skillName(D.t,iv.skill))}</b><div class="meta">${ESC(iv.unit)} \u00b7 Owner ${ESC(iv.owner)} \u00b7 Due ${ESC(iv.due)}${iv.gain!=null?` \u00b7 <span class="gain">+${iv.gain} pts at target</span>`:''}</div>${st==='planned'?`<button class="btn sm" data-act="ivgo" data-id="${iv.id}" type="button">Start</button> <button class="btn sm" data-act="ivdel" data-id="${iv.id}" type="button">Remove</button>`:st==='active'?`<button class="btn sm pri" data-act="ivdone" data-id="${iv.id}" type="button">Mark complete</button>`:''}</div>`).join('')||'<div class="empty">None</div>'}</div>`};
  return `<h1>Remediate: ${D.gaps.length} gaps, ${D.gaps.filter(g=>g.why==='mis').length} driven by misinformation.</h1><p class="sub">Muster finds where each gap is and why it exists, then recommends the fix that matches the cause. Completing a remediation re-measures the unit.</p>
  <div class="card"><h2>Gaps ranked by risk</h2><p class="hint">Misinformed gaps are weighted higher: confident errors cause operational failures.</p>${D.gaps.length?`<div class="scroll"><table class="stack"><thead><tr><th>Unit</th><th>Skill</th><th class="num">At target</th><th>Root cause</th><th>Recommended</th><th></th></tr></thead><tbody>${gapRows}</tbody></table></div>`:'<div class="empty">No gaps under 80%. Raise targets in Outcomes & roles to stretch the force.</div>'}</div>
  <div class="card"><h2>Remediation plan</h2><div class="board">${col('planned','Planned')}${col('active','In progress')}${col('done','Complete')}</div></div>`;
}

function pAnalytics(D){
  const t=D.t;const Q=D.Q;const R=D.resp;
  const learners=new Set(R.map(r=>r.p.id));
  const possible=D.people.reduce((a,p)=>a+Q.filter(q=>p.scores[q.skill]).length,0);
  const avg=R.length?Math.round(100*R.filter(r=>r.ok).length/R.length):0;
  const completed=D.people.filter(p=>{const need=Q.map((q,i)=>i).filter(i=>p.scores[Q[i].skill]);return need.length&&need.every(i=>R.some(r=>r.p===p&&r.qi===i))}).length;
  // questions
  const qstats=Q.map((q,qi)=>{const rs=R.filter(r=>r.qi===qi);const miss=rs.filter(r=>!r.ok);const dist=q.opts.map((_,j)=>rs.filter(r=>r.ans===j).length);const confWrong=miss.filter(r=>r.conf>=60).length;return {q,qi,n:rs.length,miss,rate:rs.length?Math.round(100*miss.length/rs.length):0,dist,confWrong}}).sort((a,b)=>b.rate-a.rate);
  const qcards=qstats.map(s=>`<div class="qcard"><div class="row-form" style="justify-content:space-between"><b style="max-width:60ch">${ESC(s.q.q)}</b><span class="pill ${s.rate>=40?'q-mis':s.rate>=20?'q-doubt':'q-mastery'}">${s.rate}% missed</span></div>
    <div class="hint" style="margin:2px 0 8px">${ESC(skillName(t,s.q.skill))} \u00b7 ${s.n} responses \u00b7 ${s.confWrong} wrong answers given with confidence</div>
    <div class="dist">${s.q.opts.map((o,j)=>{const pct=s.n?Math.round(100*s.dist[j]/s.n):0;return `<div class="row"><div class="bar"><span style="width:${pct}%;background:${j===s.q.a?'var(--tealbg)':s.dist[j]?'var(--redbg)':'transparent'}"></span><em>${j===s.q.a?'\u2713 ':''}${ESC(o)}</em></div><span class="num">${pct}%</span></div>`}).join('')}</div>
    ${s.miss.length?`<details style="margin-top:6px"><summary class="hint" style="cursor:pointer;margin:0">Affected learners (${s.miss.length})</summary><div class="chips" style="margin-top:6px">${s.miss.map(r=>`<span class="chip">${ESC(r.p.name)} \u00b7 ${ESC(r.p.unit)}</span>`).join('')}</div></details>`:''}</div>`).join('');
  // domains
  const doms=[...new Set(D.used.map(s=>s.dom))].map(d=>{const vals=D.people.flatMap(p=>Object.entries(p.scores).filter(([sid])=>(t.skills.find(s=>s.id===sid)||{}).dom===d).map(([,v])=>v.p));return [d,vals.length?Math.round(vals.reduce((a,b)=>a+b,0)/vals.length):0]}).sort((a,b)=>a[1]-b[1]);
  // patterns
  const skillAvg=D.used.map(s=>[s,D.cell('all',s.id)]).filter(x=>x[1]!==null).sort((a,b)=>b[1]-a[1]);
  // instructors
  const inst=t.units.map((u,i)=>{const rs=R.filter(r=>r.p.unit===u);const ps=D.people.filter(p=>p.unit===u);const poss=ps.reduce((a,p)=>a+Q.filter(q=>p.scores[q.skill]).length,0);return {name:t.instructors[i]||'\u2014',u,n:ps.length,score:rs.length?Math.round(100*rs.filter(r=>r.ok).length/rs.length):0,rr:poss?Math.round(100*rs.length/poss):0,ready:D.unitScore(u)}});
  const iu=S.instr&&inst.some(x=>x.name===S.instr)?S.instr:'all';
  const instShown=iu==='all'?inst:inst.filter(x=>x.name===iu);
  // at risk
  const risk=D.people.map(p=>{const v=Object.entries(p.scores);const mis=v.filter(([,x])=>x.q==='mis').length;const worst=v.filter(([,x])=>!x.met).sort((a,b)=>(a[1].p-a[1].target)-(b[1].p-b[1].target))[0];return {p,mis,worst}}).filter(x=>x.p.ready<50||x.mis>=2).sort((a,b)=>a.p.ready-b.p.ready).slice(0,10);
  return `<h1>Analytics: ${avg}% average score, ${risk.length} learners flagged at risk.</h1><p class="sub">Drill from the cohort down to knowledge patterns, domains, single questions, instructors and individual learners.</p>
  <div class="kpis"><div class="kpi"><b>${D.people.length}</b><span>Enrolled learners</span></div><div class="kpi hero"><b>${avg}%</b><span>Average check score</span></div><div class="kpi"><b>${completed}</b><span>Checks completed</span></div><div class="kpi"><b>${possible?Math.round(100*R.length/possible):0}%</b><span>Response rate</span></div><div class="kpi"><b>${learners.size}</b><span>Active this cycle</span></div></div>
  <div class="grid2e"><div class="card"><h2>Knowledge patterns</h2><p class="hint">Organisation-wide strengths and gaps, by share of people at target.</p>
   <h3>Strengths</h3><div class="bars">${skillAvg.slice(0,3).map(([s,v])=>`<div class="row"><span>${ESC(s.name)}</span><div class="track"><div class="fill" style="width:${v}%;background:${toneCol(v)}"></div></div><span class="v">${v}%</span></div>`).join('')}</div>
   <h3 class="mt">Gaps</h3><div class="bars">${skillAvg.slice(-3).reverse().map(([s,v])=>`<div class="row"><span>${ESC(s.name)}</span><div class="track"><div class="fill" style="width:${v}%;background:${toneCol(v)}"></div></div><span class="v">${v}%</span></div>`).join('')}</div></div>
  <div class="card"><h2>Domain proficiency</h2><p class="hint">Average proficiency score (0\u2013100) across each knowledge domain.</p><div class="bars">${doms.map(([d,v])=>`<div class="row"><span>${ESC(d)}</span><div class="track"><div class="fill" style="width:${v}%;background:${toneCol(v)}"></div></div><span class="v">${v}</span></div>`).join('')}</div></div></div>
  <div class="card mt"><h2>Most-missed questions</h2><p class="hint">Readiness check questions ranked by miss rate, with the answer distribution and who missed them.</p>${qcards}</div>
  <div class="card"><div class="row-form" style="justify-content:space-between;margin-bottom:6px"><h2>Instructor quality</h2><label class="ctl" for="instSel">Instructor <select id="instSel"><option value="all">All instructors</option>${inst.map(x=>`<option ${x.name===iu?'selected':''}>${ESC(x.name)}</option>`).join('')}</select></label></div>
   <div class="scroll"><table class="stack"><thead><tr><th>Instructor</th><th>Unit</th><th class="num">Learners</th><th class="num">Avg score</th><th class="num">Response rate</th><th class="num">Unit readiness</th></tr></thead><tbody>${instShown.map(x=>`<tr><td data-l="Instructor"><b>${ESC(x.name)}</b></td><td data-l="Unit">${ESC(x.u)}</td><td class="num" data-l="Learners">${x.n}</td><td class="num" data-l="Avg score"><b style="color:${toneInk(x.score)}">${x.score}%</b></td><td class="num" data-l="Response rate">${x.rr}%</td><td class="num" data-l="Readiness">${x.ready}%</td></tr>`).join('')}</tbody></table></div></div>
  <div class="card"><h2>At-risk learners</h2><p class="hint">Under 50% ready, or holding two or more confident misconceptions. Each gets a recommended remediation.</p>${risk.length?`<div class="scroll"><table class="stack"><thead><tr><th>Learner</th><th>Unit \u00b7 role</th><th class="num">Ready</th><th>Misinformed</th><th>Recommended</th><th></th></tr></thead><tbody>${risk.map(x=>{const w=x.worst;const f=w?FIX[w[1].q==='mastery'?'doubt':w[1].q]:null;const has=w&&D.pr.ivs.some(i=>i.unit===x.p.unit&&i.skill===w[0]&&i.status!=='done');return `<tr><td data-l="Learner"><b>${ESC(x.p.name)}</b></td><td data-l="Unit \u00b7 role">${ESC(x.p.unit)} \u00b7 ${ESC(x.p.role.name)}</td><td class="num" data-l="Ready"><b style="color:${toneInk(x.p.ready)}">${x.p.ready}%</b></td><td data-l="Misinformed">${x.mis}</td><td data-l="Recommended">${w?`${f.label}: ${ESC(skillName(t,w[0]))}`:'\u2014'}</td><td data-l="">${w?(has?'<span class="hint">Planned</span>':`<button class="btn sm pri" type="button" data-act="riskassign" data-u="${ESC(x.p.unit)}" data-s="${w[0]}" data-q="${w[1].q==='mastery'?'doubt':w[1].q}">Assign</button>`):''}</td></tr>`}).join('')}</tbody></table></div>`:'<div class="empty">No learners at risk.</div>'}</div>`;
}

function taskState(pr,p,sid){const k=p.id+'|'+sid;if(k in pr.signoffs)return pr.signoffs[k];const v=p.scores[sid];return v.met?hash(k)%100<75:hash(k)%100<12}
function pTasks(D){
  const pr=D.pr;
  if(S.role==='learner'){const me=D.people.find(p=>p.isYou);const ts=Object.keys(me.scores);
    return `<h1>My tasklist: ${ts.filter(s=>taskState(pr,me,s)).length} of ${ts.length+1} done.</h1><p class="sub">Proficiency is tracked on and off the platform. Hands-on tasks are signed off by your leader; the readiness check completes itself.</p>
    <div class="card"><div class="scroll"><table class="stack"><thead><tr><th>Task</th><th>Skill</th><th>Type</th><th>Status</th></tr></thead><tbody>
    <tr><td data-l="Task"><b>Complete the readiness check</b></td><td data-l="Skill">All</td><td data-l="Type">Quiz</td><td data-l="Status">${Object.values(pr.quiz).filter(r=>r.ans!=null).length>=5?'<span class="ok">\u2713 Done</span>':'<a class="btn sm pri" href="#measure">Start</a>'}</td></tr>
    ${ts.map(s=>`<tr><td data-l="Task"><b>${ESC(TASKS[s]||'Demonstrate '+skillName(D.t,s))}</b></td><td data-l="Skill">${ESC(skillName(D.t,s))}</td><td data-l="Type">Hands-on</td><td data-l="Status">${taskState(pr,me,s)?'<span class="ok">\u2713 Signed off</span>':'<span class="no">Awaiting sign-off</span>'}</td></tr>`).join('')}</tbody></table></div></div>`}
  const units=D.t.units;const u=units.includes(S.unit)?S.unit:units[0];
  const roles=D.t.roles.filter(r=>D.people.some(p=>p.unit===u&&p.role===r));
  const total=D.people.reduce((a,p)=>a+Object.keys(p.scores).length,0);const done=D.people.reduce((a,p)=>a+Object.keys(p.scores).filter(s=>taskState(pr,p,s)).length,0);
  return `<h1>Tasklists: ${Math.round(100*done/Math.max(1,total))}% of hands-on tasks signed off.</h1><p class="sub">Each duty position has a hands-on task for every required skill. Leaders sign off tasks done off the platform; they count toward proficiency alongside quizzes.</p>
  <div class="card"><div class="row-form" style="justify-content:space-between;margin-bottom:6px"><h2>${ESC(u)}</h2><label class="ctl" for="unitSel">Unit <select id="unitSel">${units.map(x=>`<option ${x===u?'selected':''}>${ESC(x)}</option>`).join('')}</select></label></div>
  ${roles.map(r=>{const ps=D.people.filter(p=>p.unit===u&&p.role===r);const sk=Object.keys(r.req);return `<h3 class="mt">${ESC(r.name)}</h3><div class="scroll"><table class="tlist"><thead><tr><th>Task</th><th>Skill</th>${ps.map(p=>`<th style="text-align:center">${ESC(p.name.split(' ')[0])}</th>`).join('')}</tr></thead><tbody>${sk.map(s=>`<tr><td>${ESC(TASKS[s]||'Demonstrate '+skillName(D.t,s))}</td><td>${ESC(skillName(D.t,s))}</td>${ps.map(p=>`<td><input type="checkbox" data-sign="${ESC(p.id)}|${s}" ${taskState(pr,p,s)?'checked':''} aria-label="${ESC(p.name)}: ${ESC(TASKS[s]||s)}"></td>`).join('')}</tr>`).join('')}</tbody></table></div>`}).join('')}</div>`;
}

function pWorkspaceV1(){
  const cards=S.clients.map(c=>{const ps=S.projects.filter(p=>p.clientId===c.id);
    return `<div class="card" style="margin:0"><div class="row-form" style="justify-content:space-between"><h2>${ESC(c.name)}</h2><button class="btn sm warn" data-act="delclient" data-id="${c.id}" type="button">${delArm===c.id?'Confirm delete':'Delete'}</button></div><p class="hint">${ps.length} project${ps.length===1?'':'s'}</p>
    ${ps.map(p=>{const D=compute(p);return `<div class="proj ${p.id===S.cur?'cur':''}"><div><b>${ESC(p.name)}</b><div class="hint" style="margin:0">${TEMPLATES[p.tpl].label} \u00b7 ${D.people.length} people \u00b7 <b style="color:${toneInk(D.overall)}">${D.overall}% ready</b></div></div><div class="row-form"><button class="btn sm" data-act="members" data-id="${p.id}" type="button">Members (${p.members.length})</button>${p.id===S.cur?'<span class="pill q-mastery">Open</span>':`<button class="btn sm" data-act="open" data-id="${p.id}" type="button">Open</button>`}<button class="btn sm warn" data-act="delproj" data-id="${p.id}" type="button">${delArm===p.id?'Confirm':'Delete'}</button></div></div>`}).join('')||'<div class="empty">No projects yet.</div>'}</div>`}).join('');
  return `<h1>Clients & projects: ${S.clients.length} client${S.clients.length===1?'':'s'}, ${S.projects.length} readiness program${S.projects.length===1?'':'s'}.</h1><p class="sub">Each client has its own projects, and each project keeps separate outcomes, skills, documents, lessons, assessments and remediation. Use Members to choose who works on each project.</p>
  <div class="grid2e"><div class="card"><h2>Add a client</h2><form class="row-form" id="clientForm"><input type="text" id="cName" placeholder="Client name" required style="flex:1 1 200px"><input type="text" id="cProj" placeholder="First project (optional, starts blank)" style="flex:1 1 200px"><button class="btn pri" type="submit">Add client</button></form></div>
  <div class="card"><h2>Add a project</h2><form class="stackf" id="projForm"><div class="row-form"><select id="pClient" aria-label="Client">${S.clients.map(c=>`<option value="${c.id}" ${P()&&c.id===P().clientId?'selected':''}>${ESC(c.name)}</option>`).join('')}</select><select id="pTpl" aria-label="Starting template">${Object.entries(TEMPLATES).map(([k,t])=>`<option value="${k}" ${k==='blank'?'selected':''}>${k==='blank'?'Blank project: start from scratch':t.label+' template'}</option>`).join('')}</select></div><input type="text" id="pName" placeholder="Project name, e.g. Q2 recertification" required><div><button class="btn pri" type="submit" ${S.clients.length?'':'disabled'}>Create and open</button>${S.clients.length?'':' <span class="hint">Add a client first.</span>'}</div></form></div></div>
  <div class="card mt"><h2>Sample clients</h2><p class="hint">Add a ready-made client with its projects, outcomes, sample records, lesson and readiness check. Matching training files are in the repository\u2019s samples folder.</p>
  ${SAMPLE_SETS.map(([cn,ps,d],i)=>{const has=S.clients.some(c=>c.name===cn);return `<div class="proj"><div><b>${ESC(cn)}</b><div class="hint" style="margin:0">${ESC(d)} \u00b7 ${ps.map(x=>ESC(x[0])).join(', ')}</div></div><div class="row-form">${has?'<span class="pill q-mastery">Added</span>':`<button class="btn sm" type="button" data-act="addsample" data-i="${i}">Add</button>`}</div></div>`}).join('')}</div>
  <div class="clients mt">${cards}</div>`;
}

function permTable(){
  const perms=[['View own readiness, courses & documents',1,1,1],['Take readiness checks & lesson quizzes',1,1,1],['Upload documents & share their own files',1,1,1],['View unit rosters & analytics',1,1,0],['Edit outcomes, skills, lessons & project documents',1,1,0],['Assign remediation & sign off tasks',1,1,0],['Create clients & projects, choose members',1,0,0],['Manage users, roles, e-mail & audit log',1,0,0]];
  return `<div class="scroll"><table class="matrix"><thead><tr><th>Permission</th><th>Admin</th><th>Unit leader</th><th>Learner</th></tr></thead><tbody>${perms.map(p=>`<tr><td>${p[0]}</td>${p.slice(1).map(v=>`<td>${v?'<span class="ok">\u2713</span>':'<span class="no">\u2014</span>'}</td>`).join('')}</tr>`).join('')}</tbody></table></div><p class="note">Admins see every project. Unit leaders and learners see only the projects they are members of.</p>`;
}
function pSecurity(){
  return `<h1>Security & access</h1><p class="sub">Sign-in, role-based access, upload limits and deployment settings.</p>
  <div class="grid2e"><div class="card"><h2>Single sign-on</h2><p class="hint">The identity provider your organization plans to use.</p>
  <div class="row-form"><label class="ctl" for="ssoSel">Identity provider <select id="ssoSel">${['Okta','Microsoft Entra ID','Ping Identity','CAC / PIV smart card','Google Workspace'].map(o=>`<option ${S.sso===o?'selected':''}>${o}</option>`).join('')}</select></label></div>
  <p style="margin:14px 0 6px"><label><input type="checkbox" id="mfaChk" ${S.mfa?'checked':''}> Require multi-factor authentication</label></p>
  <p style="margin:0"><label><input type="checkbox" id="mobChk" ${S.mobile?'checked':''}> Allow iOS and Android app access</label></p></div>
  <div class="card"><h2>Deployment impact level</h2><p class="hint">Choose the hosting environment that matches your data classification.</p><div class="badges">${['IL2','IL4','IL5','IL6'].map(l=>`<button type="button" class="badge ${S.il===l?'on':''}" data-act="il" data-l="${l}">${l}</button>`).join('')}</div>
  <p class="note">${{IL2:'Public and non-critical mission information.',IL4:'Controlled Unclassified Information (CUI).',IL5:'Higher-sensitivity CUI and National Security Systems.',IL6:'Classified information up to SECRET.'}[S.il]}</p></div></div>
  <div class="card mt"><h2>Uploads & sharing</h2><form class="row-form" id="limitsForm"><label class="ctl">Largest upload (MB) <input type="number" id="secMax" min="1" max="2048" value="${S.settings.maxUploadMB||50}" style="width:6.5em"></label><label class="ctl">Longest share link (days) <input type="number" id="secDays" min="1" max="365" value="${S.settings.linkMaxDays||30}" style="width:6em"></label><button class="btn pri" type="submit">Save limits</button></form>
  <p class="note">Your host also limits upload size (PHP upload_max_filesize and post_max_size). Program files, scripts and web pages are always blocked.</p></div>
  <div class="card"><h2>Role-based access</h2>${permTable()}
  <p class="note">Muster accounts use hashed passwords, a lockout after repeated failed sign-ins, session and CSRF protection, and a full <a class="al" href="#audit">audit log</a>. The identity provider and impact level are recorded settings; connecting a real SSO provider needs a separate integration.</p></div>`;
}

function welcomeBanner(){return S.toured?'':`<div class="welcome"><div><b>New to Muster?</b> <span class="hint" style="margin:0">A 2-minute guided tour shows you where everything is.</span></div><div class="row-form"><button class="btn sm" type="button" data-act="dismisswelcome">Not now</button><button class="btn sm pri" type="button" data-act="tour">Start the tour</button></div></div>`}
const GLOSS=[['Readiness','The share of required skills where a person meets the target proficiency for their role. Unit and overall readiness add these up.'],
 ['Target level (1\u20135)','How good a role needs to be at a skill: 1 Aware, 2 Basic, 3 Proficient, 4 Advanced, 5 Expert. Each maps to a proficiency score from 40 to 90.'],
 ['Mastery','Knows the material and is confident. No action needed.'],['Doubt','Knows the material but hesitates. Fix with practice and coaching.'],
 ['Misinformed','Confident but wrong. The riskiest gap: correct the misconception first.'],['Uninformed','Doesn\u2019t know and knows it. Fix with training.'],
 ['Outcome','A result the mission depends on, such as zero safety incidents. Outcomes are linked to the skills that drive them.'],
 ['Knowledge graph','The map of domains, skills, outcomes, roles and the content that teaches each skill.'],
 ['Remediation','A targeted fix assigned to a unit for one skill: a training module, a corrective lesson or coaching reps.'],
 ['Content package','What Content Curator makes from one document: sections mapped to skills, and drafted lessons, key facts, check questions, misconceptions and practice tasks, each citing the source.'],
 ['Avatar interview','An optional AI avatar that asks the SME interview questions out loud and drafts the answers into the form for you to approve.']];
const FAQ=[['Where do I start?','Pick a client and project in the header, then follow the Readiness Engine steps 1 to 6 in the left menu. The Readiness page always shows the current result.'],
 ['How do I add my own organization?','As an Admin, open Clients & projects. Add a client, create a project from the closest industry template, then add people under Users & roles and put them on the project.'],
 ['Why does the score change when I complete a remediation?','Completing a fix re-measures that unit on that skill, so the readiness board, analytics and engine update straight away.'],
 ['How do roles work?','Admins manage everything: clients, projects, users, e-mail and the audit log. Unit leaders edit the projects they are members of and manage remediation and sign-offs. Learners see their own readiness, courses, tasklist and documents.'],
 ['What does View as do?','Admins and unit leaders can preview the screens a lower role sees. It changes only what you see, not what you are allowed to do.'],
 ['How do I share a document?','Open Documents and click Details on a file. Share it with people in Muster, who get a notice and an e-mail, or create a secure link with an expiry date, an optional password and a download limit, and e-mail it to anyone.'],
 ['Who gets e-mail notices?','People with an e-mail address and notices turned on in My account. An admin connects the mail server under Email & notices. Notices cover shared documents, new project files, comments, new lessons, remediation, invitations and password resets.'],
 ['Where is my data saved?','On your Muster server: an SQLite database plus a private folder for uploaded files. Everyone on a project sees the same outcomes, lessons, documents and remediation plan.'],
 ['Is the quiz written by AI?','No. Muster builds each quiz itself: every key fact becomes one question, and the other facts\u2019 answers become the wrong choices. Key facts come from you, or are drafted by Content Curator and approved by you.'],
 ['How do I turn a document into training?','Open Curate content, pick a project document (Word, PDF, PowerPoint, Excel, text or Markdown) and select Curate. Muster splits it into sections, matches them to your skills and drafts lessons, key facts, check questions, misconceptions and practice tasks. Review each item, approve what is right, then add it to the project and create a formatted training document.'],
 ['Does Content Curator send my documents to an AI service?','Only if your administrator added an AI key and turned Curator on for your client. Text with Social Security numbers, card numbers, CUI or classification markings is never sent; Muster drafts those locally instead. Without a key, Curator drafts with built-in rules.'],
 ['Can I use Muster on an iPad or phone?','Yes. Below 1024 pixels wide (iPad portrait and phones) the menu moves behind the \u2630 button at the top left; tap it to open the menu, and tap a page, the \u00d7 button, outside the menu or Escape to close it. On phones the Client, Project and View as lists are at the top of that menu. On iPad landscape and smaller laptops the sidebar is narrower. Pages rearrange to fit the space they have.'],
 ['What is the avatar interviewer?','An optional AI avatar on Capture knowledge that asks the expert interview questions out loud, one at a time, and drafts each answer into the form. Nothing is saved until you review and approve it. Transcripts are text only; audio is never stored.']];
function pAbout(){
  const v=ESC(S.settings.version||''),mods=[PAGES.avatars?'AI avatar interviewer':'',PAGES.curate?'Content Curator':''].filter(Boolean);
  return `<h1>About Muster</h1><p class="sub">The human readiness platform: know who is ready, and fix what is not.</p>
  <div class="grid2"><div class="card"><h2>What Muster does</h2><p>Muster measures whether people are ready to do their jobs, not just whether they finished training. It maps the skills each role needs, captures what experts know, builds short lessons, checks knowledge and confidence together, and shows leaders which gaps are dangerous and how to close them.</p>
   <dl class="about-dl"><dt>Version</dt><dd>Muster v${v}</dd><dt>Optional modules</dt><dd>${mods.length?mods.join(' \u00b7 '):'None installed'}</dd><dt>Built with</dt><dd>PHP and SQLite: one file plus optional module folders. Accessible (WCAG 2.1 AA) and responsive on laptops, iPads and phones.</dd></dl></div>
  <div class="card about-credit"><h2>Credits</h2><p class="about-name">John H. Hinson III, PhD</p><p class="about-role">Developer and Engineer</p><p>NexaBridge AI</p>
   <p class="hint" style="margin-top:18px">Design, development and engineering of the Muster platform: the readiness engine and confidence model, the AI avatar interviewer, Content Curator, security design and the documentation set.</p><p class="about-name" style="margin-top:18px">Eric Martin</p><p class="about-role">Partner</p></div></div>
  <div class="card mt"><h2>Help and support</h2><p>New to Muster? <a class="al" href="#help">Help &amp; tour</a> has a getting-started list, a guided tour, a glossary and answers to common questions.</p>
   <p class="hint" style="margin-top:10px">\u00a9 2026 John H. Hinson III, PhD \u00b7 NexaBridge AI. All rights reserved.</p></div>`;
}
function pHelp(D){
  const L=S.role==='learner';
  const steps=(L?[['Check your readiness','My readiness shows every skill your role needs and where you stand.','dashboard'],['Find your documents','Files for your project and anything shared with you.','documents'],['Take a course','Short lessons with a quiz. Rate how sure you are on every answer.','courses'],['Work your tasklist','Hands-on tasks your leader signs off when you have shown the skill.','tasks'],['Take the readiness check','Five questions that update your scores straight away.','measure']]
   :[['Pick a client and project','Use the Client and Project pickers in the header. Admins add new ones under Clients & projects.','workspace'],['Add your people','Create accounts under Users & roles and put each person on their projects.','users'],['Define outcomes and roles','Say what the mission must achieve, and which skills each role needs at what level.','define'],['Capture knowledge','Import existing files or record a guided expert interview, typed or with the AI avatar if your administrator turned it on.','knowledge'],['Curate documents','Turn raw files into draft lessons, key facts and questions, review them, and add the ones you approve.','curate'],['Check the knowledge graph','Find skills that have no training content yet.','graph'],['Create content','Turn material into short lessons with a quiz built from key facts.','content'],['Assess people','See each unit\u2019s roster and run the confidence-rated readiness check.','measure'],['Remediate gaps','Assign the fix that matches why each gap exists, then mark it complete.','intervene'],['Share documents','Upload files in Documents and share them with people or by secure link.','documents'],['Watch the results','Readiness, Analytics and Tasklists show progress across the program.','analytics']]).filter(x=>allowed().includes(x[2]));
  return `<h1>Help & tour</h1><p class="sub">Everything you need to find your way around Muster, as ${L?'a learner':S.role==='admin'?'an administrator':'a unit leader'}.</p>
  <div class="help-hero"><div class="card" style="margin:0"><h2>Getting started</h2><p class="hint">${L?'Four things to do as a learner.':'Follow these in order the first time; after that, jump to whatever you need.'}</p><ol class="gs">${steps.filter(x=>PAGES[x[2]]).map(([t,d,pg])=>`<li><div><b>${t}</b><span>${d}</span></div><a class="btn sm" href="#${pg}">Open</a></li>`).join('')}</ol></div>
  <div class="tourcard"><h2>Take the guided tour</h2><p>A step-by-step walk through the screens ${L?'a learner uses':'in the order you use them'}. It takes about two minutes, and you can leave at any time with Skip or Esc.</p><button class="btn pri" type="button" data-act="tour">Start the tour</button><p style="font-size:13px">You can restart it any time from <b>? Help</b> in the header.</p></div></div>
  <div class="card"><h2>About the name \u201cMuster\u201d</h2><p class="hint">Why the platform is called Muster, and what the letters can stand for.</p>
  <div class="gloss"><div><b>To muster</b><p>To assemble troops or a crew for inspection, roll call or deployment. A muster is a check of who is present and ready, which is what this platform does for your people.</p></div>
  <div><b>To pass muster</b><p>To meet the required standard. Muster measures every person against the target level their role needs.</p></div>
  <div><b>Where the word comes from</b><p>From the Latin <i>monstrare</i>, \u201cto show,\u201d by way of Old French <i>moustre</i>. Its long military use makes it a natural fit for defense and federal programs, and it reads just as well in any industry.</p></div>
  <div><b>M\u00b7U\u00b7S\u00b7T\u00b7E\u00b7R</b><p><strong>M</strong>ission <strong>U</strong>nit <strong>S</strong>kills <strong>T</strong>raining &amp; <strong>E</strong>valuation <strong>R</strong>eadiness: the whole cycle, from what the mission needs to whether the unit is ready.</p></div></div></div>
  <div class="card"><h2>Key terms</h2><div class="gloss">${GLOSS.map(([t,d])=>`<div><b>${t}</b><p>${d}</p></div>`).join('')}</div></div>
  <div class="card"><h2>Common questions</h2>${FAQ.map(([q,a])=>`<details class="faq"><summary>${q}</summary><p>${a}</p></details>`).join('')}</div>`;
}

/* ---------- guided tour ---------- */
const TOUR_ADMIN=[
 [null,null,'Welcome to Muster','Muster shows how ready your people are for their mission, finds the gaps and helps you close them. This tour takes about two minutes.'],
 [null,'#cliSel','Pick a client and project','Each client can have several readiness projects. Everything you see belongs to the project chosen here.'],
 [null,'#roleSel','See what others see','Preview what a unit leader or learner sees. Your real permissions do not change.'],
 [null,'#bellBtn','Notifications','Shared documents, new lessons, comments and remediation updates arrive here, and by e-mail if notices are on.'],
 [null,'#nav','Find your way','The menu follows the Readiness Engine: six steps from defining outcomes to fixing gaps, then insights and admin.'],
 ['dashboard','.kpi.hero','Your headline number','The share of required skills where people meet their target. The headline above it names the biggest gap.'],
 ['dashboard','.heat','The readiness board','Every unit against every skill. Red cells are below 55% ready. Click one to plan a fix.'],
 ['dashboard','#quadFig','Why the gaps exist','Each dot is a person on a skill, by knowledge and confidence. Red dots are people who are sure but wrong.'],
 ['engine','.pipe','The Readiness Engine','The six steps at a glance, with live counts. Click any step to open it.'],
 ['define','#outForm','Step 1: outcomes and roles','Say what the mission must achieve and link it to skills. Below, set each role\u2019s required skills and levels.'],
 ['knowledge','#ivForm','Step 2: capture knowledge','Import files or interview an expert with five guided prompts. Interviews can become lesson drafts.'],
 ['curate','main h1','Curate documents','Optional module: turn manuals, SOPs, decks and spreadsheets into draft lessons, key facts and check questions mapped to your skills. You approve every item before it is added.'],
 ['documents','#upZone','Documents and sharing','Upload files for the project, then open Details to share them with people or by secure link, comment and keep versions.'],
 ['graph','#mapFig','Step 3: the knowledge graph','Roles link to the skills they need, coloured by readiness. The table below flags skills with no content.'],
 ['content','[data-act=newl]','Step 4: create content','Write short lessons and generate a quiz from key facts. Publish to make them available to learners.'],
 ['measure','#unitSel','Step 5: assess','Pick a unit to see each person\u2019s skills. Further down, try the readiness check yourself.'],
 ['intervene','.board','Step 6: remediate','Assign the fix each gap needs, move it through the board, and mark it complete to re-score the unit.'],
 ['analytics','.kpis','Analytics','Cohort numbers, most-missed questions, instructor comparison and at-risk learners with a one-click fix.'],
 ['users','main h1','Users and roles','Add people, choose their role and put them on projects. Invitations go out by e-mail.'],
 ['mail','main h1','E-mail notices','Connect your mail server so Muster can send invitations, password resets and notices.'],
 [null,'#userBtn','Your account','Change your name, e-mail, notices and password, or sign out.'],
 [null,'#helpBtn','You\u2019re ready','Open Help any time for the getting-started steps, key terms and this tour.']];
const TOUR_LEARNER=[
 [null,null,'Welcome to Muster','This short tour shows you where to see your readiness and what to do next.'],
 ['dashboard','.kpi.hero','Your readiness','The share of your role\u2019s required skills where you meet the target.'],
 ['dashboard','table','Your skill profile','Knowledge, confidence and proficiency for every skill, and whether you are ready.'],
 [null,'#nav','Your menu','Courses, your tasklist and the readiness check are all here.'],
 ['courses','main .card','My courses','Short lessons for your role. Each ends with a quiz where you rate how sure you are.'],
 ['tasks','main .card','My tasklist','Hands-on tasks your leader signs off once you have shown the skill.'],
 ['measure','main .card','Readiness check','Five questions that update your scores straight away.'],
 ['documents','#upZone','Documents','Files for your project and anything shared with you. You can upload and share your own files too.'],
 [null,'#bellBtn','Notifications','New lessons, shared documents and comments show up here.'],
 [null,'#helpBtn','You\u2019re ready','Open Help any time to see this tour again.']];
const tourEl=document.getElementById('tour'),spot=tourEl.querySelector('.spot'),tcard=tourEl.querySelector('.tcard');
let tour=null;
const tourSteps=()=>(S.role==='learner'?TOUR_LEARNER:TOUR_ADMIN).filter(s=>!s[0]||allowed().includes(s[0]));
function startTour(){quizRun=null;tour={i:0,steps:tourSteps()};tourEl.hidden=false;showStep()}
function endTour(){tour=null;tourEl.hidden=true;setDrawer(false);if(!S.toured){S.toured=true;api('setPref',{toured:true}).catch(()=>{})}render()}
function showStep(){
  const st=tour.steps[tour.i];const [pg,sel,title,text]=st;
  if(pg&&page!==pg){location.hash=pg;setTimeout(showStep,80);return}
  document.getElementById('tourStep').textContent=`Step ${tour.i+1} of ${tour.steps.length}`;
  document.getElementById('tourBar').style.width=((tour.i+1)/tour.steps.length*100)+'%';
  document.getElementById('tourTitle').textContent=title;document.getElementById('tourText').textContent=text;
  document.getElementById('tourBack').disabled=tour.i===0;
  document.getElementById('tourNext').textContent=tour.i===tour.steps.length-1?'Finish':'Next';
  const el=sel&&document.querySelector(sel);
  if(el&&el.closest('main'))el.scrollIntoView({block:'center',behavior:'instant'});
  const wantSide=!!(el&&el.closest('#side'));
  if(mqDrawer.matches&&wantSide!==drawerOpen()){setDrawer(wantSide);sideEl.style.transition='none';sideEl.offsetWidth;sideEl.style.transition=''}
  if(el&&el.closest('#side'))el.scrollIntoView({block:'nearest',behavior:'instant'});
  placeTour(el);document.getElementById('tourNext').focus();
}
function placeTour(el){
  if(!tour)return;
  const cw=tcard.offsetWidth,ch=tcard.offsetHeight,vw=innerWidth,vh=innerHeight;
  if(!el){spot.className='spot none';spot.removeAttribute('style');tcard.style.left=Math.max(16,(vw-cw)/2)+'px';tcard.style.top=Math.max(16,(vh-ch)/2.4)+'px';return}
  const r=el.getBoundingClientRect();const pad=6;
  const top=Math.max(4,r.top-pad),left=Math.max(4,r.left-pad),w=Math.min(vw-8,r.width+pad*2),h=Math.min(vh-8,r.height+pad*2);
  spot.className='spot';Object.assign(spot.style,{top:top+'px',left:left+'px',width:w+'px',height:h+'px'});
  let y=top+h+12;if(y+ch>vh-12)y=top-ch-12;if(y<12)y=Math.min(vh-ch-12,Math.max(12,top+12));
  let x=Math.min(Math.max(12,left),vw-cw-12);
  if(vw>760&&h>vh*.55){x=left+w+12<=vw-cw-12?left+w+12:Math.max(12,left-cw-12);y=Math.min(Math.max(12,top),vh-ch-12)}
  tcard.style.left=x+'px';tcard.style.top=y+'px';
}
document.getElementById('tourNext').addEventListener('click',()=>{if(tour.i>=tour.steps.length-1)return endTour();tour.i++;showStep()});
document.getElementById('tourBack').addEventListener('click',()=>{if(tour.i>0){tour.i--;showStep()}});
document.getElementById('tourSkip').addEventListener('click',endTour);
document.getElementById('helpBtn').addEventListener('click',()=>{if(page==='help')startTour();else location.hash='help'});
document.addEventListener('keydown',e=>{if(!tour)return;if(e.key==='Escape')endTour();if(e.key==='ArrowRight')document.getElementById('tourNext').click();if(e.key==='ArrowLeft')document.getElementById('tourBack').click()});
const reTour=()=>{if(tour){const s=tour.steps[tour.i];placeTour(s[1]&&document.querySelector(s[1]))}};
window.addEventListener('resize',reTour);

/* ---------- render & events ---------- */
const main=document.getElementById('main'),nav=document.getElementById('nav');
const cliSel=document.getElementById('cliSel'),prjSel=document.getElementById('prjSel');
const shellEl=document.querySelector('.app'),sideEl=document.getElementById('side'),navBtn=document.getElementById('navBtn'),scrim=document.getElementById('scrim'),sideCtx=document.getElementById('sideCtx'),hdr=document.querySelector('.app header');
const mqDrawer=matchMedia('(max-width:1023.98px)'),mqCtx=matchMedia('(max-width:639.98px)');
const hdrCtls=[...hdr.querySelectorAll('.ctl')];
function placeCtx(){const inSide=mqCtx.matches;if(inSide){hdrCtls.forEach(c=>sideCtx.appendChild(c))}else{const at=document.getElementById('helpBtn');hdrCtls.forEach(c=>hdr.insertBefore(c,at))}sideCtx.hidden=!inSide}
function setDrawer(open,focus){const d=mqDrawer.matches,o=d&&!!open;shellEl.classList.toggle('navopen',o);navBtn.setAttribute('aria-expanded',String(o));navBtn.setAttribute('aria-label',o?'Close menu':'Open menu');sideEl.inert=d&&!o;scrim.hidden=!o;
  if(d){sideEl.setAttribute('role','dialog');sideEl.setAttribute('aria-modal',o?'true':'false');sideEl.setAttribute('aria-label','Menu')}else{sideEl.removeAttribute('role');sideEl.removeAttribute('aria-modal');sideEl.removeAttribute('aria-label')}
  if(o&&focus){const f=sideEl.querySelector('nav a.on')||sideEl.querySelector('nav a');if(f)f.focus()}if(!o&&focus&&d)navBtn.focus()}
const drawerOpen=()=>shellEl.classList.contains('navopen');
navBtn.addEventListener('click',()=>setDrawer(!drawerOpen(),true));
document.getElementById('navClose').addEventListener('click',()=>setDrawer(false,true));
scrim.addEventListener('click',()=>setDrawer(false,true));
nav.addEventListener('click',e=>{if(e.target.closest('a'))setDrawer(false)});
document.addEventListener('keydown',e=>{if(e.key==='Escape'&&drawerOpen()&&!tour){e.stopPropagation();setDrawer(false,true)}
  if(e.key==='Tab'&&drawerOpen()){const f=[...sideEl.querySelectorAll('a[href],button:not([disabled]),select')].filter(x=>x.offsetParent!==null);if(!f.length)return;const a=f[0],z=f[f.length-1];if(e.shiftKey&&document.activeElement===a){e.preventDefault();z.focus()}else if(!e.shiftKey&&document.activeElement===z){e.preventDefault();a.focus()}}});
const onShell=()=>{placeCtx();setDrawer(false)};
mqDrawer.addEventListener('change',onShell);mqCtx.addEventListener('change',onShell);
const WIDTHS=[900,720,640,560];
const sizeMain=w=>{for(const b of WIDTHS)main.classList.toggle('w-lt'+b,w<b)};
if(window.ResizeObserver)new ResizeObserver(en=>{for(const x of en)sizeMain(x.contentRect.width)}).observe(main);else{sizeMain(main.clientWidth);addEventListener('resize',()=>sizeMain(main.clientWidth))}
onShell();
let delArm=null;
function render(){
  if(!S.me)return;
  if(!allowed().includes(page))page='dashboard';
  headerUser();
  const pr=P();
  cliSel.parentElement.hidden=prjSel.parentElement.hidden=!pr;
  if(pr){S.cur=pr.id;
    cliSel.innerHTML=S.clients.filter(c=>S.projects.some(p=>p.clientId===c.id)||S.me.role==='admin').map(c=>`<option value="${c.id}">${ESC(c.name)}</option>`).join('');cliSel.value=pr.clientId;
    prjSel.innerHTML=S.projects.filter(p=>p.clientId===pr.clientId).map(p=>`<option value="${p.id}">${ESC(p.name)}</option>`).join('');prjSel.value=pr.id}
  nav.innerHTML=navHTML();
  const fn={dashboard:pDashboard,engine:pEngine,documents:pDocuments,define:pDefine,knowledge:pKnowledge,graph:pGraph,content:pContent,measure:pMeasure,intervene:pIntervene,analytics:pAnalytics,tasks:pTasks,courses:pCourses,workspace:pWorkspace,users:pUsers,mail:pMail,security:pSecurity,audit:pAudit,account:pAccount,help:pHelp,about:pAbout}[page]||EXTRA_PAGES[page];
  if(!pr&&!NOPROJ.includes(page)){main.innerHTML=noProject();return}
  const D=pr&&!NOPROJ.includes(page)?compute():null;
  if(D&&needsSetup(D)&&SETUP_PAGES.includes(page)){main.innerHTML=setupHTML(D);return}
  main.innerHTML=fn(D);
  if(page==='dashboard'&&S.role!=='learner')drawQuad(D);
  if(page==='graph')drawMap(D);
  runHooks('render',page);
  keyScroll();
}
/* a page with nothing focusable can still be scrolled with the keyboard */
function keyScroll(){const f=main.querySelector('a[href],button,input,select,textarea,[tabindex]:not([tabindex="-1"])');if(f)main.removeAttribute('tabindex');else{main.tabIndex=0;main.setAttribute('aria-label','Page content')}}
function switchProject(id){S.cur=id;S.unit=null;quizRun=null;editLesson=null;openLesson=null;persistLocal();render()}
function route(){const parts=location.hash.slice(1).split('/');const h=parts[0];if(PAGES[h])page=h;
  if(h==='documents'&&parts.length>1){if(S.projects.some(p=>p.id===parts[1])&&parts[1]!==S.cur){S.cur=parts[1];S.unit=null;persistLocal()}if(parts[2]){const id=parts[2];setTimeout(()=>openDoc(id),0)}history.replaceState(null,'','#documents')}
  if(['users','mail','audit'].includes(page))delete ADM[page];
  notePanel.hidden=userMenu.hidden=true;if(!(quizRun&&((quizRun.src==='check'&&page==='measure')||(quizRun.src==='lesson'&&page==='courses'))))quizRun=null;delArm=null;render();main.scrollTop=0}
window.addEventListener('hashchange',route);
cliSel.addEventListener('change',e=>{const p=S.projects.find(x=>x.clientId===e.target.value);if(p)switchProject(p.id);else{page='workspace';location.hash='workspace';render()}});
prjSel.addEventListener('change',e=>switchProject(e.target.value));
document.getElementById('roleSel').addEventListener('change',e=>{S.role=e.target.value;quizRun=null;persistLocal();render()});
document.addEventListener('change',e=>{const el=e.target,id=el.id;if(onChange2(el,id))return;
  if(id==='unitSel'){S.unit=el.value;save();render()}
  if(id==='instSel'){S.instr=el.value;render()}
  if(id==='ssoSel'){S.sso=el.value;saveSettings({sso:el.value})}
  if(id==='mfaChk'){S.mfa=el.checked;saveSettings({mfa:el.checked})}
  if(id==='mobChk'){S.mobile=el.checked;saveSettings({mobile:el.checked})}
  if(el.dataset.sign){P().signoffs[el.dataset.sign]=el.checked;save();render()}
  if(id==='fileIn'){const sk=document.getElementById('impSkill').value;doUpload(el.files,{skills:[sk],prog:'imp'});el.value=''}
});
const val=id=>(document.getElementById(id)||{}).value||'';
const checked=name=>[...document.querySelectorAll(`input[name="${name}"]:checked`)].map(i=>i.value);
document.addEventListener('submit',e=>{e.preventDefault();const id=e.target.id;if(id==='authForm')return authSubmit(e.target);if(onSubmit2(id,e.target))return;const pr=P();if(!pr)return;
  if(id==='skillForm'){const name=val('newSkill').trim();if(!name)return;const dom=val('newDom').trim()||'General';editTpl(c=>{c.skills.push({id:uid('s'),name,dom})})}
  if(id==='outForm'){const name=val('outName').trim();if(!name)return;pr.outcomes.push({id:uid('o'),name,metric:val('outMetric').trim()||'\u2014',skills:checked('outSkill')});save();render()}
  if(id==='ivForm'){const ex=val('ivExpert').trim();if(!ex)return;const sk=val('ivSkill');const notes=IV_PROMPTS.map((q,i)=>({q,a:val('ivA'+i).trim()})).filter(x=>x.a);
    api('interviewSave',{projectId:pr.id,skill:sk,skillName:skillName(tpl(),sk),expert:ex,notes}).then(()=>{toast('Interview saved as a knowledge source.');refreshDocs(pr.id)}).catch(er=>toast(er.message,true))}
  if(id==='lessonForm'){const L=pr.lessons.find(l=>l.id===editLesson);if(!L)return;
    L.title=val('lTitle').trim()||L.title;L.skill=val('lSkill');L.assets=checked('lAsset');L.body=val('lBody');
    L.facts=val('lFacts').split('\n').map(l=>l.split('|').map(x=>x.trim())).filter(x=>x[0]&&x[1]).map(x=>[x[0],x.slice(1).join(' | ')]);save();render()}

});
main.addEventListener('scroll',()=>reTour());
document.addEventListener('click',e=>{closePops(e);const b=e.target.closest('[data-act]');if(!b)return;const a=b.dataset.act;if(a==='tour')return startTour();if(a==='dismisswelcome'){S.toured=true;api('setPref',{toured:true}).catch(()=>{});render();return}if(onClick2(a,b,e))return;const pr=P();if(!pr)return;const D=compute();
  if(a==='lvl')editTpl(c=>{c.roles.find(r=>r.id===b.dataset.r).req[b.dataset.s]=+b.dataset.l});
  if(a==='unreq')editTpl(c=>{delete c.roles.find(r=>r.id===b.dataset.r).req[b.dataset.s]});
  if(a==='req'){const v=val('add-'+b.dataset.r);editTpl(c=>{c.roles.find(r=>r.id===b.dataset.r).req[v]=3})}
  if(a==='delskill'){const sid=b.dataset.s;pr.outcomes.forEach(o=>o.skills=o.skills.filter(s=>s!==sid));editTpl(c=>{c.skills=c.skills.filter(s=>s.id!==sid);c.roles.forEach(r=>delete r.req[sid])})}
  if(a==='delout'){pr.outcomes=pr.outcomes.filter(o=>o.id!==b.dataset.id);save();render()}
  if(a==='gap'){if(S.role!=='learner')location.hash='intervene'}
  if(a==='assign'){const g=D.gaps[+b.dataset.ix];assignIv(g.unit,g.skill.id,g.why);render()}
  if(a==='riskassign'){assignIv(b.dataset.u,b.dataset.s,b.dataset.q);render()}
  if(a==='ivgo'){pr.ivs.find(i=>i.id===b.dataset.id).status='active';save();render()}
  if(a==='ivdel'){pr.ivs=pr.ivs.filter(i=>i.id!==b.dataset.id);save();render()}
  if(a==='ivdone'){const iv=pr.ivs.find(i=>i.id===b.dataset.id);const before=D.cell(iv.unit,iv.skill)||0;iv.status='done';iv.gain=Math.max(0,(compute().cell(iv.unit,iv.skill)||0)-before);save();render()}
  if(a==='il'){S.il=b.dataset.l;saveSettings({il:S.il});render()}
  if(a==='delasset'){if(delArm!==b.dataset.id){delArm=b.dataset.id;render();return}delArm=null;deleteDoc(b.dataset.id,pr.id)}
  if(a==='draft'){const as=pr.assets.find(x=>x.id===b.dataset.id);const L={id:uid('l'),title:`${skillName(D.t,as.skills[0])}: what the experts know`,skill:as.skills[0],assets:[as.id],body:(as.notes||[]).map(n=>`${n.q}\n${n.a}`).join('\n\n')||`Notes from ${as.expert}.`,facts:[],quiz:[],published:false,completions:0};pr.lessons.push(L);editLesson=L.id;save();location.hash='content';render()}
  if(a==='newl'){const L={id:uid('l'),title:'Untitled lesson',skill:D.used[0]?D.used[0].id:(D.t.skills[0]||{id:''}).id,assets:[],body:'',facts:[],quiz:[],published:false,completions:0};pr.lessons.push(L);editLesson=L.id;save();render()}
  if(a==='editl'){editLesson=b.dataset.id;render()}
  if(a==='closel'){editLesson=null;render()}
  if(a==='genq'){const L=pr.lessons.find(l=>l.id===editLesson);L.facts=val('lFacts').split('\n').map(l=>l.split('|').map(x=>x.trim())).filter(x=>x[0]&&x[1]).map(x=>[x[0],x.slice(1).join(' | ')]);L.title=val('lTitle').trim()||L.title;L.body=val('lBody');L.skill=val('lSkill');L.quiz=genQuiz(L.facts,L.id);save();render()}
  if(a==='publ'){const L=pr.lessons.find(l=>l.id===editLesson);L.published=!L.published;save();render()}
  if(a==='dell'){pr.lessons=pr.lessons.filter(l=>l.id!==editLesson);editLesson=null;save();render()}
  if(a==='lopen'){openLesson=b.dataset.id;render();main.scrollTop=0}
  if(a==='lback'){openLesson=null;render()}
  if(a==='lstart'){const L=pr.lessons.find(l=>l.id===b.dataset.id);quizRun={src:'lesson',lessonId:L.id,qs:L.quiz.map(q=>({...q,skill:L.skill})),i:0,sel:null,ans:[]};render()}
  if(a==='open'){closeDlg();switchProject(b.dataset.id);if(page==='workspace')location.hash='dashboard'}
  if(a==='delproj'||a==='delclient'){if(delArm!==b.dataset.id){delArm=b.dataset.id;render();return}
    delArm=null;api(a==='delproj'?'projectDelete':'clientDelete',{id:b.dataset.id}).then(()=>reload()).then(()=>toast(a==='delproj'?'Project deleted.':'Client deleted.')).catch(er=>{toast(er.message,true);render()})}
  if(a==='qstart'){quizRun={src:'check',qs:D.Q,i:0,sel:null,ans:[]};render()}
  if(a==='qcancel'){quizRun=null;render()}
  if(a==='qopt'){quizRun.sel=+b.dataset.o;render()}
  if(a==='qconf'){const q=quizRun.qs[quizRun.i];const right=quizRun.sel===q.a;const c=b.dataset.c;
    const M={sure:right?[92,90]:[25,85],think:right?[80,64]:[32,62],guess:right?[66,32]:[20,20]}[c];
    quizRun.ans.push({skill:q.skill,ans:quizRun.sel,k:M[0],c:M[1],ok:right});quizRun.i++;quizRun.sel=null;
    if(quizRun.i>=quizRun.qs.length){
      const results={};let extra={};
      if(quizRun.src==='check')quizRun.ans.forEach(r=>{pr.quiz[r.skill]={ans:r.ans,k:r.k,c:r.c};results[r.skill]=pr.quiz[r.skill]});
      else{const L=pr.lessons.find(l=>l.id===quizRun.lessonId);const n=quizRun.ans.length;const k=Math.round(quizRun.ans.reduce((s,r)=>s+r.k,0)/n),cc=Math.round(quizRun.ans.reduce((s,r)=>s+r.c,0)/n);
        const prev=pr.quiz[L.skill];pr.quiz[L.skill]={ans:prev?prev.ans:null,k,c:cc};if(pr.done[L.id]==null)L.completions=(L.completions||0)+1;pr.done[L.id]=Math.round(100*quizRun.ans.filter(r=>r.ok).length/n);openLesson=L.id;results[L.skill]=pr.quiz[L.skill];extra={lessonId:L.id,score:pr.done[L.id]}}
      quizRun=null;api('saveQuiz',{projectId:pr.id,results,...extra}).then(()=>toast('Your answers are saved.')).catch(er=>toast('Answers not saved: '+er.message,true));if(S.me.role!=='learner')save()}
    render()}
});

/* =====================================================================
   v2: server API, sign-in, documents & sharing, users, e-mail, audit
   ===================================================================== */
let CSRF=(document.querySelector('meta[name=csrf]')||{}).content||'';
let RESET=new URLSearchParams(location.search).get('reset')||'';
const ROLE_NAME={admin:'Admin',leader:'Unit leader',learner:'Learner'};
const ROLE_HINT={admin:'Manages everything: clients, projects, users, e-mail and the audit log. Sees every project.',leader:'Edits the projects they are a member of: outcomes, lessons, documents, remediation and sign-offs.',learner:'Sees their own readiness, courses, tasklist and documents on their projects.'};
const XBTN='<button class="xbtn" type="button" data-act="dlgclose" aria-label="Close">\u2715</button>';
const appEl=document.querySelector('.app'),authEl=document.getElementById('auth');
const notePanel=document.getElementById('notePanel'),userMenu=document.getElementById('userMenu');
const dlg=document.getElementById('dlg'),dlgBody=document.getElementById('dlgBody'),toastEl=document.getElementById('toast');
const ADM={},admLoading={};
let docOpen=null;
/* ---------- module bridge (v2.7): optional modules such as avatar/ plug in here ---------- */
const HOOKS={render:[],api:[],boot:[]},EXTRA_PAGES={};
function runHooks(k,...a){for(const f of HOOKS[k])try{f(...a)}catch(e){console.error(e)}}
window.Muster={
  get S(){return S},get page(){return page},get csrf(){return CSRF},get me(){return S.me},
  P:()=>P(),tpl:()=>tpl(),api,toast,openDlg,closeDlg,render:()=>render(),reload:()=>reload(),ESC,skillName:id=>skillName(tpl(),id),IV_PROMPTS,XBTN,
  save:()=>save(),genQuiz:(f,s)=>genQuiz(f,s),uid:x=>uid(x),refreshDocs:id=>refreshDocs(id),dlUrl:(d,i)=>dlUrl(d,i),
  on(k,f){HOOKS[k].push(f)},
  // add a page to the menu: group is a NAV heading such as 'Administration'; roles who see it
  addPage(key,label,icon,fn,{group='Administration',roles=['admin'],noProject=true,after=''}={}){
    PAGES[key]=[label,icon];EXTRA_PAGES[key]=fn;if(noProject&&!NOPROJ.includes(key))NOPROJ.push(key);
    for(const r of roles){const g=(NAV[r]||[]).find(x=>x[0]===group);if(g&&!g[1].includes(key)){const at=after?g[1].indexOf(after):-1;if(at>=0)g[1].splice(at+1,0,key);else g[1].push(key)}}}
};

async function api(action,data){
  let r,j;
  try{r=await fetch('?api='+action,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:JSON.stringify(data||{})})}
  catch(e){throw new Error('Cannot reach the server. Check your connection and try again.')}
  try{j=await r.json()}catch(e){j={ok:false,error:'The server sent an unexpected response ('+r.status+').'}}
  if(j.csrf)CSRF=j.csrf;
  if(j.ok)runHooks('api',action,data,j);
  if(!j.ok){
    if(r.status===401&&S.me&&action!=='login'){S.me=null;showAuth('login','Your session ended. Please sign in again.')}
    const er=new Error(j.error||'Request failed.');er.status=r.status;er.data=j;throw er}
  return j;
}
let toastT;
function toast(msg,bad){toastEl.textContent=msg;toastEl.className='toast show'+(bad?' bad':'');clearTimeout(toastT);toastT=setTimeout(()=>{toastEl.className='toast'+(bad?' bad':'')},bad?6500:3200)}
function openDlg(html){const st=dlg.open?dlg.scrollTop:0;dlgBody.innerHTML=html;if(!dlg.open){dlg.showModal();const f=dlgBody.querySelector('[autofocus]');if(f)f.focus()}else dlg.scrollTop=st}
function closeDlg(){if(dlg.open)dlg.close()}
dlg.addEventListener('close',()=>{docOpen=null;dlgBody.innerHTML=''});
dlg.addEventListener('click',e=>{if(e.target===dlg)closeDlg()});
const ago=iso=>{if(!iso)return '\u2014';const s=(Date.now()-Date.parse(iso))/1000;if(s<60)return 'just now';if(s<3600)return Math.floor(s/60)+' min ago';if(s<86400)return Math.floor(s/3600)+' h ago';if(s<604800)return Math.floor(s/86400)+' d ago';return new Date(iso).toLocaleDateString(undefined,{month:'short',day:'numeric',year:'numeric'})};
const fmtSize=b=>b>=1048576?(b/1048576).toFixed(1)+' MB':b>=1024?Math.round(b/1024)+' KB':b?b+' B':'\u2014';
const dlUrl=(d,inline)=>'?dl='+encodeURIComponent(d.id)+(inline?'&inline=1':'');
const progHTML=k=>`<div id="${k}Prog" hidden class="mt"><div class="progress"><div id="${k}Bar" style="width:0"></div></div><div class="hint" id="${k}Txt"></div></div>`;
const loading=t=>`<h1>${ESC(t)}</h1><div class="card"><div class="loading">Loading\u2026</div></div>`;
const errBox=m=>`<div class="card"><p class="amsg">${ESC(m)}</p></div>`;
function need(key,action,body){if(ADM[key]!==undefined)return ADM[key];if(!admLoading[key]){admLoading[key]=1;api(action,body).then(j=>{ADM[key]=j}).catch(e=>{ADM[key]={error:e.message}}).finally(()=>{admLoading[key]=0;if(page===key)render()})}return null}
function copyText(id){const el=document.getElementById(id);if(!el)return;const done=()=>toast('Copied to the clipboard.');if(navigator.clipboard&&isSecureContext)navigator.clipboard.writeText(el.value).then(done,()=>{el.select();document.execCommand('copy');done()});else{el.select();document.execCommand('copy');done()}}
const viewRoles=()=>({admin:['admin','leader','learner'],leader:['leader','learner'],learner:['learner']})[S.me.role];
function prep(pr){
  const obj=v=>v&&typeof v==='object'&&!Array.isArray(v)?v:{};
  pr.signoffs=obj(pr.signoffs);pr.quiz=obj(pr.quiz);pr.done=obj(pr.done);pr.ivs=pr.ivs||[];pr.outcomes=pr.outcomes||[];pr.lessons=pr.lessons||[];pr.assets=pr.assets||[];pr.members=pr.members||[];
  if(pr.custom&&pr.custom.roles)pr.custom.roles.forEach(r=>r.req=obj(r.req));
  pr.lessons.forEach(l=>{l.assets=l.assets||[];l.quiz=l.quiz||[];l.facts=l.facts||[]});
  pr._saved=JSON.stringify(stateOf(pr));return pr;
}
function applyBoot(j){
  if(j.me.theme)applyTheme(readTheme(j.me.theme));
  S.me=j.me;S.clients=j.clients;S.projects=j.projects.map(prep);S.shared=j.sharedWithMe||[];S.unread=j.unread;S.settings=j.settings;
  Object.assign(S,{sso:j.settings.sso,il:j.settings.il,mfa:j.settings.mfa,mobile:j.settings.mobile,toured:j.me.toured});
  if(!S.projects.some(p=>p.id===S.cur))S.cur=(S.projects[0]||{}).id||null;
}
async function reload(){applyBoot(await api('bootstrap'));render()}
async function boot(){
  const j=await api('bootstrap');S.cur=null;applyBoot(j);
  const L=loadPrefs();if(S.projects.some(p=>p.id===L.cur))S.cur=L.cur;S.unit=L.unit||null;
  S.role=viewRoles().includes(L.role)?L.role:S.me.role;
  authEl.hidden=true;appEl.hidden=false;route();startPolling();runHooks('boot');
}
async function start(){
  if(RESET)return showAuth('reset');
  try{const j=await api('status');if(j.setup)return showAuth('setup');if(!j.signedIn)return showAuth('login');await boot()}
  catch(e){showAuth('login',e.message)}
}
function headerUser(){
  const vr=viewRoles();const rs=document.getElementById('roleSel');
  rs.innerHTML=vr.map(r=>`<option value="${r}">${ROLE_NAME[r]}</option>`).join('');rs.value=S.role;document.getElementById('roleWrap').hidden=vr.length<2;
  const ini=S.me.name.split(/\s+/).filter(Boolean).map(w=>w[0]).slice(0,2).join('').toUpperCase();
  document.getElementById('userAv').textContent=ini||'?';document.getElementById('userNm').textContent=S.me.name.split(' ')[0];
  document.getElementById('userHead').innerHTML=`<b>${ESC(S.me.name)}</b>${ESC(S.me.username)} \u00b7 ${ROLE_NAME[S.me.role]}`;
  document.getElementById('themeMenu').innerHTML='<div class="flabel" style="margin-bottom:8px">Appearance</div>'+themePicker(false).replace('class="tp "','class=""');
  bellCount();
}
function bellCount(){const b=document.getElementById('bellN');b.textContent=S.unread>9?'9+':String(S.unread||0);b.hidden=!S.unread}
let pollT;
function startPolling(){clearInterval(pollT);pollT=setInterval(async()=>{if(document.hidden||!S.me)return;try{const j=await api('notifications');S.unread=j.items.filter(n=>!n.read).length;bellCount()}catch(e){}},60000)}
window.addEventListener('beforeunload',e=>{if(S.me&&S.me.role!=='learner'&&S.projects.some(p=>JSON.stringify(stateOf(p))!==p._saved)){flush();e.preventDefault();e.returnValue=''}});

/* ---------- appearance (v2.3) ---------- */
const PALETTES=[['classic','Classic','#101418','#ffd84a'],['ocean','Ocean','#1d4ed8','#d6e5ff'],['forest','Forest','#15803d','#d3f3df'],['plum','Plum','#6d28d9','#e9e1ff'],['sunrise','Sunrise','#c2410c','#ffe4cf'],['slate','Slate','#334155','#e2e8f0']];
const MODES=[['light','Light'],['dark','Dark'],['system','Match system']];
let THEME={mode:'light',palette:'classic'};
function readTheme(raw){let t={};try{t=typeof raw==='string'?JSON.parse(raw||'{}'):(raw||{})}catch(e){}return {mode:MODES.some(m=>m[0]===t.mode)?t.mode:'light',palette:PALETTES.some(p=>p[0]===t.palette)?t.palette:'classic'}}
function applyTheme(t){THEME=t;const r=document.documentElement;if(t.mode==='system')delete r.dataset.theme;else r.dataset.theme=t.mode;r.dataset.palette=t.palette;
  try{localStorage.setItem('muster.theme',JSON.stringify(t))}catch(e){}
  document.querySelectorAll('[data-act=thememode]').forEach(b=>{b.classList.toggle('on',b.dataset.v===t.mode);b.setAttribute('aria-pressed',b.dataset.v===t.mode)});
  document.querySelectorAll('[data-act=themepal]').forEach(b=>{b.classList.toggle('on',b.dataset.v===t.palette);b.setAttribute('aria-pressed',b.dataset.v===t.palette)})}
function themePicker(big){
  return `<div class="tp ${big?'tp-big':''}"><div class="flabel">Mode</div><div class="seg" role="group" aria-label="Light or dark mode">${MODES.map(([k,l])=>`<button type="button" data-act="thememode" data-v="${k}" class="${THEME.mode===k?'on':''}" aria-pressed="${THEME.mode===k}">${l}</button>`).join('')}</div>
  <div class="flabel">Color</div><div class="sw" role="group" aria-label="Color palette">${PALETTES.map(([k,l,a,b])=>`<button type="button" class="swb ${THEME.palette===k?'on':''}" data-act="themepal" data-v="${k}" title="${l}" aria-label="${l} palette" aria-pressed="${THEME.palette===k}"><span style="background:linear-gradient(135deg,${a} 50%,${b} 50%)"></span>${big?l:''}</button>`).join('')}</div></div>`}
function setTheme(ch){const t={...THEME,...ch};applyTheme(t);if(S.me){S.me.theme=JSON.stringify(t);api('setPref',{theme:t}).catch(()=>{})}}
try{applyTheme(readTheme(localStorage.getItem('muster.theme')))}catch(e){applyTheme(THEME)}

/* ---------- sign-in screens ---------- */
function showAuth(mode,msg,ok){
  appEl.hidden=true;authEl.hidden=false;closeDlg();if(tour){tour=null;tourEl.hidden=true}
  const f=(id,label,type,extra)=>`<label>${label}<input type="${type||'text'}" id="${id}" ${extra||''}></label>`;
  const T={
    setup:['Set up Muster','Create the first administrator. You can add people, clients and projects next.',
      f('aName','Your name','text','required autocomplete="name" autofocus')+f('aEmail','E-mail, for notices and password resets','email','autocomplete="email"')+f('aUser','User name','text','required minlength="3" autocomplete="username"')+f('aPass','Password: 10 or more characters, letters with numbers or symbols','password','required minlength="10" autocomplete="new-password"')+`<label class="inl"><input type="checkbox" id="aSample" checked> Load the sample clients and projects</label>`,'Create administrator',''],
    login:['Sign in',' ',f('aUser','User name or e-mail','text','required autocomplete="username" autofocus')+f('aPass','Password','password','required autocomplete="current-password"'),'Sign in',`<div class="alinks"><button class="al" type="button" data-act="authmode" data-m="forgot">Forgot your password?</button></div>`],
    forgot:['Reset your password','Enter your user name or e-mail. If e-mail is set up, we will send you a link to choose a new password.',f('aUser','User name or e-mail','text','required autofocus'),'Send reset link',`<div class="alinks"><button class="al" type="button" data-act="authmode" data-m="login">Back to sign in</button></div>`],
    reset:['Choose a password','Pick a password you do not use anywhere else.',f('aPass','New password: 10 or more characters','password','required minlength="10" autocomplete="new-password" autofocus')+f('aPass2','Repeat the password','password','required autocomplete="new-password"'),'Save password',`<div class="alinks"><button class="al" type="button" data-act="authmode" data-m="login">Back to sign in</button></div>`]}[mode];
  const logo=document.querySelector('header .brand svg').outerHTML;
  authEl.innerHTML=`<div class="authcard"><div class="brand">${logo}Muster <small>Human readiness platform</small></div><h1>${T[0]}</h1>${T[1].trim()?`<p class="sub">${T[1]}</p>`:''}${msg?`<p class="amsg ${ok?'ok':''}">${ESC(msg)}</p>`:''}<form class="stackf" id="authForm" data-mode="${mode}">${T[2]}<button class="btn pri big" type="submit">${T[3]}</button></form>${T[4]}</div>`;
  const af=authEl.querySelector('[autofocus]');if(af)af.focus();
}
function authErr(m){let el=authEl.querySelector('.amsg');if(!el){el=document.createElement('p');authEl.querySelector('form').before(el)}el.className='amsg';el.textContent=m}
async function authSubmit(form){
  const m=form.dataset.mode;const btn=form.querySelector('button[type=submit]');const label=btn.textContent;btn.disabled=true;
  try{
    if(m==='login'){await api('login',{username:val('aUser'),password:val('aPass')});await boot()}
    else if(m==='setup'){await api('setup',{name:val('aName'),email:val('aEmail'),username:val('aUser'),password:val('aPass')});
      if(document.getElementById('aSample').checked){btn.textContent='Loading sample data\u2026';await loadSamples()}await boot()}
    else if(m==='forgot'){const j=await api('forgot',{username:val('aUser')});showAuth('login',j.message,true)}
    else if(m==='reset'){if(val('aPass')!==val('aPass2'))throw new Error('The two passwords do not match.');const j=await api('reset',{token:RESET,password:val('aPass')});RESET='';history.replaceState(null,'',location.pathname);showAuth('login',j.message,true)}
  }catch(e){btn.disabled=false;btn.textContent=label;authErr(e.message)}
}
async function createProject(clientId,name,tk){
  const p=seedProject('p'+hash(name+tk+Date.now()),clientId,name,tk);
  const j=await api('projectCreate',{clientId,name,tpl:tk,state:{custom:null,outcomes:p.outcomes,lessons:p.lessons,ivs:[],signoffs:{}},assets:p.assets});return j.id;
}
const SAMPLE_SETS=[['Ironside Defense Group',[['Live-fire certification','defense'],['Medic recertification','defense']],'Defense training programs'],['Northfield Therapeutics',[['Immunology launch','life']],'Life sciences product launch'],['Ridgeline Power Co-op',[['Storm season 2027','util']],'Utility storm readiness'],['Crossway Freight',[['Peak season','freight']],'Freight and logistics peak season'],
  ['Federal Benefits Services Agency',[['DevSecOps','devsecops'],['IT Help Desk','helpdesk'],['Customer Service Call Center','callcenter']],'Federal agency IT and public service'],
  ['Maximus Federal \u2013 Business Development & Growth',[['Capture Management','capture'],['Proposal Development','proposal'],['Post-Submission & Growth','postaward']],'Federal proposal lifecycle: capture, proposal development, orals, debriefs and growth']];
async function addSampleSet(i){const [cn,ps]=SAMPLE_SETS[i];const c=await api('clientSave',{name:cn});let first=null;for(const [pn,tk] of ps){const id=await createProject(c.id,pn,tk);first=first||id}return first}
async function loadSamples(){for(let i=0;i<SAMPLE_SETS.length;i++)await addSampleSet(i)}

/* ---------- notifications & menus ---------- */
async function openNotes(){
  if(!notePanel.hidden){notePanel.hidden=true;return}
  userMenu.hidden=true;notePanel.hidden=false;notePanel.innerHTML='<div class="empty">Loading\u2026</div>';
  try{const j=await api('notifications');
    notePanel.innerHTML=`<div class="nphead"><b>Notifications</b><a class="al" href="#account" style="font-size:13px">E-mail settings</a></div>`+(j.items.length?j.items.map(n=>`<button class="nitem ${n.read?'':'unread'}" data-act="note" data-link="${ESC(n.link)}" type="button"><span>${ESC(n.text)}</span><small>${ago(n.at)}</small></button>`).join(''):'<div class="empty">Nothing yet. Shared documents, new lessons, comments and remediation updates appear here.</div>');
    if(j.items.some(n=>!n.read)){S.unread=0;bellCount();api('readNotifications').catch(()=>{})}
  }catch(e){notePanel.innerHTML=`<div class="empty">${ESC(e.message)}</div>`}
}
document.getElementById('bellBtn').addEventListener('click',e=>{e.stopPropagation();openNotes()});
document.getElementById('userBtn').addEventListener('click',e=>{e.stopPropagation();notePanel.hidden=true;userMenu.hidden=!userMenu.hidden});
function closePops(e){if(!e.target.closest('#notePanel,#bellBtn'))notePanel.hidden=true;if(!e.target.closest('#userMenu,#userBtn')||e.target.closest('#userMenu a'))userMenu.hidden=true}
document.addEventListener('keydown',e=>{if(e.key==='Escape'){notePanel.hidden=true;userMenu.hidden=true}});

/* ---------- documents ---------- */
async function refreshDocs(pid){const pr=S.projects.find(p=>p.id===pid);if(!pr)return;try{const j=await api('docs',{projectId:pid});pr.assets=j.docs;render()}catch(e){toast(e.message,true)}}
function doUpload(files,o){
  files=[...files];if(!files.length)return Promise.resolve(null);
  const lim=S.settings.maxUploadMB||50,max=lim*1048576;const big=files.filter(f=>f.size>max);
  if(big.length){toast(`${big.map(f=>f.name).join(', ')}: larger than ${lim} MB.`,true);files=files.filter(f=>f.size<=max);if(!files.length)return Promise.resolve(null)}
  const pid=o.pid||P().id;const fd=new FormData();fd.append('projectId',pid);fd.append('skills',(o.skills||[]).join(','));fd.append('visibility',o.vis||'project');if(o.replaceId)fd.append('replaceId',o.replaceId);
  files.forEach(f=>fd.append('files[]',f,f.name));
  const el=k=>document.getElementById((o.prog||'up')+k);const box=el('Prog');if(box){box.hidden=false;el('Txt').textContent=`Uploading ${files.length} file${files.length>1?'s':''}\u2026`}
  return new Promise(res=>{const x=new XMLHttpRequest();x.open('POST','?api=upload');x.setRequestHeader('X-CSRF',CSRF);
    x.upload.onprogress=e=>{if(e.lengthComputable&&el('Bar')){const p=Math.round(100*e.loaded/e.total);el('Bar').style.width=p+'%';el('Txt').textContent=`Uploading\u2026 ${p}%`}};
    x.onload=()=>{let j;try{j=JSON.parse(x.responseText)}catch(e){j={ok:false,error:'Upload failed ('+x.status+'). The file may be larger than the server allows.'}}
      if(box)box.hidden=true;
      if(!j.ok)toast(j.error,true);else{const n=j.ids.length;if(j.errors.length)toast(j.errors.join(' '),true);else if(n)toast(o.replaceId?'New version uploaded.':`${n} file${n>1?'s':''} uploaded.`)}
      refreshDocs(pid).then(()=>res(j))};
    x.onerror=()=>{if(box)box.hidden=true;toast('Upload failed. Check your connection.',true);res(null)};x.send(fd)});
}
function docBadges(d){const b=[];if(d.shares)b.push(`${d.shares} ${d.shares===1?'person':'people'}`);if(d.links)b.push(`${d.links} link${d.links>1?'s':''}`);if(d.comments)b.push(`${d.comments} comment${d.comments>1?'s':''}`);return b.length?`<span class="hint" style="margin:0">${b.join(' \u00b7 ')}</span>`:'<span class="no">\u2014</span>'}
function docActions(d){return `<div class="row-form" style="flex-wrap:nowrap;justify-content:flex-end">${d.hasFile&&d.inline?`<a class="btn sm" href="${dlUrl(d,1)}" target="_blank" rel="noopener">View</a>`:''}${d.hasFile?`<a class="btn sm" href="${dlUrl(d)}">Download</a>`:''}<button class="btn sm pri" data-act="docopen" data-id="${d.id}" type="button">Details</button></div>`}
function pDocuments(D){
  const pr=D.pr,t=D.t,docs=pr.assets;const files=docs.filter(d=>d.hasFile);const mine=docs.filter(d=>d.ownerId===S.me.id).length;
  const rows=docs.slice().sort((a,b)=>(b.updatedAt||'').localeCompare(a.updatedAt||'')).map(d=>`<tr data-s="${ESC((d.name+' '+d.kind+' '+d.owner).toLowerCase())}"><td data-l="Name"><button class="linkbtn" data-act="docopen" data-id="${d.id}" type="button"><b>${ESC(d.name)}</b></button><div class="hint" style="margin:0">${d.visibility==='private'?'Private \u00b7 ':''}${d.hasFile?'Version '+d.version:'Sample record, no file yet'}${d.expert?' \u00b7 '+ESC(d.expert):''}</div></td><td data-l="Type"><span class="pill q-un">${ESC(d.kind)}</span></td><td class="num" data-l="Size">${d.hasFile?fmtSize(d.bytes):'\u2014'}</td><td data-l="Skills"><div class="chips">${d.skills.map(s=>`<span class="chip">${ESC(skillName(t,s))}</span>`).join('')||'<span class="chip warn">Untagged</span>'}</div></td><td data-l="Owner">${ESC(d.owner||'\u2014')}</td><td data-l="Updated">${ago(d.updatedAt)}</td><td data-l="Shared">${docBadges(d)}</td><td data-l="">${docActions(d)}</td></tr>`).join('');
  const sh=S.shared.map(d=>{const p=S.projects.find(x=>x.id===d.projectId);return `<tr><td data-l="Name"><button class="linkbtn" data-act="docopen" data-id="${d.id}" type="button"><b>${ESC(d.name)}</b></button></td><td data-l="Type"><span class="pill q-un">${ESC(d.kind)}</span></td><td class="num" data-l="Size">${d.hasFile?fmtSize(d.bytes):'\u2014'}</td><td data-l="From">${ESC(d.owner)}${p?' \u00b7 '+ESC(p.name):''}</td><td data-l="Updated">${ago(d.updatedAt)}</td><td data-l="">${docActions(d)}</td></tr>`}).join('');
  return `<h1>Documents: ${docs.length} in ${ESC(pr.name)}.</h1><p class="sub">One library per project. Upload files, tag them to skills, and share them with people in Muster or by a secure link with an expiry date. Comments and versions live in each document\u2019s Details.</p>
  <div class="kpis"><div class="kpi hero"><b>${files.length}</b><span>Files stored</span></div><div class="kpi"><b>${docs.length-files.length}</b><span>Sample records and interviews</span></div><div class="kpi"><b>${mine}</b><span>Uploaded by you</span></div><div class="kpi"><b>${docs.reduce((a,d)=>a+d.links,0)}</b><span>Active share links</span></div><div class="kpi"><b>${S.shared.length}</b><span>Shared with you from other projects</span></div></div>
  <div class="card"><h2>Upload documents</h2><p class="hint">Up to ${S.settings.maxUploadMB||50} MB each. Program files, scripts and web pages are blocked.</p>
  <div class="upzone" id="upZone"><b>Drop files here</b><span class="hint" style="margin:0">or</span><label class="btn pri">Choose files<input type="file" id="upIn" multiple hidden></label></div>
  <div class="row-form mt"><label class="ctl" for="upVis">Visible to <select id="upVis"><option value="project">Everyone on this project</option><option value="private">Only me, leaders and people I share with</option></select></label></div>
  <div class="flabel" style="margin-top:12px">Tag with skills (optional)</div>${skillChecks(t,'upSkill')}${progHTML('up')}</div>
  <div class="card"><div class="row-form" style="justify-content:space-between;margin-bottom:8px"><h2>Project library</h2><input type="search" id="docQ" placeholder="Filter by name, type or owner" aria-label="Filter documents" style="flex:0 1 280px"></div>
  ${docs.length?`<div class="scroll"><table class="stack" id="docTable"><thead><tr><th>Name</th><th>Type</th><th class="num">Size</th><th>Teaches</th><th>Owner</th><th>Updated</th><th>Shared</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>`:'<div class="empty">No documents yet. Upload the first one above.</div>'}</div>
  <div class="card"><h2>Shared with me</h2><p class="hint">Documents from other projects that someone shared with you directly.</p>${S.shared.length?`<div class="scroll"><table class="stack"><thead><tr><th>Name</th><th>Type</th><th class="num">Size</th><th>From</th><th>Updated</th><th></th></tr></thead><tbody>${sh}</tbody></table></div>`:'<div class="empty">Nothing shared with you from outside your projects.</div>'}</div>`;
}
async function openDoc(id){
  docOpen={id};openDlg(`<div class="dlghead"><h2>Loading\u2026</h2>${XBTN}</div>`);
  try{const j=await api('docDetail',{id});if(!docOpen||docOpen.id!==id)return;docOpen.data=j;
    let dir=[];if(j.doc.canEdit){try{dir=(await api('directory',{projectId:j.doc.projectId})).users}catch(e){}}
    if(!docOpen||docOpen.id!==id)return;docOpen.dir=dir;drawDoc()}
  catch(e){openDlg(`<div class="dlghead"><h2>Document</h2>${XBTN}</div><p class="amsg">${ESC(e.message)}</p>`)}
}
async function reloadDoc(){if(!docOpen)return;try{const j=await api('docDetail',{id:docOpen.id});if(!docOpen)return;docOpen.data=j;drawDoc();refreshDocs(j.doc.projectId)}catch(e){toast(e.message,true)}}
function drawDoc(){
  const {doc:d,versions,shares,links,comments}=docOpen.data;const can=d.canEdit;
  const pr=S.projects.find(p=>p.id===d.projectId);const t=pr?tpl(pr):null;
  const dir=(docOpen.dir||[]).filter(u=>u.id!==d.ownerId&&u.id!==S.me.id&&!shares.some(s=>s.userId===u.id));
  const maxDays=S.settings.linkMaxDays||30;
  const meta=[d.kind,d.hasFile?fmtSize(d.bytes):'No file attached',d.hasFile?'version '+d.version:'','owner '+(d.owner||'\u2014'),pr?pr.name:'',d.visibility==='private'?'private':''].filter(Boolean).join(' \u00b7 ');
  let h=`<div class="dlghead"><div><h2>${ESC(d.name)}</h2><p class="hint" style="margin:0">${ESC(meta)}</p></div>${XBTN}</div>
  <div class="row-form">${d.hasFile&&d.inline?`<a class="btn" href="${dlUrl(d,1)}" target="_blank" rel="noopener">View</a>`:''}${d.hasFile?`<a class="btn pri" href="${dlUrl(d)}">Download</a>`:''}${can?`<label class="btn">${d.hasFile?'Upload new version':'Attach a file'}<input type="file" id="verIn" hidden></label><button class="btn warn" type="button" data-act="ddel">${docOpen.arm?'Click again to delete':'Delete'}</button>`:''}</div>${progHTML('ver')}`;
  if(!d.hasFile)h+=`<p class="hint mt">${d.kind==='SME interview'?'An expert interview captured in Muster. Its notes feed lesson drafts.':'A sample record from the project template. Attach a real file to download it or share it by link.'}</p>`;
  if(d.notes&&d.notes.length)h+=`<div class="dsec"><h3>Interview notes${d.expert?' \u00b7 '+ESC(d.expert):''}</h3>${d.notes.map(n=>`<div class="cmt"><b>${ESC(n.q)}</b><p>${ESC(n.a)}</p></div>`).join('')}</div>`;
  if(can&&t)h+=`<div class="dsec"><h3>Details</h3><form class="stackf" id="docEditForm"><div class="row2"><label>Name<input type="text" id="deName" value="${ESC(d.name)}" required maxlength="180"></label><label>Visible to<select id="deVis"><option value="project" ${d.visibility==='project'?'selected':''}>Everyone on the project</option><option value="private" ${d.visibility==='private'?'selected':''}>Owner, leaders and people it is shared with</option></select></label></div><div><div class="flabel">Teaches these skills</div>${skillChecks(t,'deSkill',d.skills)}</div><div><button class="btn sm pri" type="submit">Save details</button></div></form></div>`;
  else if(t&&d.skills.length)h+=`<div class="dsec"><h3>Teaches</h3><div class="chips">${d.skills.map(s=>`<span class="chip">${ESC(skillName(t,s))}</span>`).join('')}</div></div>`;
  h+=`<div class="dsec"><h3><span>People with access</span><span class="hint" style="margin:0">${shares.length} shared</span></h3>${shares.length?`<div class="scroll"><table><tbody>${shares.map(s=>`<tr><td><b>${ESC(s.name)}</b>${s.email?`<div class="hint" style="margin:0">${ESC(s.email)}</div>`:''}</td><td>${s.perm==='edit'?'Can edit':'Can view'}</td><td class="hint">${ago(s.at)}</td><td class="num">${can?`<button class="btn sm" type="button" data-act="unshare" data-u="${s.userId}">Remove</button>`:''}</td></tr>`).join('')}</tbody></table></div>`:`<p class="hint">${d.visibility==='project'?'Everyone on the project can already see this. Share it to reach someone outside the project, or to give edit rights.':'Only the owner and project leaders can see this so far.'}</p>`}
  ${can?(dir.length?`<form class="stackf mt" id="shareForm"><div class="flabel">Share with</div><div class="pick">${dir.map(u=>`<label><input type="checkbox" name="shU" value="${u.id}"> ${ESC(u.name)} <span class="hint" style="margin:0">\u00b7 ${ROLE_NAME[u.role]||''}</span></label>`).join('')}</div><div class="row2"><label>Access<select id="shPerm"><option value="view">Can view and download</option><option value="edit">Can edit and upload versions</option></select></label><label>Message (optional)<input type="text" id="shMsg" maxlength="500"></label></div><div class="row-form"><button class="btn pri sm" type="submit">Share</button><span class="hint" style="margin:0">They get a notice${S.settings.mailReady?' and an e-mail':''}.</span></div></form>`:'<p class="hint">Everyone you can share with already has access.</p>'):''}</div>`;
  if(can)h+=`<div class="dsec"><h3><span>Secure links</span><span class="hint" style="margin:0">${links.filter(l=>l.status==='Active').length} active</span></h3><p class="hint">Anyone with a link can download the file until it expires, without a Muster account.</p>
  ${docOpen.url?`<div class="linkout"><input type="text" readonly id="linkUrl" value="${ESC(docOpen.url)}" aria-label="Share link"><button class="btn pri" type="button" data-act="copy" data-t="linkUrl">Copy link</button></div>${docOpen.mailErr?`<p class="amsg mt">${ESC(docOpen.mailErr)}</p>`:docOpen.sentTo?`<p class="hint mt">E-mailed to ${ESC(docOpen.sentTo)}.</p>`:''}`:''}
  ${links.length?`<div class="scroll mt"><table class="stack"><thead><tr><th>Created</th><th>Expires</th><th>Password</th><th class="num">Downloads</th><th>Status</th><th></th></tr></thead><tbody>${links.map(l=>`<tr><td data-l="Created">${ago(l.at)} \u00b7 ${ESC(l.by)}${l.sentTo?`<div class="hint" style="margin:0">Sent to ${ESC(l.sentTo)}</div>`:''}</td><td data-l="Expires">${new Date(l.expires).toLocaleDateString(undefined,{month:'short',day:'numeric'})}</td><td data-l="Password">${l.password?'Yes':'No'}</td><td class="num" data-l="Downloads">${l.downloads}${l.maxDl?' / '+l.maxDl:''}</td><td data-l="Status"><span class="pill ${l.status==='Active'?'q-mastery':'q-un'}">${l.status}</span></td><td data-l="">${l.status==='Active'?`<button class="btn sm" type="button" data-act="revoke" data-id="${l.id}">Switch off</button>`:''}</td></tr>`).join('')}</tbody></table></div>`:''}
  ${d.hasFile?`<form class="stackf mt" id="linkForm"><div class="row2"><label>Expires after (days, up to ${maxDays})<input type="number" id="lkDays" value="${Math.min(7,maxDays)}" min="1" max="${maxDays}"></label><label>Download limit (0 = no limit)<input type="number" id="lkMax" value="0" min="0" max="1000"></label></div><div class="row2"><label>Password (optional, 6+ characters)<input type="text" id="lkPw" autocomplete="off"></label><label>E-mail the link to (optional)<input type="text" id="lkTo" placeholder="name@example.com, \u2026"></label></div><label>Note to include (optional)<input type="text" id="lkNote" maxlength="500"></label><div><button class="btn pri sm" type="submit">Create link</button></div></form>`:'<p class="hint">Attach a file to create links.</p>'}</div>`;
  if(versions.length)h+=`<div class="dsec"><h3>Versions</h3><div class="scroll"><table><tbody>${versions.map(v=>`<tr><td><b>v${v.version}</b> ${ESC(v.name)}</td><td class="hint">${ESC(v.by)} \u00b7 ${ago(v.at)}</td><td class="num">${fmtSize(v.size)}</td><td class="num"><a class="btn sm" href="?dl=${encodeURIComponent(d.id)}&amp;v=${v.id}">Download</a></td></tr>`).join('')}</tbody></table></div></div>`;
  h+=`<div class="dsec"><h3><span>Comments</span><span class="hint" style="margin:0">${comments.length}</span></h3>${comments.map(c=>`<div class="cmt"><b>${ESC(c.by)}</b> <small>${ago(c.at)}</small><p>${ESC(c.body)}</p></div>`).join('')||'<p class="hint">No comments yet.</p>'}<form class="row-form mt" id="commentForm"><input type="text" id="cmBody" placeholder="Add a comment" maxlength="2000" required style="flex:1 1 240px" aria-label="Comment"><button class="btn sm pri" type="submit">Post</button></form></div>`;
  openDlg(h);
}
async function deleteDoc(id,pid){
  try{await api('docDelete',{id});const pr=S.projects.find(p=>p.id===pid);
    if(pr){pr.assets=pr.assets.filter(a=>a.id!==id);let ch=false;pr.lessons.forEach(l=>{const n=l.assets.length;l.assets=l.assets.filter(x=>x!==id);if(n!==l.assets.length)ch=true});if(ch)save()}
    S.shared=S.shared.filter(d=>d.id!==id);toast('Document deleted.');render()}
  catch(e){toast(e.message,true);render()}
}

/* ---------- people, e-mail, audit, account ---------- */
function pUsers(){
  const j=need('users','users');if(!j)return loading('Users & roles');if(j.error)return `<h1>Users & roles</h1>`+errBox(j.error);
  const act=j.users.filter(u=>!u.disabled);const n=r=>act.filter(u=>u.role===r).length;
  const pname=id=>{const p=S.projects.find(x=>x.id===id);return p?p.name:''};
  const rows=j.users.map(u=>`<tr><td data-l="Name"><b>${ESC(u.name)}</b><div class="hint" style="margin:0">${ESC(u.username)}${u.id===S.me.id?' \u00b7 you':''}</div></td><td data-l="E-mail">${u.email?ESC(u.email):'<span class="no">none</span>'}</td><td data-l="Role"><span class="pill ${u.role==='admin'?'q-mis':u.role==='leader'?'q-doubt':'q-un'}">${ROLE_NAME[u.role]}</span></td><td data-l="Projects">${u.role==='admin'?'<span class="hint" style="margin:0">All projects</span>':u.projects.length?ESC(u.projects.map(pname).filter(Boolean).slice(0,3).join(', '))+(u.projects.length>3?` +${u.projects.length-3}`:''):'<span class="chip warn">None</span>'}</td><td data-l="Last sign-in">${u.lastLogin?ago(u.lastLogin):u.hasPassword?'Never':'Invited'}</td><td data-l="Status">${u.disabled?'<span class="pill q-un">Disabled</span>':'<span class="pill q-mastery">Active</span>'}</td><td data-l=""><button class="btn sm" data-act="useredit" data-id="${u.id}" type="button">Edit</button></td></tr>`).join('');
  return `<h1>Users & roles: ${act.length} active ${act.length===1?'person':'people'}.</h1><p class="sub">Add people, choose their role and put them on the projects they work on. Admins see every project; unit leaders and learners see only their own.</p>
  <div class="kpis"><div class="kpi hero"><b>${act.length}</b><span>Active accounts</span></div><div class="kpi"><b>${n('admin')}</b><span>Admins</span></div><div class="kpi"><b>${n('leader')}</b><span>Unit leaders</span></div><div class="kpi"><b>${n('learner')}</b><span>Learners</span></div><div class="kpi"><b>${j.users.length-act.length}</b><span>Disabled</span></div></div>
  <div class="card"><div class="row-form" style="justify-content:space-between;margin-bottom:6px"><h2>People</h2><button class="btn pri" data-act="useradd" type="button">Add user</button></div>${j.mailReady?'':'<p class="hint">E-mail is not set up, so new users get a temporary password to pass on. <a class="al" href="#mail">Set up e-mail</a> to send invitations.</p>'}
  <div class="scroll"><table class="stack"><thead><tr><th>Name</th><th>E-mail</th><th>Role</th><th>Projects</th><th>Last sign-in</th><th>Status</th><th></th></tr></thead><tbody>${rows}</tbody></table></div></div>
  <div class="card"><h2>What each role can do</h2>${permTable()}</div>`;
}
function userDlg(u){
  const isNew=!u;u=u||{name:'',username:'',email:'',role:'learner',projects:[],disabled:false};const mail=ADM.users&&ADM.users.mailReady;
  openDlg(`<div class="dlghead"><h2>${isNew?'Add a user':'Edit '+ESC(u.name)}</h2>${XBTN}</div><form class="stackf" id="userForm" data-id="${isNew?'':u.id}">
  <div class="row2"><label>Full name<input type="text" id="uName" value="${ESC(u.name)}" required maxlength="100" autofocus></label><label>User name<input type="text" id="uUser" value="${ESC(u.username)}" required minlength="3" maxlength="60" autocomplete="off"></label></div>
  <label>E-mail<input type="email" id="uEmail" value="${ESC(u.email)}"></label>
  <label>Role<select id="uRole">${Object.entries(ROLE_NAME).map(([k,v])=>`<option value="${k}" ${u.role===k?'selected':''}>${v}</option>`).join('')}</select></label><p class="hint" id="uRoleHint" style="margin:-4px 0 0">${ROLE_HINT[u.role]}</p>
  <div><div class="flabel">Projects</div><div class="pick">${S.clients.map(c=>{const ps=S.projects.filter(p=>p.clientId===c.id);return ps.length?`<div class="pickgrp"><b>${ESC(c.name)}</b>${ps.map(p=>`<label><input type="checkbox" name="uProj" value="${p.id}" ${u.projects.includes(p.id)?'checked':''}> ${ESC(p.name)}</label>`).join('')}</div>`:''}).join('')||'<span class="hint">No projects yet.</span>'}</div><p class="hint" style="margin:4px 0 0">Admins can open every project whether it is ticked or not.</p></div>
  ${isNew?`<label class="inl"><input type="checkbox" id="uInvite" ${mail?'checked':'disabled'}> E-mail an invitation with a link to set a password</label>${mail?'':'<p class="hint" style="margin:0">E-mail is not set up, so Muster will show a temporary password for you to pass on.</p>'}`:`<label class="inl"><input type="checkbox" id="uDis" ${u.disabled?'checked':''} ${u.id===S.me.id?'disabled':''}> Account disabled (cannot sign in)</label>`}
  <div class="row-form"><button class="btn pri" type="submit">${isNew?'Create user':'Save changes'}</button>${isNew?'':`<button class="btn" type="button" data-act="userpw" data-id="${u.id}">Set a temporary password</button>${mail&&u.email?`<button class="btn" type="button" data-act="usermailpw" data-id="${u.id}">E-mail a reset link</button>`:''}`}</div></form>`);
}
function showTemp(name,pw,extra){openDlg(`<div class="dlghead"><h2>Temporary password</h2>${XBTN}</div>${extra?`<p class="amsg">${ESC(extra)}</p>`:''}<p>Give this password to <b>${ESC(name)}</b> privately. It is shown only once. They can change it under My account.</p><div class="linkout"><input type="text" readonly id="tmpPw" value="${ESC(pw)}" aria-label="Temporary password"><button class="btn pri" type="button" data-act="copy" data-t="tmpPw">Copy</button></div><div class="row-form mt"><button class="btn" data-act="dlgclose" type="button">Done</button></div>`)}
async function membersDlg(pid){
  const pr=S.projects.find(p=>p.id===pid);let j=ADM.users;
  if(!j||j.error){try{j=ADM.users=await api('users')}catch(e){return toast(e.message,true)}}
  const users=j.users.filter(u=>!u.disabled);
  openDlg(`<div class="dlghead"><div><h2>Members of ${ESC(pr.name)}</h2><p class="hint" style="margin:0">${ESC(clientOf(pr).name)}</p></div>${XBTN}</div><form class="stackf" id="membersForm" data-id="${pid}"><div class="pick" style="max-height:340px">${users.map(u=>`<label><input type="checkbox" name="mem" value="${u.id}" ${pr.members.includes(u.id)?'checked':''}> ${ESC(u.name)} <span class="hint" style="margin:0">\u00b7 ${ROLE_NAME[u.role]}${u.role==='admin'?', sees every project':''}</span></label>`).join('')}</div><p class="hint" style="margin:0">New members get a notice${S.settings.mailReady?' and an e-mail':''}. Add people first under <a class="al" href="#users">Users & roles</a>.</p><div class="row-form"><button class="btn pri" type="submit">Save members</button></div></form>`);
}
function pMail(){
  const j=need('mail','mailGet');if(!j)return loading('Email & notifications');if(j.error)return `<h1>Email & notifications</h1>`+errBox(j.error);const m=j.mail;
  const ck=(id,on,label)=>`<label class="inl"><input type="checkbox" id="${id}" ${on?'checked':''}> ${label}</label>`;
  return `<h1>Email & notifications: sending is ${m.ready?'on':'off'}.</h1><p class="sub">Muster e-mails invitations, password resets and notices about shared documents, new lessons, comments and remediation. Every notice also appears under the bell in the app.</p>
  <div class="grid2"><div class="card"><h2>Mail server</h2><form class="stackf" id="mailForm">
  ${ck('mEn',m.mailEnabled,'Send e-mail from Muster')}
  <div class="row2"><label>From address<input type="email" id="mFrom" value="${ESC(m.mailFrom)}" placeholder="muster@yourdomain.com"></label><label>From name<input type="text" id="mName" value="${ESC(m.mailFromName)}" maxlength="80"></label></div>
  <div class="row2"><label>SMTP server<input type="text" id="mHost" value="${ESC(m.smtpHost)}" placeholder="smtp.hostinger.com"></label><label>Port<input type="number" id="mPort" value="${m.smtpPort}" min="1" max="65535"></label></div>
  <div class="row2"><label>Security<select id="mSec">${[['ssl','SSL/TLS (port 465)'],['tls','STARTTLS (port 587)'],['none','None (not recommended)']].map(([k,l])=>`<option value="${k}" ${m.smtpSecure===k?'selected':''}>${l}</option>`).join('')}</select></label><label>SMTP user name<input type="text" id="mUser" value="${ESC(m.smtpUser)}" autocomplete="off"></label></div>
  <label>SMTP password<input type="password" id="mPass" placeholder="${m.smtpPassSet?'Saved. Leave blank to keep it.':''}" autocomplete="new-password"></label>
  ${m.smtpPassSet?ck('mClear',false,'Remove the saved password'):''}
  ${ck('mVerify',m.smtpVerify,'Verify the server\u2019s certificate')}
  <label>Web address of this Muster site, used in e-mail links<input type="url" id="mUrl" value="${ESC(m.appUrl)}" placeholder="${ESC(m.detectedUrl)}"></label>
  <p class="hint" style="margin:0">Leave the SMTP server blank to use the host\u2019s built-in PHP mail(). On Hostinger, create a mailbox in hPanel, then use <span class="code">smtp.hostinger.com</span>, port 465, SSL/TLS, and the mailbox address and password.</p>
  <div class="flabel" style="margin-top:6px">Also send notices for</div>
  ${ck('nUp',m.notifyUploads,'New documents added to a project (to its members)')}
  ${ck('nLes',m.notifyLessons,'Lessons published (to the project\u2019s learners)')}
  ${ck('nRem',m.notifyRemediation,'Remediation assigned or completed (to the project\u2019s unit leaders)')}
  <p class="hint" style="margin:0">Always sent: invitations, password resets, documents shared with someone, comments on their documents, and role or project changes. People can turn e-mail notices off under My account.</p>
  <div><button class="btn pri" type="submit">Save settings</button></div></form></div>
  <div class="card"><h2>Status</h2><p>${m.ready?'<span class="pill q-mastery">Ready to send</span>':'<span class="pill q-mis">Not sending</span>'}</p><p class="hint">${m.ready?`Sending from ${ESC(m.mailFrom)} via ${m.smtpHost?ESC(m.smtpHost):'PHP mail()'}.`:'Tick \u201cSend e-mail from Muster\u201d and set a From address to start.'}</p>
  <h3 class="mt">Send a test</h3><form class="stackf" id="mailTestForm"><input type="email" id="mTo" value="${ESC(S.me.email)}" placeholder="you@example.com" required aria-label="Send the test to"><div><button class="btn" type="submit">Send test e-mail</button></div></form><p class="hint mt">Save your settings first. Results appear in the log below.</p></div></div>
  <div class="card mt"><h2>Recent e-mail</h2>${j.log.length?`<div class="scroll"><table class="stack"><thead><tr><th>When</th><th>Type</th><th>To</th><th>Subject</th><th>Result</th></tr></thead><tbody>${j.log.map(r=>`<tr><td data-l="When">${ago(r.at)}</td><td data-l="Type">${ESC(r.kind)}</td><td data-l="To" style="max-width:24ch;overflow-wrap:anywhere">${ESC(r.to)}</td><td data-l="Subject">${ESC(r.subject)}</td><td data-l="Result">${r.status==='sent'?'<span class="pill q-mastery">Sent</span>':`<span class="pill q-mis">Failed</span><div class="hint" style="margin:3px 0 0;max-width:36ch">${ESC(r.error)}</div>`}</td></tr>`).join('')}</tbody></table></div>`:'<div class="empty">No e-mail sent yet.</div>'}</div>`;
}
function pAudit(){
  const j=need('audit','audit');if(!j)return loading('Audit log');if(j.error)return `<h1>Audit log</h1>`+errBox(j.error);
  return `<h1>Audit log: ${j.items.length} recent events.</h1><p class="sub">Sign-ins, role changes, uploads, downloads, shares, links and settings changes, newest first.</p>
  <div class="card"><div class="row-form" style="margin-bottom:8px"><input type="search" id="audQ" placeholder="Filter by person, event or detail" aria-label="Filter events" style="flex:1 1 260px"></div>
  ${j.items.length?`<div class="scroll"><table class="stack" id="audTable"><thead><tr><th>When</th><th>Who</th><th>Event</th><th>Detail</th><th>IP address</th></tr></thead><tbody>${j.items.map(r=>`<tr data-s="${ESC((r.user+' '+r.event+' '+r.detail).toLowerCase())}"><td data-l="When" title="${ESC(r.at)}">${ago(r.at)}</td><td data-l="Who">${ESC(r.user||'\u2014')}</td><td data-l="Event"><span class="pill ${/FAIL|DENIED|DELETED|DISABLED|REVOKED/.test(r.event)?'q-mis':'q-un'}">${ESC(r.event.replace(/_/g,' ').toLowerCase())}</span></td><td data-l="Detail" style="overflow-wrap:anywhere">${ESC(r.detail)}</td><td data-l="IP" class="hint">${ESC(r.ip)}</td></tr>`).join('')}</tbody></table></div>`:'<div class="empty">No events yet.</div>'}</div>`;
}
function pAccount(){
  const u=S.me;
  return `<h1>My account</h1><p class="sub">Signed in as ${ESC(u.username)} \u00b7 ${ROLE_NAME[u.role]}.</p>
  <div class="grid2e"><div class="card"><h2>Profile & notices</h2><form class="stackf" id="accountForm"><label>Name<input type="text" id="acName" value="${ESC(u.name)}" required maxlength="100"></label><label>E-mail<input type="email" id="acEmail" value="${ESC(u.email)}"></label><label class="inl"><input type="checkbox" id="acNotice" ${u.emailNotices?'checked':''}> E-mail me notices as well as showing them under the bell</label><p class="hint" style="margin:0">${S.settings.mailReady?'You will hear about documents shared with you, comments, new lessons and project changes.':'E-mail is not set up on this server yet, so notices appear under the bell only.'}</p><div><button class="btn pri" type="submit">Save profile</button></div></form></div>
  <div class="card"><h2>Change password</h2><form class="stackf" id="pwForm"><label>Current password<input type="password" id="pwCur" required autocomplete="current-password"></label><label>New password<input type="password" id="pwNew" required minlength="10" autocomplete="new-password"></label><label>Repeat the new password<input type="password" id="pwNew2" required autocomplete="new-password"></label><p class="hint" style="margin:0">At least 10 characters, with letters and numbers or symbols.</p><div><button class="btn pri" type="submit">Change password</button></div></form></div></div>
  <div class="card mt"><h2>Appearance</h2><p class="hint">Choose light or dark, and a color palette. Your choice follows you to any device you sign in on.</p>${themePicker(true)}</div>
  <div class="card"><h2>My projects</h2>${u.role==='admin'?'<p class="hint">Admins can open every project.</p>':''}${S.projects.length?`<div class="chips">${S.projects.map(p=>`<span class="chip">${ESC(clientOf(p).name)} \u00b7 ${ESC(p.name)}</span>`).join('')}</div>`:'<p class="hint">You are not on any project yet. Ask an administrator to add you.</p>'}</div>`;
}
function noProject(){
  if(S.me.role==='admin')return `<h1>Welcome to Muster, ${ESC(S.me.name.split(' ')[0])}.</h1><p class="sub">There are no projects yet. Create a client and its first readiness project, then add your people.</p><div class="row-form"><a class="btn pri" href="#workspace">Create a client and project</a><a class="btn" href="#users">Add users</a><a class="btn" href="#mail">Set up e-mail</a></div>`;
  return `<h1>Welcome to Muster, ${ESC(S.me.name.split(' ')[0])}.</h1><p class="sub">You are not on a project yet. An administrator will add you, and you will get a notice when they do.</p>
  <div class="card"><h2>Shared with me</h2>${S.shared.length?`<div class="scroll"><table class="stack"><tbody>${S.shared.map(d=>`<tr><td data-l="Name"><b>${ESC(d.name)}</b><div class="hint" style="margin:0">From ${ESC(d.owner)}</div></td><td data-l="">${docActions(d)}</td></tr>`).join('')}</tbody></table></div>`:'<div class="empty">Nothing shared with you yet.</div>'}</div>`;
}
async function saveSettings(o){try{await api('settingsSave',o);Object.assign(S.settings,o);toast('Settings saved.')}catch(e){toast(e.message,true)}}
async function busy(form,fn){const b=form.querySelector('button[type=submit]');if(b)b.disabled=true;try{await fn()}catch(e){toast(e.message,true)}finally{if(b&&b.isConnected)b.disabled=false}}

/* ---------- blank projects (v2.5) ---------- */
const SETUP_PAGES=['dashboard','engine','graph','measure','intervene','analytics','tasks','courses'];
const needsSetup=D=>!D.t.units.length||!D.t.roles.length||!D.used.length;
function setupSteps(D){const t=D.t,pr=D.pr;const pub=pr.lessons.filter(l=>l.published&&l.quiz.length).length;
  return [['Describe the mission',!!t.mission,'Program basics','define'],['Add teams',t.units.length>0,`${t.units.length} teams`,'define'],['Add duty positions',t.roles.length>0,`${t.roles.length} positions`,'define'],
    ['Build the skill library',t.skills.length>0,`${t.skills.length} skills`,'define'],['Require skills for each position',D.used.length>0,`${D.used.length} skills required`,'define'],
    ['Add performance outcomes (optional)',pr.outcomes.length>0,`${pr.outcomes.length} outcomes`,'define'],['Add training material (optional)',pr.assets.length>0,`${pr.assets.length} sources`,'documents'],
    ['Publish a lesson with key facts (gives learners a readiness check)',pub>0,`${pub} published`,'content']]}
function setupHTML(D){
  const t=D.t,pr=D.pr,ed=S.role!=='learner';
  if(!ed)return `<h1>${ESC(pr.name)} is being set up.</h1><p class="sub">Your program leaders are still defining the teams, positions and skills for this project. Check back soon. Your documents are available now.</p><div class="row-form"><a class="btn pri" href="#documents">Open documents</a></div>`;
  const steps=setupSteps(D);
  const done=steps.filter(x=>x[1]).length;
  return `<h1>Set up ${ESC(pr.name)}: ${done} of ${steps.length} steps done.</h1><p class="sub">This project started blank. Add teams, duty positions and the skills each position needs, and the readiness dashboards fill in automatically.</p>
  <div class="card"><div class="progress" style="margin-bottom:14px"><div style="width:${Math.round(100*done/steps.length)}%"></div></div><ol class="gs">${steps.map(([h,ok,d,pg])=>`<li><div><b>${ok?'\u2713 ':''}${ESC(h)}</b><span>${ESC(d)}</span></div><a class="btn sm ${ok?'':'pri'}" href="#${pg}">${ok?'Review':'Start'}</a></li>`).join('')}</ol></div>`;
}

/* ---------- clients & projects management (v2.6) ---------- */
const tplName=k=>k==='blank'?'Blank':((TEMPLATES[k]||{}).label||k)+' template';
const tplOptions=sel=>Object.entries(TEMPLATES).map(([k,t])=>`<option value="${k}" ${k===(sel||'blank')?'selected':''}>${k==='blank'?'Blank project: start from scratch':t.label+' template'}</option>`).join('');
let dlgArm=null;
function pWorkspace(){
  const q=(S.wsq||'').toLowerCase();
  const cards=S.clients.map(c=>{
    const all=S.projects.filter(p=>p.clientId===c.id);const cm=!q||c.name.toLowerCase().includes(q);
    const ps=cm?all:all.filter(p=>p.name.toLowerCase().includes(q));if(!cm&&!ps.length)return '';
    const rows=ps.map(p=>{const D=compute(p);const setup=needsSetup(D);const st=setup?setupSteps(D):null;const dn=st?st.filter(x=>x[1]).length:0;
      return `<div class="proj ${p.id===S.cur?'cur':''}"><div style="min-width:0"><b>${ESC(p.name)}</b><div class="hint" style="margin:0">${ESC(tplName(p.tpl))} \u00b7 ${setup?`<span style="color:var(--amb-ink);font-weight:700">Setup: ${dn} of ${st.length} steps</span>`:`${D.people.length} people \u00b7 <b style="color:${toneInk(D.overall)}">${D.overall}% ready</b>`} \u00b7 ${p.members.length} member${p.members.length===1?'':'s'}</div></div>
      <div class="row-form" style="flex-wrap:nowrap">${p.id===S.cur?'<span class="pill q-mastery">Open</span>':`<button class="btn sm" data-act="open" data-id="${p.id}" type="button">Open</button>`}<button class="btn sm" data-act="members" data-id="${p.id}" type="button">Members</button><button class="btn sm" data-act="projmanage" data-id="${p.id}" type="button">Manage</button></div></div>`}).join('');
    return `<div class="card" style="margin:0"><div class="row-form" style="justify-content:space-between;flex-wrap:nowrap"><div style="min-width:0"><h2 style="overflow-wrap:anywhere">${ESC(c.name)}</h2><p class="hint" style="margin:2px 0 0">${all.length} project${all.length===1?'':'s'}${ps.length<all.length?` \u00b7 ${ps.length} shown`:''}</p></div><button class="btn sm" data-act="clientmanage" data-id="${c.id}" type="button">Manage</button></div>
      <div class="mt">${rows||'<div class="empty" style="padding:14px">No projects yet. Add a blank one below.</div>'}</div>
      <form class="row-form mt" id="qp-${c.id}" data-c="${c.id}"><input type="text" name="qpName" placeholder="New blank project name" required maxlength="120" style="flex:1 1 180px" aria-label="New blank project for ${ESC(c.name)}"><button class="btn sm pri" type="submit">Add blank project</button></form></div>`}).join('');
  const shown=cards.trim()?cards:(S.clients.length?'<div class="card"><div class="empty">No clients or projects match your search.</div></div>':'');
  return `<h1>Clients & projects: ${S.clients.length} client${S.clients.length===1?'':'s'}, ${S.projects.length} project${S.projects.length===1?'':'s'}.</h1><p class="sub">Each client has its own projects, and each project keeps separate outcomes, skills, documents, lessons, assessments and remediation. Start any project blank or from a template; rename, move or delete it with Manage.</p>
  <div class="card"><div class="row-form" style="justify-content:space-between"><input type="search" id="wsQ" value="${ESC(S.wsq||'')}" placeholder="Search clients and projects" aria-label="Search clients and projects" style="flex:1 1 240px"><div class="row-form"><button class="btn pri" data-act="newclient" type="button">New client</button><button class="btn" data-act="newproject" type="button" ${S.clients.length?'':'disabled'}>New project</button></div></div></div>
  ${S.clients.length?`<div class="clients mt">${shown}</div>`:`<div class="card"><div class="empty">No clients yet. Choose <b>New client</b> to add your first one; you can give it a blank project at the same time.</div></div>`}
  <div class="card mt"><h2>Sample clients</h2><p class="hint">Add a ready-made client with its projects, outcomes, sample records, lesson and readiness check. Matching training files are in the repository\u2019s samples folder.</p>
  ${SAMPLE_SETS.map(([cn,ps,d],i)=>{const has=S.clients.some(c=>c.name===cn);return `<div class="proj"><div><b>${ESC(cn)}</b><div class="hint" style="margin:0">${ESC(d)} \u00b7 ${ps.map(x=>ESC(x[0])).join(', ')}</div></div><div class="row-form">${has?'<span class="pill q-mastery">Added</span>':`<button class="btn sm" type="button" data-act="addsample" data-i="${i}">Add</button>`}</div></div>`}).join('')}</div>`;
}
function newClientDlg(){openDlg(`<div class="dlghead"><h2>New client</h2>${XBTN}</div><form class="stackf" id="newClientForm"><label>Client name<input type="text" id="ncName" required maxlength="120" autofocus></label><label>First project name (optional)<input type="text" id="ncProj" maxlength="120" placeholder="Leave empty to add projects later"></label><p class="hint" style="margin:0">The first project starts blank. You can add more blank or template projects any time.</p><div class="row-form"><button class="btn pri" type="submit">Create client</button><button class="btn" type="button" data-act="dlgclose">Cancel</button></div></form>`)}
function newProjectDlg(cid){openDlg(`<div class="dlghead"><h2>New project</h2>${XBTN}</div><form class="stackf" id="newProjForm"><label>Client<select id="npClient">${S.clients.map(c=>`<option value="${c.id}" ${c.id===(cid||(P()||{}).clientId)?'selected':''}>${ESC(c.name)}</option>`).join('')}</select></label><label>Project name<input type="text" id="npName" required maxlength="120" autofocus placeholder="e.g. Q2 recertification"></label><label>Start from<select id="npTpl">${tplOptions('blank')}</select></label><div class="row-form"><button class="btn pri" type="submit">Create and open</button><button class="btn" type="button" data-act="dlgclose">Cancel</button></div></form>`)}
function clientDlg(id){const c=S.clients.find(x=>x.id===id);if(!c)return;const ps=S.projects.filter(p=>p.clientId===id);dlgArm=null;
  openDlg(`<div class="dlghead"><h2>Manage client</h2>${XBTN}</div><form class="stackf" id="clientEditForm" data-id="${id}"><label>Client name<input type="text" id="ceName" value="${ESC(c.name)}" required maxlength="120" autofocus></label><div class="row-form"><button class="btn pri" type="submit">Save name</button><button class="btn" type="button" data-act="newprojectfor" data-c="${id}">Add a project</button></div></form>
  <div class="dsec"><h3>Delete client</h3><p class="hint">${ps.length?`This also deletes ${ps.length} project${ps.length===1?'':'s'} (${ps.map(p=>ESC(p.name)).join(', ')}) with their documents, lessons and results. This cannot be undone.`:'This client has no projects.'}</p><button class="btn warn" type="button" data-act="clientdel" data-id="${id}" id="cdBtn">Delete client</button></div>`)}
function projectDlg(id){const p=S.projects.find(x=>x.id===id);if(!p)return;dlgArm=null;
  openDlg(`<div class="dlghead"><div><h2>Manage project</h2><p class="hint" style="margin:0">${ESC(tplName(p.tpl))} \u00b7 ${p.assets.length} documents \u00b7 ${p.lessons.length} lessons</p></div>${XBTN}</div><form class="stackf" id="projEditForm" data-id="${id}"><label>Project name<input type="text" id="peName" value="${ESC(p.name)}" required maxlength="120" autofocus></label><label>Client<select id="peClient">${S.clients.map(c=>`<option value="${c.id}" ${c.id===p.clientId?'selected':''}>${ESC(c.name)}</option>`).join('')}</select></label><p class="hint" style="margin:0">Moving a project keeps its members, documents, lessons and results.</p><div class="row-form"><button class="btn pri" type="submit">Save changes</button><button class="btn" type="button" data-act="open" data-id="${id}">Open project</button></div></form>
  <div class="dsec"><h3>Delete project</h3><p class="hint">Deletes the project with its documents, lessons and results. This cannot be undone.</p><button class="btn warn" type="button" data-act="projdel" data-id="${id}" id="pdBtn">Delete project</button></div>`)}
function armBtn(btn,label){if(dlgArm!==btn.id){dlgArm=btn.id;btn.textContent=label;return false}return true}

/* ---------- extra event handling ---------- */
function onClick2(a,b,e){
  const H={
    logout:()=>{flush();api('logout').finally(()=>{location.hash='';location.reload()})},
    authmode:()=>showAuth(b.dataset.m),
    dlgclose:closeDlg,
    note:()=>{notePanel.hidden=true;const l=b.dataset.link;if(l){if(location.hash==='#'+l)route();else location.hash=l}},
    copy:()=>copyText(b.dataset.t),
    docopen:()=>openDoc(b.dataset.id),
    ddel:()=>{if(!docOpen)return;if(!docOpen.arm){docOpen.arm=true;drawDoc();return}const d=docOpen.data.doc;closeDlg();deleteDoc(d.id,d.projectId)},
    unshare:()=>api('shareRemove',{id:docOpen.id,userId:b.dataset.u}).then(()=>{toast('Access removed.');reloadDoc()}).catch(er=>toast(er.message,true)),
    revoke:()=>api('linkRevoke',{linkId:b.dataset.id}).then(()=>{toast('Link switched off.');docOpen.url='';reloadDoc()}).catch(er=>toast(er.message,true)),
    useradd:()=>userDlg(null),
    useredit:()=>userDlg((ADM.users.users||[]).find(u=>u.id===b.dataset.id)),
    userpw:()=>{const u=ADM.users.users.find(x=>x.id===b.dataset.id);api('userResetPw',{id:u.id}).then(j=>showTemp(u.name,j.tempPassword)).catch(er=>toast(er.message,true))},
    usermailpw:()=>api('userResetPw',{id:b.dataset.id,email:true}).then(j=>{toast(j.message);closeDlg()}).catch(er=>toast(er.message,true)),
    members:()=>membersDlg(b.dataset.id),
    newclient:newClientDlg,
    newproject:()=>newProjectDlg(),
    newprojectfor:()=>newProjectDlg(b.dataset.c),
    clientmanage:()=>clientDlg(b.dataset.id),
    projmanage:()=>projectDlg(b.dataset.id),
    clientdel:()=>{if(!armBtn(b,'Click again to delete the client and its projects'))return;b.disabled=true;api('clientDelete',{id:b.dataset.id}).then(async()=>{closeDlg();await reload();toast('Client deleted.')}).catch(er=>{b.disabled=false;toast(er.message,true)})},
    projdel:()=>{if(!armBtn(b,'Click again to delete this project'))return;b.disabled=true;api('projectDelete',{id:b.dataset.id}).then(async()=>{closeDlg();await reload();toast('Project deleted.')}).catch(er=>{b.disabled=false;toast(er.message,true)})},
    delunit:()=>{const i=+b.dataset.i;editTpl(c=>{c.units.splice(i,1)});S.unit=null},
    delrole:()=>{const rid=b.dataset.r;if(delArm!==rid){delArm=rid;render();return}delArm=null;editTpl(c=>{c.roles=c.roles.filter(r=>r.id!==rid)})},
    addsample:()=>{b.disabled=true;b.textContent='Adding\u2026';addSampleSet(+b.dataset.i).then(async id=>{await reload();if(id)switchProject(id);toast('Sample client added. Add members to give people access.')}).catch(er=>{toast(er.message,true);render()})},
    thememode:()=>setTheme({mode:b.dataset.v}),
    themepal:()=>setTheme({palette:b.dataset.v})};
  if(!H[a])return false;H[a]();return true;
}
function onChange2(el,id){
  if(id==='upIn'){doUpload(el.files,{skills:checked('upSkill'),vis:val('upVis'),prog:'up'});el.value='';return true}
  if(id==='verIn'&&docOpen){const d=docOpen.data.doc;doUpload(el.files,{pid:d.projectId,replaceId:d.id,prog:'ver'}).then(()=>reloadDoc());el.value='';return true}
  if(id==='uRole'){const h=document.getElementById('uRoleHint');if(h)h.textContent=ROLE_HINT[el.value];return true}
  if(id==='mSec'){const p=document.getElementById('mPort');if(p)p.value=el.value==='ssl'?465:el.value==='tls'?587:25;return true}
  return false;
}
document.addEventListener('input',e=>{if(e.target.id==='wsQ'){S.wsq=e.target.value;const pos=e.target.selectionStart;render();const el=document.getElementById('wsQ');if(el){el.focus();el.setSelectionRange(pos,pos)}return}const id=e.target.id;const map={docQ:'docTable',audQ:'audTable'};if(!map[id])return;const q=e.target.value.trim().toLowerCase();document.querySelectorAll('#'+map[id]+' tbody tr').forEach(tr=>{tr.hidden=q&&!(tr.dataset.s||'').includes(q)})});
document.addEventListener('dragover',e=>{const z=e.target.closest&&e.target.closest('#upZone');if(z){e.preventDefault();z.classList.add('over')}});
document.addEventListener('dragleave',e=>{const z=e.target.closest&&e.target.closest('#upZone');if(z&&!z.contains(e.relatedTarget))z.classList.remove('over')});
document.addEventListener('drop',e=>{const z=e.target.closest&&e.target.closest('#upZone');if(!z)return;e.preventDefault();z.classList.remove('over');if(e.dataTransfer&&e.dataTransfer.files.length)doUpload(e.dataTransfer.files,{skills:checked('upSkill'),vis:val('upVis'),prog:'up'})});
function onSubmit2(id,f){
  if(id.startsWith('qp-'))return busy(f,async()=>{const n=f.qpName.value.trim();if(!n)return;const pid=await createProject(f.dataset.c,n,'blank');await reload();switchProject(pid);location.hash='define';toast('Blank project created. Start by adding teams and positions.')}),true;
  const H={
    newClientForm:()=>busy(f,async()=>{const n=val('ncName').trim();if(!n)return;const pn=val('ncProj').trim();const c=await api('clientSave',{name:n});let pid=null;if(pn)pid=await createProject(c.id,pn,'blank');closeDlg();await reload();if(pid){switchProject(pid);location.hash='define';toast('Client and blank project created.')}else toast('Client added. Add a blank project on its card.')}),
    newProjForm:()=>busy(f,async()=>{const n=val('npName').trim();if(!n)return;const tk=val('npTpl');const pid=await createProject(val('npClient'),n,tk);closeDlg();await reload();switchProject(pid);if(tk==='blank'){location.hash='define';toast('Blank project created. Start by adding teams and positions.')}else toast('Project created. Add members to give people access.')}),
    clientEditForm:()=>busy(f,async()=>{await api('clientSave',{id:f.dataset.id,name:val('ceName')});closeDlg();await reload();toast('Client renamed.')}),
    projEditForm:()=>busy(f,async()=>{const id=f.dataset.id;await api('projectUpdate',{id,name:val('peName'),clientId:val('peClient')});closeDlg();await reload();toast('Project saved.')}),
    missionForm:()=>{editTpl(c=>{c.mission=val('mission').trim()});toast('Mission saved.')},
    unitForm:()=>{const n=val('newUnit').trim();if(!n)return;if(tpl().units.includes(n))return toast('That team already exists.',true);editTpl(c=>{c.units.push(n)})},
    roleForm:()=>{const n=val('newRole').trim();if(!n)return;editTpl(c=>{c.roles.push({id:uid('r'),name:n,req:{}})})},
    clientForm:()=>busy(f,async()=>{const n=val('cName').trim();if(!n)return;const pn=val('cProj').trim();const c=await api('clientSave',{name:n});let pid=null;if(pn)pid=await createProject(c.id,pn,'blank');await reload();if(pid){switchProject(pid);location.hash='define';toast('Client and blank project created. Start by adding teams and positions.')}else toast('Client added.')}),
    projForm:()=>busy(f,async()=>{const n=val('pName').trim();if(!n)return;const tk=val('pTpl');const pid=await createProject(val('pClient'),n,tk);await reload();switchProject(pid);if(tk==='blank'){location.hash='define';toast('Blank project created. Start by adding teams and positions.')}else toast('Project created. Add members to give people access.')}),
    limitsForm:()=>saveSettings({maxUploadMB:+val('secMax')||50,linkMaxDays:+val('secDays')||30}),
    docEditForm:()=>busy(f,async()=>{await api('docUpdate',{id:docOpen.id,name:val('deName'),visibility:val('deVis'),skills:checked('deSkill')});toast('Details saved.');await reloadDoc()}),
    shareForm:()=>busy(f,async()=>{const ids=checked('shU');if(!ids.length)throw new Error('Tick at least one person.');const j=await api('shareAdd',{id:docOpen.id,userIds:ids,perm:val('shPerm'),message:val('shMsg')});toast(`Shared with ${j.added} ${j.added===1?'person':'people'}.`);await reloadDoc()}),
    linkForm:()=>busy(f,async()=>{const to=val('lkTo').trim();const j=await api('linkCreate',{id:docOpen.id,days:+val('lkDays')||7,maxDl:+val('lkMax')||0,password:val('lkPw'),emails:to,note:val('lkNote')});docOpen.url=j.url;docOpen.mailErr=j.mailError||'';docOpen.sentTo=j.mailError?'':to;toast(to&&!j.mailError?'Link created and e-mailed.':'Link created.');await reloadDoc()}),
    commentForm:()=>busy(f,async()=>{await api('commentAdd',{id:docOpen.id,body:val('cmBody')});await reloadDoc()}),
    userForm:()=>busy(f,async()=>{const id=f.dataset.id;const body={id,name:val('uName'),username:val('uUser'),email:val('uEmail'),role:val('uRole'),projects:checked('uProj')};
      if(id)body.disabled=!!(document.getElementById('uDis')||{}).checked;else body.invite=!!(document.getElementById('uInvite')||{}).checked;
      const j=await api('userSave',body);delete ADM.users;
      if(id===S.me.id)await reload();else{const r=await api('bootstrap');applyBoot(r)}
      if(j.tempPassword)showTemp(body.name,j.tempPassword,j.mailMessage&&j.mailMessage.startsWith('Invitation not sent')?j.mailMessage:'');else{closeDlg();toast(j.mailMessage||'Saved.')}render()}),
    membersForm:()=>busy(f,async()=>{const pid=f.dataset.id;const ids=checked('mem');await api('membersSave',{id:pid,userIds:ids});const pr=S.projects.find(p=>p.id===pid);if(pr)pr.members=ids;delete ADM.users;closeDlg();toast('Members saved.');render()}),
    mailForm:()=>busy(f,async()=>{const c=x=>!!(document.getElementById(x)||{}).checked;
      const j=await api('mailSave',{mailEnabled:c('mEn'),mailFrom:val('mFrom'),mailFromName:val('mName'),smtpHost:val('mHost'),smtpPort:+val('mPort'),smtpSecure:val('mSec'),smtpUser:val('mUser'),smtpPass:val('mPass'),clearPass:c('mClear'),smtpVerify:c('mVerify'),appUrl:val('mUrl'),notifyUploads:c('nUp'),notifyLessons:c('nLes'),notifyRemediation:c('nRem')});
      S.settings.mailReady=j.ready;delete ADM.mail;toast('E-mail settings saved.');render()}),
    mailTestForm:()=>busy(f,async()=>{try{const j=await api('mailTest',{to:val('mTo')});toast(j.message)}finally{delete ADM.mail;render()}}),
    accountForm:()=>busy(f,async()=>{const j=await api('account',{name:val('acName'),email:val('acEmail'),emailNotices:document.getElementById('acNotice').checked});S.me=j.me;toast('Profile saved.');render()}),
    pwForm:()=>busy(f,async()=>{if(val('pwNew')!==val('pwNew2'))throw new Error('The new passwords do not match.');await api('account',{name:S.me.name,email:S.me.email,emailNotices:S.me.emailNotices,currentPassword:val('pwCur'),newPassword:val('pwNew')});f.reset();toast('Password changed.')})};
  if(!H[id])return false;H[id]();return true;
}

start();
}
</script>
{{MODULES}}
</body></html>
