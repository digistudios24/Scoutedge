<?php

/**
 * NflInjuryReportService — pins the canonical injury designations produced
 * from ESPN's per-team injury endpoint, and the fail-safe behaviour the
 * slate filter depends on (fetch failure → all UNKNOWN → no drops, no
 * haircut).
 *
 * See app/Services/NflInjuryReportService.php for the producer.
 */

use App\Dtos\NflInjuryStatus;
use App\Services\NflInjuryReportService;
use App\Support\CacheSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Convenience builder for the flat-shape ESPN injury payload.
 *
 * @param  array<int, array<string, mixed>>  $rows
 * @return array<string, mixed>
 */
function espnInjuryFixture(array $rows): array
{
    $injuries = [];
    foreach ($rows as $r) {
        $entry = [
            'athlete' => ['id' => $r['id']],
        ];
        if (isset($r['type'])) {
            $entry['type'] = ['description' => $r['type']];
        }
        if (isset($r['status'])) {
            $entry['status'] = ['name' => $r['status']];
        }
        if (isset($r['comment'])) {
            $entry['shortComment'] = $r['comment'];
        }
        $injuries[] = $entry;
    }

    return ['injuries' => $injuries];
}

it('canonicalises ESPN designations from either type.description or status.name', function () {
    Http::fake([
        'site.web.api.espn.com/apis/site/v2/sports/football/nfl/teams/kc/injuries*' => Http::response(
            espnInjuryFixture([
                ['id' => 111, 'type' => 'Questionable', 'comment' => 'Limited practice Wed/Thu'],
                ['id' => 222, 'status' => 'Doubtful'],
                ['id' => 333, 'type' => 'Out'],
                ['id' => 444, 'type' => 'Injured Reserve'],
                ['id' => 555, 'type' => 'Physically Unable to Perform'],
                ['id' => 666, 'status' => 'Suspended by team'],
                ['id' => 777, 'type' => 'Active'],
            ])
        ),
    ]);

    $svc = app(NflInjuryReportService::class);
    $map = $svc->getStatusesForTeam('KC');

    expect($map[111]->designation)->toBe(NflInjuryStatus::QUESTIONABLE);
    expect($map[111]->impact)->toBe('Limited practice Wed/Thu');
    expect($map[222]->designation)->toBe(NflInjuryStatus::DOUBTFUL);
    expect($map[333]->designation)->toBe(NflInjuryStatus::OUT);
    expect($map[444]->designation)->toBe(NflInjuryStatus::IR);
    expect($map[555]->designation)->toBe(NflInjuryStatus::PUP);
    expect($map[666]->designation)->toBe(NflInjuryStatus::SUSPENDED);
    expect($map[777]->designation)->toBe(NflInjuryStatus::ACTIVE);
});

it('returns Unknown for players missing from the injuries payload', function () {
    Http::fake([
        'site.web.api.espn.com/apis/site/v2/sports/football/nfl/teams/kc/injuries*' => Http::response(
            espnInjuryFixture([
                ['id' => 111, 'type' => 'Questionable'],
            ])
        ),
    ]);

    $svc = app(NflInjuryReportService::class);

    // Player on the list.
    expect($svc->getStatusForPlayer(111, 'KC')->designation)
        ->toBe(NflInjuryStatus::QUESTIONABLE);

    // Player NOT on the list → Unknown (default-safe).
    $unknown = $svc->getStatusForPlayer(999, 'KC');
    expect($unknown)->toBeInstanceOf(NflInjuryStatus::class)
        ->and($unknown->designation)->toBe(NflInjuryStatus::UNKNOWN)
        ->and($unknown->shouldDrop())->toBeFalse()
        ->and($unknown->isQuestionable())->toBeFalse();
});

