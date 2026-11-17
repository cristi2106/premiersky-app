<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Re-check of the "correct password fails first, then any password works"
 * report. The core fix lives in routes/auth.php + AuthenticatedSessionController;
 * these tests pin the behaviour from every starting state we can think of.
 */
class LoginHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'CorrectHorse#2026';

    private function user(): User
    {
        return User::factory()->create([
            'email' => 'office@premiersky.test',
            'password' => bcrypt(self::PASSWORD),
        ]);
    }

    private function wrongAttempt(User $user, int $i): void
    {
        // Each wrong attempt comes from a different IP so the 5-attempt
        // rate limiter never kicks in -- we want to see auth itself refuse.
        $this->withServerVariables(['REMOTE_ADDR' => "10.0.1.{$i}"])
            ->post('/login', ['email' => $user->email, 'password' => "nope-{$i}"])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_wrong_password_fails_ten_times_in_a_row_from_a_fresh_session(): void
    {
        $user = $this->user();

        for ($i = 1; $i <= 10; $i++) {
            $this->wrongAttempt($user, $i);
        }
    }

    public function test_wrong_password_fails_every_time_after_a_successful_login(): void
    {
        $user = $this->user();

        for ($i = 1; $i <= 10; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD]);
            $this->assertAuthenticatedAs($user);

            // Submitting a bad password while signed in must sign you OUT.
            $this->wrongAttempt($user, $i);
            $this->get('/dashboard')->assertRedirect(route('login'));
        }
    }

    public function test_wrong_password_fails_after_the_session_was_flushed(): void
    {
        $user = $this->user();
        $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD]);
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        for ($i = 1; $i <= 10; $i++) {
            $this->wrongAttempt($user, $i);
        }
    }

    public function test_rate_limit_still_locks_out_after_five_wrong_attempts(): void
    {
        $user = $this->user();
        RateLimiter::clear(strtolower($user->email).'|127.0.0.1');

        for ($i = 1; $i <= 5; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'bad']);
        }

        // Even the CORRECT password is refused while locked out.
        $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_expired_csrf_token_on_login_returns_to_the_login_page_with_a_message(): void
    {
        $user = $this->user();

        // Turn the real CSRF check back on (it is skipped under PHPUnit).
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        $this->post('/login', [
            '_token' => 'stale-token-from-an-old-page',
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Your session expired. Please sign in again.');

        $this->assertGuest();
    }
}
