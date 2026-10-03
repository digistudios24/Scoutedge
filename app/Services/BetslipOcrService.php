<?php

namespace App\Services;

use App\Dtos\BetslipExtraction;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * BetslipOcrService — sends a sportsbook betslip screenshot to Claude's
 * Messages API (vision) and returns a structured BetslipExtraction the
 * FlagLog form can apply to its state.
 *
 * Design posture:
 *   · Fail-soft everywhere. Any failure path (missing API key, HTTP error,
 *     non-JSON response, mangled payload) returns null so the form falls
 *     back to manual entry rather than throwing.
 *   · Never log the raw image bytes. Only the extraction result + confidence
 *     level ever makes it to the log channel. The user's betslip may show
 *     their bankroll or linked card last-4 — that stays local.
 *   · Short HTTP timeout (20s). A hung form is worse than a failed OCR.
 *   · haiku-4-5 chosen over sonnet/opus: this is an extraction task, not a
 *     reasoning task, and we want sub-second responses. Per-call cost at
 *     published Oct-2026 pricing is ~$0.0006 (one ~1KB image + 150 tokens of
 *     prompt + ~120 tokens of JSON out), so a daily power-user doing 30
 *     flags/day runs about $0.02.
 */
class BetslipOcrService
{
    /** Anthropic Messages API endpoint. */
    private const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    /** Current Anthropic API version header. */
    private const API_VERSION = '2023-06-01';

    /** Fast + cheap vision-capable model. */
    private const MODEL = 'claude-haiku-4-5-20251001';

    /** HTTP timeout for the API call, in seconds. */
    private const TIMEOUT_SECONDS = 20;

    /** Hard cap on response tokens — the JSON schema is tiny. */
    private const MAX_TOKENS = 400;

    /**
     * Parse a sportsbook betslip screenshot and return the extracted fields.
     *
     * @param  string  $imagePath  absolute path on the local filesystem
     * @param  string  $mimeType   e.g. "image/png"
     * @return BetslipExtraction|null  null on any failure (never throws)
     */
    public function parse(string $imagePath, string $mimeType): ?BetslipExtraction
    {
        $apiKey = (string) (config('services.anthropic.api_key') ?? '');
        if ($apiKey === '') {
            // Fail silently with a hint for the operator — not an error.
            Log::info('BetslipOcrService.skip: ANTHROPIC_API_KEY not set');
            return null;
        }

        if (! is_readable($imagePath)) {
            Log::warning('BetslipOcrService.skip: image path not readable');
            return null;
        }

        $raw = @file_get_contents($imagePath);
        if ($raw === false || $raw === '') {
            Log::warning('BetslipOcrService.skip: image read failed');
            return null;
        }

        // Anthropic wants base64 without the data: prefix.
        $base64 = base64_encode($raw);

        try {
            $response = Http::withHeaders([
                    'x-api-key'         => $apiKey,
                    'anthropic-version' => self::API_VERSION,
                    'content-type'      => 'application/json',
                ])
                ->timeout(self::TIMEOUT_SECONDS)
                ->post(self::ENDPOINT, [
                    'model'      => self::MODEL,
                    'max_tokens' => self::MAX_TOKENS,
                    'system'     => $this->systemPrompt(),
                    'messages'   => [[
                        'role'    => 'user',
                        'content' => [
                            [
                                'type'   => 'image',
                                'source' => [
                                    'type'       => 'base64',
                                    'media_type' => $this->normalizeMime($mimeType),
                                    'data'       => $base64,
                                ],
                            ],
                            [
                                'type' => 'text',
                                'text' => 'Extract the betslip fields as JSON. First leg only.',
                            ],
                        ],
                    ]],
                ]);
        } catch (Throwable $e) {
            // Network error, timeout, DNS, etc. Fail-soft.
            Log::warning('BetslipOcrService.network_error', [
                'message' => $e->getMessage(),
            ]);
            return null;
        }

        if (! $response->successful()) {
            Log::warning('BetslipOcrService.http_error', [
                'status' => $response->status(),
            ]);
            return null;
        }

        $body = $response->json();
        if (! is_array($body)) {
            Log::warning('BetslipOcrService.non_json');
            return null;
        }

        // Messages API shape:
        //   content: [ { type: "text", text: "..." }, ... ]
        $text = null;
        foreach (($body['content'] ?? []) as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text') {
                $text = (string) ($block['text'] ?? '');
                break;
            }
        }
        if ($text === null || $text === '') {
            Log::warning('BetslipOcrService.empty_text');
            return null;
        }

