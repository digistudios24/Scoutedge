<?php

namespace App\Services;

use App\Dtos\PickCardDto;
use App\Enums\ConfidenceTier;
use App\Models\Flag;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * PickCardService — composes today's subscriber-facing Pick Card.
 *
 * SSoT bindings:
 *   BR-011  subscribers see only the pick card; never owner surfaces.
 *   BR-012  Pick Card = at most 3 earliest-filed high-confidence flags,
 *           filed today (APP_TIMEZONE), verdict IS NULL. Earliest filed
 *           wins on ties (FOUNDER-DECISIONS-LOG #P4).
 *
 * This service intentionally reads through Flag directly rather than
 * routing through FlagService. FlagService is the owner-facing read
 * layer (stats + writes); the subscriber projection stays walled off so
 * it can never accidentally leak an owner-only field or query shape.
 *
 * Phase 1: there is exactly one owner (single-owner invariant enforced
 * by users:make-owner). We memoize the owner id for the request only —
 * across-request caching would violate ADR-003 (no cached stats).
 */
class PickCardService
{
    private ?int $ownerId = null;

    /**
     * Return today's Pick Card — 0 to 3 subscriber-safe DTOs.
     *
     * Query hits the (user_id, verdict, ...) composite index; ORDER BY
     * created_at ASC materializes "earliest filed wins".
     *
     * @return array<int, PickCardDto>
     */
    public function todaysCard(): array
    {
        $ownerId = $this->resolveOwnerId();

        if ($ownerId === null) {
            return [];
        }

        $today = Carbon::today(config('scoutedge.timezone'))->toDateString();

        $flags = Flag::query()
            ->where('user_id', $ownerId)
            ->whereNull('verdict')
            ->where('confidence_tier', ConfidenceTier::High->value)
            ->whereDate('flagged_date', $today)
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->limit(3)
            ->get();

        return $flags->map(fn (Flag $flag): PickCardDto => PickCardDto::fromFlag($flag))
            ->all();
    }

    /**
     * Resolve the sole owner id (Phase 1 invariant). Cached per-request.
     */
    private function resolveOwnerId(): ?int
    {
        return $this->ownerId ??= User::query()
            ->where('role', 'owner')
            ->orderBy('id')
            ->value('id');
    }
}
