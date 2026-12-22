<?php

declare(strict_types=1);

namespace App\Services\Learning;

use App\Models\ModelWeight;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Applies the per-signal multipliers fitted by `picks:learn-weights` to a
 * score breakdown. Each row keeps its unweighted value in `raw` (that is
 * what gets logged and re-fitted, so fits never compound) and `delta`
 * becomes round(raw * multiplier).
 *
 * No fitted row, no table, or any error: rows pass through unchanged.
 */
final class LearnedWeights
{
    /** Rows that are bookkeeping or haircuts, never re-weighted. */
    public const FIXED_KEYS = ['base', 'cap'];

    /** @var array<string, array{weights: array<string, float>, samples: int}|null> */
    private static array $memo = [];

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public static function apply(array $rows, string $sport): array
    {
        $model = self::model($sport);
        foreach ($rows as &$row) {
            $raw = (float) ($row['delta'] ?? 0);
            $row['raw'] = $raw;
            $key = (string) ($row['key'] ?? '');
            if ($model === null || self::isFixed($key) || ! isset($model['weights'][$key])) {
                continue;
            }
            $row['delta'] = is_float($row['delta']) ? round($raw * $model['weights'][$key], 1) : (int) round($raw * $model['weights'][$key]);
        }
        unset($row);
        return $rows;
    }

    public static function isFixed(string $key): bool
    {
        return in_array($key, self::FIXED_KEYS, true) || str_starts_with($key, 'injury');
    }

    /**
     * @return array{weights: array<string, float>, samples: int}|null
     */
    public static function model(string $sport): ?array
    {
        if (array_key_exists($sport, self::$memo)) {
            return self::$memo[$sport];
        }
        try {
            $model = Cache::remember("v1:model_weights.{$sport}", 3600, function () use ($sport) {
                $row = ModelWeight::query()->where('sport', $sport)->first();
                return $row ? ['weights' => array_map('floatval', $row->weights), 'samples' => $row->samples] : false;
            });
        } catch (Throwable) {
            $model = false;
        }
        return self::$memo[$sport] = $model ?: null;
    }

    public static function forget(string $sport): void
    {
        unset(self::$memo[$sport]);
        try {
            Cache::forget("v1:model_weights.{$sport}");
        } catch (Throwable) {
        }
    }
}
