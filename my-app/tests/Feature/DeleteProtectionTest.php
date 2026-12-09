<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Contract;
use App\Models\QuoteOffer;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Services\QuoteEmailSearcher;
use App\Services\TripCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Signed contracts, and quotes whose contract is signed, can never be
 * deleted; a quote with an unsigned contract can, leaving the contract.
 */
class DeleteProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());

        $mock = Mockery::mock(QuoteEmailSearcher::class);
        $mock->shouldNotReceive('search');
        $this->app->instance(QuoteEmailSearcher::class, $mock);

        $codes = ['K7QX', 'M2PB', 'R9TW'];
        $this->app->instance(TripCode::class, new TripCode(function () use (&$codes) {
            return array_shift($codes) ?? throw new RuntimeException('out of codes');
        }));
    }

    /** A quote and a contract on the same trip, signed or not. */
    private function quoteWithContract(bool $signed): array
    {
        $client = Client::create(['company_name' => 'Acme']);
        $quote = QuoteRequest::create(['avinode_trip_id' => 'TRIP'.random_int(100, 999), 'client_id' => $client->id]);
        QuoteOffer::create([
            'quote_request_id' => $quote->id, 'operator_name' => 'X', 'aircraft_type' => 'Challenger 605',
            'offered_price' => 1000, 'offered_currency' => 'EUR', 'raw_email_body' => '',
        ]);
        $contract = (new Contract)->forceFill(['trip_id' => $quote->trip_id])->fill([
            'client_id' => $client->id, 'price' => 1000, 'currency' => 'EUR', 'vat_percentage' => 0, 'status' => 'draft',
        ]);
        $contract->save();

        if ($signed) {
            $contract->forceFill(['signed_at' => now(), 'signature_status' => 'signed'])->save();
        }

        return [$quote, $contract];
    }

    public function test_a_quote_with_a_signed_contract_cannot_be_deleted(): void
    {
        [$quote, $contract] = $this->quoteWithContract(signed: true);

        $this->from(route('quotes.index'))
            ->delete(route('quote-requests.destroy', $quote))
            ->assertRedirect(route('quotes.index'))
            ->assertSessionHas('error', "K7QX-Q1 has a signed contract and can't be deleted.");

        $this->assertDatabaseHas('quote_requests', ['id' => $quote->id]);
        $this->assertSame(1, QuoteOffer::where('quote_request_id', $quote->id)->count());
        $this->assertDatabaseHas('contracts', ['id' => $contract->id]);
    }

    public function test_every_quote_of_a_trip_with_a_signed_contract_is_protected(): void
    {
        [$quote] = $this->quoteWithContract(signed: true);
        $revision = QuoteRequest::create(['avinode_trip_id' => $quote->avinode_trip_id]);

        $this->assertSame('K7QX-Q2', $revision->reference);
        $this->delete(route('quote-requests.destroy', $revision))->assertSessionHas('error');
        $this->assertDatabaseHas('quote_requests', ['id' => $revision->id]);
    }

    public function test_a_signed_contract_cannot_be_deleted(): void
    {
        [, $contract] = $this->quoteWithContract(signed: true);

        $this->delete(route('contracts.destroy', $contract))
            ->assertRedirect(route('contracts.index'))
            ->assertSessionHas('error', "K7QX-C is signed and can't be deleted.");

        $this->assertDatabaseHas('contracts', ['id' => $contract->id]);
    }

    public function test_a_quote_with_an_unsigned_contract_can_be_deleted_and_the_contract_stays(): void
    {
        [$quote, $contract] = $this->quoteWithContract(signed: false);
        $before = $contract->fresh()->getRawOriginal();

        $this->delete(route('quote-requests.destroy', $quote))->assertSessionHas('success');

        $this->assertDatabaseMissing('quote_requests', ['id' => $quote->id]);
        $this->assertEquals($before, $contract->fresh()->getRawOriginal());
        $this->assertSame('K7QX-C', $contract->fresh()->reference);
        $this->assertDatabaseHas('trips', ['id' => $contract->trip_id, 'code' => 'K7QX']);
    }

    public function test_an_unsigned_contract_and_a_plain_quote_can_still_be_deleted(): void
    {
        [, $contract] = $this->quoteWithContract(signed: false);
        $plain = QuoteRequest::create(['avinode_trip_id' => null, 'reference_label' => 'MANUAL-1']);

        $this->delete(route('contracts.destroy', $contract))->assertSessionHas('success');
        $this->delete(route('quote-requests.destroy', $plain))->assertSessionHas('success');

        $this->assertDatabaseMissing('contracts', ['id' => $contract->id]);
        $this->assertDatabaseMissing('quote_requests', ['id' => $plain->id]);
    }

    public function test_the_lists_tell_the_page_what_can_be_deleted(): void
    {
        [$signedQuote] = $this->quoteWithContract(signed: true);
        [$openQuote] = $this->quoteWithContract(signed: false);
        $this->travel(1)->minutes();
        $plain = QuoteRequest::create(['avinode_trip_id' => null, 'reference_label' => 'MANUAL-1']);

        $rows = collect($this->get(route('quotes.index'))->viewData('page')['props']['quotes']['data'])->keyBy('id');

        $this->assertTrue($rows[$signedQuote->id]['has_signed_contract']);
        $this->assertFalse($rows[$openQuote->id]['has_signed_contract']);
        $this->assertSame(['M2PB-C'], $rows[$openQuote->id]['contract_references']);
        $this->assertFalse($rows[$plain->id]['has_signed_contract']);
        $this->assertSame([], $rows[$plain->id]['contract_references']);

        $contracts = collect($this->get(route('contracts.index'))->viewData('page')['props']['contracts']['data'])->keyBy('reference');
        $this->assertFalse($contracts['K7QX-C']['can_delete']);
        $this->assertTrue($contracts['M2PB-C']['can_delete']);
    }
}
