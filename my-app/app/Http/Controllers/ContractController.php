<?php

namespace App\Http\Controllers;

use App\Models\Airport;
use App\Models\AircraftSpeedReference;
use App\Models\Contract;
use App\Models\ContractLeg;
use App\Services\ContractDocument;
use App\Services\ContractSigningService;
use App\Services\FlightCalculator;
use App\Support\PdfResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use App\Models\QuoteRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class ContractController extends Controller
{
    public function __construct(
        private readonly FlightCalculator $calculator,
        private readonly ContractSigningService $signing,
    ) {}

    /**
     * The Contracts list: newest first, 25 per page, searchable by our
     * reference / Trip ID ("K7QX", "k7qx-c"), the old contract number,
     * the client and the trip's Avinode ID. The search stays in the URL.
     */
    public function index(Request $request): Response
    {
        $this->signing->expireStale();

        $search = trim((string) $request->query('search', ''));

        $contracts = Contract::query()
            ->with(['client', 'legs.departureAirport', 'legs.arrivalAirport'])
            ->when($search !== '', function (Builder $query) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';

                $query->where(fn (Builder $q) => $q
                    ->where('reference', 'like', $like)
                    ->orWhere('reference_number', 'like', $like)
                    ->orWhereHas('client', fn (Builder $c) => $c->where('company_name', 'like', $like))
                    ->orWhereHas('trip', fn (Builder $t) => $t->where('avinode_trip_id', 'like', $like)));
            })
            ->latest('created_at')
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('Contracts/Index', [
            'contracts' => $contracts->through(function (Contract $contract) {
                $firstLeg = $contract->legs->first();
                $lastLeg = $contract->legs->last();

                return [
                    'id' => $contract->id,
                    // Ours ("K7QX-C"), or the old number before trips existed.
                    'reference' => $contract->displayReference(),
                    'client_name' => $contract->client->company_name ?? 'Untitled client',
                    'status' => $contract->status,
                    'signature_status' => $contract->signature_status,
                    'can_delete' => ! $contract->isLocked(),
                    'flight_date' => $firstLeg?->flight_date?->format('Y-m-d'),
                    'departure_icao' => $firstLeg?->departureAirport?->icao_code,
                    'arrival_icao' => $lastLeg?->arrivalAirport?->icao_code,
                    'extra_legs' => max($contract->legs->count() - 1, 0),
                ];
            }),
            'filters' => ['search' => $search],
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(): Response
    {
        return Inertia::render('Contracts/Create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        // Created directly, so it starts its own trip ("K7QX-C") — see Contract.
        DB::transaction(function () use ($data) {
            $contract = Contract::create([
                'client_id' => $data['client_id'],
                'aircraft_speed_reference_id' => $data['aircraft_speed_reference_id'],
                'price' => $data['price'],
                'currency' => $data['currency'],
                'vat_percentage' => $data['vat_percentage'],
                'special_information' => $data['special_information'] ?? null,
                'cancellation_policy' => $data['cancellation_policy'] ?? null,
            ]);

            $this->saveLegs($contract, $data['legs']);
        });

        return Redirect::route('contracts.index')->with('success', 'Contract created.');
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Contract $contract): Response
    {
        $this->signing->expireStale($contract->id);
        $contract->refresh()->load(['legs.departureAirport', 'legs.arrivalAirport']);

        return Inertia::render('Contracts/Edit', [
            'signing' => $this->signingProps($contract),
            // Set when QuoteOfferController::generateContract() just
            // redirected here from the Quotes module — see its own doc
            // comment for why this landing page, specifically, is the
            // review step for a best-effort-matched draft.
            'status' => session('status'),
            // The quote(s) of the same trip, linked from the contract page.
            'tripQuotes' => $contract->trip_id === null ? [] : QuoteRequest::where('trip_id', $contract->trip_id)
                ->orderBy('version')
                ->get(['id', 'reference'])
                ->map(fn (QuoteRequest $quote) => ['id' => $quote->id, 'reference' => $quote->reference])
                ->all(),
            'contract' => [
                'id' => $contract->id,
                'reference' => $contract->displayReference(),
                'client_id' => $contract->client_id,
                'aircraft_speed_reference_id' => $contract->aircraft_speed_reference_id,
                'price' => $contract->price,
                'currency' => $contract->currency,
                'vat_percentage' => $contract->vat_percentage,
                'special_information' => $contract->special_information,
                'cancellation_policy' => $contract->cancellation_policy,
                'status' => $contract->status,
                'client' => $contract->client()->select(['id', 'company_name'])->first(),
                'aircraft' => $contract->aircraft()->select(['id', 'type_name'])->first(),
                'legs' => $contract->legs->map(fn (ContractLeg $leg) => [
                    'departure_airport_id' => $leg->departure_airport_id,
                    'arrival_airport_id' => $leg->arrival_airport_id,
                    'flight_date' => $leg->flight_date->format('Y-m-d'),
                    'departure_time' => substr($leg->departure_time, 0, 5),
                    'pax' => $leg->pax,
                    'departure_airport' => $leg->departureAirport,
                    'arrival_airport' => $leg->arrivalAirport,
                ])->all(),
            ],
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Contract $contract): RedirectResponse
    {
        abort_if($contract->isLocked(), 403, 'This contract is signed and can no longer be edited.');

        $data = $this->validated($request);
        $linkCancelled = false;

        DB::transaction(function () use ($contract, $data, &$linkCancelled) {
            // The client signs a frozen snapshot; once the contract changes,
            // an open link would be for an outdated version.
            $linkCancelled = $this->signing->cancelActive($contract, 'contract_edited');

            $contract->update([
                'client_id' => $data['client_id'],
                'aircraft_speed_reference_id' => $data['aircraft_speed_reference_id'],
                'price' => $data['price'],
                'currency' => $data['currency'],
                'vat_percentage' => $data['vat_percentage'],
                'special_information' => $data['special_information'] ?? null,
                'cancellation_policy' => $data['cancellation_policy'] ?? null,
                'status' => $data['status'] ?? $contract->status,
            ]);

            $contract->legs()->delete();
            $this->saveLegs($contract, $data['legs']);
        });

        if ($linkCancelled) {
            return Redirect::route('contracts.edit', $contract)->with(
                'error',
                'Contract updated. The signing link was cancelled because the contract changed — send a new one.',
            );
        }

        return Redirect::route('contracts.index')->with('success', 'Contract updated.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Contract $contract): RedirectResponse
    {
        // Signed: never deletable, whichever way the request arrives.
        if ($contract->isLocked()) {
            return Redirect::route('contracts.index')->with('error', "{$contract->displayReference()} is signed and can't be deleted.");
        }

        $contract->delete();

        return Redirect::route('contracts.index')->with('success', 'Contract deleted.');
    }

    /**
     * Stream the charter agreement PDF for the given contract.
     */
    public function pdf(Contract $contract): SymfonyResponse
    {
        // Once signed, "the PDF" is the signed original — never a re-render
        // from live data that may have drifted (e.g. client address edits).
        if ($contract->isLocked() && ($signed = $contract->signedSignatureRequest()->first())?->signed_pdf_path) {
            return PdfResponse::fromDisk(
                ContractSigningService::DISK,
                $signed->signed_pdf_path,
                ContractSigningService::filenameFor($signed->snapshotData(), signed: true),
            );
        }

        $pdf = Pdf::loadView('contracts.pdf', ['doc' => ContractDocument::fromContract($contract)]);

        return PdfResponse::make($pdf->output(), PdfResponse::filename('Contract', $contract->displayReference()));
    }

    /**
     * Everything the Edit page's Signature panel needs.
     */
    private function signingProps(Contract $contract): array
    {
        $tz = config('app.display_timezone');
        $fmt = fn ($dt) => $dt?->copy()->setTimezone($tz)->format('d M Y, H:i T');

        $active = $contract->activeSignatureRequest()->first();
        $signed = $contract->signedSignatureRequest()->first();
        $last = $active ?? $signed ?? $contract->signatureRequests()->first();

        return [
            'status' => $contract->signature_status,
            'locked' => $contract->isLocked(),
            // Present only on the redirect right after creation (flashed once).
            'new_link' => session('signing_link'),
            'expiry_presets' => config('signing.expiry_presets'),
            'default_expiry' => (string) config('signing.default_expiry_hours'),
            'active' => $active ? [
                'status' => $active->status,
                'created_at' => $fmt($active->created_at),
                'expires_at' => $fmt($active->expires_at),
                'expires_at_iso' => $active->expires_at->toIso8601String(),
                'first_viewed_at' => $fmt($active->first_viewed_at),
                'last_viewed_at' => $fmt($active->last_viewed_at),
                'view_count' => $active->view_count,
            ] : null,
            'last_closed' => (! $active && ! $signed && $last) ? [
                'status' => $last->status,
                'reason' => $last->cancel_reason,
                'at' => $fmt($last->cancelled_at ?? $last->expires_at),
            ] : null,
            'signed' => $signed ? [
                'signer_name' => $signed->signer_name,
                'signed_at' => $fmt($signed->signed_at),
                'signed_at_utc' => $signed->signed_at->copy()->utc()->format('Y-m-d H:i:s').' UTC',
                'ip' => $signed->signer_ip,
                'user_agent' => $signed->signer_user_agent,
                'document_id' => $signed->documentId(),
                'snapshot_hash' => $signed->snapshot_hash,
                'signed_pdf_hash' => $signed->signed_pdf_hash,
                'signature_url' => route('contracts.signature-image', $contract),
            ] : null,
        ];
    }

    /**
     * Calculate and persist each leg for a contract, in order, reusing the
     * same FlightCalculator the standalone Flight Calculator page and its
     * live per-leg preview both call.
     */
    private function saveLegs(Contract $contract, array $legs): void
    {
        $aircraft = AircraftSpeedReference::findOrFail($contract->aircraft_speed_reference_id);

        foreach ($legs as $index => $legData) {
            $departureAirport = Airport::findOrFail($legData['departure_airport_id']);
            $arrivalAirport = Airport::findOrFail($legData['arrival_airport_id']);

            $departureLocal = CarbonImmutable::createFromFormat(
                'Y-m-d H:i',
                "{$legData['flight_date']} {$legData['departure_time']}",
                $departureAirport->timezone,
            );

            $result = $this->calculator->calculate(
                $departureAirport,
                $arrivalAirport,
                $aircraft->cruise_speed_knots,
                $departureLocal,
            );

            ContractLeg::create([
                'contract_id' => $contract->id,
                'leg_number' => $index + 1,
                'departure_airport_id' => $departureAirport->id,
                'arrival_airport_id' => $arrivalAirport->id,
                'flight_date' => $legData['flight_date'],
                'departure_time' => $legData['departure_time'],
                'pax' => $legData['pax'],
                'flight_duration_minutes' => $result->durationMinutes,
                'distance_nm' => round($result->distanceNauticalMiles, 1),
                'arrival_datetime' => $result->arrivalLocal->format('Y-m-d H:i:s'),
            ]);
        }
    }

    /**
     * Validate the incoming request data for storing/updating a contract
     * and its legs.
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'aircraft_speed_reference_id' => ['required', 'integer', 'exists:aircraft_speed_reference,id'],
            'price' => ['required', 'numeric', 'min:0'],
            'currency' => ['required', Rule::in(['EUR', 'RON', 'USD'])],
            'vat_percentage' => ['required', 'numeric', 'min:0', 'max:100'],
            'special_information' => ['nullable', 'string'],
            'cancellation_policy' => ['nullable', 'string'],
            'status' => ['sometimes', 'required', Rule::in(['draft', 'confirmed', 'completed'])],
            'legs' => ['required', 'array', 'min:1'],
            'legs.*.departure_airport_id' => ['required', 'integer', 'exists:airports,id'],
            'legs.*.arrival_airport_id' => ['required', 'integer', 'different:legs.*.departure_airport_id', 'exists:airports,id'],
            'legs.*.flight_date' => ['required', 'date_format:Y-m-d'],
            'legs.*.departure_time' => ['required', 'date_format:H:i'],
            'legs.*.pax' => ['required', 'integer', 'min:1'],
        ]);
    }
}
