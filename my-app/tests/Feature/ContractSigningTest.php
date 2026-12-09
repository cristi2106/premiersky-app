<?php

namespace Tests\Feature;

use App\Models\AircraftSpeedReference;
use App\Models\Airport;
use App\Models\Client;
use App\Models\Contract;
use App\Services\TripCode;
use App\Models\ContractLeg;
use App\Models\ContractSignatureRequest;
use App\Models\User;
use App\Notifications\ContractSigned;
use App\Services\ContractSigningService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContractSigningTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Contract $contract;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('signing');
        Notification::fake();
        $this->withoutVite();

        $this->user = User::factory()->create();

        $otp = Airport::create([
            'name' => 'Henri Coandă International', 'icao_code' => 'LROP', 'iata_code' => 'OTP',
            'country' => 'Romania', 'latitude' => 44.57, 'longitude' => 26.08, 'timezone' => 'Europe/Bucharest',
        ]);
        $nce = Airport::create([
            'name' => 'Nice Côte d\'Azur', 'icao_code' => 'LFMN', 'iata_code' => 'NCE',
            'country' => 'France', 'latitude' => 43.66, 'longitude' => 7.21, 'timezone' => 'Europe/Paris',
        ]);
        $aircraft = AircraftSpeedReference::create(['type_name' => 'Embraer Praetor 600', 'cruise_speed_knots' => 450]);

        // A fixed Trip ID, so the contract is "K7QX-C" on every document.
        $this->app->instance(TripCode::class, new TripCode(fn () => 'K7QX'));

        $this->contract = Contract::create([
            'client_id' => Client::create(['company_name' => 'Acme Holdings', 'address' => '1 Main St'])->id,
            'aircraft_speed_reference_id' => $aircraft->id,
            'price' => 25000,
            'currency' => 'EUR',
            'vat_percentage' => 19,
        ]);
        ContractLeg::create([
            'contract_id' => $this->contract->id, 'leg_number' => 1,
            'departure_airport_id' => $otp->id, 'arrival_airport_id' => $nce->id,
            'flight_date' => '2026-12-20', 'departure_time' => '09:30', 'pax' => 4,
            'flight_duration_minutes' => 165, 'distance_nm' => 900, 'arrival_datetime' => '2026-12-20 11:15:00',
        ]);
    }

    /** @return array{0: ContractSignatureRequest, 1: string} */
    private function createLink(string $expiry = '168'): array
    {
        $response = $this->actingAs($this->user)
            ->post(route('contracts.signature-requests.store', $this->contract), ['expiry' => $expiry]);

        $response->assertRedirect(route('contracts.edit', $this->contract));
        $link = session('signing_link');
        $this->assertNotNull($link);
        $token = basename($link);

        auth()->logout();

        return [ContractSignatureRequest::latest('id')->first(), $token];
    }

    private function signaturePng(): string
    {
        $img = imagecreatetruecolor(400, 150);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        $ink = imagecolorallocate($img, 10, 20, 60);
        imagesetthickness($img, 4);
        imageline($img, 20, 120, 380, 30, $ink);
        imageline($img, 20, 30, 380, 120, $ink);
        ob_start();
        imagepng($img);

        return 'data:image/png;base64,'.base64_encode(ob_get_clean());
    }

    private function blankPng(): string
    {
        $img = imagecreatetruecolor(400, 150);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        ob_start();
        imagepng($img);

        return 'data:image/png;base64,'.base64_encode(ob_get_clean());
    }

    private function signPayload(array $overrides = []): array
    {
        return array_merge([
            'agree' => '1',
            'signer_name' => 'Jane Smith',
            'signature' => $this->signaturePng(),
        ], $overrides);
    }

    public function test_link_stores_only_a_hash_of_a_long_token(): void
    {
        [$request, $token] = $this->createLink();

        $this->assertSame(48, strlen($token));
        $this->assertSame(hash('sha256', $token), $request->token_hash);
        $this->assertDatabaseMissing('contract_signature_requests', ['token_hash' => $token]);
        $this->assertStringNotContainsString($token, json_encode($request->getAttributes()));
        $this->assertSame('sent', $this->contract->fresh()->signature_status);
        $this->assertTrue($request->expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));
        $this->assertSame(hash('sha256', $request->snapshot), $request->snapshot_hash);
    }

    public function test_snapshot_does_not_contain_operator_or_registration(): void
    {
        [$request] = $this->createLink();
        $snapshot = $request->snapshotData();

        $this->assertSame('Embraer Praetor 600', $snapshot['aircraft_type']);
        foreach (['operator', 'tail', 'registration', 'tail_id', 'operator_price'] as $key) {
            $this->assertStringNotContainsString('"'.$key.'"', $request->snapshot);
        }
    }

    public function test_public_page_renders_snapshot_marks_viewed_and_sets_security_headers(): void
    {
        [$request, $token] = $this->createLink();

        $response = $this->get(route('signing.show', $token));

        $response->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('noindex', false)
            ->assertSee('K7QX-C')
            ->assertSee('Acme Holdings')
            ->assertSee('OTP')
            ->assertSee('09:30')
            ->assertSee('29,750 EUR')
            ->assertSee('Embraer Praetor 600')
            ->assertSee('STANDARD TERMS AND CONDITIONS')
            ->assertSee('name="_token"', false);

        $this->assertSame('viewed', $request->fresh()->status);
        $this->assertSame('viewed', $this->contract->fresh()->signature_status);
        $first = $request->fresh()->first_viewed_at;

        $this->travel(5)->minutes();
        $this->get(route('signing.show', $token))->assertOk();
        $this->assertEquals($first, $request->fresh()->first_viewed_at);
        $this->assertSame(2, $request->fresh()->view_count);
    }

    public function test_page_shows_the_frozen_snapshot_not_later_data(): void
    {
        [, $token] = $this->createLink();

        // Change a related record directly (not via the contract form).
        $this->contract->client->update(['company_name' => 'Renamed Ltd']);

        $this->get(route('signing.show', $token))->assertSee('Acme Holdings')->assertDontSee('Renamed Ltd');
    }

    public function test_unknown_token_shows_friendly_page(): void
    {
        $this->get('/sign/'.str_repeat('a', 48))->assertNotFound()->assertSee('Link not found');
    }

    public function test_unsigned_pdf_downloads_via_token(): void
    {
        [, $token] = $this->createLink();

        $this->get(route('signing.pdf', $token))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename=Premier-Sky-Contract-K7QX-C.pdf')
            ->assertHeader('Access-Control-Expose-Headers', 'Content-Disposition');

        // Preview links ask for the PDF inline.
        $this->get(route('signing.pdf', ['token' => $token, 'view' => 1]))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'inline; filename=Premier-Sky-Contract-K7QX-C.pdf');
    }

    public function test_every_pdf_is_an_uncached_attachment_named_after_our_reference(): void
    {
        [, $token] = $this->createLink();
        $this->post(route('signing.sign', $token), $this->signPayload());

        $expected = 'attachment; filename=Premier-Sky-Contract-K7QX-C-signed.pdf';

        foreach ([
            $this->get(route('signing.signed-pdf', $token)),
            $this->actingAs($this->user)->get(route('contracts.signed-pdf', $this->contract)),
            $this->actingAs($this->user)->get(route('contracts.pdf', $this->contract)),
        ] as $response) {
            $response->assertOk()->assertHeader('Content-Disposition', $expected);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
    }

    public function test_pdf_file_names_never_carry_anything_but_the_reference(): void
    {
        $this->assertSame('Premier-Sky-Contract-PS-2026-014-signed.pdf', \App\Support\PdfResponse::filename('Contract', 'PS 2026/014', signed: true));
        $this->assertSame('Premier-Sky-Quote-11-2026-Q01.pdf', \App\Support\PdfResponse::filename('Quote', '11-2026/Q01'));
    }

    public function test_full_signing_flow(): void
    {
        [$request, $token] = $this->createLink();
        $this->get(route('signing.show', $token));

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withHeader('User-Agent', 'Mozilla/5.0 (iPhone)')
            ->post(route('signing.sign', $token), $this->signPayload())
            ->assertRedirect(route('signing.show', $token));

        $request->refresh();
        $contract = $this->contract->fresh();

        $this->assertSame('signed', $request->status);
        $this->assertSame('Jane Smith', $request->signer_name);
        $this->assertSame('203.0.113.9', $request->signer_ip);
        $this->assertSame('Mozilla/5.0 (iPhone)', $request->signer_user_agent);
        $this->assertNotNull($request->signed_at);
        Storage::disk('signing')->assertExists($request->signature_path);
        Storage::disk('signing')->assertExists($request->signed_pdf_path);
        $this->assertSame(hash('sha256', Storage::disk('signing')->get($request->signed_pdf_path)), $request->signed_pdf_hash);
        $this->assertStringStartsWith('%PDF', Storage::disk('signing')->get($request->signed_pdf_path));

        $this->assertSame('signed', $contract->signature_status);
        $this->assertSame('confirmed', $contract->status);
        $this->assertTrue($contract->isLocked());

        $audit = app(ContractSigningService::class)->auditLine($request);
        $this->assertStringContainsString('Signed electronically by Jane Smith', $audit);
        $this->assertStringContainsString('IP 203.0.113.9', $audit);
        $this->assertStringContainsString($request->snapshot_hash, $audit);

        Notification::assertSentTo($this->user, ContractSigned::class);

        // Signed page + signed PDF via token.
        $this->get(route('signing.show', $token))->assertOk()->assertSee('This contract has been signed');
        $this->get(route('signing.signed-pdf', $token))->assertOk();
    }

    public function test_token_cannot_be_used_to_sign_twice(): void
    {
        [$request, $token] = $this->createLink();

        $this->post(route('signing.sign', $token), $this->signPayload());
        $this->post(route('signing.sign', $token), $this->signPayload(['signer_name' => 'Someone Else']))
            ->assertRedirect(route('signing.show', $token));

        $this->assertSame('Jane Smith', $request->fresh()->signer_name);
        $this->assertSame(1, ContractSignatureRequest::where('status', 'signed')->count());
    }

    public function test_signed_link_shows_only_the_signed_message_and_pdf_for_ten_minutes(): void
    {
        [, $token] = $this->createLink();
        $this->post(route('signing.sign', $token), $this->signPayload());

        $this->travel(9)->minutes();

        $this->get(route('signing.show', $token))
            ->assertOk()
            ->assertSee('This contract has been signed')
            // A plain download link (attachment response), not the share sheet.
            ->assertSee('<a class="sg-button sg-button-primary" href="'.route('signing.signed-pdf', $token).'" download>', false)
            ->assertSee('Download signed contract')
            // Nothing else about the contract.
            ->assertDontSee('K7QX-C')
            ->assertDontSee('Acme Holdings')
            ->assertDontSee('Jane Smith')
            ->assertDontSee('sign-form');

        $this->get(route('signing.signed-pdf', $token))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename=Premier-Sky-Contract-K7QX-C-signed.pdf');
        // The unsigned PDF is gone from the moment it is signed.
        $this->get(route('signing.pdf', $token))->assertNotFound();
    }

    public function test_signed_link_is_permanently_closed_after_the_window(): void
    {
        [$request, $token] = $this->createLink();
        $this->post(route('signing.sign', $token), $this->signPayload());

        $this->travel(10)->minutes();
        $this->travel(1)->seconds();

        $this->get(route('signing.show', $token))
            ->assertOk()
            ->assertSee('This link is no longer active')
            ->assertSee('Please contact Premier Sky')
            ->assertSee('office@premiersky.ro')
            ->assertSee('+40 721 974 756')
            ->assertSee('+40 765 020 533')
            ->assertDontSee('K7QX-C')
            ->assertDontSee('Acme Holdings')
            ->assertDontSee('Jane Smith')
            ->assertDontSee(route('signing.signed-pdf', $token), false);

        $pdf = $this->get(route('signing.signed-pdf', $token));
        $pdf->assertStatus(410)->assertSee('This link is no longer active');
        $this->assertStringNotContainsString('application/pdf', (string) $pdf->headers->get('Content-Type'));
        $this->get(route('signing.pdf', $token))->assertNotFound();

        // Still can't be signed again, and the admin side keeps its copy.
        $this->post(route('signing.sign', $token), $this->signPayload(['signer_name' => 'Someone Else']))
            ->assertRedirect(route('signing.show', $token));
        $this->assertSame('Jane Smith', $request->fresh()->signer_name);
        $this->actingAs($this->user)->get(route('contracts.signed-pdf', $this->contract))->assertOk();
    }

    public function test_signed_link_window_is_configurable(): void
    {
        config(['signing.signed_link_minutes' => 30]);
        [, $token] = $this->createLink();
        $this->post(route('signing.sign', $token), $this->signPayload());

        $this->travel(20)->minutes();
        $this->get(route('signing.show', $token))->assertSee('This contract has been signed');

        $this->travel(11)->minutes();
        $this->get(route('signing.show', $token))->assertSee('This link is no longer active');
    }

    public function test_signing_requires_agreement_name_and_real_signature(): void
    {
        [$request, $token] = $this->createLink();

        $this->post(route('signing.sign', $token), $this->signPayload(['agree' => null]))->assertSessionHasErrors('agree');
        $this->post(route('signing.sign', $token), $this->signPayload(['signer_name' => '']))->assertSessionHasErrors('signer_name');
        $this->post(route('signing.sign', $token), $this->signPayload(['signature' => $this->blankPng()]))->assertSessionHasErrors('signature');
        $this->post(route('signing.sign', $token), $this->signPayload(['signature' => 'data:image/png;base64,'.base64_encode('<svg/>')]))->assertSessionHasErrors('signature');

        $this->assertNotSame('signed', $request->fresh()->status);
    }

    public function test_expired_link_cannot_sign(): void
    {
        [$request, $token] = $this->createLink('24');

        $this->travel(25)->hours();

        $this->get(route('signing.show', $token))->assertOk()->assertSee('This link has expired');
        $this->post(route('signing.sign', $token), $this->signPayload());

        $this->assertSame('expired', $request->fresh()->status);
        $this->assertSame('expired', $this->contract->fresh()->signature_status);
        $this->get(route('signing.pdf', $token))->assertNotFound();
    }

    public function test_cancelled_link_cannot_sign(): void
    {
        [$request, $token] = $this->createLink();

        $this->actingAs($this->user)
            ->delete(route('contracts.signature-requests.cancel', $this->contract))
            ->assertRedirect();
        auth()->logout();

        $this->get(route('signing.show', $token))->assertSee('This link is no longer valid');
        $this->post(route('signing.sign', $token), $this->signPayload());
        $this->assertSame('cancelled', $request->fresh()->status);
        $this->assertSame('cancelled', $this->contract->fresh()->signature_status);
    }

    public function test_new_link_supersedes_old_one(): void
    {
        [$old, $oldToken] = $this->createLink();
        [$new] = $this->createLink();

        $this->assertSame('cancelled', $old->fresh()->status);
        $this->assertSame('superseded', $old->fresh()->cancel_reason);
        $this->assertSame('sent', $new->fresh()->status);
        $this->get(route('signing.show', $oldToken))->assertSee('This link is no longer valid');
    }

    public function test_editing_contract_cancels_active_link_and_warns(): void
    {
        [$request] = $this->createLink();
        $leg = $this->contract->legs()->first();

        $this->actingAs($this->user)
            ->put(route('contracts.update', $this->contract), [
                'client_id' => $this->contract->client_id,
                'aircraft_speed_reference_id' => $this->contract->aircraft_speed_reference_id,
                'price' => 26000,
                'currency' => 'EUR',
                'vat_percentage' => 19,
                'legs' => [[
                    'departure_airport_id' => $leg->departure_airport_id,
                    'arrival_airport_id' => $leg->arrival_airport_id,
                    'flight_date' => '2026-12-20',
                    'departure_time' => '09:30',
                    'pax' => 4,
                ]],
            ])
            ->assertRedirect(route('contracts.edit', $this->contract))
            ->assertSessionHas('error');

        $this->assertSame('cancelled', $request->fresh()->status);
        $this->assertSame('contract_edited', $request->fresh()->cancel_reason);
    }

    public function test_signed_contract_is_locked(): void
    {
        [, $token] = $this->createLink();
        $this->post(route('signing.sign', $token), $this->signPayload());

        $this->actingAs($this->user);
        $this->put(route('contracts.update', $this->contract), [])->assertForbidden();
        $this->post(route('contracts.signature-requests.store', $this->contract), ['expiry' => '24'])->assertForbidden();
        $this->delete(route('contracts.destroy', $this->contract));
        $this->assertModelExists($this->contract);

        $this->get(route('contracts.signed-pdf', $this->contract))->assertOk();
        $this->get(route('contracts.signature-image', $this->contract))->assertOk();
        $this->get(route('contracts.pdf', $this->contract))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_guests_cannot_reach_admin_signing_files(): void
    {
        [, $token] = $this->createLink();
        $this->post(route('signing.sign', $token), $this->signPayload());

        $this->get(route('contracts.signed-pdf', $this->contract))->assertRedirect(route('login'));
        $this->get(route('contracts.signature-image', $this->contract))->assertRedirect(route('login'));
        $this->post(route('contracts.signature-requests.store', $this->contract), ['expiry' => '24'])->assertRedirect(route('login'));
    }

    public function test_custom_expiry_is_bounded(): void
    {
        $this->actingAs($this->user)
            ->post(route('contracts.signature-requests.store', $this->contract), [
                'expiry' => 'custom',
                'expires_at' => now()->addDays(200)->toIso8601String(),
            ])
            ->assertSessionHasErrors('expires_at');

        $this->actingAs($this->user)
            ->post(route('contracts.signature-requests.store', $this->contract), [
                'expiry' => 'custom',
                'expires_at' => CarbonImmutable::now()->addDays(3)->toIso8601String(),
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue(ContractSignatureRequest::first()->expires_at->between(now()->addDays(3)->subMinute(), now()->addDays(3)->addMinute()));
    }

    public function test_submit_is_rate_limited(): void
    {
        [, $token] = $this->createLink();
        RateLimiter::clear('signing-submit');

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('signing.sign', $token), $this->signPayload(['agree' => null]));
        }

        $this->post(route('signing.sign', $token), $this->signPayload(['agree' => null]))
            ->assertStatus(429)
            ->assertSee('Please wait a moment');
    }

    public function test_signing_page_is_outside_the_admin_app(): void
    {
        [, $token] = $this->createLink();

        $response = $this->get(route('signing.show', $token));

        // No Inertia payload, no Ziggy route list, no admin user data.
        $response->assertDontSee('data-page', false)
            ->assertDontSee('Ziggy', false)
            ->assertDontSee($this->user->email);
    }
}
