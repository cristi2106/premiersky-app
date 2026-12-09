<?php

namespace App\Console\Commands;

use App\Models\QuoteOffer;
use App\Models\QuoteRequest;
use App\Services\AvinodeQuoteEmailParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Re-reads every email-pulled quote's stored Avinode emails with the
 * current parser and reports what changes.
 *
 * Each leg itself is never stored (an email quote's schedule is re-read
 * from raw_email_body whenever it's shown), so legs need no backfill. The
 * only stored figures that depend on legs are each offer's flight_duration
 * and distance_nm. Before multi-leg support these held the *last* leg's
 * figures; now they hold the whole-trip totals. --apply rewrites exactly
 * those two columns and nothing else: no prices, commissions, selections
 * or photos.
 *
 * Accepted offers present in a stored email but never imported (an older
 * parser could not read their line) are listed too, but not created here.
 * The Quotes page's Refresh button imports them from the mailbox.
 *
 * Read-only unless --apply is given.
 */
class ReparseQuoteLegs extends Command
{
    protected $signature = 'quotes:reparse-legs
                            {--apply : Write the new flight time / distance totals (default: list only)}
                            {--trip= : Only this Avinode trip ID}';

    protected $description = 'Re-parse stored Avinode emails for multi-leg trips; lists changes, writes only with --apply';

    public function handle(AvinodeQuoteEmailParser $parser): int
    {
        $apply = (bool) $this->option('apply');

        $quoteRequests = QuoteRequest::query()
            ->whereNotNull('avinode_trip_id')
            ->when($this->option('trip'), fn ($q, $trip) => $q->whereRaw('UPPER(avinode_trip_id) = ?', [strtoupper($trip)]))
            ->with(['offers' => fn ($q) => $q->where('source', 'email')->orderBy('offered_price')])
            ->orderBy('id')
            ->get();

        $rows = [];
        $updates = [];
        $missing = [];

        foreach ($quoteRequests as $quoteRequest) {
            $bodies = [];

            foreach ($quoteRequest->offers as $offer) {
                if (($offer->raw_email_body ?? '') === '') {
                    continue;
                }

                $bodies[md5($offer->raw_email_body)] = $offer->raw_email_body;

                $parsed = $parser->findOffer(
                    $offer->raw_email_body,
                    $offer->aircraft_type,
                    $offer->aircraft_registration,
                    (float) ($offer->operator_price ?? $offer->offered_price),
                    $offer->avinode_request_id
                );

                if ($parsed === null) {
                    continue;
                }

                $legs = $parsed['itinerary']['legs'];
                $newDuration = $parsed['flight_duration'];
                $newDistance = $parsed['distance_nm'];
                $changed = $offer->flight_duration !== $newDuration
                    || ($offer->distance_nm !== null ? (int) $offer->distance_nm : null) !== $newDistance;

                if (count($legs) < 2 && ! $changed && ! $parsed['itinerary']['legs_incomplete']) {
                    continue;
                }

                $rows[] = [
                    $quoteRequest->avinode_trip_id,
                    $offer->id,
                    $offer->aircraft_type,
                    count($legs),
                    implode(' > ', $this->route($legs)),
                    ($offer->flight_duration ?? '-').($changed ? ' -> '.($newDuration ?? '-') : ''),
                    ($offer->distance_nm ?? '-').($changed ? ' -> '.($newDistance ?? '-') : ''),
                    $parsed['itinerary']['legs_incomplete'] ? 'Some legs may be missing' : '',
                ];

                if ($changed) {
                    $updates[$offer->id] = ['flight_duration' => $newDuration, 'distance_nm' => $newDistance];
                }
            }

            foreach ($this->unimportedOffers($parser, $quoteRequest, $bodies) as $offer) {
                $missing[] = [
                    $quoteRequest->avinode_trip_id,
                    $offer['aircraft_type'],
                    $offer['aircraft_registration'] ?? '-',
                    count($offer['itinerary']['legs']),
                ];
            }
        }

        if ($rows === []) {
            $this->info('No multi-leg or changed offers found.');
        } else {
            $this->table(['Trip', 'Offer', 'Aircraft', 'Legs', 'Route', 'Flight time (stored -> new)', 'NM (stored -> new)', 'Warning'], $rows);
        }

        if ($missing !== []) {
            $this->newLine();
            $this->warn('Accepted offers in stored emails that were never imported (use Refresh on the Quotes page to import them):');
            $this->table(['Trip', 'Aircraft', 'Registration', 'Legs'], $missing);
        }

        $this->newLine();

        if ($updates === []) {
            $this->info('Nothing to update.');

            return self::SUCCESS;
        }

        if (! $apply) {
            $this->info(count($updates).' offer(s) would be updated (flight_duration, distance_nm only). Nothing was changed. Re-run with --apply to write.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($updates) {
            foreach ($updates as $id => $values) {
                QuoteOffer::whereKey($id)->update($values);
            }
        });

        $this->info(count($updates).' offer(s) updated (flight_duration, distance_nm only).');

        return self::SUCCESS;
    }

    /**
     * "LROP-LRCL", "LRCL-LIPB", … one entry per leg.
     *
     * @param  list<array<string, mixed>>  $legs
     * @return list<string>
     */
    private function route(array $legs): array
    {
        return array_map(fn (array $leg) => ($leg['departure_icao'] ?? '?').'-'.($leg['arrival_icao'] ?? '?'), $legs);
    }

    /**
     * Accepted offers found in this quote's stored emails that have no
     * quote_offers row — matched on Request ID when the email has one,
     * otherwise on type + registration, the same keys the importer uses.
     *
     * @param  array<string, string>  $bodies
     * @return list<array<string, mixed>>
     */
    private function unimportedOffers(AvinodeQuoteEmailParser $parser, QuoteRequest $quoteRequest, array $bodies): array
    {
        $missing = [];

        foreach ($bodies as $body) {
            foreach ($parser->parse($body)['offers'] as $parsed) {
                $exists = $quoteRequest->offers->contains(fn (QuoteOffer $offer) => $parsed['avinode_request_id'] !== null
                    ? $offer->avinode_request_id === $parsed['avinode_request_id']
                    : $offer->aircraft_type === $parsed['aircraft_type'] && $offer->aircraft_registration === $parsed['aircraft_registration']);

                $key = $parsed['avinode_request_id'] ?? $parsed['aircraft_type'].'|'.$parsed['aircraft_registration'];

                if (! $exists) {
                    $missing[$key] = $parsed;
                }
            }
        }

        return array_values($missing);
    }
}
