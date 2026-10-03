<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Odds\BestPriceResolver;
use App\Services\Odds\OddsApiClient;
use Illuminate\Console\Command;
use Throwable;

/**
 * odds:warm — pre-fetch The Odds API event/odds caches for every active
 * sport so the first Edge Board render of the day is a straight cache hit.
 *
 * Burn target: ~20-30 credits per full-slate warm (4 sports × ~5-10 events
 * per sport × 1 market each). Scheduled daily at 08:30 ET — right after
 * the sport-specific slate warms at 08:00 / 11:00 so the event list is
 * already a known quantity.
 *
 * Fail-soft per sport: a 404 on one market (free-tier gap) just skips that
 * sport. The command exits SUCCESS even on partial fills so the scheduler
 * doesn't retry (retries would burn credits on a known-dead endpoint).
 */
class WarmOddsCommand extends Command
{
    protected $signature = 'odds:warm';

    protected $description = 'Pre-fetches The Odds API events + market odds for every active sport so the Edge Board renders instantly.';

    /**
     * Sport slug → market key pairs we pre-warm. Mirrors
     * BestPriceResolver::MARKET_FOR_SPORT so a change there doesn't drift
     * silently; a missing match on either side would show up as a "no
     * line" row in the Edge Board rather than a crash.
     */
    private const WARM_MATRIX = [
        ['sport' => 'MLB', 'odds_sport_key' => 'baseball_mlb',         'market' => 'batter_home_runs'],
        ['sport' => 'NFL', 'odds_sport_key' => 'americanfootball_nfl', 'market' => 'player_anytime_td'],
        ['sport' => 'NHL', 'odds_sport_key' => 'icehockey_nhl',        'market' => 'player_goal_scorer_anytime'],
        ['sport' => 'NBA', 'odds_sport_key' => 'basketball_nba',       'market' => 'player_first_basket_scorer'],
    ];

    public function handle(OddsApiClient $client, BestPriceResolver $resolver): int
    {
        if (! $client->isConfigured()) {
            $this->warn('odds:warm — client not configured (missing key, feature off, or circuit breaker tripped). Skipping.');
            return self::SUCCESS;
        }

        $credits = $client->creditsRemaining();
        $this->info('odds:warm — starting with '.($credits === null ? 'unknown' : $credits).' credits remaining');

        $start = microtime(true);
        $totalEvents = 0;
        $totalOdds = 0;

        foreach (self::WARM_MATRIX as $row) {
            $sportKey = $row['odds_sport_key'];
            $market   = $row['market'];

            try {
                $events = $client->fetchEventsForSport($sportKey);
            } catch (Throwable $e) {
                $this->warn("  {$sportKey}: events fetch failed — {$e->getMessage()}");
                continue;
            }

            $this->line("  {$sportKey}: ".count($events).' events');
            $totalEvents += count($events);

            foreach ($events as $event) {
                $id = (string) ($event['event_id'] ?? '');
                if ($id === '') continue;

                try {
                    $client->fetchOddsForEvent($sportKey, $id, $market);
                    $totalOdds++;
                } catch (Throwable $e) {
                    $this->warn("    event {$id}: odds fetch failed — {$e->getMessage()}");
                }

                // Mid-run circuit-breaker check so we don't blow through
                // the budget on one unlucky morning.
                if (! $client->isConfigured()) {
                    $this->warn('  circuit breaker tripped mid-warm — stopping');
                    break 2;
                }
            }
        }

        $elapsed = (int) round((microtime(true) - $start) * 1000);
        $after   = $client->creditsRemaining();
        $this->info("odds:warm — {$totalEvents} events + {$totalOdds} odds-fetches in {$elapsed}ms. Credits now: ".($after === null ? 'unknown' : $after));

        // Silence unused-import warnings on $resolver — it's injected so a
        // future warm step (e.g. pre-resolving every pick's best price) has
        // the typed handle without re-plumbing the DI.
        unset($resolver);

        return self::SUCCESS;
    }
}
