<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laragear\WebAuthn\Models\WebAuthnCredential;
use Tests\TestCase;

/**
 * Face ID / passkey login and management.
 *
 * The login tests run a *real* WebAuthn assertion: an EC P-256 key pair plays
 * the part of the iPhone's Secure Enclave, and every byte the server checks
 * (rpId hash, flags, challenge, origin, ECDSA signature) is genuinely
 * produced -- nothing in the verification pipeline is mocked.
 */
class PasskeyTest extends TestCase
{
    use RefreshDatabase;

    private const RP_ID = 'app.premiersky.test';

    private const PASSWORD = 'CorrectHorse#2026';

    private \OpenSSLAsymmetricKey $privateKey;

    protected function setUp(): void
    {
        parent::setUp();
        config(['webauthn.relying_party.id' => self::RP_ID, 'webauthn.origins' => null]);
    }

    private function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function user(): User
    {
        return User::factory()->create([
            'email' => 'office@premiersky.test',
            'password' => bcrypt(self::PASSWORD),
        ]);
    }

    /** Registers a passkey for $user directly in the DB; returns [credentialId, userHandle]. */
    private function passkeyFor(User $user, string $alias = 'iPhone', bool $enabled = true): array
    {
        $this->privateKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        $pem = openssl_pkey_get_details($this->privateKey)['key'];

        $id = $this->b64url(random_bytes(32));
        $handle = (string) Str::uuid();

        WebAuthnCredential::forceCreate([
            'id' => $id,
            'authenticatable_type' => $user->getMorphClass(),
            'authenticatable_id' => $user->getKey(),
            'user_id' => $handle,
            'alias' => $alias,
            'counter' => 0, // Apple passkeys always report 0
            'rp_id' => self::RP_ID,
            'origin' => 'https://'.self::RP_ID,
            'public_key' => $pem,
            'attestation_format' => 'none',
            'disabled_at' => $enabled ? null : now(),
        ]);

        return [$id, $handle];
    }

