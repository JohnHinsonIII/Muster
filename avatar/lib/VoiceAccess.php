<?php
declare(strict_types=1);
/**
 * Who hears natural (ElevenLabs) voices. Step 1: nobody or everyone. Step 2: special voice codes an admin assigns to people.
 * Step 3: daily and monthly character caps; past a cap everyone falls back to the free browser voices.
 * Users can never switch natural voices on for themselves.
 */
final class VoiceAccess {
    public static function settings(): array {
        $d = avatar_config()['defaults'];
        $v = avatar_setting('voice', []);
        return ['mode' => in_array($v['mode'] ?? '', ['off', 'all'], true) ? $v['mode'] : $d['voice_mode'],
            'daily' => max(0, (int)($v['daily'] ?? $d['daily_chars'])), 'monthly' => max(0, (int)($v['monthly'] ?? $d['month_chars']))];
    }
    public static function configured(): bool { return avatar_secrets()['elevenlabs_key'] !== '' && function_exists('curl_init'); }
    public static function codes(): array { return avatar_db()->query('SELECT * FROM avatar_voice_codes ORDER BY created_at')->fetchAll(); }
    /** @return array{0:bool,1:string} [allowed, usage bucket] */
    public static function access(array $u): array {
        if (!self::configured()) return [false, ''];
        if (self::settings()['mode'] === 'all') return [true, 'everyone'];
        foreach (self::codes() as $c) if ($c['active'] && in_array($u['id'], json_decode($c['users'], true) ?: [], true)) return [true, $c['code']];
        return [false, ''];
    }
    public static function used(string $like): int { $s = avatar_db()->prepare('SELECT COALESCE(SUM(chars),0) FROM avatar_tts_usage WHERE day LIKE ?'); $s->execute([$like]); return (int)$s->fetchColumn(); }
    public static function hasRoom(int $more = 0): bool {
        $v = self::settings();
        if ($v['daily'] > 0 && self::used(date('Y-m-d')) + $more > $v['daily']) return false;
        if ($v['monthly'] > 0 && self::used(date('Y-m') . '-%') + $more > $v['monthly']) return false;
        return true;
    }
    public static function record(string $bucket, int $chars): void {
        avatar_db()->prepare('INSERT INTO avatar_tts_usage(day,code,chars,lines) VALUES(?,?,?,1) ON CONFLICT(day,code) DO UPDATE SET chars=chars+excluded.chars, lines=lines+1')->execute([date('Y-m-d'), $bucket, $chars]);
    }
    public static function voiceIdFor(array $persona): string {
        $V = (array)avatar_secrets()['elevenlabs_voices'];
        $id = (string)($V[$persona['voice_key']] ?? '');
        if ($id === '') $id = (string)($V[$persona['gender'] === 'm' ? 'men' : 'women'] ?? '');
        return preg_match('/^[A-Za-z0-9]{8,40}$/', $id) ? $id : '';
    }
    public static function usage(): array {
        $s = avatar_db()->prepare('SELECT code, SUM(chars) chars, SUM(lines) lines FROM avatar_tts_usage WHERE day LIKE ? GROUP BY code'); $out = [];
        foreach (['today' => date('Y-m-d'), 'month' => date('Y-m') . '-%'] as $k => $like) { $s->execute([$like]); foreach ($s as $r) $out[$r['code']][$k] = ['chars' => (int)$r['chars'], 'lines' => (int)$r['lines']]; }
        return $out;
    }
}
