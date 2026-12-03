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

    protected $casts = [
        'price' => 'decimal:2',
        'vat_percentage' => 'decimal:2',
        'signed_at' => 'datetime',
    ];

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
