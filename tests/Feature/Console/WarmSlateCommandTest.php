<?php

/**
 * slate:warm — the nightly cache-warmer artisan command.
 *
 * Pins:
 *   · resolves TodaySlateService from the container and invokes slateFor()
 *     exactly once (so a scheduled run does one pass, not many).
 *   · exits SUCCESS (0) on happy path.
 *   · output reports the game count in the "Warmed N games in Xms." line.
 *
 * The real TodaySlateService is swapped for a fake via the container so
 * this test never touches MLB StatsAPI, Open-Meteo, or the roster file.
 */

use App\Services\TodaySlate\TodaySlateService;
use Illuminate\Support\Facades\Http;

/**
 * Minimal test double that satisfies the TodaySlateService contract used
 * by WarmSlateCommand — records call count and returns a fixed 2-game slate.
 */
class FakeTodaySlateService extends TodaySlateService
{
    public int $calls = 0;

    /** @var array<int, array<string, mixed>> */
    public array $stub;

    public function __construct(?array $stub = null)
    {
        // Deliberately skip parent::__construct — the fake does not touch
        // any of the real collaborators.
        $this->stub = $stub ?? [
            ['home_team' => 'NYY', 'away_team' => 'BOS', 'players' => []],
            ['home_team' => 'LAD', 'away_team' => 'SF',  'players' => []],
        ];
    }

    public function slateFor(?\Carbon\CarbonImmutable $date = null): array
    {
        $this->calls++;

        return $this->stub;
    }
}

beforeEach(function () {
    // Belt-and-braces: if any code path escaped the fake, this would kill
    // an outbound HTTP call before it hit the network.
    Http::preventStrayRequests();
});

it('warms the /today slate by calling TodaySlateService::slateFor() exactly once', function () {
    $fake = new FakeTodaySlateService();
    app()->instance(TodaySlateService::class, $fake);

    $this->artisan('slate:warm')
        ->expectsOutputToContain('Warmed 2 games')
        ->assertExitCode(0);

    expect($fake->calls)->toBe(1);
});

it('accepts --sport option and reports it in the warming line', function () {
    $fake = new FakeTodaySlateService([]);
    app()->instance(TodaySlateService::class, $fake);

    $this->artisan('slate:warm', ['--sport' => 'mlb'])
        ->expectsOutputToContain('Warming mlb slate for')
        ->expectsOutputToContain('Warmed 0 games')
        ->assertExitCode(0);
});
