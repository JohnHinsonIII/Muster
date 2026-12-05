<?php
/**
 * Muster Content Curator (optional module).
 * Turns unformatted documents into draft lessons, key facts, check questions, misconceptions and practice tasks,
 * mapped to the project's skills, for a person to review and approve. Approved lessons are saved through Muster's
 * own project save; formatted training documents are stored as project documents.
 * Included once from index.php. Delete the curator/ folder and Muster runs exactly as before.
 */
declare(strict_types=1);
if (!function_exists('db')) { http_response_code(403); exit; }

const CURATOR_VERSION = '1.0.0';
define('CURATOR_DIR', __DIR__);

require __DIR__ . '/lib/Extractor.php';
require __DIR__ . '/lib/Sectioner.php';
require __DIR__ . '/lib/SkillMatcher.php';
require __DIR__ . '/lib/SafetyScreen.php';
require __DIR__ . '/lib/CuratorAi.php';
require __DIR__ . '/lib/Drafter.php';
require __DIR__ . '/lib/CuratorPdf.php';
require __DIR__ . '/lib/DocBuilder.php';
require __DIR__ . '/api/handlers.php';
require __DIR__ . '/admin/handlers.php';

function curator_config(): array { static $c = null; return $c ??= require __DIR__ . '/config/config.php'; }

/** Shares the avatar interviewer's secrets file (outside the web root). */
function curator_secrets(): array {
    static $s = null; if ($s !== null) return $s;
    $s = [];
    foreach ([getenv('MUSTER_SECRETS') ?: '', dataDir() . '/secrets.php', dirname(dirname(__DIR__)) . '/muster-secrets.php'] as $f) {
        if ($f !== '' && is_file($f)) { $v = require $f; if (is_array($v)) { $s = $v; break; } }
    }
    $s += ['anthropic_key' => '', 'anthropic_model' => 'claude-sonnet-5-5', 'anthropic_base' => 'https://api.anthropic.com'];
    return $s;
}

function curator_db(): PDO {
    static $ready = false; $d = db(); if ($ready) return $d;
    $d->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS curator_packages (id TEXT PRIMARY KEY, project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE, user_id TEXT NOT NULL,
      source_doc_id TEXT NOT NULL DEFAULT '', source_name TEXT NOT NULL DEFAULT '', source_kind TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '',
      status TEXT NOT NULL DEFAULT 'review', mode TEXT NOT NULL DEFAULT 'scripted', blocked TEXT NOT NULL DEFAULT '', skills TEXT NOT NULL DEFAULT '[]',
      sections TEXT NOT NULL DEFAULT '[]', stats TEXT NOT NULL DEFAULT '{}', out_docs TEXT NOT NULL DEFAULT '[]', created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS curator_items (id INTEGER PRIMARY KEY AUTOINCREMENT, package_id TEXT NOT NULL REFERENCES curator_packages(id) ON DELETE CASCADE,
      section INTEGER NOT NULL, kind TEXT NOT NULL, data TEXT NOT NULL DEFAULT '{}', cite TEXT NOT NULL DEFAULT '{}', status TEXT NOT NULL DEFAULT 'drafted',
      sort INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL);
    CREATE INDEX IF NOT EXISTS ix_cu_pkg_project ON curator_packages(project_id);
    CREATE INDEX IF NOT EXISTS ix_cu_items_pkg ON curator_items(package_id, section);
    SQL);
    $ready = true; return $d;
}

function curator_setting(string $k, mixed $def): mixed { $v = settings()['curator_' . $k] ?? null; if ($v === null) return $def; $j = json_decode((string)$v, true); return $j ?? $def; }
function curator_set(string $k, mixed $v): void { setSetting('curator_' . $k, json_encode($v)); }

function curator_enabled_for(array $project): bool {
    $pv = curator_setting('projects', [])[$project['id']] ?? 'inherit';
    if ($pv === 'off') return false;
    return !empty(curator_setting('clients', [])[$project['client_id']]) || $pv === 'on';
}

function curator_script_tag(string $nonce): string {
    $v = rawurlencode(APP_VERSION . '-' . CURATOR_VERSION);
    return '<script nonce="' . htmlspecialchars($nonce, ENT_QUOTES) . '" src="curator/assets/js/loader.js?v=' . $v . '" defer></script>';
}
