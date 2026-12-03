<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContractSignatureRequest extends Model
{
    public const STATUS_SENT = 'sent';

    public const STATUS_VIEWED = 'viewed';

    public const STATUS_SIGNED = 'signed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const ACTIVE_STATUSES = [self::STATUS_SENT, self::STATUS_VIEWED];

    protected $guarded = ['id'];

    // Never serialise the hashed token or file paths by accident.
    protected $hidden = ['token_hash', 'snapshot', 'signature_path', 'signed_pdf_path'];

    protected $casts = [
        'expires_at' => 'datetime',
        'first_viewed_at' => 'datetime',
        'last_viewed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'signed_at' => 'datetime',
        'view_count' => 'integer',
    ];

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function findByToken(string $token): ?self
    {
        // Tokens are 48 alphanumerics; anything else can't match, so skip the query.
        if (! preg_match('/^[A-Za-z0-9]{40,128}$/', $token)) {
            return null;
        }

        return static::where('token_hash', static::hashToken($token))->first();
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::ACTIVE_STATUSES);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    public function isPastExpiry(): bool
    {
        return $this->expires_at->isPast();
    }

    /**
     * Signed, and still inside the short window (config signing.
     * signed_link_minutes) in which the client's link offers the signed PDF.
     * False once that window has passed: the link is then closed for good.
     */
    public function signedLinkIsOpen(): bool
    {
        return $this->status === self::STATUS_SIGNED
            && $this->signed_at !== null
            && now()->lessThan($this->signed_at->copy()->addMinutes(max(0, (int) config('signing.signed_link_minutes'))));
    }

    /** The frozen snapshot as an array (see App\Services\ContractDocument). */
    public function snapshotData(): array
    {
        return json_decode($this->snapshot, true, flags: JSON_THROW_ON_ERROR);
    }

    /** Short, human-quotable identifier printed in the audit line. */
    public function documentId(): string
    {
        return sprintf('PS-SIG-%06d', $this->id);
    }
}
