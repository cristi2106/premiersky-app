<?php

namespace App\Models;

use App\Services\TripCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A trip: the internal Trip ID ("K7QX") shared by the quotes ("K7QX-Q1",
 * "K7QX-Q2"…) and contracts ("K7QX-C", "K7QX-C2"…) of the same charter.
 *
 * Data only for now (no pages). Only ever soft-deleted, so a code is
 * never handed out twice.
 */
class Trip extends Model
{
    use SoftDeletes;

    /** Attempts at a free code before giving up (each one re-rolls). */
    public const MAX_CODE_ATTEMPTS = 10;

    protected $fillable = ['code', 'client_id', 'avinode_trip_id'];

    /**
     * A new trip with a fresh random code. The code is checked against
     * every trip ever created (deleted ones included); the unique index
     * catches the rare case of two requests picking the same free code
     * at the same moment, and that attempt is simply retried.
     */
    public static function open(array $attributes = []): self
    {
        $codes = app(TripCode::class);

        for ($attempt = 1; $attempt <= self::MAX_CODE_ATTEMPTS; $attempt++) {
            $code = $codes->candidate();

            if (static::withTrashed()->where('code', $code)->exists()) {
                continue;
            }

            try {
                // A savepoint, so a failed insert doesn't spoil the
                // caller's surrounding transaction.
                return DB::transaction(fn () => static::create(['code' => $code] + $attributes));
            } catch (UniqueConstraintViolationException $e) {
                // Someone else just created the trip for this Avinode ID:
                // use theirs rather than a second one.
                if (! empty($attributes['avinode_trip_id']) && ($existing = static::forAvinodeId($attributes['avinode_trip_id']))) {
                    return $existing;
                }
            }
        }

        throw new RuntimeException('Could not find a free Trip ID after '.self::MAX_CODE_ATTEMPTS.' attempts.');
    }

    /** The trip already holding this Avinode trip ID (any casing), if any. */
    public static function forAvinodeId(string $avinodeTripId): ?self
    {
        return static::where('avinode_trip_id', strtoupper(trim($avinodeTripId)))->first();
    }

    /** The trip for this Avinode trip ID: the existing one, or a new one. */
    public static function findOrOpenForAvinode(string $avinodeTripId, ?int $clientId = null): self
    {
        $avinodeTripId = strtoupper(trim($avinodeTripId));

        return static::forAvinodeId($avinodeTripId)
            ?? static::open(['avinode_trip_id' => $avinodeTripId, 'client_id' => $clientId]);
    }

    /** Takes the trip's next quote number (1 for Q1…); never reused. */
    public function takeQuoteVersion(): int
    {
        return $this->takeNext('last_quote_version');
    }

    /** Takes the trip's next contract number (1 for C, 2 for C2…); never reused. */
    public function takeContractVersion(): int
    {
        return $this->takeNext('last_contract_version');
    }

    public function quoteReference(int $version): string
    {
        return "{$this->code}-Q{$version}";
    }

    public function contractReference(int $version): string
    {
        return $version === 1 ? "{$this->code}-C" : "{$this->code}-C{$version}";
    }

    /** Sets the trip's client from its first quote or contract that has one. */
    public function adoptClient(?int $clientId): void
    {
        if ($clientId !== null && $this->client_id === null) {
            $this->forceFill(['client_id' => $clientId])->save();
        }
    }

    /** The trip row is locked while the counter moves, so two callers never get the same number. */
    private function takeNext(string $column): int
    {
        return DB::transaction(function () use ($column) {
            $current = (int) DB::table('trips')->where('id', $this->id)->lockForUpdate()->value($column);
            DB::table('trips')->where('id', $this->id)->update([$column => $current + 1]);
            $this->setAttribute($column, $current + 1);
            $this->syncOriginalAttribute($column);

            return $current + 1;
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function quoteRequests(): HasMany
    {
        return $this->hasMany(QuoteRequest::class)->orderBy('version');
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class)->orderBy('version');
    }
}
