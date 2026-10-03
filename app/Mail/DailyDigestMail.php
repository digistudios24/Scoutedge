<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Daily morning digest — 09:00 ET send, top-3 picks per in-season sport
 * plus yesterday's flag outcomes. Delivered by `scoutedge:digest-daily`.
 *
 * The payload is a plain nested array (not Eloquent models) so the
 * Mailable stays queue-serializable and the command builds every per-
 * user summary once instead of the view re-querying.
 *
 * Shape expectations:
 *   subject_date   — pre-formatted "Tue, Oct 7" style string
 *   sport_count    — count of sports with at least one game today
 *   total_games    — summed across the included sports
 *   sports         — ordered list of sport blocks:
 *     [
 *       'key'        => 'MLB'|'NFL'|'NHL',
 *       'emoji'      => '🏒' etc.,
 *       'label'      => 'NHL · Anytime Goal',
 *       'picks'      => array<array{
 *         rank: int, name: string, team: string, opponent: ?string,
 *         score: int, tier: ?string, context: ?string
 *       }>,
 *     ]
 *   yesterday      — null OR ['flags'=>int, 'hits'=>int, 'misses'=>int, 'rate'=>?float]
 *   hot_patterns   — array of ['label'=>string, 'rate'=>0..1, 'sample'=>int]
 *                    rows from PatternMiningService, already filtered to
 *                    rate >= 0.60 and capped at 2 entries. [] when the user
 *                    has no qualifying combos — the view omits the section.
 *   window_days    — int window used to mine hot_patterns (shown in copy)
 *   total_picks    — summed count across sports (drives subject copy)
 *   unsubscribe_url — pre-signed URL from the user's token
 */
final class DailyDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array{
     *   subject_date: string,
     *   sport_count: int,
     *   total_games: int,
     *   total_picks: int,
     *   sports: array<int, array{
     *     key: string, emoji: string, label: string,
     *     picks: array<int, array{rank:int, name:string, team:string, opponent:?string, score:int, tier:?string, context:?string}>,
     *   }>,
     *   yesterday: ?array{flags:int, hits:int, misses:int, rate:?float},
     *   hot_patterns: array<int, array{label:string, rate:float, sample:int}>,
     *   window_days: int,
     *   unsubscribe_url: string,
     * } $summary
     */
    public function __construct(
        public readonly User $recipient,
        public readonly array $summary,
    ) {}

    public function envelope(): Envelope
    {
        // Never crash on a null name — subject stays clean even if the
        // user signed up without one. Keeps the format predictable so
        // Gmail's preview-grouping stays stable session over session.
        $picks  = (int) $this->summary['total_picks'];
        $sports = (int) $this->summary['sport_count'];
        $plural = $picks === 1 ? 'pick' : 'picks';
        $across = $sports === 1 ? 'sport' : 'sports';

        return new Envelope(
            subject: "Your ScoutEdge morning — {$picks} {$plural} across {$sports} {$across}",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.daily-digest',
            with: [
                'name'    => $this->recipient->name,
                'summary' => $this->summary,
            ],
        );
    }
}
