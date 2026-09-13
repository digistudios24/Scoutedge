<?php

namespace App\Livewire;

use App\Services\TodaySlate\TodaySlateService;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Today — the owner's daily discovery slate.
 *
 * Reads TodaySlateService for the current date and renders a game-grouped
 * list of hitters with their computed HR-prop probability. "Flag" button on
 * each row jumps to /flags/new with query-string prefills so FlagLog::mount()
 * can pre-fill player + team + mlb_id and kick its analytics fetches.
 *
 * Route `/today` is behind `['auth','owner']`; mount() adds a defense-in-depth
 * 403 in line with the rest of the owner surfaces.
 *
 * Only MLB is implemented for now. NBA / NFL chips are visible-but-disabled
 * so the surface reads as intentional.
 */
#[Layout('layouts.app')]
#[Title("Today's slate · ScoutEdge")]
class Today extends Component
{
    /** Sport toggle. MLB is the only value the component acts on today. */
    public string $sport = 'MLB';

    public function mount(): void
    {
        abort_unless(auth()->user()?->role === 'owner', 403);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function slate(): array
    {
        if ($this->sport !== 'MLB') {
            return [];
        }
        return app(TodaySlateService::class)->slateFor();
    }

    /**
     * Human date for the header. Uses APP_TIMEZONE so the label matches the
     * schedule the service actually asked for.
     */
    #[Computed]
    public function dateLabel(): string
    {
        return CarbonImmutable::now(config('app.timezone'))
            ->translatedFormat('D · M j');
    }

    /**
     * Fire a soft-nav to /flags/new with query params so FlagLog::mount can
     * pre-fill the form and trigger its weather + player + matchup fetches.
     */
    public function flagPlayer(string $playerName, string $team, ?int $mlbId = null): void
    {
        $params = [
            'player' => $playerName,
            'team'   => $team,
        ];
        if ($mlbId !== null && $mlbId > 0) {
            $params['mlb_id'] = $mlbId;
        }

        $this->redirectRoute('flags.new', $params, navigate: true);
    }

    public function render()
    {
        return view('livewire.today');
    }
}