    /** Signs the server's challenge exactly as an authenticator would. */
    private function assertion(string $credentialId, string $handle, string $challenge, string $origin = 'https://'.self::RP_ID, int $flags = 0x05): array
    {
        $clientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $challenge,
            'origin' => $origin,
            'crossOrigin' => false,
        ]);

        // rpIdHash(32) | flags(1: UP=0x01, UV=0x04) | signCount(4)
        $authData = hash('sha256', self::RP_ID, true).chr($flags).pack('N', 0);

        openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->privateKey, OPENSSL_ALGO_SHA256);

        return [
            'id' => $credentialId,
            'rawId' => $credentialId,
            'type' => 'public-key',
            'response' => [
                'authenticatorData' => $this->b64url($authData),
                'clientDataJSON' => $this->b64url($clientData),
                'signature' => $this->b64url($signature),
                'userHandle' => $handle,
            ],
        ];
    }

    private function challenge(): string
    {
        $options = $this->postJson('/webauthn/login/options')->assertOk();

        // secureLogin(): Face ID / Touch ID must actually verify the user.
        $this->assertSame('required', $options->json('userVerification'));
        // Usernameless: no credential list is leaked to an anonymous caller.
        $this->assertEmpty($options->json('allowCredentials') ?? []);

        return $options->json('challenge');
    }

    // ---- Login --------------------------------------------------------

    public function test_face_id_login_with_a_valid_signed_assertion(): void
    {
        $user = $this->user();
        [$id, $handle] = $this->passkeyFor($user);

        $this->postJson('/webauthn/login', $this->assertion($id, $handle, $this->challenge()))
            ->assertOk()
            ->assertJsonPath('redirect', fn ($url) => str_ends_with($url, '/dashboard'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_assertion_signed_by_a_different_key_is_rejected(): void
    {
        $user = $this->user();
        [$id, $handle] = $this->passkeyFor($user);
        $challenge = $this->challenge();

        // An attacker's key, not the one stored for this credential.
        $this->privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

        $this->postJson('/webauthn/login', $this->assertion($id, $handle, $challenge))->assertStatus(422);
        $this->assertGuest();
    }

    public function test_replayed_assertion_is_rejected(): void
    {
        $user = $this->user();
        [$id, $handle] = $this->passkeyFor($user);
        $payload = $this->assertion($id, $handle, $this->challenge());

        $this->postJson('/webauthn/login', $payload)->assertOk();
        $this->post('/logout');

        // Same signed payload again: the one-time challenge is gone.
        $this->postJson('/webauthn/login', $payload)->assertStatus(422);
        $this->assertGuest();
    }

    public function test_assertion_from_another_website_is_rejected(): void
    {
        $user = $this->user();
        [$id, $handle] = $this->passkeyFor($user);

        $this->postJson('/webauthn/login', $this->assertion($id, $handle, $this->challenge(), 'https://evil.example'))
            ->assertStatus(422);
        $this->assertGuest();
    }

    public function test_assertion_without_face_id_verification_is_rejected(): void
    {
        $user = $this->user();
        [$id, $handle] = $this->passkeyFor($user);

        // flags 0x01 = user present (tap) but NOT verified (no Face ID).
        $this->postJson('/webauthn/login', $this->assertion($id, $handle, $this->challenge(), flags: 0x01))
            ->assertStatus(422);
        $this->assertGuest();
    }

    public function test_removed_passkey_can_no_longer_log_in(): void
    {
        $user = $this->user();
        [$id, $handle] = $this->passkeyFor($user);
        WebAuthnCredential::whereKey($id)->delete();

        $this->postJson('/webauthn/login', $this->assertion($id, $handle, $this->challenge()))
            ->assertStatus(422);
        $this->assertGuest();
    }

    public function test_face_id_login_is_rate_limited(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/webauthn/login/options')->assertOk();
        }

        $this->postJson('/webauthn/login/options')->assertStatus(429);
    }

    public function test_password_login_still_works_and_wrong_password_still_fails(): void
    {
        $user = $this->user();
        $this->passkeyFor($user);

        $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    public function test_password_form_cannot_smuggle_passkey_fields(): void
    {
        $user = $this->user();
        [$id] = $this->passkeyFor($user);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong',
            'id' => $id,
            'rawId' => $id,
            'type' => 'public-key',
            'response' => ['signature' => 'x'],
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    // ---- Managing devices ------------------------------------------------

    public function test_adding_a_device_requires_login(): void
    {
        $this->postJson('/profile/passkeys/options')->assertUnauthorized();
        $this->postJson('/profile/passkeys/confirm-password', ['password' => 'x'])->assertUnauthorized();
    }

    public function test_adding_a_device_requires_a_recent_password_confirmation(): void
    {
        $user = $this->user();

        $this->actingAs($user)->postJson('/profile/passkeys/options')->assertStatus(423);

        $this->postJson('/profile/passkeys/confirm-password', ['password' => 'wrong'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
        $this->postJson('/profile/passkeys/options')->assertStatus(423);

        $this->postJson('/profile/passkeys/confirm-password', ['password' => self::PASSWORD])->assertOk();

        $options = $this->postJson('/profile/passkeys/options')->assertOk();
        $this->assertSame(self::RP_ID, $options->json('rp.id'));
        $this->assertSame('required', $options->json('authenticatorSelection.userVerification'));
        $this->assertSame('required', $options->json('authenticatorSelection.residentKey'));
    }

    public function test_profile_lists_only_my_devices_and_i_can_remove_one(): void
    {
        $me = $this->user();
        $other = User::factory()->create();
        [$mine] = $this->passkeyFor($me, 'iPhone');
        [$theirs] = $this->passkeyFor($other, 'Their Mac');

        $this->actingAs($me)->get('/profile')->assertInertia(fn ($page) => $page
            ->component('Profile/Edit')
            ->has('passkeys', 1)
            ->where('passkeys.0.alias', 'iPhone')
            ->where('passkeys.0.id', $mine)
        );

        // Cannot delete someone else's passkey.
        $this->delete('/profile/passkeys', ['id' => $theirs])->assertSessionHas('error');
        $this->assertDatabaseHas('webauthn_credentials', ['id' => $theirs]);

        $this->delete('/profile/passkeys', ['id' => $mine])->assertSessionHas('success');
        $this->assertDatabaseMissing('webauthn_credentials', ['id' => $mine]);
    }

    public function test_face_id_login_updates_last_used(): void
    {
        $user = $this->user();
        [$id, $handle] = $this->passkeyFor($user);
        $this->travel(2)->days();

        $this->postJson('/webauthn/login', $this->assertion($id, $handle, $this->challenge()))->assertOk();

        $this->assertTrue(WebAuthnCredential::find($id)->updated_at->isToday());
        $this->assertTrue(WebAuthnCredential::find($id)->created_at->lt(now()->subDay()));
    }
}
