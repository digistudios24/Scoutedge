<?php

namespace App\Enums;

/**
 * BR-005 — Verdict states. NULL while active; on resolution exactly one of these.
 * BR-002 — Hit-rate math excludes 'Expired' from the denominator (see
 * QUERY-PATTERNS.md #5-8). Streaks (QUERY-PATTERNS.md #9) walk only Hit/Miss;
 * expired flags are invisible to the streak calculation.
 */
enum Verdict: string
{
    case Hit = 'hit';
    case Miss = 'miss';
    case Expired = 'expired';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }

    /** Owner-decided verdicts (the ones that count for/against hit-rate). */
    public static function decided(): array
    {
        return [self::Hit->value, self::Miss->value];
    }
}
