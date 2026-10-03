<?php

/**
 * ReadGeneratorServiceTest — pins the Daily Reads template permutations
 * across all four sports. ReadGeneratorService is pure (no HTTP, no DB),
 * so every case here hand-builds the player row + career baseline and
 * asserts against the returned two-line read.
 *
 * Covers:
 *   · Outlier volume label (current 1.5× career)
 *   · Below-baseline fade (current 0.7× career)
 *   · Vegas-driven fade when Elite + low individual volume
 *   · Shot/volume-driven strength when Elite + high volume
 *   · Hot / cold spot context lines
 *   · Null read when career data unavailable AND no spot signal
 *   · All generated lines stay under 90 chars (mobile card budget)
 */

use App\Dtos\CareerBaseline;
use App\Services\Reads\ReadGeneratorService;

function playerWithScore(string $sport, string $tier, int $score, string $team = 'TOR', ?float $teamImplied = 3.5): array
{
    $block = match ($sport) {
        'nhl' => ['goalScore' => ['score' => $score, 'tier' => $tier]],
        'nfl' => ['tdScore'   => ['score' => $score, 'tier' => $tier]],
        'mlb' => ['hrScore'   => ['score' => $score, 'tier' => $tier, 'recentHr' => 3]],
        'nba' => ['nbaScore'  => ['score' => $score, 'tier' => $tier]],
    };
    return array_merge([
        'name'         => 'Test Player',
        'team'         => $team,
        'team_implied' => $teamImplied,
    ], $block);
}

// -----------------------------------------------------------------------------
// Line 1 — outlier / below / baseline tags
// -----------------------------------------------------------------------------

it('tags outlier volume when current ≥ 1.4× career (nhl)', function () {
    $svc    = new ReadGeneratorService();
    $player = playerWithScore('nhl', 'elite', 70);
    $game   = ['home_team' => 'TOR', 'away_team' => 'MTL'];
    $career = new CareerBaseline(
        sport: 'nhl', volumeCurrent: 8.0, volumeCareer: 4.5,
        volumeLabel: 'shots', gamesSample: 300,
    );

    $read = $svc->generateFor($player, $game, 'nhl', $career, null);

    expect($read)->not->toBeNull()
        ->and($read['volume_line'])->toContain('8.0 shots/g, career 4.5')
        ->and($read['volume_line'])->toContain('outlier volume');
});

it('tags below-career fade when current < 0.85× career (nhl)', function () {
    $svc    = new ReadGeneratorService();
    $player = playerWithScore('nhl', 'target', 50);
    $game   = ['home_team' => 'TOR', 'away_team' => 'MTL'];
    $career = new CareerBaseline(
        sport: 'nhl', volumeCurrent: 2.1, volumeCareer: 3.5,
        volumeLabel: 'shots', gamesSample: 400,
    );

    $read = $svc->generateFor($player, $game, 'nhl', $career, null);

    expect($read['volume_line'])->toContain('below career rate')
        ->and($read['volume_line'])->toContain('fade candidate');
});

it('tags at-baseline when current ≈ career (nfl)', function () {
    $svc    = new ReadGeneratorService();
    $player = playerWithScore('nfl', 'target', 55, 'KC', 24.5);
    $game   = ['home_team' => 'KC', 'away_team' => 'DEN'];
    $career = new CareerBaseline(
        sport: 'nfl', volumeCurrent: 7.8, volumeCareer: 7.5,
        volumeLabel: 'targets', gamesSample: 60,
    );

    $read = $svc->generateFor($player, $game, 'nfl', $career, null);

    expect($read['volume_line'])->toContain('right at career baseline');
});

// -----------------------------------------------------------------------------
// Line 2 — Vegas-driven fade (Elite + low volume)
// -----------------------------------------------------------------------------

it('emits a vegas-driven fade for an elite nfl WR with low target volume', function () {
    $svc    = new ReadGeneratorService();
    $player = playerWithScore('nfl', 'elite', 85, 'KC', 28.0);
    $game   = ['home_team' => 'KC', 'away_team' => 'DEN'];
    $career = new CareerBaseline(
        sport: 'nfl', volumeCurrent: 5.0, volumeCareer: 6.0,
        volumeLabel: 'targets', gamesSample: 50,
    );

    $read = $svc->generateFor($player, $game, 'nfl', $career, null);

    expect($read['context_line'])->toContain('Score leaning on KC implied total')
        ->and($read['context_line'])->toContain('not individual volume');
});

it('emits a shot-driven strength signal for an elite nhl shooter', function () {
    $svc    = new ReadGeneratorService();
    $player = playerWithScore('nhl', 'elite', 75, 'COL', 4.0);
    $game   = ['home_team' => 'COL', 'away_team' => 'VGK'];
    $career = new CareerBaseline(
        sport: 'nhl', volumeCurrent: 6.2, volumeCareer: 4.4,
        volumeLabel: 'shots', gamesSample: 500,
    );

    $read = $svc->generateFor($player, $game, 'nhl', $career, null);

    expect($read['context_line'])->toContain('Elite volume read')
        ->and($read['context_line'])->toContain('COL context stacking');
});

