<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QuoteRequest extends Model
{
    /**
     * pending — trip ID logged, no accepted offers parsed in yet.
     * offers_received — at least one ACCEPTED aircraft line has been
     * parsed into a quote_offers row.
     */
    public const STATUSES = ['pending', 'offers_received'];

    /**
     * The Quotes list's status, derived (see listStatus()):
     * draft — no quotation PDF generated yet;
     * sent — a quotation PDF has been generated;
     * converted — a contract was generated from one of its offers.
     */
    public const LIST_STATUSES = ['draft', 'sent', 'converted'];

    protected $fillable = [
        'avinode_trip_id',
        'client_id',
        'status',
        'quotation_reference',
        'reference_label',
        'tail_id',
        'pdf_generated_at',
        'converted_at',
        'first_flight_date',
        'route_departure_icao',
        'route_arrival_icao',
        'leg_count',
        'route_search',
        'trip_id',
    ];

    /**
     * Every new quote belongs to a trip and gets the trip's next quote
     * reference ("K7QX-Q1", then "K7QX-Q2"…). A quote pulled from Avinode
     * joins the trip that already holds its Avinode trip ID, if any; any
     * other new quote starts a trip. trip_id, version and reference are
     * set here only (not fillable).
     */
    protected static function booted(): void
    {
        static::creating(function (QuoteRequest $quoteRequest) {
            if ($quoteRequest->reference !== null) {
                return; // already assigned (trips:backfill)
            }

            if ($quoteRequest->avinode_trip_id !== null) {
                $quoteRequest->avinode_trip_id = strtoupper(trim($quoteRequest->avinode_trip_id));
            }

            $trip = $quoteRequest->trip_id !== null
                ? Trip::findOrFail($quoteRequest->trip_id)
                : ($quoteRequest->avinode_trip_id !== null
                    ? Trip::findOrOpenForAvinode($quoteRequest->avinode_trip_id, $quoteRequest->client_id)
                    : Trip::open(['client_id' => $quoteRequest->client_id]));

            $version = $trip->takeQuoteVersion();

            $quoteRequest->trip_id = $trip->id;
            $quoteRequest->version = $version;
            $quoteRequest->reference = $trip->quoteReference($version);
        });

        static::saved(function (QuoteRequest $quoteRequest) {
            if ($quoteRequest->client_id !== null && ($quoteRequest->wasRecentlyCreated || $quoteRequest->wasChanged('client_id'))) {
                $quoteRequest->trip?->adoptClient($quoteRequest->client_id);
            }
        });
    }

    protected $casts = [
        'pdf_generated_at' => 'datetime',
        'converted_at' => 'datetime',
        'first_flight_date' => 'date',
    ];

    /**
     * A quotation_reference is only ever assigned when the PDF is first
     * generated, so it also counts as "sent" for quotes from before
     * pdf_generated_at existed — no backfill needed.
     */
    public function listStatus(): string
    {
        if ($this->converted_at !== null) {
            return 'converted';
        }

        return $this->pdf_generated_at !== null || $this->quotation_reference !== null ? 'sent' : 'draft';
    }

    /**
     * The database version of listStatus(), for filtering.
     */
    public function scopeWithListStatus(Builder $query, string $status): Builder
    {
        return match ($status) {
            'converted' => $query->whereNotNull('converted_at'),
            'sent' => $query->whereNull('converted_at')->where(
                fn (Builder $q) => $q->whereNotNull('pdf_generated_at')->orWhereNotNull('quotation_reference')
            ),
            'draft' => $query->whereNull('converted_at')->whereNull('pdf_generated_at')->whereNull('quotation_reference'),
            default => $query,
        };
    }

    /**
     * The reference shown everywhere: ours ("K7QX-Q1"), or for a quote from
     * before trips existed its old quote number / manual label / Avinode ID.
     */
    public function displayReference(): string
    {
        return $this->reference ?? $this->quotation_reference ?? $this->reference_label ?? $this->avinode_trip_id ?? "Quote #{$this->id}";
    }

    /**
     * The contracts of this quote's trip ("K7QX-C"…): a quote and the
     * contract made from it share the trip. Empty for a quote from before
     * trips existed.
     *
     * @return \Illuminate\Support\Collection<int, Contract>
     */
    public function tripContracts()
    {
        return $this->trip_id === null
            ? collect()
            : ($this->relationLoaded('trip') && $this->trip?->relationLoaded('contracts')
                ? $this->trip->contracts
                : Contract::where('trip_id', $this->trip_id)->orderBy('version')->get());
    }

    /** A quote whose contract is signed can never be deleted. */
    public function hasSignedContract(): bool
    {
        return $this->tripContracts()->contains(fn (Contract $contract) => $contract->isLocked());
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function offers(): HasMany
    {
        return $this->hasMany(QuoteOffer::class);
    }

    /**
     * A manually-created quote's schedule — see
     * QuoteRequestController::saveLegs(). Always empty for an email-pulled
     * quote, which keeps deriving its schedule from parsed offer data
     * instead — see TripScheduleResolver. Ordered by leg_number so every
     * consumer (the offer page's Schedule card, the schedule editor, the
     * Quote PDF's Itinerary table) can just iterate the relation directly
     * without re-sorting.
     */
    public function legs(): HasMany
    {
        return $this->hasMany(QuoteRequestLeg::class)->orderBy('leg_number');
    }

    /**
     * The reference aircraft picked for a manually-created quote — gives
     * quote_request_legs' flight-time calculation a cruise speed (see
     * QuoteRequestController::saveLegs()). This relation isn't a link to
     * any QuoteOffer; store() does seed the quote's first offer from the
     * same Tail at creation time, but that offer carries its own tail_id
     * and is edited independently thereafter. Null for an email-pulled
     * quote.
     */
    public function tail(): BelongsTo
    {
        return $this->belongsTo(Tail::class);
    }
}
