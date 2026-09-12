<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * Nightly nudge — reminds the owner about flags whose conversion window has
 * closed but still carry NULL verdict. Without this, the founder had to
 * remember to come back and mark Hit/Miss; misses silently expire and
 * corrupt hit-rate stats (BR-006 / DB-DESIGN §expiry).
 *
 * Design decisions:
 *   - Markdown mailable — Laravel's built-in Markdown template renders
 *     cleanly across Gmail, Apple Mail, and Outlook; it uses inline styles
 *     so dark-mode auto-invert in Gmail/Apple Mail does not shatter the
 *     brand accents.
 *   - Links go to /flags/{id}/edit — NOT direct Hit/Miss verdict endpoints.
 *     Spam scanners routinely prefetch links and would poison the stats
 *     (see requirements block: "email links can be triggered by spam
 *     scanners").
 */
class VerdictReminderMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  Collection<int, \App\Models\Flag>  $flags
     */
    public function __construct(
        public User $owner,
        public Collection $flags,
    ) {}

    public function envelope(): Envelope
    {
        $count = $this->flags->count();

        return new Envelope(
            subject: "{$count} flags waiting for a verdict — ScoutEdge",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.verdict-reminder',
            with: [
                'owner' => $this->owner,
                'flags' => $this->flags,
            ],
        );
    }
}
