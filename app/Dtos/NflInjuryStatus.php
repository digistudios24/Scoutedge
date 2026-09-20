<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * NflInjuryStatus — canonical weekly injury designation for a single NFL
 * player, produced by NflInjuryReportService from ESPN's public per-team
 * injuries feed.
 *
 * The slate filter uses `designation` to decide who plays Sunday:
 *   · OUT / IR / PUP / SUSPENDED / DOUBTFUL → drop (won't or almost-won't
 *     play; ~0-25% probability isn't worth a leaderboard slot)
 *   · QUESTIONABLE                          → keep, but haircut tdScore by
 *     0.75 (matches the sportsbooks' rough play-probability price)
 *   · ACTIVE / UNKNOWN                      → keep, no adjustment
 *
 * The value object is deliberately small — one canonical enum-style string
 * plus the ESPN athlete id it belongs to. `impact` carries a short human
 * line for the card (e.g. "Limited practice Wed/Thu") when ESPN ships one;
 * null otherwise. `null` should never propagate through this object — the
 * service returns `NflInjuryStatus::unknown($espnId)` when nothing is known
 * so callers can default-safe without a null check.
 */
final class NflInjuryStatus implements Wireable
{
    public const ACTIVE = 'Active';

    public const QUESTIONABLE = 'Questionable';

    public const DOUBTFUL = 'Doubtful';

    public const OUT = 'Out';

    public const IR = 'IR';

    public const PUP = 'PUP';

    public const SUSPENDED = 'Suspended';

    public const UNKNOWN = 'Unknown';

    /** Designations the slate filter treats as "won't play". */
    public const DROP_DESIGNATIONS = [
        self::OUT,
        self::DOUBTFUL,
        self::IR,
        self::PUP,
        self::SUSPENDED,
    ];

    public function __construct(
        public readonly int $espnId,
        public readonly string $designation,
        public readonly ?string $impact = null,
    ) {
    }

    /**
     * Default constructor for players ESPN didn't return an injury row for.
     * The slate filter treats UNKNOWN as ACTIVE (no drop, no haircut) — the
     * fail-safe path when a team's endpoint is down or a player is simply
     * healthy and therefore missing from the injuries list.
     */
    public static function unknown(int $espnId): self
    {
        return new self(
            espnId:      $espnId,
            designation: self::UNKNOWN,
            impact:      null,
        );
    }

    /**
     * True when the slate filter should drop this player entirely (OUT /
     * DOUBTFUL / IR / PUP / SUSPENDED). Never true for ACTIVE / UNKNOWN /
     * QUESTIONABLE.
     */
    public function shouldDrop(): bool
    {
        return in_array($this->designation, self::DROP_DESIGNATIONS, true);
    }

    /**
     * True when the slate should keep the player but haircut their tdScore
     * by the questionable multiplier (0.75 today).
     */
    public function isQuestionable(): bool
    {
        return $this->designation === self::QUESTIONABLE;
    }

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'espnId'      => $this->espnId,
            'designation' => $this->designation,
            'impact'      => $this->impact,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        return new self(
            espnId:      (int) ($v['espnId'] ?? 0),
            designation: (string) ($v['designation'] ?? self::UNKNOWN),
            impact:      isset($v['impact']) && $v['impact'] !== '' ? (string) $v['impact'] : null,
        );
    }
}
