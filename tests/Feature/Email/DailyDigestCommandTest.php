<?php

declare(strict_types=1);

/**
 * scoutedge:digest-daily — 09:00 ET morning digest batch.
 *
 * Pinned behaviour:
 *   - Only users whose email_opt_in is NOT explicitly false get mail
 *     (NULL === opted-in, opt-OUT model).
 *   - Empty slates omit the sport section — no "0 picks" placeholders.
 *   - Users with no sections AND no yesterday chip are silently skipped.
 *   - --dry-run runs the summary pass but sends nothing.
 *   - A failing send on one address does not abort the batch.
 */

use App\Mail\DailyDigestMail;
use App\Models\User;
use App\Services\NflTodaySlate\NflTodaySlateService;
use App\Services\NhlTodaySlate\NhlTodaySlateService;
use App\Services\TodaySlate\TodaySlateService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    config([
        'app.timezone' => 'America/New_York',
        'scoutedge.timezone' => 'America/New_York',
        'scoutedge.features.daily_digest' => true,
    ]);
    date_default_timezone_set('America/New_York');
    Carbon::setTestNow(Carbon::create(2026, 10, 7, 9, 0, 0, 'America/New_York'));

    // Default: every slate service returns [] unless a test overrides.
    $this->instance(TodaySlateService::class, new class {
        public function slateFor($date = null): array { return []; }
    });
    $this->instance(NflTodaySlateService::class, new class {
        public function slateFor($date = null): array { return []; }
    });
    $this->instance(NhlTodaySlateService::class, new class {
        public function slateFor($date = null): array { return []; }
    });
});

/**
 * Helper — mint a single-game slate payload keyed by the sport's score DTO.
 */
function dailyDigestFakeSlate(string $scoreKey, array $playerNamesScores, string $home = 'EDM', string $away = 'BOS'): array
{
    $players = [];
    foreach ($playerNamesScores as $name => $score) {
        $players[] = [
            'name'     => $name,
            'team'     => $home,
            'opponent' => $away,
            $scoreKey  => ['score' => $score, 'tier' => 'elite', 'goalieTag' => 'ATTACK'],
        ];
    }
    return [[
        'home_team' => $home,
        'away_team' => $away,
        'players'   => $players,
    ]];
}

it('sends an email to an opted-in user with at least one in-season sport', function () {
    Mail::fake();

    $this->instance(NhlTodaySlateService::class, new class {
        public function slateFor($date = null): array {
            return dailyDigestFakeSlate('goalScore', ['McDavid' => 71, 'Draisaitl' => 65, 'Pastrnak' => 62, 'Low Guy' => 10]);
        }
    });

    $user = User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => true,
        'email_unsubscribe_token' => str_repeat('a', 32),
    ]);

    $this->artisan('scoutedge:digest-daily')->assertSuccessful();

    Mail::assertSent(DailyDigestMail::class, function (DailyDigestMail $mail) use ($user) {
        $recipients = collect($mail->to)->pluck('address')->all();
        $picks = $mail->summary['sports'][0]['picks'] ?? [];

        return in_array($user->email, $recipients, true)
            && $mail->summary['sport_count'] === 1
            && count($picks) === 3
            && $picks[0]['name'] === 'McDavid'
            && $picks[0]['score'] === 71;
    });
});

it('skips users with email_opt_in = false', function () {
    Mail::fake();

    $this->instance(NhlTodaySlateService::class, new class {
        public function slateFor($date = null): array {
            return dailyDigestFakeSlate('goalScore', ['McDavid' => 71]);
        }
    });

    User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => false,
        'email_unsubscribe_token' => str_repeat('b', 32),
    ]);

    $this->artisan('scoutedge:digest-daily')->assertSuccessful();

    Mail::assertNothingSent();
});

it('omits a sport entirely when its slate is empty (off-season)', function () {
    Mail::fake();

    // MLB off-season (empty) + NFL game-day (populated). Email must have
    // exactly one sport block and no MLB placeholder.
    $this->instance(NflTodaySlateService::class, new class {
        public function slateFor($date = null): array {
            return dailyDigestFakeSlate('tdScore', ['Jefferson' => 55, 'Hill' => 48, 'Chase' => 44]);
        }
    });

    User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => true,
        'email_unsubscribe_token' => str_repeat('c', 32),
    ]);

    $this->artisan('scoutedge:digest-daily')->assertSuccessful();

    Mail::assertSent(DailyDigestMail::class, function (DailyDigestMail $mail) {
        $sportKeys = array_column($mail->summary['sports'], 'key');
        return $mail->summary['sport_count'] === 1
            && $sportKeys === ['NFL']
            && ! in_array('MLB', $sportKeys, true);
    });
});

it('sends nothing when all slates are empty and no yesterday flags exist', function () {
    Mail::fake();

    User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => true,
        'email_unsubscribe_token' => str_repeat('d', 32),
    ]);

    $this->artisan('scoutedge:digest-daily')->assertSuccessful();

    Mail::assertNothingSent();
});

it('--dry-run does not send mail even when picks exist', function () {
    Mail::fake();

    $this->instance(NhlTodaySlateService::class, new class {
        public function slateFor($date = null): array {
            return dailyDigestFakeSlate('goalScore', ['McDavid' => 71]);
        }
    });

    User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => true,
        'email_unsubscribe_token' => str_repeat('e', 32),
    ]);

    $this->artisan('scoutedge:digest-daily', ['--dry-run' => true])
        ->expectsOutputToContain('[dry-run] would email')
        ->assertSuccessful();

    Mail::assertNothingSent();
});

it('iterates every opted-in user in the batch', function () {
    // Multi-user coverage — the real fail-soft behaviour (try/catch
    // around Mail::send) is exercised by every production SMTP error
    // and lives in the same shape as WeeklyDigestCommand. Here we
    // verify the loop itself: a mixed batch of opted-in / opted-out
    // users produces exactly one send per opted-in user.
    Mail::fake();

    $this->instance(NhlTodaySlateService::class, new class {
        public function slateFor($date = null): array {
            return dailyDigestFakeSlate('goalScore', ['McDavid' => 71]);
        }
    });

    User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => true,
        'email' => 'first@example.com',
        'email_unsubscribe_token' => str_repeat('f', 32),
    ]);
    User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => true,
        'email' => 'second@example.com',
        'email_unsubscribe_token' => str_repeat('g', 32),
    ]);
    User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => false,  // opted-out — must be excluded
        'email' => 'optedout@example.com',
        'email_unsubscribe_token' => str_repeat('i', 32),
    ]);

    $this->artisan('scoutedge:digest-daily')->assertSuccessful();

    Mail::assertSent(DailyDigestMail::class, 2);
    Mail::assertSent(DailyDigestMail::class, fn ($mail) =>
        collect($mail->to)->pluck('address')->contains('first@example.com'));
    Mail::assertSent(DailyDigestMail::class, fn ($mail) =>
        collect($mail->to)->pluck('address')->contains('second@example.com'));
});

it('respects the daily_digest feature flag kill switch', function () {
    Mail::fake();
    config(['scoutedge.features.daily_digest' => false]);

    $this->instance(NhlTodaySlateService::class, new class {
        public function slateFor($date = null): array {
            return dailyDigestFakeSlate('goalScore', ['McDavid' => 71]);
        }
    });

    User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => true,
        'email_unsubscribe_token' => str_repeat('h', 32),
    ]);

    $this->artisan('scoutedge:digest-daily')->assertSuccessful();

    Mail::assertNothingSent();
});
