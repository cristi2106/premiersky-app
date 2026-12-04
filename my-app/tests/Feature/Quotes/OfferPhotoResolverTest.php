<?php

namespace Tests\Feature\Quotes;

use App\Models\AircraftSpeedReference;
use App\Models\AircraftSpeedReferencePhoto;
use App\Models\Client;
use App\Models\QuoteOffer;
use App\Models\QuoteRequest;
use App\Models\Tail;
use App\Models\User;
use App\Services\OfferPhotoResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

class OfferPhotoResolverTest extends TestCase
{
    use RefreshDatabase;

    private AircraftSpeedReference $praetor;
    private AircraftSpeedReference $citation;
    private QuoteRequest $quoteRequest;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->actingAs(User::factory()->create());

        $this->praetor = AircraftSpeedReference::create(['type_name' => 'Embraer Praetor 600', 'cruise_speed_knots' => 450]);
        $this->citation = AircraftSpeedReference::create(['type_name' => 'Cessna Citation Excel', 'cruise_speed_knots' => 430]);
        $this->quoteRequest = QuoteRequest::create(['avinode_trip_id' => null, 'status' => 'offers_received', 'reference_label' => 'T-1', 'client_id' => Client::create(['company_name' => 'Acme'])->id]);
    }

    private function image(string $path): string
    {
        $file = UploadedFile::fake()->image('x.jpg', 400, 300);
        Storage::disk('public')->put($path, file_get_contents($file->getRealPath()));

        return $path;
    }

    private function tail(string $reg, string $operator, AircraftSpeedReference $type, int $photos = 0, ?string $category = null): Tail
    {
        return Tail::create([
            'tail' => $reg, 'operator' => $operator, 'category' => $category,
            'aircraft_speed_reference_id' => $type->id, 'year_of_make' => 2015, 'max_pax' => 8,
            'photo_1' => $photos >= 1 ? $this->image("tails/{$reg}-1.jpg") : null,
            'photo_2' => $photos >= 2 ? $this->image("tails/{$reg}-2.jpg") : null,
        ]);
    }

    private function library(AircraftSpeedReference $type, int $slot): void
    {
        AircraftSpeedReferencePhoto::create([
            'aircraft_speed_reference_id' => $type->id, 'slot' => $slot,
            'path' => $this->image("aircraft-types/{$type->id}/s{$slot}.jpg"),
            'thumbnail_path' => $this->image("aircraft-types/{$type->id}/s{$slot}-thumb.jpg"),
            'is_main' => $slot === 1, 'position' => $slot,
        ]);
    }

    private function offer(array $overrides = []): QuoteOffer
    {
        return QuoteOffer::create(array_merge([
            'quote_request_id' => $this->quoteRequest->id,
            'operator_name' => 'CTR Atmospherica Jets',
            'aircraft_type' => 'Praetor 600',
            'aircraft_registration' => null,
            'offered_price' => 30000, 'operator_price' => 30000, 'final_price' => 30000,
            'offered_currency' => 'EUR', 'raw_email_body' => '', 'selected' => true, 'source' => 'email',
        ], $overrides));
    }

    private function resolve(QuoteOffer $offer): array
    {
        return app(OfferPhotoResolver::class)->resolve($offer->fresh('tail'));
    }

    public function test_an_assigned_tails_photos_come_first(): void
    {
        $assigned = $this->tail('OK-AAA', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 2);
        $this->tail('OK-BBB', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 2);
        $this->library($this->praetor, 1);

        $r = $this->resolve($this->offer(['tail_id' => $assigned->id, 'aircraft_registration' => 'OK-AAA']));

        $this->assertSame('tails/OK-AAA-1.jpg', $r['slots'][1]['path']);
        $this->assertSame('tails/OK-AAA-2.jpg', $r['slots'][2]['path']);
        $this->assertSame('Photos: OK-AAA (assigned tail)', $r['label']);
    }

    public function test_a_floating_offer_uses_a_same_operator_same_type_tail_despite_name_differences(): void
    {
        $this->tail('OK-PRF', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 2);

        // "Praetor 600" (offer) vs "Embraer Praetor 600" (type); "CTR Atmospherica Jets" vs "... s.r.o."
        $r = $this->resolve($this->offer());

        $this->assertSame('tails/OK-PRF-1.jpg', $r['slots'][1]['path']);
        $this->assertSame('Photos: OK-PRF (same operator)', $r['label']);
        $this->assertSame('auto', $r['mode']);
    }

    public function test_among_several_tails_the_one_with_most_photos_then_lowest_id_wins_every_time(): void
    {
        $this->tail('OK-ONE', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 1);
        $this->tail('OK-TWO', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 2);
        $this->tail('OK-TRE', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 2);

        $offer = $this->offer();

        foreach (range(1, 3) as $_) {
            $this->assertStringContainsString('OK-TWO', $this->resolve($offer)['label']);
        }
    }

    public function test_other_operators_and_other_types_are_not_used_only_the_library(): void
    {
        $this->tail('OK-OTH', 'Some Other Operator', $this->praetor, 2);
        $this->tail('OK-EXC', 'CTR Atmospherica Jets s.r.o.', $this->citation, 2);
        $this->library($this->praetor, 1);

        $r = $this->resolve($this->offer());

        $this->assertSame('aircraft-types/'.$this->praetor->id.'/s1.jpg', $r['slots'][1]['path']);
        $this->assertNull($r['slots'][2]);
        $this->assertSame('Photos: aircraft type library — exterior only', $r['label']);
    }

    public function test_each_slot_falls_back_independently(): void
    {
        $this->tail('OK-EXT', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 1); // exterior only
        $this->library($this->praetor, 1);
        $this->library($this->praetor, 2);

        $r = $this->resolve($this->offer());

        $this->assertSame('tails/OK-EXT-1.jpg', $r['slots'][1]['path']);
        $this->assertSame('aircraft-types/'.$this->praetor->id.'/s2.jpg', $r['slots'][2]['path']);
        $this->assertSame('Photos: exterior from OK-EXT (same operator), cabin from aircraft type library', $r['label']);
    }

    public function test_an_assigned_tail_without_photos_falls_back_to_same_operator_then_library(): void
    {
        $assigned = $this->tail('OK-NOP', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 0);
        $this->tail('OK-PIC', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 1);
        $this->library($this->praetor, 2);

        $r = $this->resolve($this->offer(['tail_id' => $assigned->id]));

        $this->assertSame('tails/OK-PIC-1.jpg', $r['slots'][1]['path']);
        $this->assertSame('aircraft-types/'.$this->praetor->id.'/s2.jpg', $r['slots'][2]['path']);
    }

    public function test_nothing_available_resolves_to_empty_slots(): void
    {
        $r = $this->resolve($this->offer());

        $this->assertSame([1 => null, 2 => null], $r['slots']);
        $this->assertSame('Photos: none available', $r['label']);
    }

    public function test_a_missing_file_is_skipped_rather_than_selected(): void
    {
        $tail = $this->tail('OK-GON', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 1);
        Storage::disk('public')->delete($tail->photo_1);
        $this->library($this->praetor, 1);

        $this->assertSame('library', $this->resolve($this->offer())['slots'][1]['kind']);
    }

    public function test_manual_override_to_a_tail_the_library_or_back_to_automatic(): void
    {
        $same = $this->tail('OK-SAM', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 2);
        $chosen = $this->tail('OK-CHO', 'Another Operator', $this->praetor, 2);
        $this->library($this->praetor, 1);
        $offer = $this->offer();

        $this->patchJson(route('quote-offers.update', $offer), ['photo_source' => 'tail', 'photo_tail_id' => $chosen->id])
            ->assertOk()->assertJsonPath('offer.photos.label', 'Photos: OK-CHO (chosen manually)');

        $this->patchJson(route('quote-offers.update', $offer), ['photo_source' => 'library'])
            ->assertOk()->assertJsonPath('offer.photos.label', 'Photos: aircraft type library — exterior only · set manually');
        $this->assertNull($offer->fresh()->photo_tail_id);

        $this->patchJson(route('quote-offers.update', $offer), ['photo_source' => null])
            ->assertOk()->assertJsonPath('offer.photos.label', 'Photos: OK-SAM (same operator)');
    }

    public function test_override_is_limited_to_tails_of_the_same_type_that_have_photos(): void
    {
        $otherType = $this->tail('OK-OTY', 'CTR Atmospherica Jets s.r.o.', $this->citation, 2);
        $noPhotos = $this->tail('OK-NOP', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 0);
        $offer = $this->offer();

        foreach ([$otherType, $noPhotos] as $tail) {
            $this->patchJson(route('quote-offers.update', $offer), ['photo_source' => 'tail', 'photo_tail_id' => $tail->id])
                ->assertStatus(422);
        }

        $this->assertNull($offer->fresh()->photo_source);
    }

    public function test_photo_options_lists_only_same_type_tails_with_photos(): void
    {
        $this->tail('OK-ONE', 'Op A', $this->praetor, 1);
        $this->tail('OK-TWO', 'Op B', $this->praetor, 2);
        $this->tail('OK-OTY', 'Op C', $this->citation, 2);
        $this->tail('OK-NOP', 'Op D', $this->praetor, 0);

        $this->getJson(route('quote-offers.photo-options', $this->offer()))
            ->assertOk()
            ->assertJsonCount(2, 'tails')
            ->assertJsonPath('tails.0.tail', 'OK-TWO')
            ->assertJsonPath('tails.1.tail', 'OK-ONE');
    }

    public function test_deleting_the_chosen_tail_returns_the_offer_to_automatic(): void
    {
        $chosen = $this->tail('OK-CHO', 'Another Operator', $this->praetor, 2);
        $offer = $this->offer(['photo_source' => 'tail', 'photo_tail_id' => $chosen->id]);

        $chosen->delete();

        $this->assertNull($offer->fresh()->photo_tail_id);
        $this->assertSame('auto', $this->resolve($offer)['mode']);
    }

    public function test_category_comes_from_the_assigned_tail_then_same_operator_then_any_tail_of_the_type(): void
    {
        $this->tail('OK-SO1', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 0, 'Midsize Jet');
        $this->tail('OK-AN1', 'Another Operator', $this->praetor, 0, 'Super Midsize Jet');
        $this->tail('OK-AN2', 'Another Operator', $this->praetor, 0, 'Super Midsize Jet');

        // Same operator's category beats the more common one.
        $this->assertSame('Midsize Jet', $this->resolve($this->offer())['category']);

        // Different operator -> most common among all tails of the type.
        $this->assertSame('Super Midsize Jet', $this->resolve($this->offer(['operator_name' => 'Unknown Air']))['category']);

        // Nobody has one -> empty.
        $this->assertNull($this->resolve($this->offer(['aircraft_type' => 'Citation Excel']))['category']);
    }

    public function test_the_pdf_gets_photos_for_a_floating_offer_but_never_the_operator_or_registration(): void
    {
        $this->tail('OK-PRF', 'CTR Atmospherica Jets s.r.o.', $this->praetor, 2);
        $this->offer();

        $captured = null;
        View::creator('quotes.pdf', function ($view) use (&$captured) {
            $captured = $view->getData();
        });

        $this->get(route('quote-requests.pdf', $this->quoteRequest->id))
            ->assertOk()->assertHeader('content-type', 'application/pdf');

        $this->assertCount(2, $captured['offers'][0]['photos']);
        $this->assertStringStartsWith('data:image/jpeg;base64,', $captured['offers'][0]['photos'][0]['src']);
        $this->assertSame(['left', 'right'], array_column($captured['offers'][0]['photos'], 'box'));
        $this->assertSame([], $captured['offers'][0]['amenities'], 'amenities are never borrowed from another operator\'s tail');

        // Everything the template can print: no operator, no registration, no file names.
        $html = view('quotes.pdf', $captured)->render();
        $this->assertStringContainsString('alt="Aircraft photo"', $html);
        foreach (['CTR Atmospherica', 'OK-PRF', 'tails/', '.jpg'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $html);
        }
    }

    public function test_the_pdf_hides_the_image_block_cleanly_when_no_photos_exist(): void
    {
        $this->offer();

        $captured = null;
        View::creator('quotes.pdf', function ($view) use (&$captured) {
            $captured = $view->getData();
        });

        $this->get(route('quote-requests.pdf', $this->quoteRequest->id))->assertOk();

        $this->assertSame([], $captured['offers'][0]['photos']);
        $html = view('quotes.pdf', $captured)->render();
        $this->assertStringNotContainsString('alt="Aircraft photo"', $html);
        $this->assertStringNotContainsString('<table class="photos">', $html);
    }
}
