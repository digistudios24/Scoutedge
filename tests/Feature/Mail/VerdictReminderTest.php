<?php

/**
 * flags:remind — nightly verdict-reminder nudge.
 *
 * Pinned behaviour:
 *   - Only owners get mail (role = 'owner').
 *   - Only flags whose window_closes_at is on/before today AND verdict IS
 *     NULL land in the mail body.
 *   - Owners with zero waiting flags are silent (no empty-inbox spam).
 *   - --dry-run performs the query pass but sends nothing.
 */

use App\Mail\VerdictReminderMail;
use App\Models\Flag;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York', 'scoutedge.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
    Carbon::setTestNow(Carbon::create(2026, 9, 15, 20, 0, 0, 'America/New_York'));
});

it('sends a reminder to an owner with waiting flags, listing only the closed-no-verdict ones', function () {
    Mail::fake();

    $owner = User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_verified_at' => now(),
    ]);

    // Waiting: window closed 2 days ago, no verdict.
    $waiting = Flag::factory()->for($owner)->active()->create([
        'flagged_date' => '2026-09-10',
        'window_closes_at' => '2026-09-13',
        'conversion_window_days' => 3,
    ]);

    // Still active but window is open (closes in the future) — must NOT appear.
    $stillOpen = Flag::factory()->for($owner)->active()->create([
        'flagged_date' => '2026-09-15',
        'window_closes_at' => '2026-09-17',
        'conversion_window_days' => 2,
    ]);

    $this->artisan('flags:remind')->assertSuccessful();

    Mail::assertSent(VerdictReminderMail::class, function (VerdictReminderMail $mail) use ($owner, $waiting, $stillOpen) {
        $recipients = collect($mail->to)->pluck('address')->all();
        $ids = $mail->flags->pluck('id')->all();

        return in_array($owner->email, $recipients, true)
            && in_array($waiting->id, $ids, true)
            && ! in_array($stillOpen->id, $ids, true)
            && $mail->flags->count() === 1;
    });

    Mail::assertSent(VerdictReminderMail::class, 1);
});

it('subject reflects the waiting-flag count', function () {
    Mail::fake();

    $owner = User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_verified_at' => now(),
    ]);

    Flag::factory()->count(3)->for($owner)->active()->create([
        'flagged_date' => '2026-09-10',
        'window_closes_at' => '2026-09-13',
        'conversion_window_days' => 3,
    ]);

    $this->artisan('flags:remind')->assertSuccessful();

    Mail::assertSent(VerdictReminderMail::class, function (VerdictReminderMail $mail) {
        return $mail->envelope()->subject === '3 flags waiting for a verdict — ScoutEdge';
    });
});

it('does not send when an owner has zero waiting flags', function () {
    Mail::fake();

    $owner = User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_verified_at' => now(),
    ]);

    // A decided flag — not waiting.
    Flag::factory()->for($owner)->hit()->create([
        'flagged_date' => '2026-09-10',
        'window_closes_at' => '2026-09-13',
        'conversion_window_days' => 3,
    ]);

    // A still-open active flag — window has not closed yet.
    Flag::factory()->for($owner)->active()->create([
        'flagged_date' => '2026-09-15',
        'window_closes_at' => '2026-09-17',
        'conversion_window_days' => 2,
    ]);

    $this->artisan('flags:remind')->assertSuccessful();

    Mail::assertNothingSent();
});

it('--dry-run does not send mail even when waiting flags exist', function () {
    Mail::fake();

    $owner = User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_verified_at' => now(),
    ]);

    Flag::factory()->for($owner)->active()->create([
        'flagged_date' => '2026-09-10',
        'window_closes_at' => '2026-09-13',
        'conversion_window_days' => 3,
    ]);

    $this->artisan('flags:remind', ['--dry-run' => true])
        ->expectsOutputToContain('[dry-run] would email')
        ->assertSuccessful();

    Mail::assertNothingSent();
});

it('skips owners whose email is not verified', function () {
    Mail::fake();

    $owner = User::factory()->unverified()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
    ]);

    Flag::factory()->for($owner)->active()->create([
        'flagged_date' => '2026-09-10',
        'window_closes_at' => '2026-09-13',
        'conversion_window_days' => 3,
    ]);

    $this->artisan('flags:remind')->assertSuccessful();

    Mail::assertNothingSent();
});
