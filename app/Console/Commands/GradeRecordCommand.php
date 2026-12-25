<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\RecordDay;
use App\Services\Record\TrackRecordService;
use Illuminate\Console\Command;
use Throwable;

/**
 * record:grade — grade every locked track-record day whose games are final.
 * Days still in progress are left for the next run.
 */
class GradeRecordCommand extends Command
{
    protected $signature = 'record:grade';

    protected $description = 'Grade locked track-record picks from final box scores.';

    public function handle(TrackRecordService $record): int
    {
        $days = RecordDay::query()
            ->whereNull('graded_at')
            ->whereDate('date', '<', now(config('app.timezone'))->toDateString())
            ->orderBy('date')
            ->with('picks')
            ->get();

        foreach ($days as $day) {
            try {
                $ok = $record->grade($day);
                $this->line(sprintf('%s %s: %s', $day->sport, $day->date->toDateString(), $ok ? 'graded' : 'not final yet'));
            } catch (Throwable $e) {
                report($e);
                $this->error("{$day->sport} {$day->date->toDateString()}: ".$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
