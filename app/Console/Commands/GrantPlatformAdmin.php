<?php

namespace App\Console\Commands;

use App\Constants\RolesConstants;
use App\Models\User;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Platform-admin checks now use the `admin` role instead of a hardcoded email address.
 * Run once per platform operator: php artisan app:grant-platform-admin you@example.com
 */
class GrantPlatformAdmin extends Command
{
    protected $signature = 'app:grant-platform-admin {email} {--revoke : Remove the admin role instead}';

    protected $description = 'Give (or remove) the platform-wide admin role for a user';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();
        if (!$user) {
            $this->error('No user with that email.');
            return self::FAILURE;
        }
        Role::findOrCreate(RolesConstants::ADMIN, 'web');
        if ($this->option('revoke')) {
            $user->removeRole(RolesConstants::ADMIN);
            $this->info("Removed admin from user #{$user->id}.");
        } else {
            $user->assignRole(RolesConstants::ADMIN);
            $this->info("User #{$user->id} is now a platform admin.");
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        return self::SUCCESS;
    }
}
