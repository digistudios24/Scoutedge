<?php

use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $email = '';

    /**
     * Send a password reset link to the provided email address.
     */
    public function sendPasswordResetLink(): void
    {
        // SECURITY: 3 requests / 1 minute per IP.
        // See docs/AUTH_HARDENING.md.
        $throttleKey = 'password-request|'.request()->ip();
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

        $this->validate([
            'email' => ['required', 'string', 'email'],
        ]);

        $status = Password::sendResetLink(
            $this->only('email')
        );

        if ($status != Password::RESET_LINK_SENT) {
            $this->addError('email', __($status));

            return;
        }

        $this->reset('email');

        session()->flash('status', __($status));
    }
}; ?>

<div>
    <div class="text-center mb-6">
        <x-eyebrow color="green" class="mb-2">Reset</x-eyebrow>
        <h2 class="text-card-lg text-text">Forgot your password.</h2>
    </div>

    <div class="mb-5 text-body text-text-mid leading-normal">
        {{ __('Forgot your password? No problem. Just let us know your email address and we will email you a password reset link that will allow you to choose a new one.') }}
    </div>

    <!-- Session Status -->
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form wire:submit="sendPasswordResetLink" class="space-y-5">
        <!-- Email Address -->
        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input wire:model="email" id="email" type="email" name="email" required autofocus />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <div class="pt-2 space-y-3">
            <x-primary-button class="w-full">
                {{ __('Email Password Reset Link') }}
            </x-primary-button>
            <div class="text-center">
                <a class="text-meta text-text-mid hover:text-text underline decoration-border-soft underline-offset-4"
                   href="{{ route('login') }}" wire:navigate>
                    {{ __('Back to log in') }}
                </a>
            </div>
        </div>
    </form>
</div>
