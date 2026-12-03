<?php
declare(strict_types=1);
/** Text-only transcript of each avatar interview. Audio is never stored. */
final class TranscriptStore {
    public static function add(string $sid, string $role, string $text, string $field = '', string $action = ''): void {
        if (trim($text) === '') return;
        avatar_db()->prepare('INSERT INTO avatar_turns(session_id,role,text,field_id,action,ts) VALUES(?,?,?,?,?,?)')->execute([$sid, $role, mb_substr($text, 0, 6000), $field, $action, now()]);
    }
    public static function turns(string $sid): array { $s = avatar_db()->prepare('SELECT role,text,field_id,action,ts FROM avatar_turns WHERE session_id=? ORDER BY id'); $s->execute([$sid]); return $s->fetchAll(); }
    public static function drafts(string $sid): array {
        $s = avatar_db()->prepare('SELECT field_id,draft,final,status FROM avatar_field_drafts WHERE session_id=?'); $s->execute([$sid]);
        $o = []; foreach ($s as $r) $o[$r['field_id']] = $r; return $o;
    }
    public static function setDraft(string $sid, string $field, string $draft): void {
        avatar_db()->prepare("INSERT INTO avatar_field_drafts(session_id,field_id,draft,status,updated_at) VALUES(?,?,?,'drafted',?) ON CONFLICT(session_id,field_id) DO UPDATE SET draft=excluded.draft,status='drafted',updated_at=excluded.updated_at")
            ->execute([$sid, $field, $draft, now()]);
    }
    public static function header(array $s): array {
        $p = projectRow($s['project_id']); $per = avatar_persona($s['persona_id']);
        return ['Project' => $p['name'] ?? '', 'Skill' => $s['skill_name'], 'Expert' => $s['expert'] ?: userNameOf($s['user_id']), 'Interviewed by' => ($per['name'] ?? 'Avatar') . ' (AI avatar)',
            'Started' => date('M j, Y g:i a T', (int)$s['started_at']), 'Status' => ucfirst($s['status']), 'Mode' => $s['mode'] === 'typed' ? 'Typed only' : 'Voice and text'];
    }
    /** @return list<array{0:string,1:string}> [style, text] lines for the PDF writer */
    public static function toLines(array $s): array {
        $per = avatar_persona($s['persona_id']); $who = $per['name'] ?? 'Avatar'; $me = userNameOf($s['user_id']);
        $L = []; foreach (self::header($s) as $k => $v) $L[] = ['meta', "$k: $v"];
        $L[] = ['gap', '']; $L[] = ['h', 'Conversation'];
        foreach (self::turns($s['id']) as $t) {
            if ($t['role'] === 'system') { $L[] = ['note', '— ' . $t['text'] . ' —']; continue; }
            $L[] = ['who', ($t['role'] === 'avatar' ? $who : $me) . '  ·  ' . date('g:i a', (int)$t['ts'])]; $L[] = ['p', $t['text']];
        }
        $plan = json_decode($s['plan'], true) ?: []; $dr = self::drafts($s['id']);
        if ($dr) { $L[] = ['gap', '']; $L[] = ['h', 'Drafted answers'];
            foreach ($plan as $i => $q) { $d = $dr[$q['id']] ?? null; if (!$d) continue;
                $L[] = ['who', ($i + 1) . '. ' . $q['label']];
                $L[] = ['p', $d['status'] === 'edited' ? $d['final'] : $d['draft']];
                $L[] = ['note', ['drafted' => 'Drafted by avatar, not yet saved', 'approved' => 'Approved as drafted', 'edited' => 'Edited and approved by ' . $me][$d['status']] ?? $d['status']]; } }
        return $L;
    }
    public static function toText(array $s): string {
        $o = "AVATAR INTERVIEW TRANSCRIPT\n" . str_repeat('=', 27) . "\n";
        foreach (self::toLines($s) as [$st, $t]) $o .= match ($st) { 'h' => "\n" . strtoupper($t) . "\n" . str_repeat('-', mb_strlen($t)) . "\n", 'who' => "\n$t\n", 'gap' => '', 'note' => "  ($t)\n", default => wordwrap($t, 96) . "\n" };
        return $o;
    }
}
