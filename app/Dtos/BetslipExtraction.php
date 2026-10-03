<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * BetslipExtraction — structured output from Claude vision OCR of a
 * sportsbook betslip screenshot.
 *
 * This DTO is a *carrier*, not a validator. BetslipOcrService is responsible
 * for massaging whatever Claude returns into clean fields, mapping vague
 * market strings to our canonical labels, and inferring sport from market
 * when the model is unsure. The Livewire form just applies the fields it
 * cares about and discards the rest.
 *
 * Nullable almost everywhere — a low-confidence read on a blurry phone shot
 * might only recover the player name, and that's still worth saving the user
 * five seconds of typing.
 *
 * `confidence` is one of {high, medium, low}. The UI uses it to decide
 * whether to show a green "parsed" chip or an amber "verify before saving"
 * nudge; `BetslipOcrService` always sets it to one of those three strings
 * (defaulting to "low" when the model emits something off-script).
 *
 * Implements Livewire\Wireable so a FlagLog component can hold an instance
 * as a `public ?BetslipExtraction` prop if we want to carry it across
 * requests — matches the pattern established by PlayerStats.
 */
final class BetslipExtraction implements Wireable
{
    public function __construct(
        public readonly ?string $sport,
        public readonly ?string $player_name,
        public readonly ?string $team,
        public readonly ?string $position,
        public readonly ?string $market,
        public readonly ?int $odds_american,
        public readonly ?string $sportsbook,
        public readonly string $confidence,
        public readonly ?string $notes,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toLivewire(): array
    {
        return [
            'sport'         => $this->sport,
            'player_name'   => $this->player_name,
            'team'          => $this->team,
            'position'      => $this->position,
            'market'        => $this->market,
            'odds_american' => $this->odds_american,
            'sportsbook'    => $this->sportsbook,
            'confidence'    => $this->confidence,
            'notes'         => $this->notes,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        return new self(
            sport:         isset($v['sport']) ? (string) $v['sport'] : null,
            player_name:   isset($v['player_name']) ? (string) $v['player_name'] : null,
            team:          isset($v['team']) ? (string) $v['team'] : null,
            position:      isset($v['position']) ? (string) $v['position'] : null,
            market:        isset($v['market']) ? (string) $v['market'] : null,
            odds_american: isset($v['odds_american']) && is_numeric($v['odds_american'])
                ? (int) $v['odds_american']
                : null,
            sportsbook:    isset($v['sportsbook']) ? (string) $v['sportsbook'] : null,
            confidence:    isset($v['confidence']) ? (string) $v['confidence'] : 'low',
            notes:         isset($v['notes']) ? (string) $v['notes'] : null,
        );
    }
}
