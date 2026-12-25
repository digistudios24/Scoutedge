<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Record\TrackRecordService;
use Illuminate\Console\Command;
use Throwable;

/**
 * record:lock — freeze each game date's public track-record picks shortly
 * before its first game. Safe to run every few minutes: a date locks once
 * and is never rewritten.
 */
class LockRecordCommand extends Command
{
    protected $signature = 'record:lock {--sport= : nhl or nfl (default both)} {--force : lock now even if the first game is not near}';

    protected $description = 'Lock the public track-record picks before the first game of each game date.';

    public function handle(TrackRecordService $record): int
    {
        $sports = $this->option('sport') ? [strtolower((string) $this->option('sport'))] : TrackRecordService::SPORTS;
        foreach ($sports as $sport) {
            try {
                foreach ($record->lock($sport, null, (bool) $this->option('force')) as $day) {
                    $this->info(sprintf('Locked %s %s: %d picks, %d games, %s', $sport, $day->date->toDateString(), $day->picks->count(), $day->games, substr($day->hash, 0, 12)));
                }
            } catch (Throwable $e) {
                report($e);
                $this->error("{$sport}: ".$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
