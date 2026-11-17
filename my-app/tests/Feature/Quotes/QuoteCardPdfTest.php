<?php

namespace Tests\Feature\Quotes;

use App\Models\AircraftSpeedReference;
use App\Models\Client;
use App\Models\QuoteOffer;
use App\Models\QuoteRequest;
use App\Models\Tail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * The quote PDF's aircraft cards: photo boxes, specs row, amenity pills,
 * whole-number price -- and that nothing names the operator/registration.
 * Goes through the real PDF route and inspects what the view receives.
 */
class QuoteCardPdfTest extends TestCase
{
    use RefreshDatabase;

    private AircraftSpeedReference $praetor;

    private QuoteRequest $quoteRequest;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->actingAs(User::factory()->create());

        $this->praetor = AircraftSpeedReference::create([
            'type_name' => 'Embraer Praetor 600', 'cruise_speed_knots' => 450,
            'cabin_width_m' => 1.83, 'cabin_height_m' => 1.75, 'cabin_length_m' => 10.40,
            'baggage_capacity_m3' => 3.90, 'seating_capacity' => '8–12',
        ]);
        $this->quoteRequest = QuoteRequest::create([
            'avinode_trip_id' => null, 'status' => 'offers_received', 'reference_label' => 'T-1',
            'client_id' => Client::create(['company_name' => 'Acme'])->id,
        ]);
    }

    private function image(string $path): string
    {
        // Large source, so the 2x-box target size is what limits the output.
        $file = UploadedFile::fake()->image('x.jpg', 2400, 1600);
        Storage::disk('public')->put($path, file_get_contents($file->getRealPath()));

        return $path;
    }

    private function tail(string $reg, int $photos, array $extra = []): Tail
    {
        return Tail::create(array_merge([
            'tail' => $reg, 'operator' => 'Secret Operator s.r.o.', 'category' => 'Super Midsize Jet',
            'aircraft_speed_reference_id' => $this->praetor->id, 'year_of_make' => 2020, 'max_pax' => 9,
            'photo_1' => $photos >= 1 ? $this->image("tails/{$reg}-1.jpg") : null,
            'photo_2' => $photos >= 2 ? $this->image("tails/{$reg}-2.jpg") : null,
        ], $extra));
    }

    private function offer(array $overrides = []): QuoteOffer
    {
        return QuoteOffer::create(array_merge([
            'quote_request_id' => $this->quoteRequest->id,
            'operator_name' => 'Secret Operator s.r.o.',
            'aircraft_type' => 'Praetor 600',
            'aircraft_registration' => null,
            'offered_price' => 37000, 'operator_price' => 37000, 'final_price' => 41250.50,
            'commission_type' => 'fixed', 'commission_value' => 4250.50,
            'offered_currency' => 'EUR', 'raw_email_body' => '', 'selected' => true, 'source' => 'email',
        ], $overrides));
    }

    /** @return array{0: array, 1: string} view data + rendered HTML */
    private function generate(): array
    {
        $captured = null;
        View::creator('quotes.pdf', function ($view) use (&$captured) {
            $captured = $view->getData();
        });

        $this->get(route('quote-requests.pdf', $this->quoteRequest->id))
            ->assertOk()->assertHeader('content-type', 'application/pdf');

        return [$captured, view('quotes.pdf', $captured)->render()];
    }

    private function jpegSize(string $dataUri): array
    {
        return array_slice(getimagesizefromstring(base64_decode(substr($dataUri, strlen('data:image/jpeg;base64,')))), 0, 2);
    }

    public function test_two_photos_are_cropped_to_the_left_and_right_boxes_at_2x(): void
    {
        $tail = $this->tail('OK-TWO', 2);
        $this->offer(['tail_id' => $tail->id, 'aircraft_registration' => 'OK-TWO']);

        [$data] = $this->generate();
        $photos = $data['offers'][0]['photos'];

        $this->assertSame(['left', 'right'], array_column($photos, 'box'));
        $this->assertSame([836, 400], $this->jpegSize($photos[0]['src'])); // 418 x 200 box
        $this->assertSame([558, 400], $this->jpegSize($photos[1]['src'])); // 279 x 200 box
    }

    public function test_a_single_photo_takes_the_full_width(): void
    {
        $tail = $this->tail('OK-ONE', 1);
        $this->offer(['tail_id' => $tail->id, 'aircraft_registration' => 'OK-ONE']);

        [$data, $html] = $this->generate();
        $photos = $data['offers'][0]['photos'];

        $this->assertSame(['full'], array_column($photos, 'box'));
        $this->assertSame([1402, 400], $this->jpegSize($photos[0]['src'])); // 701 x 200 box
        $this->assertStringContainsString('class="photo-full"', $html);
    }

    public function test_specs_row_in_order_and_without_flight_time(): void
    {
        $tail = $this->tail('OK-SPC', 0);
        $this->offer(['tail_id' => $tail->id, 'flight_duration' => '02:50']);

        [$data] = $this->generate();

        $this->assertSame([
            ['label' => 'Seats', 'value' => '8–12'],
            ['label' => 'Cabin height', 'value' => '1.75 m'],
            ['label' => 'Cabin width', 'value' => '1.83 m'],
            ['label' => 'Cabin length', 'value' => '10.40 m'],
            ['label' => 'Baggage', 'value' => '3.90 m³'],
        ], $data['offers'][0]['specs']);
    }

    public function test_missing_specs_are_hidden(): void
    {
        $this->praetor->update(['baggage_capacity_m3' => null, 'cabin_length_m' => null]);
        $this->offer(['flight_duration' => '02:15']); // floating fleet, matched to the type by name

        [$data] = $this->generate();

        $this->assertSame(['Seats', 'Cabin height', 'Cabin width'], array_column($data['offers'][0]['specs'], 'label'));
    }

    public function test_flight_time_appears_once_in_the_itinerary_and_never_on_a_card(): void
    {
        $this->offer(['flight_duration' => '02:15']);

        [, $html] = $this->generate();

        $this->assertSame(1, substr_count($html, '2h 15m'));
        $this->assertStringNotContainsString('Flight time</div>', $html);
    }

    public function test_amenity_pills_come_from_the_tail_plus_the_catering_choice(): void
    {
        $tail = $this->tail('OK-AMN', 0, ['wifi' => true, 'galley' => true, 'lavatory' => false]);
        $this->offer(['tail_id' => $tail->id, 'catering' => 'snacks_drinks']);

        [$data, $html] = $this->generate();

        $this->assertSame(['Snacks & drinks', 'Wi-Fi', 'Galley'], array_column($data['offers'][0]['amenities'], 'label'));
        foreach ($data['offers'][0]['amenities'] as $pill) {
            $this->assertStringStartsWith('data:image/svg+xml;base64,', $pill['icon']);
        }
        $this->assertStringContainsString('Snacks &amp; drinks', $html);
    }

    public function test_catering_pill_wording_and_hidden_when_not_chosen(): void
    {
        foreach (['included' => 'Catering included', 'not_included' => 'No catering', null => null] as $value => $pill) {
            QuoteOffer::query()->delete();
            $this->offer(['catering' => $value ?: null]);

            [$data] = $this->generate();
            $labels = array_column($data['offers'][0]['amenities'], 'label');

            $pill === null ? $this->assertSame([], $labels) : $this->assertSame([$pill], $labels);
        }
    }

    public function test_price_is_the_final_price_as_a_whole_number_and_nothing_internal_leaks(): void
    {
        $tail = $this->tail('OK-PRV', 2);
        $this->offer(['tail_id' => $tail->id, 'aircraft_registration' => 'OK-PRV']);

        [, $html] = $this->generate();

        $this->assertStringContainsString('41,251 <span class="price-currency">EUR</span>', $html);
        foreach (['41,250.50', '41250', '37,000', '37000', '4,250', 'Secret Operator', 'OK-PRV', 'tails/', '.jpg'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $html);
        }
    }

    public function test_email_quote_itinerary_shows_the_cheapest_offers_flight_time(): void
    {
        $this->offer(['offered_price' => 30000, 'final_price' => 31000, 'flight_duration' => '02:15']);
        $this->offer(['offered_price' => 45000, 'final_price' => 46000, 'flight_duration' => '01:55']);

        [$data, $html] = $this->generate();

        $this->assertTrue($data['showFlightTime']);
        $this->assertSame(135, $data['itineraryLegs'][0]['flight_duration_minutes']);
        $this->assertStringContainsString('<th class="nowrap-col">Flight Time</th>', $html);
        $this->assertStringContainsString('2h 15m', $html);
    }

    public function test_flight_time_column_is_hidden_when_no_time_is_known(): void
    {
        $this->offer(['flight_duration' => null]);

        [$data, $html] = $this->generate();

        $this->assertFalse($data['showFlightTime']);
        $this->assertStringNotContainsString('Flight Time</th>', $html);
    }

    public function test_intro_page_alone_then_two_cards_per_page(): void
    {
        foreach (range(1, 3) as $i) {
            $this->offer(['final_price' => 30000 + $i]);
        }

        [$data, $html] = $this->generate();

        $this->assertSame(2, substr_count($html, '<div class="card-page"'));
        $this->assertSame(3, substr_count($html, '<div class="card">'));
        // The option number sits above its card, not inside it.
        $this->assertMatchesRegularExpression('/<div class="option-number">Option 01<\/div>\s*<div class="card">/', $html);
        $this->assertStringContainsString('Option 03', $html);
        // Intro comes before the first card page.
        $this->assertLessThan(strpos($html, '<div class="card-page"'), strpos($html, 'Itinerary'));

        // Vertically centred: each card page gets a measured top offset; the
        // lone third card has more room to centre in than the pair.
        $this->assertCount(2, $data['cardPageOffsets']);
        $this->assertGreaterThan(0, $data['cardPageOffsets'][0]);
        $this->assertGreaterThan($data['cardPageOffsets'][0], $data['cardPageOffsets'][1]);
        $this->assertStringContainsString('style="padding-top: '.$data['cardPageOffsets'][1].'px"', $html);
    }
}
