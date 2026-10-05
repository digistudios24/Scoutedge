<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Services\NflTodaySlate\NflTodaySlateService;
use App\Services\NhlTodaySlate\NhlTodaySlateService;
use App\Services\Parlay\ParlayStrategyService;
use App\Services\TodaySlate\TodaySlateService;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * ParlayBuilder — owner-only sandbox for assembling a three-leg
 * parlay from the current slate under one of four pre-set strategies.
 *
 * Live data only: pulls the SAME TodaySlate* services the /today page
 * uses, so a leg surfaced here is a leg visible on /today for context.
 * We never re-query the ESPN / MLB / NHL feeds — the owner's slate
 * cache is single source of truth.
 *
 * UX contract:
 *   · 3 sport chips (MLB / NFL / NHL)
 *   · 4 strategy chips (Chalk Stack / Longshot / Due / Correlation Max)
 *   · 3 leg rows + a right-rail summary with combined odds + edge
 *   · empty state when the slate can't produce three qualifying legs
 */
#[Layout('layouts.owner-desktop')]
#[Title('Parlay Builder · ScoutEdge')]
class ParlayBuilder extends Component
{
    #[Url(as: 'sport', keep: false)]
    public string $sport = 'MLB';

    #[Url(as: 'mode', keep: false)]
    public string $mode  = ParlayStrategyService::MODE_CHALK;

    private const SUPPORTED_SPORTS = ['MLB', 'NFL', 'NHL'];

    private const SUPPORTED_MODES  = [
        ParlayStrategyService::MODE_CHALK,
        ParlayStrategyService::MODE_LONGSHOT,
        ParlayStrategyService::MODE_DUE,
        ParlayStrategyService::MODE_CORRELATION_MAX,
    ];

    public function mount(): void
    {
        abort_unless(auth()->user()?->role === 'owner', 403);

        // Sanitize URL-bound inputs — a visitor can type anything into the
        // ?sport= / ?mode= query string, so clamp them back to a supported
        // value before Livewire renders. Prevents a 500 inside slate() and
        // keeps the UI tolerant of share-link typos.
        $s = strtoupper($this->sport);
        $this->sport = in_array($s, self::SUPPORTED_SPORTS, true) ? $s : 'MLB';
        if (! in_array($this->mode, self::SUPPORTED_MODES, true)) {
            $this->mode = ParlayStrategyService::MODE_CHALK;
        }
    }

    public function setSport(string $sport): void
    {
        $s = strtoupper($sport);
        if (! in_array($s, self::SUPPORTED_SPORTS, true)) {
            return;
        }
        $this->sport = $s;
        unset($this->slate, $this->parlay);
    }

    public function setMode(string $mode): void
    {
        if (! in_array($mode, self::SUPPORTED_MODES, true)) {
            return;
        }
        $this->mode = $mode;
        unset($this->parlay);
    }

    /**
     * Pull today's slate for the selected sport from the existing
     * TodaySlate* services. Fail-soft to an empty slate — the view
     * then renders the empty-state card instead of a 500.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function slate(): array
    {
        try {
            return match ($this->sport) {
                'MLB' => app(TodaySlateService::class)->slateFor(),
                'NFL' => app(NflTodaySlateService::class)->slateFor(),
                'NHL' => app(NhlTodaySlateService::class)->slateFor(),
                default => [],
            };
        } catch (\Throwable $e) {
            Log::error('ParlayBuilder::slate fail-soft', [
                'sport' => $this->sport,
                'ex'    => $e::class,
                'msg'   => $e->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * Run the current sport+mode through ParlayStrategyService.
     * Null = empty state. The view branches on this.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function parlay(): ?array
    {
        $slate = $this->slate;
        if ($slate === []) {
            return null;
        }
        return app(ParlayStrategyService::class)->build($this->sport, $this->mode, $slate);
    }

    /**
     * Static copy table for the 4 strategy chips. Kept in PHP so the
     * blade doesn't have to redeclare it per sport.
     *
     * @return array<string, array{title: string, blurb: string}>
     */
    #[Computed]
    public function strategies(): array
    {
        return [
            ParlayStrategyService::MODE_CHALK => [
                'title' => 'Chalk Stack',
                'blurb' => '3 elite picks, same team. Safest, lowest payout.',
            ],
            ParlayStrategyService::MODE_LONGSHOT => [
                'title' => 'Longshot Lottery',
                'blurb' => '3 target-tier picks, different games. Max payout.',
            ],
            ParlayStrategyService::MODE_DUE => [
                'title' => 'Due Stack',
                'blurb' => 'Hot volume, zero recent production. Regression plays.',
            ],
            ParlayStrategyService::MODE_CORRELATION_MAX => [
                'title' => 'Correlation Max',
                'blurb' => 'Max positive correlation: QB-WR-RB / HR stack / PP1 line.',
            ],
        ];
    }

    public function render(): View
    {
        return view('livewire.parlay-builder');
    }
}
