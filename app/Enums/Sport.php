<?php

namespace App\Enums;

/**
 * BR-009 — The three sports are fixed. Adding a sport is an SSOT change.
 */
enum Sport: string
{
    case MLB = 'MLB';
    case NBA = 'NBA';
    case NFL = 'NFL';
    case NHL = 'NHL';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
