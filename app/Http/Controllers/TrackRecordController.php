<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\RecordDay;
use App\Models\RecordPick;
use App\Services\Record\TrackRecordService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/**
 * /record — the public verified track record. Picks for a day stay hidden
 * (only the lock time and fingerprint show) until the day is graded, so
 * the page proves the record without giving away tonight's picks.
 */
class TrackRecordController extends Controller
{
    private const LABELS = ['nhl' => 'NHL anytime goal', 'nfl' => 'NFL anytime TD'];

    public function index(Request $request, TrackRecordService $record): View
    {
        $sport = strtolower((string) $request->query('sport', ''));
        if (! in_array($sport, TrackRecordService::SPORTS, true)) {
            $sport = (string) (RecordDay::query()->orderByDesc('date')->value('sport') ?? 'nhl');
        }

        $data = Cache::remember("v1:record.page.{$sport}", 600, function () use ($record, $sport) {
            return [
                'windows' => [
                    'Last 30 days' => $record->stats($sport, 30),
                    'Last 90 days' => $record->stats($sport, 90),
                    'All time'     => $record->stats($sport),
                ],
                'days' => $record->days($sport, 21)->map(fn (RecordDay $d) => $this->dayView($d))->all(),
            ];
        });

        return view('record', [
            'sport'   => $sport,
            'sports'  => self::LABELS,
            'windows' => $data['windows'],
            'days'    => $data['days'],
        ]);
    }

    /**
     * The canonical pick list a graded day's fingerprint was computed
     * from. `sha256` of this exact body equals the published fingerprint.
     */
    public function json(string $sport, string $date, TrackRecordService $record): Response
    {
        $day = RecordDay::query()
            ->where('sport', strtolower($sport))
            ->whereDate('date', $date)
            ->with('picks')
            ->first();
        abort_if($day === null, 404);
        abort_if($day->graded_at === null, 404, 'Picks are revealed after the games are graded.');

        return response($record->canonical($day), 200, [
            'Content-Type'  => 'application/json',
            'X-Record-Hash' => $day->hash,
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function dayView(RecordDay $d): array
    {
        $pick = static fn (RecordPick $p) => [
            'name'    => $p->name,
            'team'    => $p->team,
            'pos'     => $p->position,
            'matchup' => $p->matchup,
            'tier'    => $p->tier,
            'prob'    => $p->prob,
            'result'  => $p->result,
            'stat'    => $p->stat,
        ];
        $top = $d->picks->where('kind', 'top')->values();
        $legs = $d->picks->where('kind', 'parlay')->values();

        return [
            'date'      => $d->date->toDateString(),
            'label'     => $d->date->format('D, M j'),
            'locked'    => $d->locked_at->copy()->setTimezone(config('app.timezone'))->format('g:i A T'),
            'games'     => $d->games,
            'hash'      => $d->hash,
            'graded'    => $d->graded_at !== null,
            'count'     => $top->count(),
            'hits'      => $top->where('result', 'hit')->count(),
            'decided'   => $top->whereIn('result', ['hit', 'miss'])->count(),
            'top'       => $top->map($pick)->all(),
            'parlay'    => $legs->map($pick)->all(),
            'parlay_result' => $d->parlay_result,
            'parlay_prob'   => $legs->isEmpty() ? null : array_product($legs->pluck('prob')->all()),
        ];
    }
}
