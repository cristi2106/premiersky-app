<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AircraftSpeedReference extends Model
{
    protected $table = 'aircraft_speed_reference';

    protected $fillable = [
        'type_name',
        'cruise_speed_knots',
        'cabin_width_m',
        'cabin_height_m',
        'cabin_length_m',
        'cabin_volume_m3',
        'baggage_capacity_m3',
        'seating_capacity',
    ];

    protected $casts = [
        'cruise_speed_knots' => 'integer',
        'cabin_width_m' => 'decimal:2',
        'cabin_height_m' => 'decimal:2',
        'cabin_length_m' => 'decimal:2',
        'cabin_volume_m3' => 'decimal:2',
        'baggage_capacity_m3' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        // The DB cascade removes the photo rows, but not their files — go
        // through the model so each photo's deleted hook cleans up storage.
        static::deleting(fn (self $type) => $type->photos->each->delete());
    }

    public function photos(): HasMany
    {
        return $this->hasMany(AircraftSpeedReferencePhoto::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The photo in a slot (1 = exterior, 2 = cabin), or null. Reads the
     * photos relation, so eager-load `photos` when reading many types.
     */
    public function photoForSlot(int $slot): ?AircraftSpeedReferencePhoto
    {
        return $this->photos->firstWhere('slot', $slot);
    }

    /**
     * URL of this type's exterior photo (slot 1, the large PDF-quality
     * version), or null — for the Quotes generator. Deliberately not in
     * $appends: this model is serialized in bulk by the search endpoint,
     * and appending it would lazy-load photos per row.
     */
    protected function photoUrl(): Attribute
    {
        return Attribute::get(fn () => $this->photoForSlot(1)?->url);
    }

    protected function photoThumbUrl(): Attribute
    {
        return Attribute::get(fn () => $this->photoForSlot(1)?->thumbnail_url);
    }

    protected function cabinPhotoUrl(): Attribute
    {
        return Attribute::get(fn () => $this->photoForSlot(2)?->url);
    }
}
