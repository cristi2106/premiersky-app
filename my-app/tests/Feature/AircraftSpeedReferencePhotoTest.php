<?php

namespace Tests\Feature;

use App\Models\AircraftSpeedReference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AircraftSpeedReferencePhotoTest extends TestCase
{
    use RefreshDatabase;

    private function aircraftType(): AircraftSpeedReference
    {
        $this->actingAs(User::factory()->create());

        return AircraftSpeedReference::create(['type_name' => 'Citation X', 'cruise_speed_knots' => 480]);
    }

    private function upload(AircraftSpeedReference $type, ?UploadedFile $file = null, int $slot = 1)
    {
        return $this->post(
            route('aircraft-speed-references.photo.store', $type),
            ['photo' => $file ?? UploadedFile::fake()->image('plane.jpg', 3000, 2000), 'slot' => $slot],
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_upload_stores_a_resized_large_version_and_a_thumbnail(): void
    {
        $type = $this->aircraftType();

        $this->upload($type)->assertRedirect();

        $photo = $type->fresh()->photoForSlot(1);
        $this->assertNotNull($photo);
        Storage::disk('public')->assertExists([$photo->path, $photo->thumbnail_path]);

        [$largeW] = getimagesizefromstring(Storage::disk('public')->get($photo->path));
        [$thumbW] = getimagesizefromstring(Storage::disk('public')->get($photo->thumbnail_path));
        $this->assertSame(1600, $largeW);
        $this->assertSame(320, $thumbW);
    }

    public function test_a_small_photo_is_not_upscaled(): void
    {
        $type = $this->aircraftType();

        $this->upload($type, UploadedFile::fake()->image('small.png', 800, 600))->assertRedirect();

        [$w, $h] = getimagesizefromstring(Storage::disk('public')->get($type->fresh()->photoForSlot(1)->path));
        $this->assertSame([800, 600], [$w, $h]);
    }

    public function test_replacing_deletes_the_old_files_and_keeps_one_main_photo(): void
    {
        $type = $this->aircraftType();
        $this->upload($type);
        $old = $type->fresh()->photoForSlot(1);

        $this->upload($type);

        $new = $type->fresh()->photoForSlot(1);
        $this->assertNotSame($old->path, $new->path);
        Storage::disk('public')->assertMissing([$old->path, $old->thumbnail_path]);
        Storage::disk('public')->assertExists([$new->path, $new->thumbnail_path]);
        $this->assertSame(1, $type->photos()->count());
    }

    public function test_the_two_slots_are_independent(): void
    {
        $type = $this->aircraftType();
        $this->upload($type, null, 1);
        $this->upload($type, null, 2);

        $type = $type->fresh();
        $exterior = $type->photoForSlot(1);
        $cabin = $type->photoForSlot(2);
        $this->assertNotNull($exterior);
        $this->assertNotNull($cabin);
        $this->assertSame($exterior->url, $type->photo_url);
        $this->assertSame($cabin->url, $type->cabin_photo_url);

        // Replacing and deleting one slot leaves the other untouched.
        $this->upload($type, null, 2);
        Storage::disk('public')->assertMissing($cabin->path);
        Storage::disk('public')->assertExists($exterior->path);

        $this->delete(route('aircraft-speed-references.photo.destroy', [$type, 2]));
        $this->assertSame(1, $type->photos()->count());
        $this->assertNotNull($type->fresh()->photoForSlot(1));
    }

    public function test_an_invalid_slot_is_rejected(): void
    {
        $type = $this->aircraftType();

        $this->upload($type, null, 3)->assertSessionHasErrors('slot');
        $this->assertSame(0, $type->photos()->count());
    }

    public function test_deleting_the_photo_removes_files_and_rows(): void
    {
        $type = $this->aircraftType();
        $this->upload($type);
        $photo = $type->fresh()->photoForSlot(1);

        $this->delete(route('aircraft-speed-references.photo.destroy', [$type, 1]))->assertRedirect();

        Storage::disk('public')->assertMissing([$photo->path, $photo->thumbnail_path]);
        $this->assertSame(0, $type->photos()->count());
        $this->assertNull($type->fresh()->photo_url);
    }

    public function test_deleting_the_aircraft_type_removes_its_photo_files(): void
    {
        $type = $this->aircraftType();
        $this->upload($type);
        $photo = $type->fresh()->photoForSlot(1);

        $this->delete(route('aircraft-speed-references.destroy', $type));

        Storage::disk('public')->assertMissing([$photo->path, $photo->thumbnail_path]);
    }

    public function test_rejects_non_images_and_oversized_files(): void
    {
        $type = $this->aircraftType();

        $this->upload($type, UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf'))
            ->assertSessionHasErrors('photo');

        $this->upload($type, UploadedFile::fake()->image('huge.jpg', 100, 100)->size(11000))
            ->assertSessionHasErrors('photo');

        $this->assertSame(0, $type->photos()->count());
    }

    public function test_a_raw_heic_file_gets_a_clear_message_and_nothing_is_stored(): void
    {
        $type = $this->aircraftType();
        $heic = UploadedFile::fake()->createWithContent('IMG_1.jpg', "\0\0\0\x18ftypheic".str_repeat("\0", 64));

        $this->upload($type, $heic)->assertSessionHasErrors('photo');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_photo_url_accessors_return_null_without_a_photo_and_urls_with_one(): void
    {
        $type = $this->aircraftType();
        $this->assertNull($type->photo_url);
        $this->assertNull($type->photo_thumb_url);

        $this->upload($type);
        $type = $type->fresh();

        $this->assertStringStartsWith('/storage/aircraft-types/'.$type->id.'/', $type->photo_url);
        $this->assertStringEndsWith('-thumb.jpg', $type->photo_thumb_url);
    }

    public function test_index_lists_specs_and_thumbnail_and_search_still_works(): void
    {
        $type = $this->aircraftType();
        AircraftSpeedReference::create(['type_name' => 'Phenom 300', 'cruise_speed_knots' => 450]);
        $this->upload($type);

        $this->get(route('aircraft-speed-references.index', ['search' => 'citation']))
            ->assertInertia(fn ($page) => $page
                ->component('AircraftSpeedReferences/Index')
                ->has('aircraftSpeedReferences.data', 1)
                ->where('aircraftSpeedReferences.data.0.type_name', 'Citation X')
                ->where('aircraftSpeedReferences.data.0.cruise_speed_knots', 480)
                ->whereNot('aircraftSpeedReferences.data.0.photo_thumb_url', null));
    }
}
