<?php

namespace App\Dtos;

use App\Models\Flag;

/**
 * PickCardDto — subscriber-safe projection of a Flag.
 *
 * Threat-model binding (docs/security/THREAT-MODEL.md §"Info disclosure —
 * cross-tenant"): subscribers must NEVER see the full observation, the
 * exact confidence tier value, the raw sport_data map, or window
 * internals. This DTO carries only the whitelisted, redacted fields:
 *   - sport
 *   - player  (player_name)
 *   - team
 *   - summary (truncated first sentence of the observation)
 *   - tierBucket (always "HIGH" — subscribers only receive high-tier picks)
 *   - factorsAligned / factorsTotal (the matchup score, e.g. 4 / 5)
 *   - oddsAtFlag (American odds at flag time; nullable)
 *   - factorLabels (top-3 compact factor phrases — never raw sport_data)
 *
 * Constructing anywhere other than `fromFlag()` bypasses redaction; keep
 * this class as the sole entry point.
 */
final readonly class PickCardDto
{
    /**
     * Mapping of sport_data boolean keys to human-safe compact labels.
     * The declared order IS the render order — take the first 3 true keys.
     *
     * NEVER add raw values or numeric fields to this map; the point of the
     * map is that only these fixed strings can leak to the subscriber view.
     *
     * @var array<string, array<string, string>>
     */
    private const FACTOR_LABELS = [
        'MLB' => [
            'platoon_advantage'          => 'Strong platoon',
            'pitcher_fb_rate_favorable'  => 'Fly-ball pitcher',
            'pitcher_hr9_favorable'      => 'HR-prone RHP',
            'park_hr_factor_favorable'   => "Hitter's park",
            'wind_out'                   => 'Wind out',
            'temperature_favorable'      => 'Hot night',
            'matchup_notes_favorable'    => 'Eye-test aligned',
        ],
        'NBA' => [
            'opponent_dvp_favorable'     => 'Weak DvP',
            'pace_favorable'             => 'Fast pace',
            'rest_favorable'             => 'Well-rested',
            'minutes_context_favorable'  => 'Heavy minutes',
            'matchup_notes_favorable'    => 'Eye-test aligned',
        ],
        'NFL' => [
            'opponent_def_favorable'     => 'Weak defense',
            'snap_trend_favorable'       => 'Snap trend ↑',
            'game_script_favorable'      => 'Positive script',
            'share_trend_favorable'      => 'Share trend ↑',
        ],
    ];

    /**
     * @param  array<int, string>  $factorLabels  Max 3 compact factor phrases.
     */
    public function __construct(
        public string $sport,
        public string $player,
        public string $team,
        public string $summary,
        public string $tierBucket,
        public int $factorsAligned,
        public int $factorsTotal,
        public ?int $oddsAtFlag,
        public array $factorLabels,
    ) {
    }

    /**
     * Map an owner-side Flag to a subscriber-safe pick card.
     *
     * Only reads whitelisted columns. Raw sport_data is consumed here and
     * translated to a fixed vocabulary of compact labels — it never leaves
     * this method as free-form data.
     */
    public static function fromFlag(Flag $flag): self
    {
        $sport = $flag->sport instanceof \BackedEnum
            ? $flag->sport->value
            : (string) $flag->sport;

        return new self(
            sport: $sport,
            player: (string) ($flag->player_name ?? ''),
            team: (string) ($flag->team ?? ''),
            summary: self::redactObservation((string) ($flag->observation_note ?? '')),
            tierBucket: 'HIGH',
            factorsAligned: (int) ($flag->factors_aligned ?? 0),
            factorsTotal: (int) ($flag->factors_total ?? 0),
            oddsAtFlag: is_numeric($flag->odds_at_flag) ? (int) $flag->odds_at_flag : null,
            factorLabels: self::buildFactorLabels($sport, $flag->sport_data),
        );
    }

    /**
     * Truncate an observation to a single-sentence, ≤60-char teaser.
     * Empty input becomes a neutral placeholder — never a null / blank
     * that could imply "no read".
     */
    private static function redactObservation(string $note): string
    {
        $text = trim(strip_tags($note));

        if ($text === '') {
            return 'High-confidence read.';
        }

        // First sentence (period/question/exclamation-terminated).
        $first = preg_split('/(?<=[.!?])\s+/u', $text, 2)[0] ?? $text;

        if (mb_strlen($first) > 60) {
            return rtrim(mb_substr($first, 0, 60)) . ' …';
        }

        return $first;
    }

    /**
     * Given a sport + a sport_data map (as stored on the Flag), return the
     * top-3 aligned factor labels — in the fixed declaration order of
     * FACTOR_LABELS for that sport.
     *
     * Any key not in the map is silently dropped. Any value that isn't
     * strictly true (=== true) is skipped. This is the paywall boundary:
     * we NEVER echo the raw JSON, only the whitelisted human labels.
     *
     * @param  mixed  $sportData
     * @return array<int, string>
     */
    private static function buildFactorLabels(string $sport, $sportData): array
    {
        $map = self::FACTOR_LABELS[$sport] ?? null;

        if ($map === null || ! is_array($sportData)) {
            return [];
        }

        $labels = [];

        foreach ($map as $key => $label) {
            if (count($labels) >= 3) {
                break;
            }

            if (($sportData[$key] ?? null) === true) {
                $labels[] = $label;
            }
        }

        return $labels;
    }
}
