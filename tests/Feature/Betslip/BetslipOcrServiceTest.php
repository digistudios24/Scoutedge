<?php

/**
 * BetslipOcrService — Anthropic Messages API (vision) integration.
 *
 * The service is best-effort: any failure returns null so the FlagLog form
 * can fall back to manual entry. These tests pin:
 *   · happy path returns a populated BetslipExtraction DTO
 *   · non-JSON response → null
 *   · HTTP 401 / 500 → null (no throw)
 *   · missing ANTHROPIC_API_KEY → null (no HTTP call sent)
 *   · low-confidence response still populates fields, confidence respected
 *   · market-only payload infers sport (market → sport fallback)
 */

use App\Dtos\BetslipExtraction;
use App\Services\BetslipOcrService;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['services.anthropic.api_key' => 'test-key-123']);
});

/**
 * Write a tiny real file at a tmp path so BetslipOcrService::parse() can
 * read it. The content doesn't matter — Http is faked.
 */
function makeFakeImage(string $bytes = 'fake-png-bytes'): string
{
    $path = tempnam(sys_get_temp_dir(), 'betslip_');
    file_put_contents($path, $bytes);
    return $path;
}

/**
 * Shape the fake Anthropic Messages response: content is an array of
 * typed blocks, we only emit one text block whose body is a JSON string.
 *
 * @param  array<string, mixed>  $payload
 */
function fakeAnthropicJson(array $payload): array
{
    return [
        'id'      => 'msg_01abc',
        'type'    => 'message',
        'role'    => 'assistant',
        'content' => [
            [
                'type' => 'text',
                'text' => json_encode($payload, JSON_UNESCAPED_SLASHES),
            ],
        ],
    ];
}

it('returns a populated DTO on the happy path (FanDuel HR)', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeAnthropicJson([
            'sport'         => 'MLB',
            'player_name'   => 'Aaron Judge',
            'team'          => 'NYY',
            'market'        => 'home run',
            'odds_american' => 450,
            'sportsbook'    => 'FanDuel',
            'confidence'    => 'high',
            'notes'         => null,
        ])),
    ]);

    $path = makeFakeImage();
    try {
        $dto = app(BetslipOcrService::class)->parse($path, 'image/png');
    } finally {
        @unlink($path);
    }

    expect($dto)->toBeInstanceOf(BetslipExtraction::class)
        ->and($dto->sport)->toBe('MLB')
        ->and($dto->player_name)->toBe('Aaron Judge')
        ->and($dto->team)->toBe('NYY')
        ->and($dto->market)->toBe('home run')
        ->and($dto->odds_american)->toBe(450)
        ->and($dto->sportsbook)->toBe('FanDuel')
        ->and($dto->confidence)->toBe('high');

    // The call MUST have reached Anthropic with the right header shape.
    Http::assertSent(function ($request) {
        return str_contains($request->url(), 'api.anthropic.com/v1/messages')
            && $request->hasHeader('x-api-key', 'test-key-123')
            && $request->hasHeader('anthropic-version', '2023-06-01');
    });
});

it('returns null when the model returns non-JSON prose', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [
                ['type' => 'text', 'text' => 'Sorry, I cannot help with that.'],
            ],
        ]),
    ]);

    $path = makeFakeImage();
    try {
        $dto = app(BetslipOcrService::class)->parse($path, 'image/png');
    } finally {
        @unlink($path);
    }

    expect($dto)->toBeNull();
});

it('returns null on a 401 unauthorized without throwing', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(['error' => 'auth'], 401),
    ]);

    $path = makeFakeImage();
    try {
        $dto = app(BetslipOcrService::class)->parse($path, 'image/png');
    } finally {
        @unlink($path);
    }

    expect($dto)->toBeNull();
});

it('returns null on a 500 server error without throwing', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response('boom', 500),
    ]);

    $path = makeFakeImage();
    try {
        $dto = app(BetslipOcrService::class)->parse($path, 'image/png');
    } finally {
        @unlink($path);
    }

    expect($dto)->toBeNull();
});

it('returns null and sends no HTTP call when the API key is missing', function () {
    config(['services.anthropic.api_key' => null]);
    Http::fake();

    $path = makeFakeImage();
    try {
        $dto = app(BetslipOcrService::class)->parse($path, 'image/png');
    } finally {
        @unlink($path);
    }

    expect($dto)->toBeNull();

    Http::assertNothingSent();
});

it('still populates fields when the model reports low confidence', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeAnthropicJson([
            'sport'         => 'NFL',
            'player_name'   => 'Patrick Mahomes',
            'team'          => 'KC',
            'market'        => 'anytime td',
            'odds_american' => 220,
            'sportsbook'    => 'DraftKings',
            'confidence'    => 'low',
            'notes'         => 'blurry corners',
        ])),
    ]);

    $path = makeFakeImage();
    try {
        $dto = app(BetslipOcrService::class)->parse($path, 'image/png');
    } finally {
        @unlink($path);
    }

    expect($dto)->not->toBeNull()
        ->and($dto->player_name)->toBe('Patrick Mahomes')
        ->and($dto->market)->toBe('anytime td')
        ->and($dto->confidence)->toBe('low')
        ->and($dto->notes)->toBe('blurry corners');
});

it('infers sport from market when the model says unknown', function () {
    Http::fake([
        'api.anthropic.com/*' => Http::response(fakeAnthropicJson([
            'sport'         => 'unknown',
            'player_name'   => 'Connor McDavid',
            'team'          => 'EDM',
            'market'        => 'anytime goal',
            'odds_american' => -115,
            'sportsbook'    => 'BetMGM',
            'confidence'    => 'high',
            'notes'         => null,
        ])),
    ]);

    $path = makeFakeImage();
    try {
        $dto = app(BetslipOcrService::class)->parse($path, 'image/png');
    } finally {
        @unlink($path);
    }

    expect($dto)->not->toBeNull()
        ->and($dto->sport)->toBe('NHL')
        ->and($dto->market)->toBe('anytime goal');
});

it('strips a ```json code fence the model sometimes wraps around its JSON', function () {
    $wrapped = "```json\n"
        . json_encode([
            'sport'         => 'MLB',
            'player_name'   => 'Shohei Ohtani',
            'team'          => 'LAD',
            'market'        => 'total bases',
            'odds_american' => 150,
            'sportsbook'    => 'Caesars',
            'confidence'    => 'medium',
            'notes'         => null,
        ])
        . "\n```";

    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => $wrapped]],
        ]),
    ]);

    $path = makeFakeImage();
    try {
        $dto = app(BetslipOcrService::class)->parse($path, 'image/png');
    } finally {
        @unlink($path);
    }

    expect($dto)->not->toBeNull()
        ->and($dto->player_name)->toBe('Shohei Ohtani')
        ->and($dto->sportsbook)->toBe('Caesars');
});
