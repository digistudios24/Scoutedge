<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PickFeature;
use App\Services\Learning\PlayerResultsService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Grades logged slate players against the box scores: played (appeared in
 * the game) and hit (goal / TD / first basket / home run). Players who
 * didn't play get played = false and hit = null, so scratches never count
 * as misses. Dates whose games aren't all final are left for the next run.
 */
class GradePickFeaturesCommand extends Command
{
    protected $signature = 'picks:grade-features {--sport=nhl} {--date=}';

    protected $description = 'Grade logged slate players against box scores.';

    public function handle(PlayerResultsService $results): int
    {
        $sport = strtolower((string) $this->option('sport'));
        $dates = $this->option('date')
            ? [(string) $this->option('date')]
            : PickFeature::query()->where('sport', $sport)->whereNull('graded_at')
                ->where('date', '<', CarbonImmutable::now(config('app.timezone'))->toDateString())
                ->distinct()->orderBy('date')->pluck('date')
                ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())->all();

        foreach ($dates as $date) {
            $box = $results->forDate($sport, $date);
            if ($box === null) {
                $this->warn("{$date}: games not final or feed down, skipped.");
                continue;
            }
            $n = 0;
            $hits = 0;
            foreach (PickFeature::query()->where('sport', $sport)->whereDate('date', $date)->get() as $row) {
                $played = isset($box['played'][$row->player_id]);
                $hit = $played ? ($box['hits'][$row->player_id] ?? 0) > 0 : null;
                $row->update(['played' => $played, 'hit' => $hit, 'graded_at' => now()]);
                $n++;
                $hits += $hit ? 1 : 0;
            }
            $this->info("{$date}: graded {$n} ".strtoupper($sport).", {$hits} hit.");
        }

        return self::SUCCESS;
    }
}
