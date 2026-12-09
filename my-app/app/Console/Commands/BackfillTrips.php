<?php

namespace App\Console\Commands;

use App\Models\Contract;
use App\Models\QuoteRequest;
use App\Models\Trip;
use App\Services\QuoteRouteSummary;
use App\Services\TripCode;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Gives quotes and contracts from before trips existed their Trip ID and
 * reference ("K7QX-Q1", "K7QX-C").
 *
 * - Quotes with the same Avinode trip ID (any casing) share one trip,
 *   numbered Q1, Q2… in the order they were created. A manual quote gets
 *   its own trip.
 * - A contract joins the trip of the quote it came from: the one quote
 *   (or Avinode trip) with the same client, first flight date and route,
 *   created before it. --link=<contract id>:<quote id> sets it by hand;
 *   a contract with no single match gets its own trip.
 *
 * Without --apply it only shows the result and saves it as a plan, so
 * --apply writes exactly the Trip IDs that were shown (they are random).
 * Only trip_id / version / reference are written; the old numbers and
 * "last updated" are untouched.
 */
class BackfillTrips extends Command
{
    public const PLAN_PATH = 'trips-backfill-plan.json';

    protected $signature = 'trips:backfill
                            {--link=* : Put a contract on a quote\'s trip, as <contract id>:<quote id>}
                            {--apply : Write the plan shown by the last run without --apply}';

    protected $description = 'Assign Trip IDs to existing quotes and contracts; shows the result unless --apply';

    public function handle(QuoteRouteSummary $routeSummary, TripCode $codes): int
    {
        return $this->option('apply') ? $this->apply() : $this->plan($routeSummary, $codes);
    }

    private function plan(QuoteRouteSummary $routeSummary, TripCode $codes): int
    {
        $links = $this->parseLinks();

        if ($links === null) {
            return self::FAILURE;
        }

        $quotes = QuoteRequest::whereNull('trip_id')->orderBy('created_at')->orderBy('id')->get();
        $contracts = Contract::whereNull('trip_id')->with(['legs.departureAirport', 'legs.arrivalAirport'])
            ->orderBy('created_at')->orderBy('id')->get();

        if ($quotes->isEmpty() && $contracts->isEmpty()) {
            Storage::delete(self::PLAN_PATH);
            $this->info('Every quote and contract already has a Trip ID.');

            return self::SUCCESS;
        }

        $taken = [];
        $newCode = function () use ($codes, &$taken) {
            do {
                $code = $codes->candidate();
            } while (isset($taken[$code]) || Trip::withTrashed()->where('code', $code)->exists());

            return $taken[$code] = $code;
        };

        // Trips keyed by a group key: "avinode:<ID>" or "quote:<id>" / "contract:<id>".
        $trips = [];
        $quoteGroup = [];

        foreach ($quotes as $quote) {
            $avinode = $quote->avinode_trip_id !== null ? strtoupper(trim($quote->avinode_trip_id)) : null;
            $key = $avinode !== null ? "avinode:{$avinode}" : "quote:{$quote->id}";

            if (! isset($trips[$key])) {
                $existing = $avinode !== null ? Trip::forAvinodeId($avinode) : null;
                $trips[$key] = [
                    'existing_trip_id' => $existing?->id,
                    'code' => $existing?->code ?? $newCode(),
                    'avinode_trip_id' => $avinode,
                    'client_id' => $existing?->client_id,
                    'created_at' => $quote->created_at?->toDateTimeString(),
                    'quote_version' => $existing?->last_quote_version ?? 0,
                    'contract_version' => $existing?->last_contract_version ?? 0,
                    'quotes' => [],
                    'contracts' => [],
                ];
            }

            $trips[$key]['quote_version']++;
            $trips[$key]['client_id'] ??= $quote->client_id;
            $trips[$key]['quotes'][] = ['id' => $quote->id, 'version' => $trips[$key]['quote_version']];
            $quoteGroup[$quote->id] = $key;
        }

        $summaries = $quotes->mapWithKeys(fn (QuoteRequest $q) => [$q->id => $q->leg_count !== null ? [
            'first_flight_date' => $q->first_flight_date?->format('Y-m-d'),
            'route_departure_icao' => $q->route_departure_icao,
            'route_arrival_icao' => $q->route_arrival_icao,
        ] : $routeSummary->compute($q)]);

        $notes = [];

        foreach ($contracts as $contract) {
            if (isset($links[$contract->id])) {
                $quoteId = $links[$contract->id];
                $key = $quoteGroup[$quoteId] ?? null;

                if ($key === null) {
                    // The linked quote already has a trip: join that one.
                    $quote = QuoteRequest::find($quoteId);
                    $key = "trip:{$quote->trip_id}";
                    $trips[$key] ??= $this->existingTripEntry($quote->trip);
                }

                $notes[$contract->id] = "linked by hand to quote {$quoteId}";
            } else {
                $matches = $this->matchingGroups($contract, $quotes, $summaries, $quoteGroup);
                $key = count($matches) === 1 ? $matches[0] : null;
                $notes[$contract->id] = match (true) {
                    $key !== null => 'same client, date and route',
                    $matches === [] => 'no matching quote: own trip',
                    default => count($matches).' possible quotes: own trip, use --link',
                };
            }

            if ($key === null) {
                $key = "contract:{$contract->id}";
                $trips[$key] = [
                    'existing_trip_id' => null,
                    'code' => $newCode(),
                    'avinode_trip_id' => null,
                    'client_id' => $contract->client_id,
                    'created_at' => $contract->created_at?->toDateTimeString(),
                    'quote_version' => 0,
                    'contract_version' => 0,
                    'quotes' => [],
                    'contracts' => [],
                ];
            }

            $trips[$key]['contract_version']++;
            $trips[$key]['client_id'] ??= $contract->client_id;
            $trips[$key]['contracts'][] = ['id' => $contract->id, 'version' => $trips[$key]['contract_version']];
        }

        $rows = [];

        foreach ($trips as $trip) {
            foreach ($trip['quotes'] as $q) {
                $quote = $quotes->firstWhere('id', $q['id']);
                $rows[] = [$trip['code'], 'Quote', $q['id'], $quote->avinode_trip_id ?? '-', $quote->quotation_reference ?? $quote->reference_label ?? '-', "{$trip['code']}-Q{$q['version']}", ''];
            }

            foreach ($trip['contracts'] as $c) {
                $contract = $contracts->firstWhere('id', $c['id']);
                $reference = $c['version'] === 1 ? "{$trip['code']}-C" : "{$trip['code']}-C{$c['version']}";
                $rows[] = [$trip['code'], 'Contract', $c['id'], $trip['avinode_trip_id'] ?? '-', $contract->reference_number ?? '-', $reference, $notes[$c['id']]];
            }
        }

        $this->table(['Trip ID', 'Type', 'ID', 'Avinode ID', 'Old number', 'New reference', 'How it was linked'], $rows);

        Storage::put(self::PLAN_PATH, json_encode([
            'quote_ids' => $quotes->pluck('id')->all(),
            'contract_ids' => $contracts->pluck('id')->all(),
            'trips' => array_values($trips),
        ], JSON_PRETTY_PRINT));

        $this->info(count($trips).' trip(s) for '.count($rows).' record(s). Nothing was changed. Run with --apply to write exactly this.');

        return self::SUCCESS;
    }

    private function apply(): int
    {
        if ($this->option('link') !== []) {
            $this->error('--link is used when planning: run it without --apply first, check the result, then run --apply alone.');

            return self::FAILURE;
        }

        if (! Storage::exists(self::PLAN_PATH)) {
            $this->error('No plan to apply: run `php artisan trips:backfill` first and check the result.');

            return self::FAILURE;
        }

        $plan = json_decode(Storage::get(self::PLAN_PATH), true);

        // Anything changed since the plan was shown means it's no longer the one approved.
        $unassignedQuotes = QuoteRequest::whereNull('trip_id')->orderBy('id')->pluck('id')->all();
        $unassignedContracts = Contract::whereNull('trip_id')->orderBy('id')->pluck('id')->all();
        $planned = fn (array $ids) => collect($ids)->sort()->values()->all();
        $codesTaken = collect($plan['trips'])->whereNull('existing_trip_id')
            ->contains(fn (array $trip) => Trip::withTrashed()->where('code', $trip['code'])->exists());

        if ($unassignedQuotes !== $planned($plan['quote_ids']) || $unassignedContracts !== $planned($plan['contract_ids']) || $codesTaken) {
            $this->error('Quotes or contracts changed since the plan was shown. Run `php artisan trips:backfill` again and check the new result.');

            return self::FAILURE;
        }

        $count = 0;

        DB::transaction(function () use ($plan, &$count) {
            foreach ($plan['trips'] as $entry) {
                $trip = $entry['existing_trip_id'] !== null
                    ? Trip::findOrFail($entry['existing_trip_id'])
                    : new Trip;

                $trip->forceFill([
                    'code' => $entry['code'],
                    'avinode_trip_id' => $entry['avinode_trip_id'],
                    'client_id' => $trip->client_id ?? $entry['client_id'],
                    'last_quote_version' => $entry['quote_version'],
                    'last_contract_version' => $entry['contract_version'],
                ]);

                if (! $trip->exists && $entry['created_at'] !== null) {
                    $trip->created_at = $entry['created_at'];
                }

                $trip->save();

                foreach ($entry['quotes'] as $q) {
                    $this->assign(QuoteRequest::findOrFail($q['id']), $trip, $q['version'], $trip->quoteReference($q['version']));
                    $count++;
                }

                foreach ($entry['contracts'] as $c) {
                    $this->assign(Contract::findOrFail($c['id']), $trip, $c['version'], $trip->contractReference($c['version']));
                    $count++;
                }
            }
        });

        Storage::delete(self::PLAN_PATH);
        $this->info("{$count} record(s) given a Trip ID and reference.");

        return self::SUCCESS;
    }

    private function assign(QuoteRequest|Contract $model, Trip $trip, int $version, string $reference): void
    {
        $model->timestamps = false;
        $model->forceFill(['trip_id' => $trip->id, 'version' => $version, 'reference' => $reference])->saveQuietly();
    }

    /** @return array<int, int>|null  contract id => quote id; null after reporting an error */
    private function parseLinks(): ?array
    {
        $links = [];

        foreach ((array) $this->option('link') as $link) {
            if (! preg_match('/^(\d+):(\d+)$/', $link, $m)) {
                $this->error("--link must look like <contract id>:<quote id>, got \"{$link}\".");

                return null;
            }

            if (! Contract::whereKey($m[1])->whereNull('trip_id')->exists() || ! QuoteRequest::whereKey($m[2])->exists()) {
                $this->error("--link={$link}: no contract {$m[1]} without a Trip ID, or no quote {$m[2]}.");

                return null;
            }

            $links[(int) $m[1]] = (int) $m[2];
        }

        return $links;
    }

    /**
     * Trip groups holding a quote with the contract's client, first flight
     * date and route, created before the contract.
     *
     * @return list<string>
     */
    private function matchingGroups(Contract $contract, Collection $quotes, Collection $summaries, array $quoteGroup): array
    {
        $first = $contract->legs->first();
        $last = $contract->legs->last();

        if ($first === null || $contract->client_id === null) {
            return [];
        }

        return $quotes
            ->filter(function (QuoteRequest $quote) use ($contract, $first, $last, $summaries) {
                $summary = $summaries[$quote->id];

                return $quote->client_id === $contract->client_id
                    && (! $contract->created_at || ! $quote->created_at || $quote->created_at->lte($contract->created_at))
                    && $summary['first_flight_date'] === $first->flight_date?->format('Y-m-d')
                    && $summary['route_departure_icao'] === $first->departureAirport?->icao_code
                    && $summary['route_arrival_icao'] === $last->arrivalAirport?->icao_code;
            })
            ->map(fn (QuoteRequest $quote) => $quoteGroup[$quote->id])
            ->unique()
            ->values()
            ->all();
    }

    private function existingTripEntry(Trip $trip): array
    {
        return [
            'existing_trip_id' => $trip->id,
            'code' => $trip->code,
            'avinode_trip_id' => $trip->avinode_trip_id,
            'client_id' => $trip->client_id,
            'created_at' => null,
            'quote_version' => $trip->last_quote_version,
            'contract_version' => $trip->last_contract_version,
            'quotes' => [],
            'contracts' => [],
        ];
    }
}
