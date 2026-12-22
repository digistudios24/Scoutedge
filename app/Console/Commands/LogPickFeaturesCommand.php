<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PickFeature;
use App\Services\NhlTodaySlate\NhlTodaySlateService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Logs every scored skater on today's NHL slate with the unweighted value
 * of each signal, for the weight learner and calibration. Runs late in the
 * afternoon (and again before puck drop) so injuries and scratches have
 * settled; reruns overwrite ungraded rows.
 */
class LogPickFeaturesCommand extends Command
{
    protected $signature = 'picks:log-features {--sport=nhl}';

    protected $description = 'Log every slate player with raw signal values for the weight learner.';

    public function handle(NhlTodaySlateService $nhl): int
    {
        if (strtolower((string) $this->option('sport')) !== 'nhl') {
            $this->warn('Only NHL is logged for now.');
            return self::SUCCESS;
        }

        try {
            $slate = $nhl->slateFor();
        } catch (Throwable $e) {
            report($e);
            return self::FAILURE;
        }

        $written = 0;
        foreach ($slate as $game) {
            $date = (string) ($game['game_date'] ?? CarbonImmutable::now(config('app.timezone'))->toDateString());
            $matchup = ($game['away_team'] ?? '').'@'.($game['home_team'] ?? '');
            foreach (is_array($game['players'] ?? null) ? $game['players'] : [] as $p) {
                $id = (int) ($p['nhl_id'] ?? 0);
                $score = $p['goalScore']['score'] ?? null;
                if ($id <= 0 || ! is_numeric($score)) {
                    continue;
                }
                $features = [];
                foreach ($p['goalScore']['breakdown'] ?? [] as $row) {
                    $key = (string) ($row['key'] ?? '');
                    if ($key === '' || $key === 'cap') {
                        continue;
                    }
                    $features[$key] = round(($features[$key] ?? 0) + (float) ($row['raw'] ?? $row['delta'] ?? 0), 2);
                }

                $existing = PickFeature::query()
                    ->where(['date' => $date, 'sport' => 'nhl', 'player_id' => $id])
                    ->first();
                if ($existing?->graded_at !== null) {
                    continue;
                }
                PickFeature::updateOrCreate(
                    ['date' => $date, 'sport' => 'nhl', 'player_id' => $id],
                    [
                        'name'     => (string) ($p['name'] ?? ''),
                        'team'     => (string) ($p['team'] ?? ''),
                        'position' => (string) ($p['position'] ?? ''),
                        'matchup'  => $matchup,
                        'score'    => max(0, min(100, (int) $score)),
                        'prob'     => isset($p['insight']['prob']) ? (float) $p['insight']['prob'] : null,
                        'features' => $features,
                    ],
                );
                $written++;
            }
        }

        $this->info("Logged {$written} NHL players.");
        return self::SUCCESS;
    }
}
