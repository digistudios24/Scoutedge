<?php

namespace App\Livewire;

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Onboarding — 3-step primer shown on first login.
 *
 * Step 1 · Welcome
 * Step 2 · Role explainer (owner vs subscriber copy)
 * Step 3 · Sport preferences (UX only in Phase 1 — no persistence yet;
 *          the users table has no sport_preferences column and adding
 *          one is outside Yuki's scope. finish() writes the preference
 *          list to the session so the destination screen could read it,
 *          then marks onboarding complete via a session flag.)
 *
 * Persistence decision: session-only for Phase 1. A durable column is a
 * migration + SSOT amendment; not this task's scope. Documented so the
 * next iteration doesn't silently regress the design.
 */
#[Layout('layouts.subscriber')]
#[Title('Welcome · ScoutEdge')]
class Onboarding extends Component
{
    public int $step = 1;

    /** @var array<int, string> Selected sport codes: MLB / NBA / NFL. */
    public array $sports = [];

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public function next(): void
    {
        if ($this->step < 3) {
            $this->step++;
        }
    }

    public function back(): void
    {
        if ($this->step > 1) {
            $this->step--;
        }
    }

    public function toggleSport(string $sport): void
    {
        $sport = strtoupper($sport);
        if (! in_array($sport, ['MLB', 'NBA', 'NFL', 'NHL'], true)) {
            return;
        }
        if (($idx = array_search($sport, $this->sports, true)) !== false) {
            unset($this->sports[$idx]);
            $this->sports = array_values($this->sports);
        } else {
            $this->sports[] = $sport;
        }
    }

    public function finish(): void
    {
        session([
            'onboarding_complete' => true,
            'onboarding_sports' => $this->sports,
        ]);

        $user = auth()->user();

        // Route to the surface the user actually has access to. Owners go to
        // the flag entry form; active subscribers to the pick card; anyone
        // else (new user, lapsed subscription) is bounced back through the
        // /dashboard trampoline, which sends them home with a clean redirect
        // instead of hitting subscriber-only middleware and getting a 403.
        if ($user?->role === 'owner') {
            $target = route('flags.new');
        } elseif ($user?->role === 'subscriber' && in_array($user->subscription_status, ['active', 'trialing'], true)) {
            $target = route('pick.today');
        } else {
            $target = route('dashboard');
        }

        $this->redirect($target, navigate: true);
    }

    public function render()
    {
        return view('livewire.onboarding');
    }
}
