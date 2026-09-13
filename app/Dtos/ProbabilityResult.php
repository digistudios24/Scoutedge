<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * ProbabilityResult — an explainable, rule-based probability score for a flag.
 *
 * BR-019 — Rule-based probability engine. This DTO carries three things and no
 * more: the final capped score (0..1 or null for unsupported sports), the base
 * rate the engine started from, and an ordered list of modifiers that were
 * applied along with a human-readable rationale for each. The `breakdown`
 * string is the same story compressed into one line for tooltips and audit
 * logs.
 *
 * Every number is a knob the founder can tune — nothing here is inferred from
 * a model or memoised across runs. If a value looks wrong, it lives in the
 * per-sport formula and can be edited without any pipeline plumbing.
 *
 * Implements Wireable so Livewire components can hold a `ProbabilityResult`
 * as a public property. The hydration boundary is a plain associative array;
 * we never leak PHP objects across the wire.
 */
final readonly class ProbabilityResult implements Wireable
{
    /**
     * @param  float|null                                                                    $score      0.0..1.0, or null when the sport is unsupported.
     * @param  float                                                                         $baseRate   The sport's starting probability before modifiers.
     * @param  array<int, array{label: string, delta: float, rationale: string}>             $modifiers  Ordered list of applied lifts (label, delta, rationale).
     * @param  string                                                                        $breakdown  Human-readable "base + lift + lift = total" string.
     */
    public function __construct(
        public ?float $score,
        public float $baseRate,
        public array $modifiers,
        public string $breakdown,
    ) {
    }

    /**
     * Convenience factory for the "sport not supported" path.
     * We return a null score so callers can distinguish "no engine for this
     * sport" from "engine ran and gave 0%".
     */
    public static function unsupported(string $sport): self
    {
        return new self(
            score: null,
            baseRate: 0.0,
            modifiers: [],
            breakdown: "No probability engine registered for sport [{$sport}].",
        );
    }

    // -----------------------------------------------------------------
    // Wireable — plain array round-trip.
    // -----------------------------------------------------------------

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'score' => $this->score,
            'baseRate' => $this->baseRate,
            'modifiers' => $this->modifiers,
            'breakdown' => $this->breakdown,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        return new self(
            score: isset($value['score']) ? (float) $value['score'] : null,
            baseRate: (float) ($value['baseRate'] ?? 0.0),
            modifiers: is_array($value['modifiers'] ?? null) ? $value['modifiers'] : [],
            breakdown: (string) ($value['breakdown'] ?? ''),
        );
    }
}
