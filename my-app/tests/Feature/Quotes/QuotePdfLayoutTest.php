<?php

namespace Tests\Feature\Quotes;

use App\Models\Client;
use App\Models\QuoteOffer;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Quote PDF: repeating header (logo + QUOTE REF + GENERATED date), one-line
 * footer. The aircraft cards themselves: QuoteCardPdfTest.
 */
class QuotePdfLayoutTest extends TestCase
{
    use RefreshDatabase;

    private function render(array $offerOverrides = []): string
    {
        $quoteRequest = new QuoteRequest;
        $quoteRequest->quotation_reference = 'PS-Q-2026-0042';

        return view('quotes.pdf', [
            'quoteRequest' => $quoteRequest,
            'client' => new Client(['company_name' => 'Acme Aviation']),
            'itineraryLegs' => [[
                'date' => '20 Nov 2026', 'departure' => 'LROP', 'arrival' => 'LFMN',
                'departure_time' => '09:30', 'arrival_time' => '11:05', 'pax' => 6,
                'flight_duration_minutes' => null,
            ]],
            'showFlightTime' => false,
            'offers' => [array_merge([
                'total_price' => 39000.0, 'currency' => 'EUR', 'aircraft_type' => 'Citation XLS+',
                'category' => null, 'photos' => [], 'specs' => [], 'amenities' => [],
            ], $offerOverrides)],
        ])->render();
    }

    public function test_header_shows_ref_and_generated_date_once_in_local_time(): void
    {
        // 23:30 UTC on 16 Nov is already 17 Nov in Bucharest.
        Carbon::setTestNow(Carbon::parse('2026-11-16 23:30:00', 'UTC'));

        $html = $this->render();

        $this->assertStringContainsString('class="page-header"', $html);
        $this->assertSame(1, substr_count($html, 'PS-Q-2026-0042</span>'));
        $this->assertStringContainsString('<span>17 Nov 2026</span>', $html);
        $this->assertStringNotContainsString('16 Nov 2026', $html);
        // Old in-body copies are gone.
        $this->assertStringNotContainsString('Date Generated', $html);
        $this->assertStringNotContainsString('Quote Ref:', $html);
    }

    public function test_footer_is_the_single_contact_line(): void
    {
        $html = $this->render();

        $this->assertStringContainsString(
            'office@premiersky.ro &middot; +40721 974 756 &middot; +40765 020 533 &middot; www.premiersky.ro',
            $html
        );
        $this->assertStringNotContainsString('Registration no', $html);
    }

    public function test_pdf_route_renders_with_catering_and_page_numbers(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::create(['company_name' => 'Acme Aviation']);
        $quoteRequest = QuoteRequest::create([
            'avinode_trip_id' => null,
            'client_id' => $client->id,
            'status' => 'offers_received',
            'reference_label' => 'MANUAL-TEST-01',
        ]);
        QuoteOffer::create([
            'quote_request_id' => $quoteRequest->id,
            'operator_name' => 'Test Air',
            'aircraft_type' => 'Citation X',
            'offered_price' => 12000,
            'offered_currency' => 'EUR',
            'raw_email_body' => '',
            'selected' => true,
            'source' => 'manual',
            'catering' => 'included',
        ]);

        $this->get(route('quote-requests.pdf', $quoteRequest->id))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }
}
