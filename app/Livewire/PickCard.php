<?php

namespace App\Livewire;

use App\Dtos\PickCardDto;
use App\Services\PickCardService;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * PickCard — the daily subscriber landing surface.
 *
 * Route gate: ['auth', 'subscriber.active']. Middleware asserts role +
 * active/trialing subscription; the mount() check is defense-in-depth
 * against re-routing mistakes (mirrors FlagLog).
 *
 * The view NEVER receives Flag models directly — only PickCardDto — so
 * the paywall integrity boundary (THREAT-MODEL "Info disclosure —
 * cross-tenant") is enforced at the type layer, not just by discipline.
 */
#[Layout('layouts.subscriber')]
#[Title("Today's Pick · ScoutEdge")]
class PickCard extends Component
{
    public function mount(): void
    {
        $user = auth()->user();

        abort_unless(
            $user
                && $user->role === 'subscriber'
                && in_array($user->subscription_status, ['active', 'trialing'], true),
            403
        );
    }

    /**
     * @return array<int, PickCardDto>
     */
    #[Computed]
    public function picks(): array
    {
        return app(PickCardService::class)->todaysCard();
    }

    /**
     * "Monday · Sep 7" — human-friendly date in APP_TIMEZONE.
     */
    #[Computed]
    public function today(): string
    {
        return CarbonImmutable::now(config('scoutedge.timezone'))
            ->translatedFormat('l · M j');
    }

    public function render()
    {
        return view('livewire.pick-card');
    }
}
