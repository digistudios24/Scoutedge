<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PickFeature;
use App\Services\NbaTodaySlate\NbaTodaySlateService;
use App\Services\NflTodaySlate\NflTodaySlateService;
use App\Services\NhlTodaySlate\NhlTodaySlateService;
use App\Services\TodaySlate\TodaySlateService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/**
 * Logs every scored player on a sport's slate with the unweighted value of
 * each signal, for the weight learner and calibration. Runs before game
 * time so injuries and scratches have settled; reruns overwrite ungraded
 * rows, so the last pregame run wins.
 */
class LogPickFeaturesCommand extends Command
{
    protected $signature = 'picks:log-features {--sport=nhl}';

    protected $description = 'Log every slate player with raw signal values for the weight learner.';

    /** sport => [player id field, score payload field] */
    public const SPORTS = [
        'nhl' => ['nhl_id', 'goalScore'],
        'nfl' => ['espn_id', 'tdScore'],
        'nba' => ['nba_id', 'nbaScore'],
        'mlb' => ['mlb_id', 'hrScore'],
    ];

    public function handle(): int
    {
        $sport = strtolower((string) $this->option('sport'));
        if (! isset(self::SPORTS[$sport])) {
            $this->error('Unknown sport '.$sport);
            return self::FAILURE;
        }
        [$idKey, $scoreKey] = self::SPORTS[$sport];

        try {
            $slate = match ($sport) {
                'nhl' => app(NhlTodaySlateService::class)->slateFor(),
                'nfl' => app(NflTodaySlateService::class)->slateFor(),
                'nba' => app(NbaTodaySlateService::class)->slateFor(),
                'mlb' => app(TodaySlateService::class)->slateFor(),
            };
        } catch (Throwable $e) {
            report($e);
            return self::FAILURE;
        }

        $today = CarbonImmutable::now(config('app.timezone'))->toDateString();
        $written = 0;
        foreach ($slate as $game) {
            $date = (string) ($game['game_date'] ?? '') ?: $today;
            $matchup = ($game['away_team'] ?? '').'@'.($game['home_team'] ?? '');
            foreach (is_array($game['players'] ?? null) ? $game['players'] : [] as $p) {
                $id = (int) ($p[$idKey] ?? 0);
                $score = $p[$scoreKey]['score'] ?? null;
                if ($id <= 0 || ! is_numeric($score)) {
                    continue;
                }
                $features = self::features((array) ($p[$scoreKey]['breakdown'] ?? []));

                // whereDate, not where(): the date cast stores a datetime on
                // SQLite, so a plain equality lookup misses and re-inserts.
                $existing = PickFeature::query()
                    ->where(['sport' => $sport, 'player_id' => $id])
                    ->whereDate('date', $date)
                    ->first();
                if ($existing?->graded_at !== null) {
                    continue;
                }
                $values = [
                    'name'     => (string) ($p['name'] ?? ''),
                    'team'     => (string) ($p['team'] ?? ''),
                    'position' => (string) ($p['position'] ?? ''),
                    'matchup'  => $matchup,
                    'score'    => max(0, min(100, (int) $score)),
                    'prob'     => isset($p['insight']['prob']) ? (float) $p['insight']['prob'] : null,
                    'features' => $features,
                ];
                $existing
                    ? $existing->update($values)
                    : PickFeature::create(['date' => $date, 'sport' => $sport, 'player_id' => $id] + $values);
                $written++;
            }
        }

        $this->info('Logged '.$written.' '.strtoupper($sport).' players.');
        return self::SUCCESS;
    }

    /**
     * Breakdown rows → [signal key => unweighted value]. Rows without a
     * key fall back to a slug of their label with numbers stripped, so
     * "Recent form (3 HR L10)" and "Recent form (1 HR L10)" share a key.
     *
     * @param  array<int, array<string, mixed>>  $breakdown
     * @return array<string, float>
     */
    public static function features(array $breakdown): array
    {
        $out = [];
        foreach ($breakdown as $row) {
            $key = (string) ($row['key'] ?? '');
            if ($key === '') {
                $label = preg_replace('/\(.*?\)|[0-9.+%\-]+/', ' ', (string) ($row['label'] ?? ''));
                $key = Str::snake(Str::camel(trim((string) $label)));
            }
            if ($key === '' || $key === 'cap' || $key === 'score_cap') {
                continue;
            }
            $out[$key] = round(($out[$key] ?? 0) + (float) ($row['raw'] ?? $row['delta'] ?? 0), 2);
        }
        return $out;
    }
}
