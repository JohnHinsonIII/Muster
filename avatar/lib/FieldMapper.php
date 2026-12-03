<?php
declare(strict_types=1);
/**
 * Maps the interview form's fields to interview questions. The browser sends the fields it found in the form
 * (id + question label); only ids that belong to Muster's SME interview form are accepted.
 */
final class FieldMapper {
    public const FIELD_RE = '/^ivA\d{1,2}$/';

    /** @return list<array{id:string,label:string}> */
    public static function cleanPlan(mixed $fields): array {
        $out = []; $seen = [];
        foreach (is_array($fields) ? $fields : [] as $f) {
            $id = cleanStr($f['id'] ?? '', 12); $label = cleanStr($f['label'] ?? '', 300);
            if (!preg_match(self::FIELD_RE, $id) || $label === '' || isset($seen[$id])) continue;
            $seen[$id] = 1; $out[] = ['id' => $id, 'label' => preg_replace('/^\d+\.\s*/', '', $label)];
            if (count($out) >= 20) break;
        }
        return $out;
    }
    public static function isField(array $plan, string $id): bool { foreach ($plan as $f) if ($f['id'] === $id) return true; return false; }
}
