<?php

declare(strict_types=1);

namespace App\Services\Learning;

/**
 * Small ridge-penalised logistic regression (Newton / IRLS). Column 0 is
 * the intercept and is never penalised; every other coefficient is pulled
 * toward its prior with strength lambda.
 */
final class Logistic
{
    /**
     * @param  array<int, array<int, float>>  $X  rows, column 0 = 1.0
     * @param  array<int, int>  $y
     * @param  array<int, float>  $prior  per column, ignored for column 0
     * @return array<int, float>
     */
    public static function fit(array $X, array $y, array $prior, float $lambda, int $iterations = 30): array
    {
        $k = count($prior);
        $w = $prior;
        $mean = array_sum($y) / max(1, count($y));
        $w[0] = log(max(1e-6, $mean) / max(1e-6, 1 - $mean));

        for ($it = 0; $it < $iterations; $it++) {
            $H = array_fill(0, $k, array_fill(0, $k, 0.0));
            $g = array_fill(0, $k, 0.0);
            foreach ($X as $r => $x) {
                $p = self::sigmoid(self::dot($w, $x));
                $e = $y[$r] - $p;
                $wt = $p * (1 - $p);
                for ($i = 0; $i < $k; $i++) {
                    if ($x[$i] == 0.0) {
                        continue;
                    }
                    $g[$i] += $e * $x[$i];
                    $xi = $x[$i] * $wt;
                    for ($j = $i; $j < $k; $j++) {
                        if ($x[$j] != 0.0) {
                            $H[$i][$j] += $xi * $x[$j];
                        }
                    }
                }
            }
            for ($i = 0; $i < $k; $i++) {
                for ($j = 0; $j < $i; $j++) {
                    $H[$i][$j] = $H[$j][$i];
                }
                if ($i > 0) {
                    $H[$i][$i] += $lambda;
                    $g[$i] -= $lambda * ($w[$i] - $prior[$i]);
                }
                $H[$i][$i] += 1e-9;
            }
            $step = self::solve($H, $g);
            $max = 0.0;
            for ($i = 0; $i < $k; $i++) {
                $w[$i] += $step[$i];
                $max = max($max, abs($step[$i]));
            }
            if ($max < 1e-7) {
                break;
            }
        }

        return $w;
    }

    /**
     * @param  array<int, array<int, float>>  $X
     * @param  array<int, int>  $y
     * @param  array<int, float>  $w
     */
    public static function logLoss(array $X, array $y, array $w): float
    {
        $sum = 0.0;
        foreach ($X as $r => $x) {
            $p = min(1 - 1e-9, max(1e-9, self::sigmoid(self::dot($w, $x))));
            $sum -= $y[$r] ? log($p) : log(1 - $p);
        }
        return $sum / max(1, count($X));
    }

    public static function sigmoid(float $z): float
    {
        return 1.0 / (1.0 + exp(-max(-30.0, min(30.0, $z))));
    }

    /**
     * @param  array<int, float>  $a
     * @param  array<int, float>  $b
     */
    private static function dot(array $a, array $b): float
    {
        $s = 0.0;
        foreach ($a as $i => $v) {
            $s += $v * $b[$i];
        }
        return $s;
    }

    /**
     * Gaussian elimination with partial pivoting.
     *
     * @param  array<int, array<int, float>>  $A
     * @param  array<int, float>  $b
     * @return array<int, float>
     */
    private static function solve(array $A, array $b): array
    {
        $n = count($b);
        for ($i = 0; $i < $n; $i++) {
            $A[$i][] = $b[$i];
        }
        for ($c = 0; $c < $n; $c++) {
            $p = $c;
            for ($r = $c + 1; $r < $n; $r++) {
                if (abs($A[$r][$c]) > abs($A[$p][$c])) {
                    $p = $r;
                }
            }
            [$A[$c], $A[$p]] = [$A[$p], $A[$c]];
            if (abs($A[$c][$c]) < 1e-12) {
                continue;
            }
            for ($r = 0; $r < $n; $r++) {
                if ($r === $c || $A[$r][$c] == 0.0) {
                    continue;
                }
                $f = $A[$r][$c] / $A[$c][$c];
                for ($k = $c; $k <= $n; $k++) {
                    $A[$r][$k] -= $f * $A[$c][$k];
                }
            }
        }
        $x = [];
        for ($i = 0; $i < $n; $i++) {
            $x[$i] = abs($A[$i][$i]) < 1e-12 ? 0.0 : $A[$i][$n] / $A[$i][$i];
        }
        return $x;
    }
}
