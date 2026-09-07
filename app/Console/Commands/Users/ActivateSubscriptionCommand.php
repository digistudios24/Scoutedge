<?php

namespace App\Console\Commands\Users;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * OWNER-MGMT.md — activate a subscriber's paid state. Refuses owners.
 */
class ActivateSubscriptionCommand extends Command
{
    protected $signature = 'users:activate-subscription {email}';

    protected $description = "Set a subscriber user's subscription_status to 'active'.";

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->error("No user with email {$email}.");
            return self::FAILURE;
        }

        if ($user->role === 'owner') {
            $this->error("{$email} is an owner; owners don't carry subscriptions.");
            return self::FAILURE;
        }

        $before = $user->subscription_status;
        $user->forceFill([
            'subscription_status' => 'active',
            'subscription_started_at' => Carbon::now(),
        ])->save();

        $this->info("{$email}: subscription_status {$before} -> active.");
        return self::SUCCESS;
    }
}