// -----------------------------------------------------------------------------
// Line 2 — hot / cool spot
// -----------------------------------------------------------------------------

it('emits a hot-spot line when the team is in the slate top 20%', function () {
    $svc    = new ReadGeneratorService();
    $player = playerWithScore('nhl', 'target', 55, 'EDM', 4.1);
    $game   = ['home_team' => 'EDM', 'away_team' => 'VAN'];
    $career = new CareerBaseline(
        sport: 'nhl', volumeCurrent: 3.0, volumeCareer: 3.2,
        volumeLabel: 'shots', gamesSample: 200,
    );

    $read = $svc->generateFor($player, $game, 'nhl', $career, 'hot');

    expect($read['context_line'])->toContain('Top-20% scoring spot')
        ->and($read['context_line'])->toContain('EDM');
});

it('emits a cool-spot elite-skill-only line', function () {
    $svc    = new ReadGeneratorService();
    $player = playerWithScore('nhl', 'elite', 80, 'ANA', 2.0);
    $game   = ['home_team' => 'ANA', 'away_team' => 'LAK'];
    $career = new CareerBaseline(
        sport: 'nhl', volumeCurrent: 5.0, volumeCareer: 4.6,
        volumeLabel: 'shots', gamesSample: 300,
    );

    $read = $svc->generateFor($player, $game, 'nhl', $career, 'cool');

    expect($read['context_line'])->toContain('Cool spot')
        ->and($read['context_line'])->toContain('individual skill only');
});

// -----------------------------------------------------------------------------
// Null when career baseline is unavailable AND no spot signal
// -----------------------------------------------------------------------------

it('returns null when career baseline is absent and no spot signal', function () {
    $svc    = new ReadGeneratorService();
    $player = playerWithScore('nhl', 'watch', 45, 'TOR', null);
    $game   = ['home_team' => 'TOR', 'away_team' => 'MTL'];

    $read = $svc->generateFor($player, $game, 'nhl', null, null);

    expect($read)->toBeNull();
});

// -----------------------------------------------------------------------------
// Line budget — mobile card width enforcement
// -----------------------------------------------------------------------------

it('keeps every generated line under 90 characters', function () {
    $svc    = new ReadGeneratorService();
    $player = playerWithScore('nhl', 'elite', 85, 'COL', 4.0);
    $game   = ['home_team' => 'COL', 'away_team' => 'VGK'];
    $career = new CareerBaseline(
        sport: 'nhl', volumeCurrent: 8.2, volumeCareer: 4.4,
        volumeLabel: 'shots', gamesSample: 500,
    );

    $read = $svc->generateFor($player, $game, 'nhl', $career, 'hot');

    expect(mb_strlen($read['volume_line']))->toBeLessThanOrEqual(90)
        ->and(mb_strlen($read['context_line']))->toBeLessThanOrEqual(90);
});

// -----------------------------------------------------------------------------
// MLB-specific — recent-10 vs season pace
// -----------------------------------------------------------------------------

it('generates an MLB-shaped volume line comparing recent 10 vs season HRs', function () {
    $svc    = new ReadGeneratorService();
    $player = playerWithScore('mlb', 'elite', 82, 'LAD', 5.6);
    $game   = ['home_team' => 'LAD', 'away_team' => 'SD'];
    // 15 HRs in 60 season games = 2.5 HRs per 10 games expected. 6 recent
    // = 2.4× expected → outlier.
    $career = new CareerBaseline(
        sport: 'mlb', volumeCurrent: 6.0, volumeCareer: 15.0,
        volumeLabel: 'HR', gamesSample: 60,
    );

    $read = $svc->generateFor($player, $game, 'mlb', $career, null);

    expect($read['volume_line'])->toContain('6 HR last 10 games, 15 season')
        ->and($read['volume_line'])->toContain('outlier volume');
});

// -----------------------------------------------------------------------------
// NBA-specific — shot-driven read on an elite + high-FGA star
// -----------------------------------------------------------------------------

it('emits a shot-driven read for an elite nba volume scorer', function () {
    $svc    = new ReadGeneratorService();
    $player = playerWithScore('nba', 'elite', 70, 'DAL', 118.5);
    $game   = ['home_team' => 'DAL', 'away_team' => 'DEN'];
    $career = new CareerBaseline(
        sport: 'nba', volumeCurrent: 22.0, volumeCareer: 19.5,
        volumeLabel: 'FGA', gamesSample: 300,
    );

    $read = $svc->generateFor($player, $game, 'nba', $career, null);

    expect($read['context_line'])->toContain('Elite volume read')
        ->and($read['context_line'])->toContain('DAL context stacking');
});

// -----------------------------------------------------------------------------
// slateSpotTier helper
// -----------------------------------------------------------------------------

it('classifies hot and cool spots relative to the slate', function () {
    $svc = new ReadGeneratorService();
    $impliedList = [2.5, 2.8, 3.0, 3.1, 3.3, 3.4, 3.6, 3.9, 4.1, 4.3];

    expect($svc->slateSpotTier(4.3, $impliedList))->toBe('hot')
        ->and($svc->slateSpotTier(2.5, $impliedList))->toBe('cool')
        ->and($svc->slateSpotTier(3.3, $impliedList))->toBeNull();
});
