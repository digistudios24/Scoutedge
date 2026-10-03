<?php

namespace App\Livewire;

use App\Dtos\ProbabilityResult;
use App\Enums\ConfidenceTier;
use App\Enums\Sport;
use App\Enums\Verdict;
use App\Models\Flag;
use App\Services\Probability\ProbabilityEngine;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * DecidedFlags — the record (Screen: /flags/history).
 *
 * Renders the owner's decided (hit/miss/expired) flags so the founder can
 * look BACK at which observations predicted outcomes — SSOT §"the review
 * loop." The active board (ActiveFlags) hides anything with a verdict; this
 * page is the counterpart that surfaces the same rows, un-truncated, with
 * every factor toggle intact.
 *
 * SSOT bindings:
 *   BR-005  Decided flags are terminal — a verdict never returns to NULL.
 *           `Flag::decided()` = Hit/Miss; `Flag::expired()` = Expired.
 *   BR-002  Stats are computed live from `flags`; no cache.
 *
 * Route (`/flags/history`) is already gated by `auth` + `owner`; mount()
 * asserts the role again as defense-in-depth (matches the FlagLog /
 * ActiveFlags / PersonalStats precedent).
 */
#[Layout('layouts.owner-desktop')]
#[Title('Past reads · ScoutEdge')]
class DecidedFlags extends Component
{
    /** Verdict filter — closed set. Anything else clamps to 'all'. */
    #[Url(as: 'v', except: 'all')]
    public string $verdictFilter = 'all';

    /** Sport filter — closed set. */
    #[Url(as: 's', except: 'all')]
    public string $sportFilter = 'all';

    /** Confidence tier filter — closed set. */
    #[Url(as: 't', except: 'all')]
    public string $tierFilter = 'all';

    /** Case-insensitive partial-match against player_name. */
    #[Url(as: 'q', except: '')]
    public string $search = '';

    private const VERDICTS = ['all', 'hit', 'miss', 'expired'];
    private const SPORTS   = ['all', 'MLB', 'NBA', 'NFL', 'NHL'];
    private const TIERS    = ['all', 'high', 'medium', 'watch'];

    /** Hard cap on list length — the review pass is a scan, not a scroll. */
    private const ROW_LIMIT = 100;

    public function mount(): void
    {
        // Defense-in-depth. Route is already gated by `owner` middleware.
        abort_unless(auth()->user()?->role === 'owner', 403);

        if (! in_array($this->verdictFilter, self::VERDICTS, true)) {
            $this->verdictFilter = 'all';
        }
        if (! in_array($this->sportFilter, self::SPORTS, true)) {
            $this->sportFilter = 'all';
        }
        if (! in_array($this->tierFilter, self::TIERS, true)) {
            $this->tierFilter = 'all';
        }
    }

    // -----------------------------------------------------------------
    // Actions — chip clicks
    // -----------------------------------------------------------------

    public function setVerdictFilter(string $v): void
    {
        $this->verdictFilter = in_array($v, self::VERDICTS, true) ? $v : 'all';
        $this->refreshLists();
    }

    public function setSportFilter(string $s): void
    {
        $this->sportFilter = in_array($s, self::SPORTS, true) ? $s : 'all';
        $this->refreshLists();
    }

    public function setTierFilter(string $t): void
    {
        $this->tierFilter = in_array($t, self::TIERS, true) ? $t : 'all';
        $this->refreshLists();
    }

    /** Livewire re-runs `updated*` on every prop write — bust the memo. */
    public function updatedSearch(): void
    {
        $this->refreshLists();
    }

    private function refreshLists(): void
    {
        unset($this->flags, $this->counts);
    }

    // -----------------------------------------------------------------
    // Computed reads
    // -----------------------------------------------------------------

    /**
     * Base scope: this owner's rows whose verdict is one of Hit / Miss /
     * Expired. Consumers layer sport / tier / search / verdict filters on
     * top. `whereIn('verdict', [hit, miss, expired])` covers the union of
     * the model's `decided()` + `expired()` scopes without over-fetching.
     */
    private function baseDecided(): \Illuminate\Database\Eloquent\Builder
    {
        return Flag::query()
            ->forUser((int) auth()->id())
            ->whereIn('verdict', [
                Verdict::Hit->value,
                Verdict::Miss->value,
                Verdict::Expired->value,
            ]);
    }

