<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class AircraftSpeedReferencePhoto extends Model
{
    /** Same two slots a Tail has: 1 = exterior, 2 = cabin. */
    public const SLOT_EXTERIOR = 1;
    public const SLOT_CABIN = 2;

    protected $table = 'aircraft_speed_reference_photos';

    protected $fillable = [
        'aircraft_speed_reference_id',
        'slot',
        'path',
        'thumbnail_path',
        'is_main',
        'position',
    ];

    protected $casts = [
        'slot' => 'integer',
        'is_main' => 'boolean',
        'position' => 'integer',
    ];

    protected static function booted(): void
    {
        // Deleting a photo row must never orphan its files.
        static::deleted(fn (self $photo) => $photo->deleteFiles());
    }

    public function aircraftSpeedReference(): BelongsTo
    {
        return $this->belongsTo(AircraftSpeedReference::class);
    }

    // Root-relative, like Tail's photo URLs — an absolute URL built from
    // APP_URL 404s whenever the app is served from another host or port.
    public function getUrlAttribute(): string
    {
        return '/storage/'.$this->path;
    }

    public function getThumbnailUrlAttribute(): string
    {
        return '/storage/'.$this->thumbnail_path;
    }

    public function deleteFiles(): void
    {
        Storage::disk('public')->delete([$this->path, $this->thumbnail_path]);
    }
}
