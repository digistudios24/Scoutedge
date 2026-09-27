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
 * Sunday-morning weekly digest — 7-day snapshot of the owner's flag
 * activity + engine performance. Delivered by `flags:weekly-digest`
 * scheduled command.
 *
 * Payload is a plain array so the Mailable stays serializable and the
 * command builds it once (single DB round-trip per user) instead of the
 * view re-querying.
 */
final class WeeklyDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array{
     *   flags_logged: int,
     *   flags_decided: int,
     *   hit_rate: ?float,
     *   units_result: ?float,
     *   top_hit: ?array{name: string, sport: string, units: ?float},
     *   worst_miss: ?array{name: string, sport: string, units: ?float},
     *   engine_mlb_rate: ?float,
     *   engine_nfl_rate: ?float,
     *   week_start: string,
     *   week_end: string,
     * } $summary
     */
    public function __construct(
        public readonly User $recipient,
        public readonly array $summary,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your ScoutEdge week · '.$this->summary['week_end'],
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.weekly-digest',
            with: [
                'name'    => $this->recipient->name,
                'summary' => $this->summary,
            ],
        );
    }
}
