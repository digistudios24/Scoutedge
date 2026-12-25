<?php

namespace App\Livewire;

use App\Livewire\Concerns\BuildsGameParlays;
use App\Services\NflTodaySlate\NflTodaySlateService;
use App\Services\NhlTodaySlate\NhlTodaySlateService;
use App\Services\Picks\PickInsightService;
use App\Services\Watchlist\WatchlistService;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Lazy;
use Livewire\Component;

/**
 * Model picks for subscribers, embedded in /pick under the owner's card.
 *
 * Shows the same model output the owner sees on /today for NHL anytime
 * goal and NFL anytime TD: the calibrated insight per player, the ready
 * one-leg-per-game parlays, the whole-slate pool, the user's own starred
 * slip, and the 90-day model record. It deliberately carries none of the
 * owner tooling (flag filing, the analysis drawer, raw score breakdowns).
 *
 * Reads are cache-only (peek()), so a subscriber visit never triggers a
 * slate rebuild; the scheduler keeps the slates warm.
 */
#[Lazy]
class SubscriberSlate extends Component
{
    use BuildsGameParlays;

    private const SPORTS = ['NHL', 'NFL'];
    private const TOP_N  = 20;

    public string $sport = '';

    public bool $showAll = false;

    public function mount(): void
    {
        $user = auth()->user();
        abort_unless(
            $user
                && $user->role === 'subscriber'
                && in_array($user->subscription_status, ['active', 'trialing'], true),
            403
        );

        if (! in_array($this->sport, self::SPORTS, true)) {
            $counts = $this->sportCounts;
            $this->sport = collect(self::SPORTS)->first(fn ($s) => ($counts[$s] ?? 0) > 0) ?? 'NHL';
        }
    }

    public function setSport(string $sport): void
    {
        if (in_array($sport, self::SPORTS, true)) {
            $this->sport = $sport;
            $this->showAll = false;
            unset($this->slate, $this->parlayPool, $this->gameParlays, $this->mySlip, $this->topPicks, $this->modelRecord);
        }
    }

    /** @return array<string, int> games on each sport's slate right now */
    #[Computed]
    public function sportCounts(): array
    {
        $out = [];
        foreach (self::SPORTS as $s) {
            $out[$s] = count($this->slateFor($s));
        }
        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    #[Computed]
    public function slate(): array
    {
        return $this->slateFor($this->sport);
    }

    /**
     * Every pick with an insight, highest chance first.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function topPicks(): array
    {
        $rows = array_merge(...array_values($this->parlayRows() ?: [[]]));
        usort($rows, static fn ($a, $b) => ($b['insight']['prob'] ?? 0) <=> ($a['insight']['prob'] ?? 0));
        return $rows;
    }

    /** @return array<int, string> "SPORT|player name" on the user's watchlist today */
    #[Computed]
    public function watchedKeys(): array
    {
        $user = auth()->user();
        if ($user === null) {
            return [];
        }
        return app(WatchlistService::class)
            ->entriesForToday($user)
            ->map(fn ($e) => strtoupper((string) $e->sport).'|'.(string) $e->player_name)
            ->values()
            ->all();
    }

    /** @return array<string, array{hits:int, samples:int, rate:float}> */
    #[Computed]
    public function modelRecord(): array
    {
        return app(PickInsightService::class)->tierRecord(strtolower($this->sport));
    }

    public function toggleWatch(int $gameIdx, int $playerIdx): void
    {
        $user = auth()->user();
        $pick = $this->slate[$gameIdx]['players'][$playerIdx] ?? null;
        if ($user === null || ! is_array($pick) || ($pick['name'] ?? '') === '') {
            return;
        }
        app(WatchlistService::class)->toggle($user, $pick, $this->sport);
        unset($this->watchedKeys, $this->mySlip);
    }

    public function toggleShowAll(): void
    {
        $this->showAll = ! $this->showAll;
    }

    protected function parlayReady(): bool
    {
        return in_array($this->sport, self::SPORTS, true);
    }

    /** @return array<int, array<string, mixed>> */
    protected function parlaySourceSlate(): array
    {
        return $this->slate;
    }

    /** @return array<int, array<string, mixed>> */
    private function slateFor(string $sport): array
    {
        try {
            return match ($sport) {
                'NHL'   => app(NhlTodaySlateService::class)->peek(),
                'NFL'   => app(NflTodaySlateService::class)->peek(),
                default => [],
            };
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('SubscriberSlate: slate read failed', [
                'sport' => $sport, 'ex' => $e::class, 'msg' => $e->getMessage(),
            ]);
            return [];
        }
    }

    public function placeholder(): string
    {
        return <<<'HTML'
        <div class="mt-8 rounded-r14 border border-border bg-slate p-6 text-center text-meta text-text-dim animate-pulse">
            Loading tonight's model picks…
        </div>
        HTML;
    }

    public function render(): View
    {
        return view('livewire.subscriber-slate', [
            'picks' => $this->showAll ? $this->topPicks : array_slice($this->topPicks, 0, self::TOP_N),
            'topN'  => self::TOP_N,
        ]);
    }
}