it('returns an empty map (no throw) when ESPN 500s and marks players Unknown', function () {
    Http::fake([
        'site.web.api.espn.com/apis/site/v2/sports/football/nfl/teams/kc/injuries*' => Http::response(null, 500),
    ]);

    $svc = app(NflInjuryReportService::class);

    expect($svc->getStatusesForTeam('KC'))->toBe([]);
    expect($svc->getStatusForPlayer(123, 'KC')->designation)
        ->toBe(NflInjuryStatus::UNKNOWN);
});

it('caches the team fetch under the versioned CacheSchema key', function () {
    Http::fake([
        'site.web.api.espn.com/apis/site/v2/sports/football/nfl/teams/kc/injuries*' => Http::response(
            espnInjuryFixture([
                ['id' => 111, 'type' => 'Questionable'],
            ])
        ),
    ]);

    $svc = app(NflInjuryReportService::class);

    $svc->getStatusesForTeam('KC');
    $first = count(Http::recorded());
    expect($first)->toBe(1);

    // Second call within TTL → cache hit, no new HTTP.
    $svc->getStatusesForTeam('KC');
    expect(count(Http::recorded()))->toBe($first);

    // Cache is stored under the versioned key.
    expect(Cache::has(CacheSchema::key('nfl.injuries', 'KC')))->toBeTrue();
});

it('accepts the grouped athletes[].injuries[] shape too', function () {
    Http::fake([
        'site.web.api.espn.com/apis/site/v2/sports/football/nfl/teams/bal/injuries*' => Http::response([
            'athletes' => [
                [
                    'id' => 4241457,
                    'injuries' => [
                        ['type' => ['description' => 'Questionable']],
                    ],
                ],
                [
                    'id' => 4426515,
                    'injuries' => [
                        ['status' => ['name' => 'Out']],
                    ],
                ],
            ],
        ]),
    ]);

    $map = app(NflInjuryReportService::class)->getStatusesForTeam('BAL');

    expect($map[4241457]->designation)->toBe(NflInjuryStatus::QUESTIONABLE);
    expect($map[4426515]->designation)->toBe(NflInjuryStatus::OUT);
});

it('shouldDrop() flags OUT / DOUBTFUL / IR / PUP / SUSPENDED and never ACTIVE / QUESTIONABLE / UNKNOWN', function () {
    // These are the designations the slate filter drops (won't play, or
    // <25% to play). Pinning the enum-list here keeps the filter policy
    // visible in one place.
    foreach (NflInjuryStatus::DROP_DESIGNATIONS as $d) {
        expect((new NflInjuryStatus(1, $d))->shouldDrop())->toBeTrue();
    }

    expect((new NflInjuryStatus(1, NflInjuryStatus::ACTIVE))->shouldDrop())->toBeFalse();
    expect((new NflInjuryStatus(1, NflInjuryStatus::QUESTIONABLE))->shouldDrop())->toBeFalse();
    expect((new NflInjuryStatus(1, NflInjuryStatus::UNKNOWN))->shouldDrop())->toBeFalse();

    expect((new NflInjuryStatus(1, NflInjuryStatus::QUESTIONABLE))->isQuestionable())->toBeTrue();
    expect((new NflInjuryStatus(1, NflInjuryStatus::ACTIVE))->isQuestionable())->toBeFalse();
});

it('unknown() factory returns a designation-safe default value object', function () {
    $u = NflInjuryStatus::unknown(555);

    expect($u->espnId)->toBe(555)
        ->and($u->designation)->toBe(NflInjuryStatus::UNKNOWN)
        ->and($u->impact)->toBeNull()
        ->and($u->shouldDrop())->toBeFalse();
});

it('is safely called with an unknown team code or zero player id', function () {
    $svc = app(NflInjuryReportService::class);

    // Empty team code → empty map, no HTTP.
    expect($svc->getStatusesForTeam(''))->toBe([]);
    // Zero id → Unknown, no HTTP.
    expect($svc->getStatusForPlayer(0, 'KC')->designation)
        ->toBe(NflInjuryStatus::UNKNOWN);

    expect(count(Http::recorded()))->toBe(0);
});
