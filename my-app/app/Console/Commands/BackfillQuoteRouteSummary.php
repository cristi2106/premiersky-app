<?php

namespace App\Console\Commands;

use App\Models\QuoteRequest;
use App\Services\QuoteRouteSummary;
use Illuminate\Console\Command;

/**
 * Fills in the stored route summary (first flight date, route, number of
 * legs, searchable airport text) the Quotes list searches and filters on,
 * for quotes saved before it existed. New and re-pulled quotes get it
 * automatically.
 *
 * Writes only those summary columns, and only with --apply; by default it
 * lists what it would set.
 */
class BackfillQuoteRouteSummary extends Command
{
    protected $signature = 'quotes:backfill-route-summary
                            {--apply : Write the summaries (default: list only)}';

    protected $description = 'Fill in the Quotes list route summary for existing quotes; lists only unless --apply';

    public function handle(QuoteRouteSummary $routeSummary): int
    {
        $rows = [];
        $changes = [];

        QuoteRequest::query()->orderBy('id')->each(function (QuoteRequest $quoteRequest) use ($routeSummary, &$rows, &$changes) {
            $summary = $routeSummary->compute($quoteRequest);
            $quoteRequest->fill($summary);

            if (! $quoteRequest->isDirty()) {
                return;
            }

            $changes[$quoteRequest->id] = $summary;
            $rows[] = [
                $quoteRequest->id,
                $quoteRequest->avinode_trip_id ?? $quoteRequest->reference_label ?? '-',
                $summary['first_flight_date'] ?? '-',
                $summary['route_departure_icao'] && $summary['route_arrival_icao']
                    ? $summary['route_departure_icao'].' -> '.$summary['route_arrival_icao']
                    : '-',
                $summary['leg_count'],
            ];
        });

        if ($rows === []) {
            $this->info('Every quote already has an up-to-date route summary.');

            return self::SUCCESS;
        }

        $this->table(['Quote', 'Trip ID / ref', 'First flight', 'Route', 'Legs'], $rows);

        if (! $this->option('apply')) {
            $this->info(count($rows).' quote(s) would be updated (route summary columns only). Nothing was changed. Re-run with --apply to write.');

            return self::SUCCESS;
        }

        foreach ($changes as $id => $summary) {
            $routeSummary->refresh(QuoteRequest::findOrFail($id));
        }

        $this->info(count($rows).' quote(s) updated (route summary columns only).');

        return self::SUCCESS;
    }
}