        $payload = $this->extractJson($text);
        if ($payload === null) {
            Log::warning('BetslipOcrService.unparseable_text');
            return null;
        }

        $dto = $this->toExtraction($payload);

        Log::info('BetslipOcrService.ok', [
            'confidence' => $dto->confidence,
            'sport'      => $dto->sport,
            'sportsbook' => $dto->sportsbook,
            'has_player' => $dto->player_name !== null && $dto->player_name !== '',
            'has_odds'   => $dto->odds_american !== null,
        ]);

        return $dto;
    }

    /**
     * System prompt — this is the quality lever. Keep it tight and specific.
     */
    private function systemPrompt(): string
    {
        return <<<'PROMPT'
You are an OCR engine for US sportsbook betslip screenshots. The user drops
an image from FanDuel, DraftKings, BetMGM, or Caesars. Output ONLY a single
JSON object — no prose, no code fence, no commentary.

Shape (every key present, use null when unknown; confidence is required):
{
  "sport": "MLB|NFL|NHL|unknown",
  "player_name": "First Last",
  "team": "LAD",
  "market": "home run | anytime td | anytime goal | ...",
  "odds_american": -115,
  "sportsbook": "FanDuel|DraftKings|BetMGM|Caesars|unknown",
  "confidence": "high|medium|low",
  "notes": "any caveats"
}

Known layouts (use the logo + chrome to recognise the book):
- FanDuel: deep blue header, white "FD" logo top-left, odds shown as American
  (e.g. +180). Player name sits above the market line in bold.
- DraftKings: green/black crown logo top-left, odds right-aligned, market
  description reads "To Record A Home Run" / "Anytime Touchdown Scorer".
- BetMGM: gold "M" lion on black header, markets labeled "Player Props",
  american odds in gold.
- Caesars: purple header with Caesar bust icon, odds in white monospace.

Canonical market mappings (map liberally to these labels, lowercase):
- "To Record A Home Run" / "To Hit A HR" / "Home Run" -> "home run"
- "Total Bases 1+" / "Over 0.5 Total Bases" -> "total bases"
- "To Record A Hit" / "Hits 1+" -> "hits"
- "Anytime Touchdown Scorer" / "ATD" / "Any TD" -> "anytime td"
- "Receiving Yards" / "Rec Yds" -> "receiving yards"
- "Rushing Yards" -> "rushing yards"
- "Receptions" -> "receptions"
- "Anytime Goal Scorer" / "To Score A Goal" -> "anytime goal"
- "Shots On Goal" / "SOG" -> "shots on goal"
- "Assists" -> "assists"

Rules:
1. If multiple legs are visible, extract ONLY the first (top) leg. Mention
   the skipped legs in "notes".
2. Team code must be the 2-3 letter abbreviation (LAD, NYY, KC, EDM). If the
   slip shows a full team name, convert it.
3. odds_american is an integer. -115, +180, 450. No decimal/fractional.
4. If the image is clearly NOT a betslip (meme, selfie, random screenshot),
   return every field null except: {"confidence":"low","notes":"not a betslip"}.
5. If you can read the player and market but not the odds, that's medium
   confidence, not low. Low means you're guessing at the player name.
6. Return the raw JSON object. No ```json fences. No preamble.
PROMPT;
    }

    /**
     * Pull a JSON object out of whatever text the model returned. Handles
     * stray ```json fences the model occasionally emits despite instructions.
     *
     * @return array<string, mixed>|null
     */
    private function extractJson(string $text): ?array
    {
        $trimmed = trim($text);

        // Strip common code fences.
        if (str_starts_with($trimmed, '```')) {
            $trimmed = preg_replace('/^```(?:json)?\s*/i', '', $trimmed) ?? $trimmed;
            $trimmed = preg_replace('/\s*```$/', '', $trimmed) ?? $trimmed;
            $trimmed = trim($trimmed);
        }

        // Direct parse first — the happy path.
        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        // Fallback: find the first {...} block.
        $start = strpos($trimmed, '{');
        $end = strrpos($trimmed, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $slice = substr($trimmed, $start, $end - $start + 1);
        $decoded = json_decode($slice, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Translate the raw payload into a cleaned-up DTO. Applies the
     * market→sport inference and clamps the confidence string.
     *
     * @param  array<string, mixed>  $p
     */
    private function toExtraction(array $p): BetslipExtraction
    {
        $sport      = $this->normalizeSport($p['sport'] ?? null);
        $player     = $this->normalizeString($p['player_name'] ?? null);
        $team       = $this->normalizeTeam($p['team'] ?? null);
        $market     = $this->normalizeMarket($p['market'] ?? null);
        $odds       = $this->normalizeOdds($p['odds_american'] ?? null);
        $book       = $this->normalizeSportsbook($p['sportsbook'] ?? null);
        $confidence = $this->normalizeConfidence($p['confidence'] ?? null);
        $notes      = $this->normalizeString($p['notes'] ?? null);
        $position   = $this->normalizeString($p['position'] ?? null);

        // Market → sport inference when the model couldn't tell. The
        // keyword search is loose on purpose: "receiving yards" and
        // "rec yds" both route to NFL.
        if (($sport === null || $sport === 'unknown') && $market !== null) {
            $m = $market;
            if (str_contains($m, 'home run') || str_contains($m, 'total bases') || str_contains($m, 'hits')) {
                $sport = 'MLB';
            } elseif (str_contains($m, 'anytime td') || str_contains($m, 'yards') || str_contains($m, 'receptions')) {
                $sport = 'NFL';
            } elseif (str_contains($m, 'anytime goal') || str_contains($m, 'shots on goal') || str_contains($m, 'assists')) {
                $sport = 'NHL';
            }
        }

        return new BetslipExtraction(
            sport:         $sport,
            player_name:   $player,
            team:          $team,
            position:      $position,
            market:        $market,
            odds_american: $odds,
            sportsbook:    $book,
            confidence:    $confidence,
            notes:         $notes,
        );
    }

    private function normalizeString(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string) $v);
        if ($s === '' || strcasecmp($s, 'null') === 0 || strcasecmp($s, 'unknown') === 0) {
            return null;
        }
        return $s;
    }

    private function normalizeSport(mixed $v): ?string
    {
        $s = $this->normalizeString($v);
        if ($s === null) {
            return null;
        }
        $u = strtoupper($s);
        return in_array($u, ['MLB', 'NFL', 'NHL', 'NBA'], true) ? $u : null;
    }

    private function normalizeTeam(mixed $v): ?string
    {
        $s = $this->normalizeString($v);
        if ($s === null) {
            return null;
        }
        $u = strtoupper(preg_replace('/[^A-Za-z]/', '', $s) ?? '');
        if ($u === '' || strlen($u) > 4) {
            return null;
        }
        return $u;
    }

    private function normalizeMarket(mixed $v): ?string
    {
        $s = $this->normalizeString($v);
        return $s === null ? null : strtolower($s);
    }

    private function normalizeOdds(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v)) {
            return $v === 0 ? null : $v;
        }
        $digits = preg_replace('/[^\d\-+]/', '', (string) $v);
        if ($digits === '' || $digits === '-' || $digits === '+') {
            return null;
        }
        $n = (int) $digits;
        return $n === 0 ? null : $n;
    }

    private function normalizeSportsbook(mixed $v): ?string
    {
        $s = $this->normalizeString($v);
        if ($s === null) {
            return null;
        }
        $lower = strtolower($s);
        return match (true) {
            str_contains($lower, 'fanduel')    => 'FanDuel',
            str_contains($lower, 'draftkings') => 'DraftKings',
            str_contains($lower, 'dk')         => 'DraftKings',
            str_contains($lower, 'betmgm')     => 'BetMGM',
            str_contains($lower, 'mgm')        => 'BetMGM',
            str_contains($lower, 'caesars')    => 'Caesars',
            default                             => null,
        };
    }

    private function normalizeConfidence(mixed $v): string
    {
        $s = $this->normalizeString($v);
        if ($s === null) {
            return 'low';
        }
        $l = strtolower($s);
        return in_array($l, ['high', 'medium', 'low'], true) ? $l : 'low';
    }

    /**
     * Clamp whatever mime the uploader claims to one Anthropic accepts.
     */
    private function normalizeMime(string $mime): string
    {
        $m = strtolower(trim($mime));
        return match ($m) {
            'image/jpg', 'image/jpeg' => 'image/jpeg',
            'image/png'               => 'image/png',
            'image/webp'              => 'image/webp',
            'image/gif'               => 'image/gif',
            default                    => 'image/png',
        };
    }
}
