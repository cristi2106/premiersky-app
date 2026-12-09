<?php

namespace Tests\Feature\Quotes;

use App\Models\QuoteOffer;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuoteOfferCateringTest extends TestCase
{
    use RefreshDatabase;

    private function offer(): QuoteOffer
    {
        $this->actingAs(User::factory()->create());

        $quoteRequest = QuoteRequest::create([
            'avinode_trip_id' => null,
            'status' => 'offers_received',
            'reference_label' => 'MANUAL-TEST-01',
        ]);

        return QuoteOffer::create([
            'quote_request_id' => $quoteRequest->id,
            'operator_name' => 'Test Air',
            'aircraft_type' => 'Citation X',
            'offered_price' => 39000,
            'operator_price' => 39000,
            'final_price' => 41000,
            'offered_currency' => 'EUR',
            'raw_email_body' => '',
            'source' => 'email',
        ]);
    }

    public function test_catering_defaults_to_not_chosen(): void
    {
        $offer = $this->offer();

        $this->assertNull($offer->fresh()->catering);
    }

    public function test_each_catering_choice_saves(): void
    {
        $offer = $this->offer();

        foreach (['included', 'not_included', 'snacks_drinks'] as $value) {
            $this->patchJson(route('quote-offers.update', $offer), ['catering' => $value])
                ->assertOk()
                ->assertJsonPath('offer.catering', $value);

            $this->assertSame($value, $offer->fresh()->catering);
        }
    }

    public function test_catering_can_be_cleared_and_rejects_unknown_values(): void
    {
        $offer = $this->offer();
        $offer->update(['catering' => 'included']);

        // Rejected by validation. (Web routes answer validation errors with a
        // redirect + session errors, not a JSON 422 -- see bootstrap/app.php.)
        $this->patchJson(route('quote-offers.update', $offer), ['catering' => 'champagne'])
            ->assertSessionHasErrors('catering');
        $this->assertSame('included', $offer->fresh()->catering);

        $this->patchJson(route('quote-offers.update', $offer), ['catering' => null])->assertOk();
        $this->assertNull($offer->fresh()->catering);
    }

    public function test_saving_catering_leaves_the_price_alone(): void
    {
        $offer = $this->offer();

        $this->patchJson(route('quote-offers.update', $offer), ['catering' => 'included'])->assertOk();

        $this->assertSame('41000.00', $offer->fresh()->final_price);
    }
}
