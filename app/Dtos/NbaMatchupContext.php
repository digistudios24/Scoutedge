<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * NbaMatchupContext — compact matchup readout for the NBA flag form.
 *
 * Presentation DTO produced by NbaMatchupService from ESPN's free public
 * feeds (team schedule, team statistics, athlete gamelog). Every field
 * is nullable on purpose — during preseason (or on any partial upstream
 * failure) the service returns whatever it could resolve so the panel
 * can render a useful partial card rather than vanishing entirely.
 *
 * Fields:
 *   - opponent_team_abbr : opponent's short code (e.g. "BOS"), or null
 *                         when the team has no game on the flag date.
 *   - opponent_dvp_at_pos: opponent's points-allowed-per-game as a
 *                         proxy for defense-versus-position at the
 *                         player's position. The free ESPN feed does
 *                         not expose a true DvP-by-position number;
 *                         we use opp PPG so the panel always has a
 *                         signal, and label it accordingly.
 *   - opponent_pace      : opponent's team pace (possessions per 48
 *                         minutes). Compared against league_avg_pace
 *                         in the view to render the fast/slow arrow.
 *   - league_avg_pace    : rolling league-average pace for contextual
 *                         comparison. Null when we can't derive it
 *                         (very early in the season, upstream miss).
 *   - rest_days          : days since the team's previous game on the
 *                         schedule. 0 when the team played yesterday.
 *   - back_to_back       : true when the team plays today AND yesterday.
 *                         Derived from the team schedule — a reliable
 *                         proxy for most rotation players.
 *   - off_injury         : heuristic — true when the athlete's most
 *                         recent gamelog row is a DNP or minutes < 15.
 *                         Null when no athlete gamelog is available.
 *
 * Implements Livewire\Wireable so a Livewire component may hold an
 * instance as a `public ?NbaMatchupContext` prop.
 */
final class NbaMatchupContext implements Wireable
{
    public function __construct(
        public readonly ?string $opponent_team_abbr,
        public readonly ?float $opponent_dvp_at_pos,
        public readonly ?float $opponent_pace,
        public readonly ?float $league_avg_pace,
        public readonly ?int $rest_days,
        public readonly ?bool $back_to_back,
        public readonly ?bool $off_injury,
    ) {
    }

    /**
     * Convert the DTO into a plain array Livewire can JSON-encode on the
     * outgoing snapshot.
     *
     * @return array<string, mixed>
     */
    public function toLivewire(): array
    {
        return [
            'opponent_team_abbr'  => $this->opponent_team_abbr,
            'opponent_dvp_at_pos' => $this->opponent_dvp_at_pos,
            'opponent_pace'       => $this->opponent_pace,
            'league_avg_pace'     => $this->league_avg_pace,
            'rest_days'           => $this->rest_days,
            'back_to_back'        => $this->back_to_back,
            'off_injury'          => $this->off_injury,
        ];
    }

    /**
     * Rebuild the DTO from Livewire's stored snapshot. Missing keys stay
     * null so a truncated payload still hydrates a valid object.
     *
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        $castFloat = static function (mixed $x): ?float {
            return is_numeric($x) ? (float) $x : null;
        };
        $castInt = static function (mixed $x): ?int {
            return is_numeric($x) ? (int) $x : null;
        };
        $castBool = static function (mixed $x): ?bool {
            return $x === null ? null : (bool) $x;
        };

        return new self(
            opponent_team_abbr:  isset($v['opponent_team_abbr']) && $v['opponent_team_abbr'] !== null
                ? (string) $v['opponent_team_abbr'] : null,
            opponent_dvp_at_pos: $castFloat($v['opponent_dvp_at_pos'] ?? null),
            opponent_pace:       $castFloat($v['opponent_pace']       ?? null),
            league_avg_pace:     $castFloat($v['league_avg_pace']     ?? null),
            rest_days:           $castInt(  $v['rest_days']           ?? null),
            back_to_back:        $castBool( $v['back_to_back']        ?? null),
            off_injury:          $castBool( $v['off_injury']          ?? null),
        );
    }
}
