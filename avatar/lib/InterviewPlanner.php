<?php
declare(strict_types=1);
/**
 * Keeps the interview on its rails: questions in order, one at a time, at most one follow-up each.
 * The AI (or the scripted fallback) only words the lines and the drafts; this class decides what happens next.
 */
final class InterviewPlanner {
    public const ACTIONS = ['follow_up', 'next', 'recap'];
    private const FOLLOWUPS = [
        'Could you give me a concrete example of that?',
        'What would happen if someone skipped that or got it wrong?',
        'Is there a step or a check that people tend to forget?',
        'How would a new person know they are doing it right?',
    ];

    public function __construct(public array $session) {}

    public function plan(): array { return json_decode($this->session['plan'], true) ?: []; }
    public function total(): int { return count($this->plan()); }
    public function index(): int { return (int)$this->session['q_index']; }
    public function current(): ?array { return $this->plan()[$this->index()] ?? null; }
    public function followups(): array { return json_decode($this->session['followups'], true) ?: []; }
    public function followupAllowed(): bool { return (int)($this->followups()[$this->index()] ?? 0) < (int)avatar_config()['max_followups']; }
    public function firstName(string $n): string { return explode(' ', trim($n))[0] ?: $n; }

    public function greeting(array $persona, array $me): string {
        $g = trim($persona['greeting']);
        $name = $this->firstName($me['name']);
        $skill = $this->session['skill_name'] ?: 'this skill';
        $line = $g !== '' ? strtr($g, ['{name}' => $name, '{skill}' => $skill, '{count}' => (string)$this->total()])
            : "Hi {$name}, I'm {$persona['name']}. I'll ask you {$this->total()} short questions about {$skill}, one at a time. Answer in your own words; I'll draft each answer into the form for you to check. Nothing is saved until you approve it.";
        return $line . ' ' . $this->questionLine(0);
    }

    public function questionLine(int $i): string {
        $q = $this->plan()[$i] ?? null; if (!$q) return '';
        return 'Question ' . ($i + 1) . ' of ' . $this->total() . ': ' . $q['label'];
    }

    /** Scripted interviewer, used when no AI key is set or the AI call fails. */
    public function scripted(string $answerSoFar, string $latest): array {
        $words = str_word_count($latest);
        if ($this->followupAllowed() && $words > 0 && $words < 9)
            return ['say' => 'Thanks. ' . self::FOLLOWUPS[$this->index() % count(self::FOLLOWUPS)], 'draft' => self::tidy($answerSoFar), 'next_action' => 'follow_up'];
        return ['say' => self::ack($this->index()), 'draft' => self::tidy($answerSoFar), 'next_action' => 'next'];
    }
    private static function ack(int $i): string { return ['Got it, thank you.', 'That helps, thanks.', 'Thanks, that is useful.', 'Okay, noted.', 'Great, thank you.'][$i % 5]; }
    /** Light clean-up of spoken text into a readable draft. */
    public static function tidy(string $t): string {
        $t = trim(preg_replace('/\s+/', ' ', preg_replace('/\b(um+|uh+|er+|you know,?)\s+/i', '', $t)) ?? '');
        if ($t === '') return '';
        $t = preg_replace_callback('/(^|[.!?]\s+)([a-z])/', fn($m) => $m[1] . strtoupper($m[2]), $t) ?? $t;
        return preg_match('/[.!?]$/', $t) ? $t : $t . '.';
    }

    /**
     * Validate the AI's JSON turn on the server: unknown keys are dropped, the field must be the current question's field,
     * the action must be allowed, and a second follow-up becomes "next".
     */
    public function validate(?array $j, string $fallbackDraft): ?array {
        if (!$j) return null;
        $say = trim(cleanStr($j['say'] ?? '', 700, true)); $act = (string)($j['next_action'] ?? '');
        $draft = trim(cleanStr($j['draft'] ?? '', (int)avatar_config()['turn_max_chars'], true));
        $field = (string)($j['field_id'] ?? '');
        if ($say === '' || !in_array($act, self::ACTIONS, true)) return null;
        $cur = $this->current(); if (!$cur) return null;
        if ($field !== '' && $field !== $cur['id']) $field = $cur['id'];
        if ($act === 'follow_up' && !$this->followupAllowed()) $act = 'next';
        if ($act === 'recap' && $this->index() < $this->total() - 1) $act = 'next';
        return ['say' => $say, 'field_id' => $cur['id'], 'draft' => $draft !== '' ? $draft : $fallbackDraft, 'next_action' => $act];
    }
}
