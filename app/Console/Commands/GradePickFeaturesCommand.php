<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PickFeature;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Grades logged NHL players from the box scores: played (in any box score
 * on the date) and hit (scored at least one goal). Players who didn't play
 * get played = false and hit = null, so scratches never count as misses.
 * Dates whose games aren't all final are left for the next run.
 */
class GradePickFeaturesCommand extends Command
{
    protected $signature = 'picks:grade-features {--sport=nhl} {--date=}';

    protected $description = 'Grade logged slate players against box scores.';

    public function handle(): int
    {
        $dates = $this->option('date')
            ? [(string) $this->option('date')]
            : PickFeature::query()->where('sport', 'nhl')->whereNull('graded_at')
                ->where('date', '<', CarbonImmutable::now(config('app.timezone'))->toDateString())
                ->distinct()->orderBy('date')->pluck('date')
                ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())->all();

        foreach ($dates as $date) {
            $box = $this->boxScores($date);
            if ($box === null) {
                $this->warn("{$date}: games not final or feed down, skipped.");
                continue;
            }
            $n = 0;
            $hits = 0;
            foreach (PickFeature::query()->where(['sport' => 'nhl'])->whereDate('date', $date)->get() as $row) {
                $played = array_key_exists($row->player_id, $box);
                $hit = $played ? $box[$row->player_id] > 0 : null;
                $row->update(['played' => $played, 'hit' => $hit, 'graded_at' => now()]);
                $n++;
                $hits += $hit ? 1 : 0;
            }
            $this->info("{$date}: graded {$n}, {$hits} scored.");
        }

        return self::SUCCESS;
    }

    /**
     * playerId => goals for every skater who dressed, or null when any
     * game on the date isn't final yet.
     *
     * @return array<int, int>|null
     */
    private function boxScores(string $date): ?array
    {
        try {
            $games = Http::timeout(15)->acceptJson()->get('https://api-web.nhle.com/v1/score/'.$date)->json('games') ?? [];
            $out = [];
            foreach ($games as $g) {
                if ((int) ($g['gameType'] ?? 0) !== 2) {
                    continue;
                }
                if (! in_array($g['gameState'] ?? '', ['OFF', 'FINAL'], true)) {
                    return null;
                }
                $b = Http::timeout(15)->acceptJson()->get('https://api-web.nhle.com/v1/gamecenter/'.$g['id'].'/boxscore')->json();
                foreach (['awayTeam', 'homeTeam'] as $side) {
                    $stats = $b['playerByGameStats'][$side] ?? [];
                    foreach (array_merge($stats['forwards'] ?? [], $stats['defense'] ?? []) as $p) {
                        $pid = (int) ($p['playerId'] ?? 0);
                        if ($pid > 0) {
                            $out[$pid] = ($out[$pid] ?? 0) + (int) ($p['goals'] ?? 0);
                        }
                    }
                }
            }
            return $out === [] ? null : $out;
        } catch (Throwable $e) {
            report($e);
            return null;
        }
    }
}
