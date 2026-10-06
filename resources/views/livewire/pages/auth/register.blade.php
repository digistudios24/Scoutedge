<?php

use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $name = '';
    public string $email = '';
    public string $password = '';
    public string $password_confirmation = '';

    // Compliance gate. Not a legal shield on its own but the industry-
    // standard age attestation; Stripe's underwriting also asks whether
    // the product collects it. Server-side `accepted` enforces the box
    // is actually checked (unchecked Livewire boolean reaches the server
    // as false → validation blocks). See docs/AUTH_HARDENING.md.
    public bool $age_confirmed = false;

    // Post-register destination hint. Captured on initial GET of the
    // page from the query string (?next=picks) because by the time
    // register() runs, Livewire's POST hits /livewire/update and
    // request()->query('next') is empty.
    public string $next = '';

    public function mount(): void
    {
        $this->next = (string) request()->query('next', '');
    }

    /**
     * Handle an incoming registration request.
     */
    public function register(): void
    {
        // SECURITY: 3 registrations / 1 minute per IP.
        // See docs/AUTH_HARDENING.md.
        $throttleKey = 'register|'.request()->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 3)) {
            event(new Lockout(request()));
            $seconds = RateLimiter::availableIn($throttleKey);
            throw ValidationException::withMessages([
                'email' => trans('auth.throttle', [
                    'seconds' => $seconds,
                    'minutes' => ceil($seconds / 60),
                ]),
            ]);
        }
        RateLimiter::hit($throttleKey, 60);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
            'age_confirmed' => ['accepted'],
        ], [
            'age_confirmed.accepted' => 'You must confirm you are 21 or older.',
        ]);

        // The attestation is just a gate; the User table doesn't need
        // a dedicated column for it — the fact that the row exists at
        // all means the box was checked.
        unset($validated['age_confirmed']);

        $validated['password'] = Hash::make($validated['password']);

        // Public registration opens the full scouting log, new users
        // get the owner role so they can log flags, see /today, build a
        // record. The subscriber role is reserved for the Phase-4
        // Whop-gated pick card product. `role` is intentionally NOT
        // $fillable on User (HARDENING-CHECKLIST §mass-assignment), so
        // it goes through forceFill() after create instead of the
        // $validated array.
        $user = User::create($validated);
        $user->forceFill(['role' => 'owner'])->save();

        event(new Registered($user));

        Auth::login($user);

        // Honor ?next=picks on the register URL — the Pricing page's
        // "Create account + subscribe" CTA sends users here with that
        // marker and expects to land in Stripe Checkout, not /dashboard.
        // `$this->next` is captured in mount() from the GET query
        // string; reading request()->query('next') here would be empty
        // because Livewire's POST hits /livewire/update, not /register.
        // Persist the Picks intent across the whole verification detour.
        // The register handler can't just redirect to billing.checkout and
        // rely on the verified middleware stashing it as "intended" —
        // Livewire's wire:poll on /verify-email runs its own request
        // context where redirect()->intended() may not resolve back to
        // the pre-register URL. Instead we drop a signal in session and
        // the verify-email page's checkVerified() reads it first before
        // falling back to redirectIntended().
        if ($this->next === 'picks') {
            session(['post_verify_redirect' => route('billing.checkout', ['plan' => 'picks'], absolute: false)]);
            $this->redirect(route('billing.checkout', ['plan' => 'picks'], absolute: false), navigate: false);
            return;
        }

        $this->redirect(route('dashboard', absolute: false), navigate: true);
    }
}; ?>

<div>
    <div class="text-center mb-6">
        <x-eyebrow color="green" class="mb-2">New scout</x-eyebrow>
        <h2 class="text-card-lg text-text">Start your log.</h2>
        <p class="mt-2 text-meta text-text-mid max-w-sm mx-auto">
            File your first flag tonight. In sixty days you'll know
            whether your eye is actually worth money.
        </p>
    </div>

    <form wire:submit="register" class="space-y-5">
        <!-- Name -->
        <div>
            <x-input-label for="name" :value="__('Name')" />
            <x-text-input wire:model="name" id="name" type="text" name="name" required autofocus autocomplete="name" />
            <x-input-error :messages="$errors->get('name')" class="mt-2" />
        </div>

        <!-- Email Address -->
        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input wire:model="email" id="email" type="email" name="email" required autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <!-- Password -->
        <div>
            <x-input-label for="password" :value="__('Password')" />
            <x-password-input wire:model="password" id="password"
                              name="password" required autocomplete="new-password" />
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <!-- Confirm Password -->
        <div>
            <x-input-label for="password_confirmation" :value="__('Confirm Password')" />
            <x-password-input wire:model="password_confirmation" id="password_confirmation"
                              name="password_confirmation" required autocomplete="new-password" />
            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
        </div>

        {{-- 21+ attestation — compliance gate. Required by Stripe
             underwriting and by every US sportsbook-adjacent product. --}}
        <div>
            <label for="age_confirmed" class="flex items-start gap-3 cursor-pointer group">
                <input wire:model="age_confirmed" id="age_confirmed" name="age_confirmed"
                       type="checkbox" required
                       class="mt-0.5 h-5 w-5 rounded border-border-soft bg-slate text-green
                              focus:ring-2 focus:ring-green focus:ring-offset-0
                              focus:ring-offset-canvas cursor-pointer shrink-0" />
                <span class="text-meta text-text-mid leading-snug group-hover:text-text transition-colors">
                    I confirm I am 21 or older and in a jurisdiction where
                    accessing sports-wagering information is legal. I agree
                    to the
                    <a href="{{ route('legal.terms') }}" target="_blank" rel="noopener"
                       class="text-text underline decoration-border-soft hover:decoration-green">Terms</a>
                    and
                    <a href="{{ route('legal.privacy') }}" target="_blank" rel="noopener"
                       class="text-text underline decoration-border-soft hover:decoration-green">Privacy Policy</a>.
                </span>
            </label>
            <x-input-error :messages="$errors->get('age_confirmed')" class="mt-2" />
        </div>

        <div class="pt-2 space-y-3">
            <x-primary-button class="w-full">
                {{ __('Register') }}
            </x-primary-button>

            <div class="text-center">
                <a class="text-meta text-text-mid hover:text-text underline decoration-border-soft underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded"
                   href="{{ route('login') }}" wire:navigate>
                    {{ __('Already registered?') }}
                </a>
            </div>
        </div>
    </form>
</div>
