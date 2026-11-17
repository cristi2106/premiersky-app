<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminPasswordCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_changes_the_password_via_hidden_prompts(): void
    {
        $user = User::factory()->create(['email' => 'office@premiersky.ro']);

        $this->artisan('admin:password')
            ->expectsQuestion('New password (min. 12 characters, hidden)', 'Brand-new-pass-2026')
            ->expectsQuestion('Repeat new password', 'Brand-new-pass-2026')
            ->expectsOutput('Password updated.')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('Brand-new-pass-2026', $user->fresh()->password));
    }

    public function test_it_rejects_mismatched_or_short_passwords(): void
    {
        $user = User::factory()->create(['email' => 'office@premiersky.ro']);
        $old = $user->password;

        $this->artisan('admin:password')
            ->expectsQuestion('New password (min. 12 characters, hidden)', 'Long-enough-pass-1')
            ->expectsQuestion('Repeat new password', 'Different-pass-12')
            ->expectsQuestion('New password (min. 12 characters, hidden)', 'short')
            ->expectsQuestion('Repeat new password', 'short')
            ->expectsQuestion('New password (min. 12 characters, hidden)', 'x')
            ->expectsQuestion('Repeat new password', 'y')
            ->assertFailed();

        $this->assertSame($old, $user->fresh()->password);
    }

    public function test_unknown_email_fails(): void
    {
        $this->artisan('admin:password', ['--email' => 'ghost@premiersky.ro'])->assertFailed();
    }

    public function test_seeder_never_overwrites_an_existing_admin_password(): void
    {
        $user = User::factory()->create(['email' => 'office@premiersky.ro']);
        $old = $user->password;

        $this->seed(AdminUserSeeder::class);

        $this->assertSame($old, $user->fresh()->password);
        $this->assertSame(1, User::count());
    }
}
