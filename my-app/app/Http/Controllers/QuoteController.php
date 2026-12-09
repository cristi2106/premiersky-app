<?php

namespace App\Http\Controllers;

use App\Models\Contract;
use App\Models\QuoteRequest;
use App\Models\Trip;
use App\Services\QuoteEmailSearcher;
use App\Services\QuoteOfferImporter;
use App\Services\QuoteOfferPresenter;
use App\Services\QuoteRouteSummary;
use App\Services\TripScheduleResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class QuoteController extends Controller
{
    /**
     * The Quotes module: paste an Avinode trip ID, pull every matching
     * email from the mailbox, parse whichever ones have an ACCEPTED
     * aircraft line into quote_offers, and show both — the structured
     * offers (the main event) and the raw matched emails underneath (kept
     * for reference/audit, and because not every match necessarily has an
     * accepted offer — a declines-only email still matched the search but
     * legitimately produces zero offers).
     *
     * A quote can also be opened directly by its own id — /quotes/{id}
     * (show()) or the older `quote_request_id` query parameter — the only
     * way to open a manually-created quote (see
     * QuoteRequestController::store()), which has no avinode_trip_id to
     * resolve or search the mailbox by at all, and how the Quotes list
     * opens every row. Pulling again still goes through trip_id, since
     * only a real trip id can be searched against the mailbox at all.
     *
     * With neither a trip_id nor a quote id, this is the Quotes list —
     * see quoteList().
     */
    public function index(
        Request $request,
        QuoteEmailSearcher $searcher,
        QuoteOfferImporter $importer,
        QuoteOfferPresenter $presenter,
        TripScheduleResolver $scheduleResolver,
        QuoteRouteSummary $routeSummary
    ): Response {
        // Uppercased once, up front, so every use below — searching,
        // resolving/creating the QuoteRequest, and the value sent back to
        // the page — agrees on one casing. Avinode trip IDs are otherwise
        // case-insensitive (the mailbox search already treats them that
        // way — see QuoteEmailSearcher), so without this, searching the
        // same trip under different casing used to create a separate
        // duplicate QuoteRequest each time. See resolveQuoteRequest().
        $tripId = strtoupper(trim((string) $request->query('trip_id', '')));
        $quoteRequestId = $request->query('quote_request_id');

        if ($tripId === '' && $quoteRequestId === null) {
            return $this->quoteList($request, $routeSummary);
        }

        // Load whatever's already stored for that trip without hitting the
        // mailbox again (older links back to a quote use it). The pull
        // form omits this flag to run a normal live pull.
        $viewOnly = $request->boolean('view');
        $emails = [];
        $totalMatches = 0;
        $truncated = false;
        $searchScope = null;
        $searchError = null;
        $pulled = false;
        $offers = [];
        $quoteRequestData = null;

        if ($quoteRequestId !== null) {
            $quoteRequest = QuoteRequest::find($quoteRequestId);

            if ($quoteRequest !== null) {
                $tripId = strtoupper((string) $quoteRequest->avinode_trip_id);
                [$offers, $quoteRequestData] = $this->presentQuote($quoteRequest, $presenter, $scheduleResolver);
            }
        } elseif ($tripId !== '') {
            // Which step was running when something threw — only a failure
            // inside the mailbox search is an IMAP problem; anything else
            // (saving offers, building the page) used to be reported as
            // one too, which sent people to check IMAP settings that were
            // fine. The real exception is always in the log either way.
            $stage = 'saving';

            try {
                $quoteRequest = $this->resolveQuoteRequest($tripId);

                // A trip ID with no history yet always pulls regardless of
                // the view flag — there's nothing stored to show otherwise.
                $pulled = ! $viewOnly || $quoteRequest->wasRecentlyCreated;

                if ($pulled) {
                    $stage = 'mailbox';
                    $result = $searcher->search($tripId);
                    $stage = 'saving';
                    $emails = $result['emails'];
                    $totalMatches = $result['total_matches'];
                    $truncated = $result['truncated'];
                    $searchScope = $result['search_scope'];

                    $importer->importFromEmails($quoteRequest, $emails);
                    $routeSummary->refresh($quoteRequest);
                }

                [$offers, $quoteRequestData] = $this->presentQuote($quoteRequest, $presenter, $scheduleResolver);
            } catch (Throwable $e) {
                Log::error('quotes: email pull failed', [
                    'trip_id' => $tripId,
                    'stage' => $stage,
                    'message' => $e->getMessage(),
                ]);

                $searchError = $stage === 'mailbox'
                    ? 'Could not reach the mailbox. Check the IMAP settings and try again.'
                    : 'The mailbox was reached, but the offers could not be saved or displayed. Details are in the application log.';
            }
        }

        return Inertia::render('Quotes/Index', [
            'tripId' => $tripId,
            'emails' => $emails,
            'totalMatches' => $totalMatches,
            'truncated' => $truncated,
            'searchScope' => $searchScope,
            'searchError' => $searchError,
            'pulled' => $pulled,
            'offers' => $offers,
            'quoteRequest' => $quoteRequestData,
            // Set only when QuoteOfferController::generateContract() bails
            // out before creating anything (no confident schedule to build
            // a leg from) and redirects back here — see that method's own
            // doc comment for why that specific case can't just land on
            // the Contract edit page like everything else.
            'contractError' => session('contractError'),
        ]);
    }

    /**
     * Loads a QuoteRequest's offers and shapes the page's `quoteRequest`
     * prop — shared by both ways index() can end up with one: a trip_id
     * pull/view and a direct quote_request_id load. Also applies the
     * "at least one offer means offers received" status flip, which
     * applies identically either way (an offer is an offer, whichever
     * page action added it).
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    private function presentQuote(
        QuoteRequest $quoteRequest,
        QuoteOfferPresenter $presenter,
        TripScheduleResolver $scheduleResolver
    ): array {
        $offerModels = $quoteRequest->offers()->with('tail')->orderBy('offered_price')->get();

        if ($offerModels->isNotEmpty() && $quoteRequest->status !== 'offers_received') {
            $quoteRequest->update(['status' => 'offers_received']);
        }

        $offers = $offerModels->map(fn ($offer) => $presenter->present($offer))->all();

        $quoteRequest->load(['client', 'legs.departureAirport', 'legs.arrivalAirport']);

        $quoteRequestData = [
            'id' => $quoteRequest->id,
            'reference' => $quoteRequest->displayReference(),
            // The contract(s) of the same trip, linked from the quote page.
            'trip_contracts' => $quoteRequest->trip_id === null ? [] : Contract::where('trip_id', $quoteRequest->trip_id)
                ->orderBy('version')
                ->get(['id', 'reference'])
                ->map(fn (Contract $contract) => ['id' => $contract->id, 'reference' => $contract->reference])
                ->all(),
            'avinode_trip_id' => $quoteRequest->avinode_trip_id,
            'reference_label' => $quoteRequest->reference_label,
            'client' => $quoteRequest->client ? [
                'id' => $quoteRequest->client->id,
                'company_name' => $quoteRequest->client->company_name,
            ] : null,
            'schedule' => $quoteRequest->legs->isNotEmpty()
                ? $scheduleResolver->summarizeLegs($quoteRequest->legs)
                : $scheduleResolver->resolve($offers),
            // An email the parser couldn't read in full for at least one
            // offer — shown as "Some legs may be missing" on the page
            // rather than leaving a short schedule looking complete. Only
            // email-sourced offers have a parsed itinerary to flag.
            'legs_warning' => $quoteRequest->legs->isEmpty() && collect($offers)->contains(
                fn (array $offer) => $offer['source'] === 'email' && ($offer['itinerary']['legs_incomplete'] ?? false)
            ),
        ];

        return [$offers, $quoteRequestData];
    }

    /**
     * The quote a pull of this (already-uppercased) Avinode trip ID goes
     * into: the latest quote of the trip holding that Avinode ID, so
     * pulling again never starts a second trip. A trip whose quotes were
     * all deleted gets a new one on the same Trip ID ("K7QX-Q2"); an
     * Avinode ID never seen before starts a trip (see QuoteRequest).
     *
     * Quotes from before trips existed have no trip yet (until
     * trips:backfill): those are still matched on their own Avinode ID,
     * the one with the most offers winning, as before.
     *
     * Never called for a manually-created quote (avinode_trip_id null).
     */
    private function resolveQuoteRequest(string $tripId): QuoteRequest
    {
        $trip = Trip::forAvinodeId($tripId);

        $existing = $trip !== null
            ? $trip->quoteRequests()->reorder('version', 'desc')->first()
            : QuoteRequest::whereNull('trip_id')
                ->where('avinode_trip_id', $tripId)
                ->withCount('offers')
                ->orderByDesc('offers_count')
                ->orderByDesc('updated_at')
                ->first();

        return $existing ?? QuoteRequest::create(['avinode_trip_id' => $tripId]);
    }


    /**
     * One quote, by its own id — where the Quotes list's Open/Edit go, and
     * where every action on a quote returns to, so the browser's Back
     * button lands on the list page it came from.
     */
    public function show(
        Request $request,
        QuoteRequest $quoteRequest,
        QuoteEmailSearcher $searcher,
        QuoteOfferImporter $importer,
        QuoteOfferPresenter $presenter,
        TripScheduleResolver $scheduleResolver,
        QuoteRouteSummary $routeSummary
    ): Response {
        $request->query->remove('trip_id');
        $request->query->set('quote_request_id', (string) $quoteRequest->id);

        return $this->index($request, $searcher, $importer, $presenter, $scheduleResolver, $routeSummary);
    }

    /**
     * The Quotes list: every quote, newest first, 20 per page, searchable
     * by our reference / Trip ID (any casing), Avinode trip ID, old quote
     * number, client and airport, filterable by
     * status and first-flight date range. Paged and filtered in the
     * database; the query string carries page, search and filters, so a
     * page link, Back from a quote, or a reload all keep them.
     *
     * Client-facing figures only: no operator price or commission here.
     */
    private function quoteList(Request $request, QuoteRouteSummary $routeSummary): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(QuoteRequest::LIST_STATUSES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $search = trim((string) ($filters['search'] ?? ''));

        $quotes = QuoteRequest::query()
            ->with(['client:id,company_name', 'trip.contracts:id,trip_id,version,reference,signed_at'])
            ->withCount([
                'offers',
                'offers as selected_offers_count' => fn (Builder $q) => $q->where('selected', true),
                'offers as unpriced_selected_offers_count' => fn (Builder $q) => $q->where('selected', true)
                    ->where(fn (Builder $q) => $q->whereNull('offered_price')->orWhereNull('offered_currency')),
            ])
            ->when($search !== '', function (Builder $query) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';

                $query->where(fn (Builder $q) => $q
                    ->where('reference', 'like', $like)
                    ->orWhere('avinode_trip_id', 'like', $like)
                    ->orWhere('reference_label', 'like', $like)
                    ->orWhere('quotation_reference', 'like', $like)
                    ->orWhere('route_search', 'like', $like)
                    ->orWhereHas('client', fn (Builder $c) => $c->where('company_name', 'like', $like)));
            })
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->withListStatus($status))
            ->when($filters['from'] ?? null, fn (Builder $q, string $from) => $q->whereDate('first_flight_date', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, string $to) => $q->whereDate('first_flight_date', '<=', $to))
            ->latest('created_at')
            ->latest('id')
            ->paginate(20)
            ->onEachSide(1)
            ->withQueryString();

        return Inertia::render('Quotes/List', [
            'quotes' => $quotes->through(fn (QuoteRequest $quoteRequest) => $this->listRow($quoteRequest, $routeSummary)),
            'filters' => [
                'search' => $search,
                'status' => $filters['status'] ?? '',
                'from' => $filters['from'] ?? '',
                'to' => $filters['to'] ?? '',
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function listRow(QuoteRequest $quoteRequest, QuoteRouteSummary $routeSummary): array
    {
        // Stored summary when there is one; otherwise worked out just for
        // this row (a quote from before the summary was stored), so the
        // row still shows its route until quotes:backfill-route-summary
        // is run.
        $route = $quoteRequest->leg_count !== null
            ? $quoteRequest->only(['first_flight_date', 'route_departure_icao', 'route_arrival_icao', 'leg_count'])
            : $routeSummary->compute($quoteRequest);

        $firstFlightDate = $route['first_flight_date'] ?? null;

        return [
            'id' => $quoteRequest->id,
            'avinode_trip_id' => $quoteRequest->avinode_trip_id,
            'reference_label' => $quoteRequest->reference_label,
            'quotation_reference' => $quoteRequest->quotation_reference,
            // Ours ("K7QX-Q1"), or the old number before trips existed.
            'reference' => $quoteRequest->displayReference(),
            'is_manual' => $quoteRequest->avinode_trip_id === null,
            // Delete protection: a signed contract blocks it; an unsigned
            // one is named in the confirmation (it stays).
            'has_signed_contract' => $quoteRequest->hasSignedContract(),
            'contract_references' => $quoteRequest->tripContracts()->pluck('reference')->filter()->values()->all(),
            'client_name' => $quoteRequest->client?->company_name,
            'departure_icao' => $route['route_departure_icao'],
            'arrival_icao' => $route['route_arrival_icao'],
            'extra_legs' => max(((int) $route['leg_count']) - 1, 0),
            'first_flight_date' => $firstFlightDate !== null
                ? Carbon::parse($firstFlightDate)->format('d M Y')
                : null,
            'offers_count' => $quoteRequest->offers_count,
            'status' => $quoteRequest->listStatus(),
            'created_at' => $quoteRequest->created_at?->format('d M Y'),
            // The same conditions QuoteRequestController::pdf() checks
            // before generating, so the button is only live when it works.
            'can_download_pdf' => $quoteRequest->client_id !== null
                && $quoteRequest->selected_offers_count > 0
                && $quoteRequest->unpriced_selected_offers_count === 0,
        ];
    }
}
