<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Contract extends Model
{
    protected $fillable = [
        'client_id',
        'aircraft_speed_reference_id',
        'reference_number',
        'price',
        'currency',
        'vat_percentage',
        'special_information',
        'cancellation_policy',
        'status',
        'signature_status',
        'signed_at',
    ];

    /**
     * Every new contract belongs to a trip and gets the trip's next
     * contract reference ("K7QX-C", then "K7QX-C2"…): the trip of the
     * quote it was generated from (the caller sets trip_id — not fillable,
     * so use forceFill), or a new trip for a contract created directly.
     */
    protected static function booted(): void
    {
        static::creating(function (Contract $contract) {
            if ($contract->reference !== null) {
                return; // already assigned (trips:backfill)
            }

            $trip = $contract->trip_id !== null
                ? Trip::findOrFail($contract->trip_id)
                : Trip::open(['client_id' => $contract->client_id]);

            $version = $trip->takeContractVersion();

            $contract->trip_id = $trip->id;
            $contract->version = $version;
            $contract->reference = $trip->contractReference($version);
        });

        static::saved(function (Contract $contract) {
            if ($contract->client_id !== null && ($contract->wasRecentlyCreated || $contract->wasChanged('client_id'))) {
                $contract->trip?->adoptClient($contract->client_id);
            }
        });
    }

    /**
     * The reference shown everywhere: ours ("K7QX-C"), or the old
     * contract number for a contract from before trips existed.
     */
    public function displayReference(): ?string
    {
        return $this->reference ?? $this->reference_number;
    }

    protected $casts = [
        'price' => 'decimal:2',
        'vat_percentage' => 'decimal:2',
        'signed_at' => 'datetime',
    ];

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function aircraft(): BelongsTo
    {
        return $this->belongsTo(AircraftSpeedReference::class, 'aircraft_speed_reference_id');
    }

    public function legs(): HasMany
    {
        return $this->hasMany(ContractLeg::class)->orderBy('leg_number');
    }

    public function signatureRequests(): HasMany
    {
        return $this->hasMany(ContractSignatureRequest::class)->latest('id');
    }

    public function activeSignatureRequest(): HasOne
    {
        return $this->hasOne(ContractSignatureRequest::class)
            ->whereIn('status', ContractSignatureRequest::ACTIVE_STATUSES)
            ->latestOfMany();
    }

    public function signedSignatureRequest(): HasOne
    {
        return $this->hasOne(ContractSignatureRequest::class)
            ->where('status', ContractSignatureRequest::STATUS_SIGNED)
            ->latestOfMany();
    }

    /** Signed contracts are locked: no edits, no deletion. */
    public function isLocked(): bool
    {
        return $this->signed_at !== null;
    }
}
