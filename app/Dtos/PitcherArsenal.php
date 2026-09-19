<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * PitcherArsenal — the opposing starter's pitch mix, one row per pitch
 * type, sorted by usage descending.
 *
 * Produced by PitcherArsenalService::getArsenal() from the free MLB
 * StatsAPI `pitchArsenal` endpoint. The free tier does NOT expose HR/9
 * or opponent SLG per pitch type (Statcast-only), so `hrPer9` and
 * `opponentSlg` are almost always null; the drawer renders "—" for
 * missing values instead of hiding the row so the arsenal shape stays
 * visible to the founder.
 *
 * Wireable so a Livewire component can pass it back and forth to blade
 * on a public property without serialisation errors.
 */
final class PitcherArsenal implements Wireable
{
    /**
     * @param  array<int, array{name: string, usage: float, hrPer9: ?float, opponentSlg: ?float}>  $pitches
     * @param  ?string  $updatedAt  ISO 8601 stamp of when the arsenal was fetched. Null when the service can't be sure.
     */
    public function __construct(
        public readonly array $pitches,
        public readonly ?string $updatedAt = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'pitches'   => $this->pitches,
            'updatedAt' => $this->updatedAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        $pitches = is_array($v['pitches'] ?? null) ? $v['pitches'] : [];
        $normalised = [];
        foreach ($pitches as $p) {
            if (! is_array($p)) {
                continue;
            }
            $normalised[] = [
                'name'        => (string) ($p['name'] ?? ''),
                'usage'       => (float) ($p['usage'] ?? 0),
                'hrPer9'      => isset($p['hrPer9']) && $p['hrPer9'] !== null ? (float) $p['hrPer9'] : null,
                'opponentSlg' => isset($p['opponentSlg']) && $p['opponentSlg'] !== null ? (float) $p['opponentSlg'] : null,
            ];
        }

        $updatedAt = $v['updatedAt'] ?? null;

        return new self(
            pitches:   $normalised,
            updatedAt: $updatedAt === null ? null : (string) $updatedAt,
        );
    }
}
