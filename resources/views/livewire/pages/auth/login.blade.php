<?php

use App\Livewire\Forms\LoginForm;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public LoginForm $form;

    /**
     * Handle an incoming authentication request.
     */
    public function login(): void
    {
        $this->validate();

        $this->form->authenticate();

        Session::regenerate();

        $this->redirectIntended(default: route('dashboard', absolute: false), navigate: true);
    }
}; ?>

<div>
    <div class="text-center mb-6">
        <x-eyebrow color="green" class="mb-2">Log in</x-eyebrow>
        <h2 class="text-card-lg text-text">Enter the board.</h2>
    </div>

    <!-- Session Status -->
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form wire:submit="login" class="space-y-5">
        <!-- Email Address -->
        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input wire:model="form.email" id="email" type="email" name="email" required autofocus autocomplete="username" />
            <x-input-error :messages="$errors->get('form.email')" class="mt-2" />
        </div>

        <!-- Password -->
        <div>
            <x-input-label for="password" :value="__('Password')" />
            <x-text-input wire:model="form.password" id="password"
                          type="password"
                          name="password"
                          required autocomplete="current-password" />
            <x-input-error :messages="$errors->get('form.password')" class="mt-2" />
        </div>

        <!-- Remember Me -->
        <div>
            <label for="remember" class="inline-flex items-center gap-2 cursor-pointer">
                <input wire:model="form.remember" id="remember" type="checkbox"
                       class="rounded border-border-soft bg-slate-mid text-green focus:ring-green focus:ring-offset-slate"
                       name="remember">
                <span class="text-meta text-text-mid">{{ __('Remember me') }}</span>
            </label>
        </div>

        <div class="pt-2 space-y-3">
            <x-primary-button class="w-full">
                {{ __('Log in') }}
            </x-primary-button>

            @if (Route::has('password.request'))
                <div class="text-center">
                    <a class="text-meta text-text-mid hover:text-text underline decoration-border-soft underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded"
                       href="{{ route('password.request') }}" wire:navigate>
                        {{ __('Forgot your password?') }}
                    </a>
                </div>
            @endif

            @if (Route::has('register') && ! config('scoutedge.invite_required'))
                <div class="text-center pt-3 border-t border-border-soft">
                    <span class="text-meta text-text-mid">Don't have an account?</span>
                    <a class="text-meta text-green hover:text-white underline decoration-green/40 underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded ml-1"
                       href="{{ route('register') }}" wire:navigate>
                        Sign up
                    </a>
                </div>
            @else
                <div class="text-center pt-3 border-t border-border-soft">
                    <span class="text-meta text-text-mid">Registration is invite-only right now.</span>
                </div>
            @endif
        </div>
    </form>
</div>
