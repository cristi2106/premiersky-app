<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RetriesOnReferenceCollision;
use App\Models\Airport;
use App\Models\AircraftSpeedReference;
use App\Models\QuoteOffer;
use App\Models\QuoteRequest;
use App\Models\QuoteRequestLeg;
use App\Models\Tail;
use App\Services\AircraftTypeResolver;
use App\Services\AvinodeQuoteEmailParser;
use App\Services\FlightCalculator;
use App\Services\OfferPhotoResolver;
use App\Services\SequentialReferenceGenerator;
use App\Support\PdfResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class QuoteRequestController extends Controller
{
    use RetriesOnReferenceCollision;

    public function __construct(
        private readonly FlightCalculator $calculator,
        private readonly AircraftTypeResolver $aircraftTypes,
        private readonly OfferPhotoResolver $offerPhotos,
    ) {}

    /**
     * Creates a Quote entirely by hand — for a trip that never came
     * through Avinode/email at all. avinode_trip_id is deliberately left
     * null (see the migration that made it nullable); everything an
     * email-pulled quote would otherwise derive from a parsed itinerary
     * is instead collected on this form as one or more legs and saved via
     * saveLegs() below — see TripScheduleResolver::summarizeLegs(), which
     * is what the offer page's "Schedule" block ends up reading these back
     * through.
     *
     * The `legs` payload is the exact same shape updateSchedule() accepts
     * (the post-creation schedule editor) — CreateManualQuoteModal now
     * builds its legs with the same ContractLegRow the editor uses — so
     * the two go through identical validation and the same saveLegs()
     * path, and can never disagree leg-for-leg.
     *
     * tail_id is required here (not just on the schedule editor) so every
     * leg is calculated immediately — see saveLegs()' own doc comment for
     * why a cruise speed is never optional there. That same Tail is also
     * dropped straight in as the quote's first offer (see
     * createReferenceOffer()), price/commission blank, so the user lands
     * on the offer page with it already there to fill in.
     *
     * Redirects straight to the new quote's own offer page (by id, not
     * trip_id — see QuoteController::index()'s own doc comment), where
     * "Add Offer" (QuoteOfferController::store()) adds any competing
     * options on top of that first one.
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'tail_id' => ['required', 'integer', 'exists:tails,id'],
            'reference_label' => ['nullable', 'string', 'max:255'],
            'legs' => ['required', 'array', 'min:1'],
            'legs.*.departure_airport_id' => ['required', 'integer', 'exists:airports,id'],
            'legs.*.arrival_airport_id' => ['required', 'integer', 'different:legs.*.departure_airport_id', 'exists:airports,id'],
            'legs.*.flight_date' => ['required', 'date_format:Y-m-d'],
            'legs.*.departure_time' => ['required', 'date_format:H:i'],
            'legs.*.pax' => ['required', 'integer', 'min:1'],
        ]);

        $quoteRequest = null;

        DB::transaction(function () use (&$quoteRequest, $data) {
            $quoteRequest = QuoteRequest::create([
                'avinode_trip_id' => null,
                'client_id' => $data['client_id'],
                'tail_id' => $data['tail_id'],
                'reference_label' => $data['reference_label'] !== null && $data['reference_label'] !== ''
                    ? $data['reference_label']
                    : $this->generateReferenceLabel(),
            ]);

            $this->saveLegs($quoteRequest, $data['legs']);
            $this->createReferenceOffer($quoteRequest, $data['tail_id']);
        });

        return Redirect::route('quotes.index', ['quote_request_id' => $quoteRequest->id])
            ->with('success', 'Quote created.');
    }

    /**
     * Drops the quote's reference Tail in as its first offer, right away —
     * offered_price, offered_currency and commission all left null for the
     * user to fill in on the offer page (QuoteOfferCard's inline editor),
     * the same as they would for any other offer. Every "about the
     * aircraft" field is copied from the Tail via QuoteOffer::forTail() —
     * the exact same factory QuoteOfferController::store() ("Add Offer")
     * builds from, so the two paths can't disagree on what gets copied.
     *
     * status flips to 'offers_received' for the same reason "Add Offer"
     * flips it — an offer now exists — and QuoteController::presentQuote()
     * would flip it on the very next page load regardless.
     */
    private function createReferenceOffer(QuoteRequest $quoteRequest, int $tailId): void
    {
        $tail = Tail::with('aircraftSpeedReference:id,type_name')->findOrFail($tailId);

        $offer = QuoteOffer::forTail($tail);
        $offer->quoteRequest()->associate($quoteRequest);
        $offer->save();

        $quoteRequest->update(['status' => 'offers_received']);
    }

    /**
     * The schedule editor for a manually-created quote — unavailable for
     * an email-pulled one, which keeps deriving its schedule from parsed
     * offer data instead (see TripScheduleResolver) and has nothing here
     * to edit in the first place.
     */
    public function editSchedule(QuoteRequest $quoteRequest): Response
    {
        abort_if($quoteRequest->avinode_trip_id !== null, 404);

        $quoteRequest->load(['legs.departureAirport', 'legs.arrivalAirport', 'tail']);

        return Inertia::render('Quotes/Schedule', [
            'quoteRequest' => [
                'id' => $quoteRequest->id,
                'reference_label' => $quoteRequest->reference_label,
                'tail_id' => $quoteRequest->tail_id,
                'tail' => $quoteRequest->tail,
                'legs' => $quoteRequest->legs->map(fn (QuoteRequestLeg $leg) => [
                    'departure_airport_id' => $leg->departure_airport_id,
                    'arrival_airport_id' => $leg->arrival_airport_id,
                    'flight_date' => $leg->flight_date->format('Y-m-d'),
                    'departure_time' => substr($leg->departure_time, 0, 5),
                    'pax' => $leg->pax,
                    'departure_airport' => $leg->departureAirport,
                    'arrival_airport' => $leg->arrivalAirport,
                ])->values()->all(),
            ],
        ]);
    }

    /**
     * Saves the schedule editor's tail + legs — same "delete every leg,
     * recreate them all" approach as ContractController::update() takes
     * with a contract's legs, for the same reason: legs have no identity
     * of their own worth preserving row-by-row (no other table points at
     * one), so reconciling an edited list in place would be
     * meaningfully more code for no real benefit over just replacing it.
     */
    public function updateSchedule(Request $request, QuoteRequest $quoteRequest): RedirectResponse
    {
        abort_if($quoteRequest->avinode_trip_id !== null, 404);

        $data = $request->validate([
            'tail_id' => ['required', 'integer', 'exists:tails,id'],
            'legs' => ['required', 'array', 'min:1'],
            'legs.*.departure_airport_id' => ['required', 'integer', 'exists:airports,id'],
            'legs.*.arrival_airport_id' => ['required', 'integer', 'different:legs.*.departure_airport_id', 'exists:airports,id'],
            'legs.*.flight_date' => ['required', 'date_format:Y-m-d'],
            'legs.*.departure_time' => ['required', 'date_format:H:i'],
            'legs.*.pax' => ['required', 'integer', 'min:1'],
        ]);

        DB::transaction(function () use ($quoteRequest, $data) {
            $quoteRequest->update(['tail_id' => $data['tail_id']]);
            $quoteRequest->legs()->delete();
            $this->saveLegs($quoteRequest, $data['legs']);
        });

        return Redirect::route('quotes.index', ['quote_request_id' => $quoteRequest->id])
            ->with('success', 'Schedule updated.');
    }

    /**
     * Calculates and persists each leg for a manually-created quote, in
     * order — reusing FlightCalculator exactly like
     * ContractController::saveLegs() does, just against the quote's own
     * reference Tail (quote_request_id.tail_id) instead of a contract's
     * committed aircraft_speed_reference_id. Called from both store()
     * (the legs entered at creation time) and updateSchedule() (the full
     * edited list), so the two can never calculate a leg differently from
     * one another.
     *
     * $quoteRequest->tail_id is assumed already set (by the caller, in
     * the same transaction) by the time this runs. The Tail itself can
     * still have no aircraft_speed_reference_id of its own on file — see
     * the nullable-columns migration on tails — in which case there's no
     * cruise speed to calculate with and every leg's calculated trio is
     * left null, same "leave it null rather than guess" stance
     * ContractController::saveLegs() takes when a Contract's own aircraft
     * doesn't confidently match.
     */
    private function saveLegs(QuoteRequest $quoteRequest, array $legs): void
    {
        $tail = Tail::with('aircraftSpeedReference')->find($quoteRequest->tail_id);
        $cruiseSpeedKnots = $tail?->aircraftSpeedReference?->cruise_speed_knots;

        foreach ($legs as $index => $legData) {
            $departureAirport = Airport::findOrFail($legData['departure_airport_id']);
            $arrivalAirport = Airport::findOrFail($legData['arrival_airport_id']);

            $result = null;

            if ($cruiseSpeedKnots !== null) {
                $departureLocal = CarbonImmutable::createFromFormat(
                    'Y-m-d H:i',
                    "{$legData['flight_date']} {$legData['departure_time']}",
                    $departureAirport->timezone,
                );

                $result = $this->calculator->calculate(
                    $departureAirport,
                    $arrivalAirport,
                    $cruiseSpeedKnots,
                    $departureLocal,
                );
            }

            QuoteRequestLeg::create([
                'quote_request_id' => $quoteRequest->id,
                'leg_number' => $index + 1,
                'departure_airport_id' => $departureAirport->id,
                'arrival_airport_id' => $arrivalAirport->id,
                'flight_date' => $legData['flight_date'],
                'departure_time' => $legData['departure_time'],
                'pax' => $legData['pax'],
                'flight_duration_minutes' => $result?->durationMinutes,
                'distance_nm' => $result !== null ? round($result->distanceNauticalMiles, 1) : null,
                'arrival_datetime' => $result?->arrivalLocal->format('Y-m-d H:i:s'),
            ]);
        }
    }

    /**
     * "MANUAL-2026-08-29-01" — restarts from 01 each day, taking the
     * highest existing suffix for today rather than counting rows, same
     * reasoning as SequentialReferenceGenerator (a deleted quote
     * shouldn't free up its number for reuse). Not reused as-is because
     * the format itself differs (daily, not monthly, and no DB-unique
     * constraint backs it — this is a display label the user can always
     * override by typing their own, not a document reference number
     * anything downstream keys off of, so the rare double-submit race
     * producing a duplicate-looking suffix is a cosmetic non-issue, not
     * worth a locked transaction + collision retry over).
     */
    private function generateReferenceLabel(): string
    {
        $prefix = 'MANUAL-'.now()->format('Y-m-d');

        $maxSuffix = QuoteRequest::where('reference_label', 'like', "{$prefix}-%")
            ->pluck('reference_label')
            ->map(function (string $label) {
                preg_match('/(\d+)$/', $label, $matches);

                return isset($matches[1]) ? (int) $matches[1] : 0;
            })
            ->max() ?? 0;

        return sprintf('%s-%02d', $prefix, $maxSuffix + 1);
    }

    /**
     * Tail amenity column => [PDF pill text, icon file in
     * resources/images/pdf-icons]. Same columns as resources/js/tailAmenities.js
     * (the Tails form), but with the client-facing wording used on the quote.
     */
    private const AMENITIES = [
        'wifi' => ['Wi-Fi', 'wifi'],
        'bed' => ['Flat-bed seats', 'bed-double'],
        'galley' => ['Galley', 'cooking-pot'],
        'lavatory' => ['Lavatory', 'toilet'],
        'entertainment_system' => ['Entertainment', 'tv'],
        'pets_allowed' => ['Pets allowed', 'paw-print'],
        'smoking_allowed' => ['Smoking allowed', 'cigarette'],
    ];

    /** Offer catering value => [PDF pill text, icon]. */
    private const CATERING_PILLS = [
        'included' => ['Catering included', 'utensils'],
        'snacks_drinks' => ['Snacks & drinks', 'coffee'],
        'not_included' => ['No catering', 'utensils-crossed'],
    ];

    /**
     * Photo boxes on a quote card, in CSS px — must match the .photo-*
     * widths/height in quotes/pdf.blade.php. The card's inner width is
     * 701px (A4 content width minus the card's 1px borders): exterior
     * 418px + 4px white gap + cabin 279px, or one photo across all 701px.
     * dompdf has no object-fit, so every photo is centre-cropped to its
     * box's exact ratio first (croppedPhotoDataUri) and never stretches.
     */
    private const PHOTO_BOXES = [
        'left' => [418, 200],
        'right' => [279, 200],
        'full' => [701, 200],
    ];

    /** Rendered at 2x the box for print sharpness; JPEG quality 80 keeps the PDF email-sized. */
    private const PHOTO_SCALE = 2;

    private const PHOTO_JPEG_QUALITY = 80;

    /**
     * Attaches (or clears) the client this quote request is for. Plain
     * JSON, matching QuoteOfferController's update — called from the
     * Quotes page's client picker, patches just this one piece of state.
     */
    public function update(Request $request, QuoteRequest $quoteRequest): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
        ]);

        $quoteRequest->update($data);
        $quoteRequest->load('client');

        return response()->json([
            'quoteRequest' => [
                'id' => $quoteRequest->id,
                'client' => $quoteRequest->client ? [
                    'id' => $quoteRequest->client->id,
                    'company_name' => $quoteRequest->client->company_name,
                ] : null,
            ],
        ]);
    }

    /**
     * Removes one trip (or one manually-created quote) from the search
     * history entirely — the QuoteRequest row(s) and every quote_offers
     * row hanging off them.
     *
     * For an email-pulled trip, "row(s)" is plural: a trip ID can still
     * have more than one QuoteRequest on file (legacy case-variant
     * duplicates — see QuoteController::resolveQuoteRequest()). The
     * history list already collapses those into one entry, so deleting
     * must take the whole case-insensitive group with it, otherwise the
     * trip would reappear from a leftover row on the next render. A
     * manually-created quote (avinode_trip_id null) has no such group to
     * begin with — see QuoteController::searchHistory()'s own groupBy —
     * so it's always just the one row; grouping it by trip ID the same
     * way would silently match nothing (every column comparison against
     * NULL is false, never true, even UPPER(NULL) = '') and leave it
     * undeleted despite the redirect looking like success, which is
     * exactly what happened here before this null check existed.
     *
     * quote_offers and quote_request_legs both go with it via their own
     * ON DELETE CASCADE on quote_request_id (see the create_quote_offers
     * and create_quote_request_legs migrations); the explicit deletes
     * here first make that independent of whether SQLite FK enforcement
     * happens to be on for this connection. Nothing else references
     * either table — in particular no column in `contracts`/`contract_legs`
     * points back at a quote (a Contract created by
     * QuoteOfferController::generateContract() copies the values it needs
     * and keeps none of the linkage), so a contract generated from this
     * quote is completely untouched by any of this.
     */
    public function destroy(QuoteRequest $quoteRequest): RedirectResponse
    {
        $label = $quoteRequest->avinode_trip_id !== null
            ? strtoupper($quoteRequest->avinode_trip_id)
            : ($quoteRequest->reference_label ?? 'this quote');

        $requestIds = $quoteRequest->avinode_trip_id !== null
            ? QuoteRequest::whereRaw('UPPER(avinode_trip_id) = ?', [$label])->pluck('id')
            : collect([$quoteRequest->id]);

        DB::transaction(function () use ($requestIds) {
            QuoteOffer::whereIn('quote_request_id', $requestIds)->delete();
            QuoteRequestLeg::whereIn('quote_request_id', $requestIds)->delete();
            QuoteRequest::whereKey($requestIds)->delete();
        });

        return Redirect::route('quotes.index')->with('success', "Removed {$label} from search history.");
    }

    /**
     * Wipes the whole search history — every QuoteRequest and every
     * quote_offers/quote_request_legs row. Same cascade/contract-safety
     * notes as destroy() above; contracts are a separate table with no
     * reference to any of this, so they all survive.
     */
    public function clearHistory(): RedirectResponse
    {
        DB::transaction(function () {
            QuoteOffer::query()->delete();
            QuoteRequestLeg::query()->delete();
            QuoteRequest::query()->delete();
        });

        return Redirect::route('quotes.index')->with('success', 'Search history cleared.');
    }

    /**
     * Streams the client-facing quotation PDF for whichever offers are
     * currently marked `selected`.
     *
     * This is the one place in the app that's actively responsible for
     * *not* leaking operator identity: the query below never selects
     * operator_name, aircraft_registration, or avinode_request_id onto
     * anything handed to the view, and the view itself never receives the
     * QuoteOffer models directly — only the pre-shaped arrays built here.
     */
    public function pdf(QuoteRequest $quoteRequest, AvinodeQuoteEmailParser $parser): SymfonyResponse
    {
        $quoteRequest->load(['client', 'legs.departureAirport', 'legs.arrivalAirport']);

        abort_if($quoteRequest->client === null, 400, 'Select a client before generating a quotation PDF.');

        $selectedOffers = $quoteRequest->offers()
            ->where('selected', true)
            ->with('tail.aircraftSpeedReference')
            ->orderBy('offered_price')
            ->get();

        abort_if($selectedOffers->isEmpty(), 400, 'Select at least one offer before generating a quotation PDF.');

        // A manual quote's auto-created reference offer (see
        // QuoteOffer::forTail()) starts with offered_price/offered_currency
        // both null — meant to be filled in on the offer page afterward —
        // but nothing stops it from being checked "selected" before that
        // happens. Catch that here, before quotation_reference is even
        // assigned or the PDF is attempted: buildOfferForPdf()'s total_price
        // casts a null offered_price to 0.0 (never null), but offered_currency
        // passes straight through, and quotes.pdf's $formatAmount closure is
        // typed (float $amount, string $currency) — a null currency there is
        // a TypeError, not a validation failure. price-block.blade.php has
        // its own null guard as a last-resort backstop, but the real fix is
        // to never let PDF generation start at all.
        $incompleteOffer = $selectedOffers->first(
            fn (QuoteOffer $offer) => $offer->offered_price === null || $offer->offered_currency === null
        );

        abort_if(
            $incompleteOffer !== null,
            400,
            "Offer for {$incompleteOffer?->aircraft_type} is missing a price — please add one before generating the PDF."
        );

        if ($quoteRequest->quotation_reference === null) {
            $this->retryOnReferenceCollision(function () use ($quoteRequest) {
                DB::transaction(function () use ($quoteRequest) {
                    $quoteRequest->update(['quotation_reference' => $this->nextQuotationReference()]);
                });
            });
        }

        $itineraryLegs = $this->buildItineraryLegs($quoteRequest, $selectedOffers->first(), $parser);
        $offers = $selectedOffers->map(fn ($offer) => $this->buildOfferForPdf($offer))->all();

        $viewData = [
            'quoteRequest' => $quoteRequest,
            'client' => $quoteRequest->client,
            'itineraryLegs' => $itineraryLegs,
            // Flight Time column whenever at least one row has a time: a
            // manual quote's calculated legs, or an email quote's own
            // flight time. Hidden only when no source has one at all.
            'showFlightTime' => collect($itineraryLegs)->contains(fn (array $leg) => $leg['flight_duration_minutes'] !== null),
            // Sum of every leg's flight time, under a multi-leg Itinerary
            // table — null (no total row) for a single leg, or when any
            // leg has no time, so the total is never short.
            'totalFlightMinutes' => count($itineraryLegs) > 1
                && collect($itineraryLegs)->every(fn (array $leg) => $leg['flight_duration_minutes'] !== null)
                    ? collect($itineraryLegs)->sum('flight_duration_minutes')
                    : null,
            'offers' => $offers,
        ];

        // Card pages are centred vertically: lay out once to measure each
        // page's cards, then render for real with the padding that centres them.
        $viewData['cardPageOffsets'] = $this->cardPageOffsets($viewData);

        $pdf = Pdf::loadView('quotes.pdf', $viewData);

        // Embed only the glyphs actually used: the full DejaVu Sans + Bold
        // fonts were ~0.9 MB of every quote, more than all the photos
        // together. Quote PDF only -- config/dompdf.php (and so the
        // contract PDF) is left as it is.
        $pdf->setOption('enable_font_subsetting', true);

        $this->stampPageNumbers($pdf);

        return PdfResponse::make($pdf->output(), PdfResponse::filename('Quote', $quoteRequest->quotation_reference));
    }

    /**
     * Content height of a quote PDF page in pt: A4 (841.89pt) minus the
     * @page top/bottom margins in quotes/pdf.blade.php (103px + 44px, at
     * dompdf's 96 dpi = x0.75). Keep in sync with that @page rule.
     */
    private const PDF_CONTENT_HEIGHT_PT = 841.89 - (103 + 44) * 0.75;

    /**
     * Top padding (CSS px) that vertically centres each aircraft-card page
     * between the header and footer. dompdf can't centre vertically itself
     * (vertical-align: middle on a full-height cell breaks its layout), so
     * this lays the PDF out once without offsets, reads each .card-page's
     * real height from dompdf's frame tree, and returns half the leftover
     * space. A page whose cards don't fit gets 0 (plain top alignment).
     *
     * @param  array<string, mixed>  $viewData
     * @return list<int> one offset per card page, in order
     */
    private function cardPageOffsets(array $viewData): array
    {
        $measure = Pdf::loadView('quotes.pdf', ['cardPageOffsets' => []] + $viewData);
        $offsets = [];

        // dompdf frees its frame tree once rendering ends, so heights are
        // read in an end_frame callback while each frame still has them.
        $measure->getDomPDF()->setCallbacks([[
            'event' => 'end_frame',
            'f' => function ($frame) use (&$offsets) {
                $node = $frame->get_node();

                if (! $node instanceof \DOMElement || ! $node->hasAttribute('data-card-page')) {
                    return;
                }

                // A block split over two pages renders twice: keep the first.
                $index = (int) $node->getAttribute('data-card-page');

                if (isset($offsets[$index])) {
                    return;
                }

                $spare = self::PDF_CONTENT_HEIGHT_PT - $frame->get_border_box()[3];
                $offsets[$index] = $spare > 1 ? (int) floor($spare / 2 / 0.75) : 0;
            },
        ]]);

        $measure->render();

        ksort($offsets);

        return array_values($offsets);
    }

    /**
     * Writes "Page X / Y" at the right end of the quotation's one-line
     * footer (pdf.partials.footer-compact) on every page. Done here rather
     * than in CSS because dompdf only knows the page total after layout --
     * CSS counter(pages) renders as 0. Positions mirror the view's CSS:
     * 45px right margin, footer text 8px #9ca3af (px -> pt at dompdf's
     * 96 dpi = x0.75).
     */
    private function stampPageNumbers(\Barryvdh\DomPDF\PDF $pdf): void
    {
        $pdf->render();

        $pdf->getDomPDF()->getCanvas()->page_script(
            function (int $page, int $total, \Dompdf\Canvas $canvas, \Dompdf\FontMetrics $metrics) {
                $text = "Page {$page} / {$total}";
                $font = $metrics->getFont('DejaVu Sans');
                $size = 8 * 0.75;
                $width = $metrics->getTextWidth($text, $font, $size);

                $canvas->text(
                    $canvas->get_width() - 45 * 0.75 - $width,
                    // Same top as the contact text on that line (measured: 23pt
                    // above the bottom edge of an A4 page).
                    $canvas->get_height() - 23,
                    $text,
                    $font,
                    $size,
                    [156 / 255, 163 / 255, 175 / 255],
                );
            }
        );
    }

    /**
     * The Itinerary table's rows — every quote_request_leg, in order, for
     * a manually-created quote (see QuoteRequestController::saveLegs()),
     * or the single itinerary parsed from whichever selected offer sorts
     * first (cheapest) for an email-pulled one, exactly as this method
     * (then named buildItinerary()) always worked — see the class doc on
     * QuoteController for why only one offer's itinerary is shown at all,
     * repeated per option, rather than once per shared schedule.
     *
     * Both branches return the same shape, so quotes.pdf's Itinerary table
     * doesn't need to know which kind of quote it's rendering — only
     * whether to show the Leg column at all (more than one row). Flight
     * time: each leg's calculated duration (manual), or the cheapest
     * offer's own flight time from the email (email-pulled).
     *
     * @return list<array{date: ?string, departure: ?string, arrival: ?string, departure_time: ?string, arrival_time: ?string, pax: ?int, flight_duration_minutes: ?int}>
     */
    private function buildItineraryLegs(QuoteRequest $quoteRequest, QuoteOffer $cheapestOffer, AvinodeQuoteEmailParser $parser): array
    {
        if ($quoteRequest->legs->isNotEmpty()) {
            return $quoteRequest->legs->map(fn (QuoteRequestLeg $leg) => [
                'date' => $leg->flight_date->format('d M Y'),
                'departure' => $this->airportLabel($leg->departureAirport),
                'arrival' => $this->airportLabel($leg->arrivalAirport),
                'departure_time' => substr($leg->departure_time, 0, 5),
                'arrival_time' => $leg->arrival_datetime?->format('H:i'),
                'pax' => $leg->pax,
                'flight_duration_minutes' => $leg->flight_duration_minutes,
            ])->values()->all();
        }

        $parsed = $parser->findOfferItinerary(
            $cheapestOffer->raw_email_body,
            $cheapestOffer->aircraft_type,
            $cheapestOffer->aircraft_registration,
            (float) $cheapestOffer->offered_price
        ) ?? [];

        $legs = $parsed['legs'] ?? [];

        // A multi-leg email: one row per leg, in flight order, each with
        // that leg's own flight time as the operator quoted it.
        if (count($legs) > 1) {
            return array_map(fn (array $leg) => [
                'date' => $leg['date'],
                'departure' => $this->resolveAirportLabel($leg['departure_icao'], $leg['departure_airport']),
                'arrival' => $this->resolveAirportLabel($leg['arrival_icao'], $leg['arrival_airport']),
                'departure_time' => $leg['departure_time'],
                'arrival_time' => $leg['arrival_time'],
                'pax' => $leg['pax'],
                'flight_duration_minutes' => $leg['flight_minutes'],
            ], $legs);
        }

        // A single leg: exactly as it always was.
        return [[
            'date' => $parsed['departure_date'] ?? null,
            'departure' => $this->resolveAirportLabel($parsed['departure_icao'] ?? null, $parsed['departure_airport'] ?? null),
            'arrival' => $this->resolveAirportLabel($parsed['arrival_icao'] ?? null, $parsed['arrival_airport'] ?? null),
            'departure_time' => $parsed['departure_time'] ?? null,
            'arrival_time' => $parsed['arrival_time'] ?? null,
            'pax' => $parsed['pax'] ?? null,
            // The email's own flight time for the same offer the rest of
            // this row is read from ("02:15" on the offer).
            'flight_duration_minutes' => $this->offerFlightMinutes($cheapestOffer),
        ]];
    }

    /**
     * "Sibiu International Airport (LRSB/SBZ)" — identical shape to
     * resolveAirportLabel() below, just starting from an already-resolved
     * Airport model (a quote_request_leg's departure/arrival are always
     * real rows on file — picked via SearchableSelect, not free-text —
     * see QuoteRequestController::store()) instead of an ICAO string that
     * still needs looking up.
     */
    private function airportLabel(Airport $airport): string
    {
        return $airport->name.' ('.($airport->iata_code ?: $airport->icao_code).')';
    }

    /**
     * "<Full airport name> (<IATA or ICAO>)" — identical shape to how
     * Contracts label airports — when the ICAO code matches a row in our
     * own Airports table; otherwise falls back to whatever descriptive
     * text the parser already extracted from the email, so a route we
     * don't have on file yet still shows something sensible.
     */
    private function resolveAirportLabel(?string $icao, ?string $fallback): ?string
    {
        $airport = $icao !== null ? Airport::where('icao_code', $icao)->first() : null;

        if ($airport !== null) {
            return $airport->name.' ('.($airport->iata_code ?: $airport->icao_code).')';
        }

        return $fallback;
    }

    /**
     * Shapes one selected offer into exactly what the quote card may show.
     * Only the client's final price leaves this method (never operator
     * price or commission), and nothing that names the operator or the
     * registration: photos leave as anonymous data URIs, and labels are
     * built here rather than taken from the photo resolver.
     *
     * Sources:
     *  - photos: OfferPhotoResolver (assigned tail -> same operator + type
     *    tail -> aircraft type library), slot 1 = exterior, 2 = cabin;
     *  - seats / cabin / baggage: the aircraft type data
     *    (aircraft_speed_reference) of the assigned tail, or matched by
     *    type name for a floating-fleet offer;
     *  - amenities: the offer's own assigned tail only (never borrowed);
     *  - catering: the offer's own choice.
     * Flight time is deliberately not on the card: it appears once, in
     * the itinerary (see buildItineraryLegs()).
     *
     * @return array{total_price: float, currency: string, aircraft_type: string, category: ?string, photos: list<array{src: string, box: string}>, specs: list<array{label: string, value: string}>, amenities: list<array{label: string, icon: string}>}
     */
    private function buildOfferForPdf(QuoteOffer $offer): array
    {
        $tail = $offer->tail;
        $aircraftType = $this->aircraftTypes->correctBrand($offer->aircraft_type);
        $reference = $tail?->aircraftSpeedReference ?? $this->aircraftTypes->match($aircraftType);
        $resolved = $this->offerPhotos->resolve($offer);

        $amenities = [];

        if ($pill = self::CATERING_PILLS[$offer->catering] ?? null) {
            $amenities[] = ['label' => $pill[0], 'icon' => $this->iconDataUri($pill[1])];
        }

        foreach (self::AMENITIES as $column => [$label, $icon]) {
            if ($tail?->{$column}) {
                $amenities[] = ['label' => $label, 'icon' => $this->iconDataUri($icon)];
            }
        }

        return [
            // final_price = operator price + commission; falls back to the
            // bare offered price if no commission was ever set.
            'total_price' => (float) ($offer->final_price ?? $offer->offered_price),
            'currency' => $offer->offered_currency,
            'aircraft_type' => $aircraftType,
            'category' => $resolved['category'],
            'photos' => $this->buildCardPhotos($resolved['slots']),
            'specs' => $this->buildSpecs($reference),
            'amenities' => $amenities,
        ];
    }

    /**
     * Exterior (slot 1) left + cabin (slot 2) right; a lone photo takes the
     * full card width; none -> [] and the card has no photo row.
     *
     * @param  array<int, array{path: string}|null>  $slots
     * @return list<array{src: string, box: string}>
     */
    private function buildCardPhotos(array $slots): array
    {
        // Only files that actually load count, so a broken upload never
        // leaves an empty half: a lone survivor simply goes full width.
        $paths = array_values(array_filter(
            [$slots[1]['path'] ?? null, $slots[2]['path'] ?? null],
            fn (?string $path) => $path !== null && is_file(Storage::disk('public')->path($path))
                && @getimagesize(Storage::disk('public')->path($path)) !== false
        ));

        $boxes = count($paths) === 2 ? ['left', 'right'] : ['full'];
        $photos = [];

        foreach (array_slice($paths, 0, count($boxes)) as $index => $path) {
            [$width, $height] = self::PHOTO_BOXES[$boxes[$index]];

            if ($src = $this->croppedPhotoDataUri($path, $width, $height)) {
                $photos[] = ['src' => $src, 'box' => $boxes[$index]];
            }
        }

        return $photos;
    }

    /**
     * The card's specs row, in display order; a missing value drops its cell.
     *
     * @return list<array{label: string, value: string}>
     */
    private function buildSpecs(?AircraftSpeedReference $reference): array
    {
        $metres = fn ($value) => $value !== null ? number_format((float) $value, 2).' m' : null;

        $specs = [
            'Seats' => $reference?->seating_capacity ? (string) $reference->seating_capacity : null,
            'Cabin height' => $metres($reference?->cabin_height_m),
            'Cabin width' => $metres($reference?->cabin_width_m),
            'Cabin length' => $metres($reference?->cabin_length_m),
            'Baggage' => $reference?->baggage_capacity_m3 !== null
                ? number_format((float) $reference->baggage_capacity_m3, 2).' m³'
                : null,
        ];

        return collect($specs)
            ->filter(fn ($value) => $value !== null && $value !== '')
            ->map(fn ($value, $label) => ['label' => $label, 'value' => $value])
            ->values()
            ->all();
    }

    /** An offer's own flight time in minutes, parsed from "HH:MM"; null when absent/unreadable. */
    private function offerFlightMinutes(QuoteOffer $offer): ?int
    {
        if (is_string($offer->flight_duration) && preg_match('/^(\d{1,2}):(\d{2})$/', trim($offer->flight_duration), $m)) {
            $minutes = ((int) $m[1]) * 60 + (int) $m[2];

            return $minutes > 0 ? $minutes : null;
        }

        return null;
    }

    /** An amenity icon (resources/images/pdf-icons) as an inline SVG data URI. */
    private function iconDataUri(string $name): string
    {
        static $cache = [];

        return $cache[$name] ??= 'data:image/svg+xml;base64,'.base64_encode(
            (string) file_get_contents(resource_path("images/pdf-icons/{$name}.svg"))
        );
    }

    /**
     * Embeds a photo as a JPEG data URI, centre-cropped to exactly the
     * box's aspect ratio and resampled to PHOTO_SCALE x the box size, at
     * PHOTO_JPEG_QUALITY. Stands in for object-fit: cover (dompdf has none)
     * and keeps the PDF small: original uploads are never embedded. Data
     * URIs also mean no file name ever reaches the PDF.
     */
    private function croppedPhotoDataUri(?string $storagePath, int $boxWidth, int $boxHeight): ?string
    {
        if ($storagePath === null) {
            return null;
        }

        // Via the disk (root: storage/app/public) so it reads the same
        // files the resolver checked for.
        $absolutePath = Storage::disk('public')->path($storagePath);

        if (! is_file($absolutePath) || ($info = @getimagesize($absolutePath)) === false) {
            return null;
        }

        [$sourceWidth, $sourceHeight, $type] = $info;

        $source = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($absolutePath),
            IMAGETYPE_PNG => @imagecreatefrompng($absolutePath),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($absolutePath) : false,
            default => false,
        };

        if (! $source) {
            return null;
        }

        // Centre-crop to the box ratio...
        $targetRatio = $boxWidth / $boxHeight;

        if ($sourceWidth / $sourceHeight > $targetRatio) {
            $cropHeight = $sourceHeight;
            $cropWidth = (int) round($sourceHeight * $targetRatio);
            $cropX = (int) round(($sourceWidth - $cropWidth) / 2);
            $cropY = 0;
        } else {
            $cropWidth = $sourceWidth;
            $cropHeight = (int) round($sourceWidth / $targetRatio);
            $cropX = 0;
            $cropY = (int) round(($sourceHeight - $cropHeight) / 2);
        }

        // ...then resample to 2x the box (never upscale beyond the crop).
        $renderWidth = min($boxWidth * self::PHOTO_SCALE, $cropWidth);
        $renderHeight = (int) round($renderWidth / $targetRatio);

        $destination = imagecreatetruecolor($renderWidth, $renderHeight);
        imagecopyresampled(
            $destination, $source,
            0, 0, $cropX, $cropY,
            $renderWidth, $renderHeight, $cropWidth, $cropHeight
        );

        ob_start();
        imagejpeg($destination, null, self::PHOTO_JPEG_QUALITY);
        $bytes = ob_get_clean();

        imagedestroy($source);
        imagedestroy($destination);

        return 'data:image/jpeg;base64,'.base64_encode($bytes);
    }

    /**
     * Auto-generates the next quotation reference as "MM-YYYY/QNN", where
     * NN restarts from 01 each calendar month — same shape as
     * ContractController::nextReferenceNumber(), with a "Q" marker so the
     * two sequences (and the documents they identify) are never
     * ambiguous with one another. Deliberately independent of the Avinode
     * trip ID, which never appears on this document at all.
     *
     * See SequentialReferenceGenerator for why this is a max-suffix
     * lookup rather than a row count, and retryOnReferenceCollision() at
     * this method's call site for how a same-instant collision with
     * another request is handled.
     */
    private function nextQuotationReference(): string
    {
        return SequentialReferenceGenerator::next(QuoteRequest::class, 'quotation_reference', 'Q');
    }
}
