<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminUserSeeder extends Seeder
{
    /**
     * Seed the administrator account if it does not exist yet.
     *
     * An existing admin is never touched: re-running db:seed must not
     * silently replace a working password. Use `php artisan admin:password`
     * to change it.
     */
    public function run(): void
    {
        $name = env('ADMIN_NAME', 'Admin');
        $email = env('ADMIN_EMAIL', 'office@premiersky.ro');

        if (User::where('email', $email)->exists()) {
            $this->command->info("Admin user {$email} already exists; left unchanged.");
            $this->command->line('  Change its password with: php artisan admin:password');

            return;
        }

        $password = Str::password(20);

        User::forceCreate([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'email_verified_at' => now(),
        ]);

        $this->command->newLine();
        $this->command->info('Admin user created:');
        $this->command->line("  Email:    {$email}");
        $this->command->line("  Password: {$password}");
        $this->command->newLine();
        $this->command->warn('Store this password securely — it will not be shown again.');
        $this->command->warn('Or set your own right away with: php artisan admin:password');
    }
}
