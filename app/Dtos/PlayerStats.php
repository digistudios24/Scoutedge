<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * PlayerStats — compact stat-card projection for a single MLB player.
 *
 * This is a *presentation* DTO: each string is already formatted for the
 * flag-entry stats panel (mono numbers, dot-separated). The service that
 * produces it (PlayerStatsService) owns all the API-shape math; the view
 * only echoes strings so it can never accidentally mis-round or re-order.
 *
 * `hot_streak` is a boolean the view uses to decide whether to render the
 * fire glyph next to the last-15 line — true when the last-15 SLG is at
 * least 100 points (.100) above the season SLG. Threshold picked so a
 * single good game can't trip it — you need a stretch of extra-base hits.
 *
 * Any field may be an empty string when the underlying stat block is
 * missing (rookie, spring training, split unavailable). The view treats an
 * empty string as "hide that line" so partial data still renders cleanly.
 *
 * Implements Livewire\Wireable so a FlagLog component can safely hold an
 * instance as a `public ?PlayerStats` prop — Livewire needs the two
 * (toLivewire / fromLivewire) hooks to (de)hydrate custom objects across
 * requests, otherwise it refuses to serialize non-primitive property
 * types.
 */
final class PlayerStats implements Wireable
{
    public function __construct(
        public readonly string $season_line,
        public readonly string $last_15,
        public readonly string $vs_lhp,
        public readonly string $vs_rhp,
        public readonly bool $hot_streak,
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
            'season_line' => $this->season_line,
            'last_15'     => $this->last_15,
            'vs_lhp'      => $this->vs_lhp,
            'vs_rhp'      => $this->vs_rhp,
            'hot_streak'  => $this->hot_streak,
        ];
    }

    /**
     * Rebuild the DTO from Livewire's stored snapshot. Missing keys fall
     * back to safe empty/false defaults so a truncated payload still
     * reconstructs a valid object rather than throwing.
     *
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        return new self(
            season_line: (string) ($v['season_line'] ?? ''),
            last_15:     (string) ($v['last_15']     ?? ''),
            vs_lhp:      (string) ($v['vs_lhp']      ?? ''),
            vs_rhp:      (string) ($v['vs_rhp']      ?? ''),
            hot_streak:  (bool)   ($v['hot_streak']  ?? false),
        );
    }
}
