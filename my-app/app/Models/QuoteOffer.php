<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuoteOffer extends Model
{
    public const COMMISSION_TYPES = ['percentage', 'fixed'];

    /**
     * 'email' — parsed out of an Avinode email by QuoteOfferImporter.
     * 'manual' — entered by hand via QuoteOfferController::store(), for an
     * operator that responded by phone or another channel. See the
     * migration that added this column for the backfill/default split.
     */
    public const SOURCES = ['email', 'manual'];

    /** null = photos chosen automatically; otherwise a manual override. */
    public const PHOTO_SOURCES = ['tail', 'library'];

    /**
     * Catering on the flight (stored key => label). NULL = not chosen, and
     * the quote PDF shows no catering pill. The PDF's own pill wording
     * lives in QuoteRequestController::CATERING_PILLS.
     */
    public const CATERING_OPTIONS = [
        'included' => 'Included',
        'not_included' => 'Not included',
        'snacks_drinks' => 'Snacks and drinks only',
    ];

    protected $fillable = [
        'quote_request_id',
        'avinode_request_id',
        'operator_name',
        'aircraft_type',
        'aircraft_registration',
        'offered_price',
        'operator_price',
        'offered_currency',
        'year_of_make',
        'max_pax',
        'distance_nm',
        'flight_duration',
        'raw_email_body',
        'tail_id',
        'commission_type',
        'commission_value',
        'final_price',
        'selected',
        'source',
        'photo_source',
        'photo_tail_id',
        'catering',
    ];

    protected $casts = [
        'offered_price' => 'decimal:2',
        'operator_price' => 'decimal:2',
        'commission_value' => 'decimal:2',
        'final_price' => 'decimal:2',
        'selected' => 'boolean',
    ];

    public function quoteRequest(): BelongsTo
    {
        return $this->belongsTo(QuoteRequest::class);
    }

    public function tail(): BelongsTo
    {
        return $this->belongsTo(Tail::class);
    }

    /**
     * The tail whose photos were picked by hand for this offer (see
     * photo_source) — not the offer's own aircraft; that's tail().
     */
    public function photoTail(): BelongsTo
    {
        return $this->belongsTo(Tail::class, 'photo_tail_id');
    }

    /**
     * A new (unsaved) manually-sourced offer with every "about the
     * aircraft" field copied from a Tail's own record — operator, type,
     * registration, year, seats — so a hand-built offer can never
     * disagree with what the Tails module has on file. Price, currency
     * and commission are deliberately left for the caller: the "Add
     * Offer" form (QuoteOfferController::store()) fills a price in up
     * front, while a manual quote's auto-created reference offer
     * (QuoteRequestController::store()) leaves them null for the user to
     * enter on the offer page. raw_email_body is '' and source 'manual'
     * either way — there's no source email for either path.
     *
     * Reads $tail->aircraftSpeedReference; eager-load it
     * (with('aircraftSpeedReference:id,type_name')) at the call site.
     */
    public static function forTail(Tail $tail): self
    {
        return new self([
            'operator_name' => $tail->operator,
            'aircraft_type' => $tail->aircraftSpeedReference?->type_name ?? $tail->category ?? 'Unknown type',
            'aircraft_registration' => $tail->tail,
            'year_of_make' => $tail->year_of_make !== null ? (string) $tail->year_of_make : null,
            'max_pax' => $tail->max_pax,
            'raw_email_body' => '',
            'tail_id' => $tail->id,
            'source' => 'manual',
        ]);
    }

    /**
     * operator_price plus commission, per the chosen commission type.
     * Returns null until both a type and a value are set — or if there's
     * no operator price yet at all (a manual quote's auto-created
     * reference offer starts with none; see forTail()). Negative values
     * are allowed (a discount below the operator's price).
     *
     * This is the forward direction only (commission -> price). When the
     * user types the client Price instead, the controller stores that
     * figure as given and the card derives the commission backwards, so
     * rounding in a percentage never nudges the price they typed. The PDF
     * shows final_price as a single combined total — never labelled
     * "commission".
     */
    public function calculateFinalPrice(): ?string
    {
        if ($this->operator_price === null || $this->commission_type === null || $this->commission_value === null) {
            return null;
        }

        $price = (float) $this->operator_price;
        $value = (float) $this->commission_value;

        $final = $this->commission_type === 'percentage'
            ? $price * (1 + $value / 100)
            : $price + $value;

        return number_format($final, 2, '.', '');
    }
}
