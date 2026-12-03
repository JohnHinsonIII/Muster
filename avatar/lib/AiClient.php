<?php
declare(strict_types=1);
/** Server-side Claude relay. The key never leaves the server; provider errors are logged, never shown. */
final class AiClient {
    public static function ready(): bool { return avatar_secrets()['anthropic_key'] !== '' && function_exists('curl_init'); }

    /** Returns the parsed JSON object the model produced, or null (caller falls back to the scripted interviewer). */
    public static function turn(string $system, array $messages): ?array {
        if (!self::ready()) return null;
        $S = avatar_secrets(); $C = avatar_config();
        $ch = curl_init(rtrim($S['anthropic_base'], '/') . '/v1/messages');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => (int)$C['ai_timeout'], CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['x-api-key: ' . $S['anthropic_key'], 'anthropic-version: 2023-06-01', 'content-type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['model' => $S['anthropic_model'], 'max_tokens' => (int)$C['ai_max_tokens'], 'system' => $system, 'messages' => $messages])]);
        $out = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($out === false || $code >= 400) { error_log('[Muster avatar] Claude request failed: HTTP ' . $code . ' ' . substr((string)($out === false ? curl_error($ch) : $out), 0, 300)); return null; }
        $j = json_decode((string)$out, true); $text = '';
        foreach (($j['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $text .= $b['text'];
        return self::parseJson($text);
    }
    public static function parseJson(string $text): ?array {
        $a = strpos($text, '{'); $b = strrpos($text, '}');
        if ($a === false || $b === false || $b < $a) { error_log('[Muster avatar] Claude reply was not JSON'); return null; }
        $j = json_decode(substr($text, $a, $b - $a + 1), true);
        return is_array($j) ? $j : null;
    }
}
