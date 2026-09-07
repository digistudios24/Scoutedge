<?php

namespace App\Console\Commands\Users;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * BR-010 / OWNER-MGMT.md — promote a user to `role='owner'`.
 *
 * Single-owner invariant: refuses if another owner exists unless
 * --allow-multiple-owners is passed. Prints before→after state.
 */
class MakeOwnerCommand extends Command
{
    protected $signature = 'users:make-owner
                            {email : Email of the user to promote to owner}
                            {--allow-multiple-owners : Bypass the single-owner invariant}';

    protected $description = 'Promote an existing user to role=owner (Phase 1 sole owner).';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->error("No user with email {$email}. Register the user first.");
            return self::FAILURE;
        }

        if ($user->role === 'owner') {
            $this->info("{$email} is already an owner. No change.");
            return self::SUCCESS;
        }

        $existingOwner = User::where('role', 'owner')
            ->where('id', '!=', $user->id)
            ->first();

        if ($existingOwner && ! $this->option('allow-multiple-owners')) {
            $this->error(
                "Refusing: another owner already exists ({$existingOwner->email}). "
                . 'Pass --allow-multiple-owners to override.'
            );
            return self::FAILURE;
        }

        $before = $user->role;
        $user->forceFill(['role' => 'owner'])->save();

        $this->info("{$email}: role {$before} -> owner. Done.");
        return self::SUCCESS;
    }
}