    /**
     * The filtered, ordered, capped list rendered in the page body.
     * Newest verdict_date first — the review pass usually starts at the
     * latest call and works backwards.
     *
     * @return Collection<int, Flag>
     */
    #[Computed]
    public function flags(): Collection
    {
        $q = $this->baseDecided();

        if ($this->verdictFilter !== 'all') {
            $q->where('verdict', $this->verdictFilter);
        }

        if ($this->sportFilter !== 'all') {
            $q->where('sport', $this->sportFilter);
        }

        if ($this->tierFilter !== 'all') {
            $q->where('confidence_tier', $this->tierFilter);
        }

        $search = trim($this->search);
        if ($search !== '') {
            // Case-insensitive partial match. LIKE with `LOWER()` keeps
            // behaviour identical across SQLite (test) and MySQL/Postgres
            // (prod), which do not agree on default collation.
            $q->whereRaw('LOWER(player_name) LIKE ?', ['%' . strtolower($search) . '%']);
        }

        return $q
            ->orderByDesc('verdict_date')
            ->orderByDesc('id')  // stable tiebreak on same-day verdicts
            ->limit(self::ROW_LIMIT)
            ->get();
    }

    /**
     * Per-chip counts for the verdict row labels ("Hit · 12"). Each is an
     * indexed aggregate scoped to the OTHER active filters so the counts
     * reflect the current view (i.e. "how many misses match the current
     * sport + tier + search").
     *
     * @return array{all:int, hit:int, miss:int, expired:int}
     */
    #[Computed]
    public function counts(): array
    {
        // Build a base that applies every filter EXCEPT verdict, so the
        // verdict-chip counters describe what would be visible if you
        // clicked that chip while keeping the rest of your filters.
        $withOthers = function () {
            $q = $this->baseDecided();

            if ($this->sportFilter !== 'all') {
                $q->where('sport', $this->sportFilter);
            }
            if ($this->tierFilter !== 'all') {
                $q->where('confidence_tier', $this->tierFilter);
            }
            $search = trim($this->search);
            if ($search !== '') {
                $q->whereRaw('LOWER(player_name) LIKE ?', ['%' . strtolower($search) . '%']);
            }
            return $q;
        };

        return [
            'all'     => $withOthers()->count(),
            'hit'     => $withOthers()->where('verdict', Verdict::Hit->value)->count(),
            'miss'    => $withOthers()->where('verdict', Verdict::Miss->value)->count(),
            'expired' => $withOthers()->where('verdict', Verdict::Expired->value)->count(),
        ];
    }

    /**
     * Rule-based probability score for a single decided flag, memoised on
     * the component instance so repeated view lookups in one render don't
     * re-run the engine. No breakdown display here — the record page just
     * shows the score in a right-side column.
     */
    public function probabilityForFlag(int $flagId): ?ProbabilityResult
    {
        static $cache = [];

        if (array_key_exists($flagId, $cache)) {
            return $cache[$flagId];
        }

        $flag = $this->flags->firstWhere('id', $flagId);
        if (! $flag instanceof Flag) {
            return $cache[$flagId] = null;
        }

        try {
            return $cache[$flagId] = app(ProbabilityEngine::class)->computeFor($flag);
        } catch (\Throwable $e) {
            \Log::warning('DecidedFlags: ProbabilityEngine failed for flag', [
                'flag_id' => $flag->id,
                'error'   => $e->getMessage(),
            ]);
            return $cache[$flagId] = null;
        }
    }

    // -----------------------------------------------------------------
    // Render
    // -----------------------------------------------------------------

    /**
     * Inline close-odds entry — the closing-line-value loop lives or
     * dies on this field being populated. Accepts a signed American
     * line ("+205", "-115") and persists it to the flag.
     *
     * Validation:
     *   · owned by auth user (defense in depth; the view only renders
     *     this input on rows this user already owns via forUser())
     *   · integer in [-30000, 30000], not 0 (same rules the FlagLog
     *     form uses on odds_at_flag)
     *   · null / empty value clears the field
     *
     * Fail-safe: any violation flashes a dismissable error on the
     * component and leaves the row unchanged. No state corruption.
     */
    public function updateCloseOdds(int $flagId, mixed $value): void
    {
        $flag = Flag::query()
            ->where('user_id', (int) auth()->id())
            ->whereKey($flagId)
            ->first();
        if (! $flag instanceof Flag) {
            return;
        }

        $trimmed = is_string($value) ? trim($value) : $value;
        if ($trimmed === '' || $trimmed === null) {
            $flag->odds_at_close = null;
            $flag->save();
            return;
        }

        // Strict integer: must be the whole string, with an optional sign.
        // Rejects "123abc", "12.5", "+-5", etc. (int) cast would silently
        // truncate those.
        $raw = (string) $trimmed;
        if (! preg_match('/^[+-]?\d+$/', $raw)) {
            session()->flash('close-odds-error', 'Odds must be a non-zero integer between -30000 and 30000.');
            return;
        }

        $n = (int) $raw;
        if ($n === 0 || $n < -30000 || $n > 30000) {
            session()->flash('close-odds-error', 'Odds must be a non-zero integer between -30000 and 30000.');
            return;
        }

        $flag->odds_at_close = $n;
        $flag->save();
    }

    public function render()
    {
        return view('livewire.decided-flags');
    }
}
