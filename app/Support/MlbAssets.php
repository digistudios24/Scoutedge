<?php

namespace App\Support;

/**
 * MlbAssets — pure static URL builders for MLB CDN assets.
 *
 * No HTTP, no DB, no cache: every method is a string builder over
 * public MLB CDN endpoints. Safe to call from blade templates.
 *
 * The team-id map is hardcoded because the mapping changes at most
 * once per decade (relocations); we intentionally do NOT want a runtime
 * dependency on the schedule endpoint just to render a logo.
 */
final class MlbAssets
{
    /** MLB player headshot CDN template. %d = mlbId. */
    public const HEADSHOT_CDN = 'https://img.mlbstatic.com/mlb-photos/image/upload/w_180,q_100/v1/people/%d/headshot/67/current';

    /** MLB team logo CDN template. %d = MLB team id. */
    public const TEAM_LOGO_CDN = 'https://www.mlbstatic.com/team-logos/%d.svg';

    /**
     * MLB team abbreviation → MLB team id.
     *
     * Kept in sync with StatsAPI /teams. Update on relocation only.
     *
     * @var array<string, int>
     */
    private const TEAM_IDS = [
        'AZ'  => 109, 'ATL' => 144, 'BAL' => 110, 'BOS' => 111, 'CHC' => 112,
        'CWS' => 145, 'CIN' => 113, 'CLE' => 114, 'COL' => 115, 'DET' => 116,
        'HOU' => 117, 'KC'  => 118, 'LAA' => 108, 'LAD' => 119, 'MIA' => 146,
        'MIL' => 158, 'MIN' => 142, 'NYM' => 121, 'NYY' => 147, 'ATH' => 133,
        'PHI' => 143, 'PIT' => 134, 'SD'  => 135, 'SF'  => 137, 'SEA' => 136,
        'STL' => 138, 'TB'  => 139, 'TEX' => 140, 'TOR' => 141, 'WSH' => 120,
    ];

    /**
     * Build the CDN URL for a player headshot.
     *
     * @param  int|null  $mlbId  MLB person id. Null / 0 returns null so the
     *                           caller can fall back to an initials avatar.
     */
    public static function headshot(?int $mlbId): ?string
    {
        if ($mlbId === null || $mlbId <= 0) {
            return null;
        }
        return sprintf(self::HEADSHOT_CDN, $mlbId);
    }

    /**
     * Build the CDN URL for a team's SVG logo.
     *
     * @param  string|null  $teamCode  3-letter MLB abbreviation (case-insensitive).
     *                                 Unknown / null → null.
     */
    public static function teamLogo(?string $teamCode): ?string
    {
        $id = self::teamId($teamCode);
        return $id ? sprintf(self::TEAM_LOGO_CDN, $id) : null;
    }

    /**
     * Resolve an MLB team abbreviation to its numeric team id.
     *
     * @param  string|null  $teamCode  3-letter MLB abbreviation (case-insensitive).
     */
    public static function teamId(?string $teamCode): ?int
    {
        if ($teamCode === null || $teamCode === '') {
            return null;
        }
        return self::TEAM_IDS[strtoupper($teamCode)] ?? null;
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
