<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ModelWeight;
use App\Models\PickFeature;
use App\Services\Learning\LearnedWeights;
use App\Services\Learning\Logistic;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Fits per-signal multipliers from graded pick_features.
 *
 *  1. Baseline: logit(p) = a + b * (sum of raw signal values), i.e. the
 *     current hand-set weights with only the scale learned.
 *  2. Learned: logit(p) = a + sum(c_k * x_k), each c_k ridge-pulled toward
 *     b, so a signal only moves as far as its evidence allows.
 *  3. Multiplier m_k = c_k / b, clamped to [0, 2]. Fixed rows (base, cap,
 *     injury haircuts) and signals seen in fewer than 50 games keep 1.0.
 *
 * Guardrail: both are fitted on the earlier 80% of dates and scored on the
 * latest 20%. The learned weights are saved only if they beat the baseline
 * there; otherwise the current weights stay.
 */
class LearnWeightsCommand extends Command
{
    protected $signature = 'picks:learn-weights {--sport=nhl} {--min=2000} {--dry-run}';

    protected $description = 'Fit per-signal score multipliers from graded picks.';

    private const LOOKBACK_DAYS = 150;

    private const MIN_KEY_ROWS = 50;

    private const LAMBDA = 1500.0;

    public function handle(): int
    {
        $sport = strtolower((string) $this->option('sport'));
        $from = CarbonImmutable::now(config('app.timezone'))->subDays(self::LOOKBACK_DAYS)->toDateString();
        $rows = PickFeature::query()
            ->where('sport', $sport)->where('played', true)->whereNotNull('hit')
            ->where('date', '>=', $from)->orderBy('date')
            ->get(['date', 'features', 'hit']);

        $n = $rows->count();
        $min = (int) $this->option('min');
        if ($n < $min) {
            $this->info("{$n} / {$min} graded {$sport} player-games. Keeping current weights.");
            return self::SUCCESS;
        }
        $hitRate = $rows->where('hit', true)->count() / $n;
        if ($hitRate < 0.03 || $hitRate > 0.6) {
            $this->warn(sprintf('Hit rate %.1f%% looks wrong (grading problem?). Not fitting.', $hitRate * 100));
            return self::SUCCESS;
        }

        // Signal columns: every key seen non-zero in enough games.
        $counts = [];
        foreach ($rows as $r) {
            foreach ($r->features as $k => $v) {
                if ((float) $v != 0.0) {
                    $counts[$k] = ($counts[$k] ?? 0) + 1;
                }
            }
        }
        $keys = array_keys(array_filter($counts, fn ($c) => $c >= self::MIN_KEY_ROWS));
        sort($keys);

        $y = [];
        $sum = [];
        $cols = [];
        $dates = [];
        foreach ($rows as $r) {
            $f = $r->features;
            $y[] = $r->hit ? 1 : 0;
            $sum[] = [1.0, (float) array_sum($f)];
            $x = [1.0];
            $rest = 0.0;
            foreach ($f as $k => $v) {
                if (! in_array($k, $keys, true)) {
                    $rest += (float) $v;
                }
            }
            foreach ($keys as $k) {
                $x[] = (float) ($f[$k] ?? 0);
            }
            $x[] = $rest;
            $cols[] = $x;
            $dates[] = $r->date->toDateString();
        }

        // Time split: latest 20% of distinct dates are the holdout.
        $uniq = array_values(array_unique($dates));
        $cut = $uniq[(int) floor(count($uniq) * 0.8)] ?? end($uniq);
        $train = array_keys(array_filter($dates, fn ($d) => $d < $cut));
        $test = array_keys(array_filter($dates, fn ($d) => $d >= $cut));
        $pick = fn (array $a, array $idx) => array_map(fn ($i) => $a[$i], $idx);

        [$baseLoss, $learnedLoss] = [0.0, 0.0];
        if ($train !== [] && $test !== []) {
            $wb = Logistic::fit($pick($sum, $train), $pick($y, $train), [0.0, 0.03], 0.0);
            $wl = $this->fitLearned($pick($cols, $train), $pick($y, $train), $wb[1], count($keys));
            $mult = $this->multipliers($keys, $wl, $wb[1]);
            // Score the learned weights the way they'll be used: re-weighted
            // sum, then a fresh scale fit on train.
            $applied = fn (array $set) => array_map(fn ($x) => [1.0, $this->weightedSum($x, $keys, $mult)], $set);
            $wa = Logistic::fit($applied($pick($cols, $train)), $pick($y, $train), [0.0, 0.03], 0.0);
            $baseLoss = Logistic::logLoss($pick($sum, $test), $pick($y, $test), $wb);
            $learnedLoss = Logistic::logLoss($applied($pick($cols, $test)), $pick($y, $test), $wa);
        }

        $this->info(sprintf('%d player-games, hit rate %.1f%%. Holdout log loss: current %.4f, learned %.4f.',
            $n, $hitRate * 100, $baseLoss, $learnedLoss));

        if ($learnedLoss >= $baseLoss) {
            $this->info('Learned weights did not beat the current ones on the holdout. Keeping current weights.');
            return self::SUCCESS;
        }

        // Refit on everything for the saved weights.
        $wb = Logistic::fit($sum, $y, [0.0, 0.03], 0.0);
        $wl = $this->fitLearned($cols, $y, $wb[1], count($keys));
        $mult = $this->multipliers($keys, $wl, $wb[1]);
        foreach ($mult as $k => $m) {
            $this->line(sprintf('  %-14s x%.2f  (%d games)', $k, $m, $counts[$k] ?? 0));
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run: not saved.');
            return self::SUCCESS;
        }

        ModelWeight::updateOrCreate(['sport' => $sport], [
            'weights'          => $mult,
            'samples'          => $n,
            'hit_rate'         => $hitRate,
            'holdout_logloss'  => $learnedLoss,
            'baseline_logloss' => $baseLoss,
            'fitted_at'        => now(),
        ]);
        LearnedWeights::forget($sport);
        $this->info('Saved. Slates pick up the new weights on their next build.');

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array<int, float>>  $X
     * @param  array<int, int>  $y
     * @return array<int, float>
     */
    private function fitLearned(array $X, array $y, float $b, int $nKeys): array
    {
        // Prior: every signal (and the lumped rare ones) at the common slope.
        $prior = array_merge([0.0], array_fill(0, $nKeys + 1, $b));
        return Logistic::fit($X, $y, $prior, self::LAMBDA);
    }

    /**
     * @param  array<int, string>  $keys
     * @param  array<int, float>  $w
     * @return array<string, float>
     */
    private function multipliers(array $keys, array $w, float $b): array
    {
        $out = [];
        foreach ($keys as $i => $k) {
            if (LearnedWeights::isFixed($k) || $b <= 0) {
                continue;
            }
            $out[$k] = round(max(0.0, min(2.0, $w[$i + 1] / $b)), 3);
        }
        return $out;
    }

    /**
     * @param  array<int, float>  $x
     * @param  array<int, string>  $keys
     * @param  array<string, float>  $mult
     */
    private function weightedSum(array $x, array $keys, array $mult): float
    {
        $s = (float) end($x); // rare signals at 1.0
        foreach ($keys as $i => $k) {
            $s += $x[$i + 1] * ($mult[$k] ?? 1.0);
        }
        return $s;
    }
}
