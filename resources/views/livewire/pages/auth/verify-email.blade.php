<?php

use App\Livewire\Actions\Logout;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    /**
     * Poll handler. Runs every few seconds via wire:poll on the view.
     * The moment the user clicks the verification link in their email
     * (which may be on a totally different device), the DB row flips
     * and the next poll here catches it + bounces the active browser
     * to its intended destination. No manual refresh needed.
     */
    public function checkVerified(): void
    {
        if (! Auth::user()?->hasVerifiedEmail()) {
            return;
        }

        // Honour an explicit post-verify target first (set by register.blade
        // when the user signed up through the Picks CTA). Falls through to
        // redirectIntended() for everything else, which handles the generic
        // "they tried to view a verified-gated page before confirming" case.
        if ($target = Session::pull('post_verify_redirect')) {
            $this->redirect($target, navigate: false);
            return;
        }

        $this->redirectIntended(default: route('dashboard', absolute: false), navigate: true);
    }

    /**
     * Send an email verification notification to the user.
     */
    public function sendVerification(): void
    {
        if (Auth::user()->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false), navigate: true);

            return;
        }

        // SECURITY: 3 resend requests / 1 minute per user. Prevents an
        // authed account from spamming the mailer (Hostinger quotas).
        // See docs/AUTH_HARDENING.md.
        $throttleKey = 'verification-send|'.Auth::id();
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

        Auth::user()->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }

    /**
     * Log the current user out of the application.
     */
    public function logout(Logout $logout): void
    {
        $logout();

        $this->redirect('/', navigate: true);
    }
}; ?>

{{-- wire:poll fires checkVerified every 3s. The moment the DB row for
     this user flips email_verified_at (which the signed-URL click on
     any device sets), the poll handler bounces this browser onward
     without the user having to refresh. --}}
<div wire:poll.3s="checkVerified">
    <div class="text-center mb-6">
        <x-eyebrow color="green" class="mb-2">Verify</x-eyebrow>
        <h2 class="text-card-lg text-text">Check your inbox.</h2>
    </div>

    <div class="mb-4 text-body text-text-mid leading-normal">
        {{ __('Thanks for signing up! Before getting started, could you verify your email address by clicking on the link we just emailed to you? If you didn\'t receive the email, we will gladly send you another.') }}
    </div>

    <div class="mb-4 text-meta text-text-dim flex items-center gap-2">
        <span class="inline-block w-1.5 h-1.5 rounded-full bg-green animate-pulse"></span>
        <span>Waiting for you to click the link — this page updates automatically.</span>
    </div>

    @if (session('status') == 'verification-link-sent')
        <div class="mb-4 text-meta text-green" role="status">
            {{ __('A new verification link has been sent to the email address you provided during registration.') }}
        </div>
    @endif

    <div class="mt-6 flex items-center justify-between gap-3">
        <x-primary-button wire:click="sendVerification">
            {{ __('Resend Verification Email') }}
        </x-primary-button>

        <button wire:click="logout" type="button"
                class="text-meta text-text-mid hover:text-text underline decoration-border-soft underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded">
            {{ __('Log Out') }}
        </button>
    </div>
</div>
