<?php

namespace App\Enums;

/**
 * BR-003 — Confidence tiers are fixed. Introducing a fourth is an SSOT change.
 */
enum ConfidenceTier: string
{
    case High = 'high';
    case Medium = 'medium';
    case Watch = 'watch';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
