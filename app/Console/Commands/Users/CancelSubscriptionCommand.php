<?php

namespace App\Console\Commands\Users;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * OWNER-MGMT.md — cancel a subscriber. Refuses owners.
 */
class CancelSubscriptionCommand extends Command
{
    protected $signature = 'users:cancel-subscription {email}';

    protected $description = "Set a subscriber user's subscription_status to 'cancelled'.";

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
        $user->forceFill(['subscription_status' => 'cancelled'])->save();

        $this->info("{$email}: subscription_status {$before} -> cancelled.");
        return self::SUCCESS;
    }
}
