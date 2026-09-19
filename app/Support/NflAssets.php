<?php

namespace App\Support;

/**
 * NflAssets — pure static URL builders for ESPN NFL CDN assets.
 *
 * No HTTP, no DB, no cache: every method is a string builder over
 * public ESPN CDN endpoints. Safe to call from blade templates.
 *
 * Kept separate from MlbAssets so the two sports evolve independently
 * (different CDN vendors, id spaces, and logo formats).
 */
final class NflAssets
{
    /** ESPN player headshot CDN template. %d = ESPN athlete id. */
    public const HEADSHOT_CDN = 'https://a.espncdn.com/i/headshots/nfl/players/full/%d.png';

    /** ESPN team logo CDN template. %s = lowercase team code. */
    public const TEAM_LOGO_CDN = 'https://a.espncdn.com/i/teamlogos/nfl/500/%s.png';

    /**
     * Build the ESPN CDN URL for a player headshot.
     *
     * @param  int|null  $espnId  ESPN athlete id. Null / 0 → null so the
     *                            caller can fall back to an initials avatar.
     */
    public static function headshot(?int $espnId): ?string
    {
        if ($espnId === null || $espnId <= 0) {
            return null;
        }
        return sprintf(self::HEADSHOT_CDN, $espnId);
    }

    /**
     * Build the ESPN CDN URL for a team's PNG logo.
     *
     * @param  string|null  $teamCode  2-3-letter NFL abbreviation (case-insensitive).
     *                                 Blank/null → null.
     */
    public static function teamLogo(?string $teamCode): ?string
    {
        if ($teamCode === null || trim($teamCode) === '') {
            return null;
        }
        return sprintf(self::TEAM_LOGO_CDN, strtolower(trim($teamCode)));
    }

    /**
     * Return the first-letter initials for a player name — used as a
     * fallback avatar label when no headshot URL is available.
     */
    public static function initials(?string $name): string
    {
        if ($name === null || trim($name) === '') {
            return '?';
        }
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = $parts[0] ?? '';
        $last  = count($parts) > 1 ? $parts[count($parts) - 1] : '';
        $ini   = strtoupper(mb_substr($first, 0, 1) . mb_substr($last, 0, 1));
        return $ini === '' ? '?' : $ini;
    }
}
