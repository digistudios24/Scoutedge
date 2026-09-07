<?php

namespace App\Dtos;

use App\Models\Flag;

/**
 * PickCardDto — subscriber-safe projection of a Flag.
 *
 * Threat-model binding (docs/security/THREAT-MODEL.md §"Info disclosure —
 * cross-tenant"): subscribers must NEVER see the full observation, the
 * exact confidence tier value, or window internals. This DTO carries only
 * the four fields that survive that filter:
 *   - sport
 *   - player  (player_name)
 *   - team
 *   - summary (truncated first sentence of the observation)
 *   - tierBucket (always "HIGH" — subscribers only receive high-tier picks)
 *
 * Constructing anywhere other than `fromFlag()` bypasses redaction; keep
 * this class as the sole entry point.
 */
final readonly class PickCardDto
{
    public function __construct(
        public string $sport,
        public string $player,
        public string $team,
        public string $summary,
        public string $tierBucket,
    ) {
    }

    /**
     * Map an owner-side Flag to a subscriber-safe pick card.
     *
     * Only reads: sport, player_name, team, observation_note, confidence_tier.
     * confidence_tier is intentionally NOT surfaced — it's collapsed into
     * the fixed "HIGH" bucket. The full observation is redacted to the
     * first sentence (or 60 chars), never returned raw.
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
}
