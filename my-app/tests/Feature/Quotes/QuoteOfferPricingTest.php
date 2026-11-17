<?php

namespace Tests\Feature\Quotes;

use App\Models\QuoteOffer;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * operator_price is the operator's own figure and must never move when the
 * client Price (final_price) or the commission is edited.
 */
class QuoteOfferPricingTest extends TestCase
{
    use RefreshDatabase;

    private function offer(array $overrides = []): QuoteOffer
    {
        $this->actingAs(User::factory()->create());

        $quoteRequest = QuoteRequest::create([
            'avinode_trip_id' => null,
            'status' => 'offers_received',
            'reference_label' => 'MANUAL-TEST-01',
        ]);

        return QuoteOffer::create(array_merge([
            'quote_request_id' => $quoteRequest->id,
            'operator_name' => 'Test Air',
            'aircraft_type' => 'Citation X',
            'aircraft_registration' => 'N123AB',
            'offered_price' => 39000,
            'operator_price' => 39000,
            'offered_currency' => 'EUR',
            'raw_email_body' => '',
            'source' => 'email',
        ], $overrides));
    }

    public function test_fixed_commission_adds_to_operator_price_and_leaves_it_alone(): void
    {
        $offer = $this->offer();

        $this->patchJson(route('quote-offers.update', $offer), [
            'commission_type' => 'fixed',
            'commission_value' => 1500,
        ])->assertOk();

        $offer->refresh();
        $this->assertSame('39000.00', $offer->operator_price);
        $this->assertSame('39000.00', $offer->offered_price);
        $this->assertSame('40500.00', $offer->final_price);
    }

    public function test_percentage_commission_is_applied_to_operator_price(): void
    {
        $offer = $this->offer();

        $this->patchJson(route('quote-offers.update', $offer), [
            'commission_type' => 'percentage',
            'commission_value' => 10,
        ])->assertOk();

        $this->assertSame('42900.00', $offer->refresh()->final_price);
        $this->assertSame('39000.00', $offer->operator_price);
    }

    public function test_a_typed_price_is_stored_exactly_and_operator_price_is_untouched(): void
    {
        $offer = $this->offer();

        // The card derived 5.13% from a typed 41,000 — recalculating from
        // that rounded percentage would give 41,000.70, so the server must
        // keep the typed figure.
        $this->patchJson(route('quote-offers.update', $offer), [
            'commission_type' => 'percentage',
            'commission_value' => 5.13,
            'final_price' => 41000,
        ])->assertOk();

        $offer->refresh();
        $this->assertSame('41000.00', $offer->final_price);
        $this->assertSame('5.13', $offer->commission_value);
        $this->assertSame('39000.00', $offer->operator_price);
    }

    public function test_price_below_operator_price_is_allowed_as_negative_commission(): void
    {
        $offer = $this->offer();

        $this->patchJson(route('quote-offers.update', $offer), [
            'commission_type' => 'fixed',
            'commission_value' => -1000,
            'final_price' => 38000,
        ])->assertOk();

        $offer->refresh();
        $this->assertSame('-1000.00', $offer->commission_value);
        $this->assertSame('38000.00', $offer->final_price);
    }

    public function test_removing_commission_returns_final_price_to_operator_price(): void
    {
        $offer = $this->offer(['commission_type' => 'fixed', 'commission_value' => 1500, 'final_price' => 40500]);

        $this->patchJson(route('quote-offers.update', $offer), [
            'commission_type' => null,
            'commission_value' => null,
        ])->assertOk();

        $this->assertSame('39000.00', $offer->refresh()->final_price);
    }

    public function test_each_offer_is_calculated_from_its_own_operator_price(): void
    {
        $a = $this->offer();
        $b = QuoteOffer::create([
            'quote_request_id' => $a->quote_request_id,
            'operator_name' => 'Other Air',
            'aircraft_type' => 'Phenom 300',
            'offered_price' => 20000,
            'operator_price' => 20000,
            'offered_currency' => 'EUR',
            'raw_email_body' => '',
            'source' => 'email',
        ]);

        foreach ([$a, $b] as $offer) {
            $this->patchJson(route('quote-offers.update', $offer), [
                'commission_type' => 'percentage',
                'commission_value' => 10,
            ])->assertOk();
        }

        $this->assertSame('42900.00', $a->refresh()->final_price);
        $this->assertSame('22000.00', $b->refresh()->final_price);
    }

    public function test_operator_price_can_be_set_on_an_unpriced_manual_offer(): void
    {
        $offer = $this->offer(['offered_price' => null, 'operator_price' => null, 'offered_currency' => null, 'source' => 'manual']);

        $this->patchJson(route('quote-offers.update', $offer), ['operator_price' => 25000])->assertOk();

        $offer->refresh();
        $this->assertSame('25000.00', $offer->operator_price);
        $this->assertSame('25000.00', $offer->offered_price);
        $this->assertSame('25000.00', $offer->final_price);
    }
}
