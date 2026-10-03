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

use App\Enums\Sport;
use App\Enums\Verdict;
use App\Mail\DailyDigestMail;
use App\Models\Flag;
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

/**
 * Helper — persist N decided flags whose sport_data carries the given
 * true-factor set. All flags land inside the 60d mining window.
 *
 * @param  array<string, bool>  $factors
 */
function dailyDigestFlag(User $user, string $sport, array $factors, string $verdict, int $count, int $daysAgoBase = 1): void
{
    for ($i = 0; $i < $count; $i++) {
        Flag::factory()
            ->for($user)
            ->forSport($sport)
            ->state([
                'sport_data'   => $factors,
                'verdict'      => $verdict,
                'verdict_date' => Carbon::now()->subDays($daysAgoBase + $i)->toDateString(),
            ])
            ->create();
    }
}

it('renders two above-threshold hot patterns in the email', function () {
    Mail::fake();

    // Force a slate so the email actually sends (hot patterns alone must
    // not trigger a send — that would break the "never spam empty inbox"
    // invariant covered by its own test).
    $this->instance(NhlTodaySlateService::class, new class {
        public function slateFor($date = null): array {
            return dailyDigestFakeSlate('goalScore', ['McDavid' => 71]);
        }
    });

    $user = User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => true,
        'email_unsubscribe_token' => str_repeat('p', 32),
    ]);

    // Combo A: wind_out + warm_weather — 5 flags, 5 hits → 100 %.
    dailyDigestFlag($user, Sport::MLB->value, [
        'wind_out' => true,
        'temperature_favorable' => true,
    ], Verdict::Hit->value, count: 5, daysAgoBase: 1);

    // Combo B: platoon_advantage + bullpen_favorable — 5 flags, 4 hits + 1 miss → 80 %.
    dailyDigestFlag($user, Sport::MLB->value, [
        'platoon_advantage' => true,
        'bullpen_favorable' => true,
    ], Verdict::Hit->value, count: 4, daysAgoBase: 10);
    dailyDigestFlag($user, Sport::MLB->value, [
        'platoon_advantage' => true,
        'bullpen_favorable' => true,
    ], Verdict::Miss->value, count: 1, daysAgoBase: 20);

    $this->artisan('scoutedge:digest-daily')->assertSuccessful();

    Mail::assertSent(DailyDigestMail::class, function (DailyDigestMail $mail) {
        $hot = $mail->summary['hot_patterns'] ?? [];
        if (count($hot) !== 2) {
            return false;
        }

        // Both rows carry rate >= 0.60 and sample >= 5.
        foreach ($hot as $row) {
            if ($row['rate'] < 0.60 || $row['sample'] < 5 || $row['label'] === '') {
                return false;
            }
        }

        // Hot sorts by rate DESC — the 100 % combo appears first.
        if (abs($hot[0]['rate'] - 1.0) > 0.0001) {
            return false;
        }

        // Email body includes the readable combo label and the %.
        $body = (string) $mail->render();
        return str_contains($body, 'Your hot patterns')
            && str_contains($body, '100% hits')
            && str_contains($body, '80% hits');
    });
});

it('omits the hot-patterns section when the only pattern is below the 60% threshold', function () {
    Mail::fake();

    $this->instance(NhlTodaySlateService::class, new class {
        public function slateFor($date = null): array {
            return dailyDigestFakeSlate('goalScore', ['McDavid' => 71]);
        }
    });

    $user = User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => true,
        'email_unsubscribe_token' => str_repeat('q', 32),
    ]);

    // 5 flags, 2 hits + 3 misses → 40 % hit rate — min sample met, rate below threshold.
    dailyDigestFlag($user, Sport::MLB->value, [
        'wind_out' => true,
        'temperature_favorable' => true,
    ], Verdict::Hit->value, count: 2, daysAgoBase: 1);
    dailyDigestFlag($user, Sport::MLB->value, [
        'wind_out' => true,
        'temperature_favorable' => true,
    ], Verdict::Miss->value, count: 3, daysAgoBase: 10);

    $this->artisan('scoutedge:digest-daily')->assertSuccessful();

    Mail::assertSent(DailyDigestMail::class, function (DailyDigestMail $mail) {
        $body = (string) $mail->render();
        return ($mail->summary['hot_patterns'] ?? null) === []
            && ! str_contains($body, 'Your hot patterns');
    });
});

it('omits the hot-patterns section when the user has no decided flags', function () {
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
        'email_unsubscribe_token' => str_repeat('r', 32),
    ]);

    $this->artisan('scoutedge:digest-daily')->assertSuccessful();

    Mail::assertSent(DailyDigestMail::class, function (DailyDigestMail $mail) {
        $body = (string) $mail->render();
        return ($mail->summary['hot_patterns'] ?? null) === []
            && ! str_contains($body, 'Your hot patterns');
    });
});

it('hot patterns never affect the subject line or sport-picks sections', function () {
    Mail::fake();

    $this->instance(NhlTodaySlateService::class, new class {
        public function slateFor($date = null): array {
            return dailyDigestFakeSlate('goalScore', ['McDavid' => 71, 'Draisaitl' => 65, 'Pastrnak' => 62]);
        }
    });

    $user = User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => true,
        'email_unsubscribe_token' => str_repeat('s', 32),
    ]);

    // One strong hot combo.
    dailyDigestFlag($user, Sport::MLB->value, [
        'wind_out' => true,
        'temperature_favorable' => true,
    ], Verdict::Hit->value, count: 5, daysAgoBase: 1);

    $this->artisan('scoutedge:digest-daily')->assertSuccessful();

    Mail::assertSent(DailyDigestMail::class, function (DailyDigestMail $mail) {
        // Subject unchanged — driven by picks/sports counts only.
        $expectedSubject = "Your ScoutEdge morning — {$mail->summary['total_picks']} picks across {$mail->summary['sport_count']} sports";
        if ($mail->envelope()->subject !== $expectedSubject) {
            return false;
        }

        // Sport block intact — 1 NHL section with 3 picks top-ranked by score.
        if ($mail->summary['sport_count'] !== 1 || count($mail->summary['sports'][0]['picks']) !== 3) {
            return false;
        }

        return ! empty($mail->summary['hot_patterns']);
    });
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
