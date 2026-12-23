<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * The way back in for an admin who has lost both their phone and their recovery codes.
 *
 * A console command rather than a button, for the same reason is_admin is a column nobody can post
 * to: whoever can run this already has the server, and nothing a browser can send should be able to
 * switch a second factor off. The next admin sign-in is sent straight to setup.
 */
class ResetAdminTwoFactor extends Command
{
    protected $signature = 'admin:reset-two-factor {email : The admin account to reset}';

    protected $description = 'Remove an admin\'s two-factor secret and recovery codes, so they set it up again at next sign-in';

    public function handle(): int
    {
        $user = User::query()->where('email', $this->argument('email'))->where('is_admin', true)->first();

        if (! $user) {
            $this->error('No admin with that email address.');

            return self::FAILURE;
        }

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();

        $this->info('Two-factor removed. They will be asked to set it up again.');

        return self::SUCCESS;
    }
}
