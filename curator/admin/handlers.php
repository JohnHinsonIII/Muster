<?php
declare(strict_types=1);
/** Administrator actions: where Content Curator is on (per client, per project) and its status. */
function curator_admin_api(string $action, array $body): never {
    requireAdmin(); $d = curator_db();
    switch ($action) {
        case 'cuAdmin':
            $S = curator_secrets(); $C = curator_config();
            $n = $d->query("SELECT status, COUNT(*) c FROM curator_packages GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
            ok(['clients' => $d->query('SELECT id,name FROM clients ORDER BY created_at')->fetchAll(),
                'projects' => array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'clientId' => $p['client_id']], $d->query('SELECT id,name,client_id FROM projects ORDER BY created_at')->fetchAll()),
                'clientOn' => (object)curator_setting('clients', []), 'projectMode' => (object)curator_setting('projects', []),
                'counts' => (object)$n,
                'status' => ['ai' => CuratorAi::ready(), 'model' => $S['anthropic_key'] !== '' ? $S['anthropic_model'] : '', 'office' => Extractor::zipReady(), 'types' => $C['types'],
                    'secretsHint' => 'secrets.php in the Muster data folder (' . dataDir() . '), or the file named by MUSTER_SECRETS']]);
        case 'cuEnableSave':
            $cl = []; foreach ((array)($body['clients'] ?? []) as $c) { $c = cleanStr($c, 40); if ($c !== '') $cl[$c] = true; }
            $pm = []; foreach ((array)($body['projects'] ?? []) as $k => $v) { $k = cleanStr($k, 40); if ($k !== '' && in_array($v, ['on', 'off'], true)) $pm[$k] = $v; }
            curator_set('clients', (object)$cl); curator_set('projects', (object)$pm);
            audit('CURATOR_SETTINGS_CHANGED', count($cl) . ' clients on · ' . count($pm) . ' project overrides'); ok();
    }
    fail('Unknown action.', 404);
}
