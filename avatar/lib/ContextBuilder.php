<?php
declare(strict_types=1);
/**
 * Builds what the AI sees for one turn: only this user's client, project, role and skill, the questions,
 * this session's previous answers and relevant passages from documents the user may view in this project.
 */
final class ContextBuilder {
    public static function template(): string {
        foreach ([dataDir() . '/avatar/interviewer.md', AVATAR_DIR . '/prompts/interviewer.md'] as $f) if (is_file($f)) return (string)file_get_contents($f);
        return '';
    }

    public static function system(array $session, array $persona, array $me, InterviewPlanner $pl, string $query): string {
        $proj = projectRow($session['project_id']) ?? ['name' => '', 'client_id' => '', 'state' => '{}'];
        $cl = db()->prepare('SELECT name FROM clients WHERE id=?'); $cl->execute([$proj['client_id']]);
        $st = decodeState($proj); $mission = cleanStr($st['custom']['mission'] ?? '', 600);
        $plan = $pl->plan(); $qs = []; foreach ($plan as $i => $q) $qs[] = ($i + 1) . '. [' . $q['id'] . '] ' . $q['label'];
        $drafts = TranscriptStore::drafts($session['id']); $prev = [];
        foreach ($plan as $q) if (($drafts[$q['id']]['draft'] ?? '') !== '') $prev[] = $q['label'] . "\n   " . $drafts[$q['id']]['draft'];
        $passages = DocSearch::search($session['project_id'], $query, (int)avatar_config()['doc_passages']); $pp = [];
        foreach ($passages as $p) $pp[] = '«' . $p['doc'] . '»: ' . $p['text'];
        $cur = $pl->current(); $next = $plan[$pl->index() + 1] ?? null;
        $vars = [
            '{{persona_name}}' => $persona['name'], '{{persona_title}}' => $persona['title'] ?: 'interviewer',
            '{{user_name}}' => $me['name'], '{{user_role}}' => ROLES[$me['role']] ?? $me['role'], '{{expert}}' => $session['expert'] ?: $me['name'],
            '{{client}}' => (string)($cl->fetchColumn() ?: ''), '{{project}}' => $proj['name'], '{{mission}}' => $mission ?: '(not set)',
            '{{skill}}' => $session['skill_name'] ?: '(not set)', '{{questions}}' => implode("\n", $qs),
            '{{current_number}}' => (string)($pl->index() + 1), '{{total}}' => (string)$pl->total(),
            '{{current_field}}' => $cur['id'] ?? '', '{{current_question}}' => $cur['label'] ?? '',
            '{{next_question}}' => $next ? 'Question ' . ($pl->index() + 2) . ' of ' . $pl->total() . ': ' . $next['label'] : '(none: this is the last question, so use "recap" instead of "next")',
            '{{followup_allowed}}' => $pl->followupAllowed() ? 'yes (at most one for this question)' : 'no (already used)',
            '{{previous_answers}}' => $prev ? implode("\n", $prev) : '(none yet)',
            '{{doc_passages}}' => $pp ? implode("\n\n", $pp) : '(no matching passages)',
        ];
        return strtr(self::template(), $vars);
    }

    /** One user message holding this question's exchange so far; the model answers with one JSON object. */
    public static function messages(string $sessionId, array $current): array {
        $lines = [];
        foreach (TranscriptStore::turns($sessionId) as $t) if ($t['field_id'] === $current['id'] && in_array($t['role'], ['avatar', 'user'], true))
            $lines[] = ($t['role'] === 'avatar' ? 'Interviewer' : 'Person') . ': ' . $t['text'];
        return [['role' => 'user', 'content' => "Exchange for the current question so far:\n" . implode("\n", array_slice($lines, -8)) . "\n\nReply with the JSON object only."]];
    }
}
