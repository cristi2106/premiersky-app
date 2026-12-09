<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\ContractLeg;
use App\Models\Tail;

/**
 * Builds the plain-data form of a contract that both the PDF template and
 * the public signing page render from.
 *
 * The same array is what gets frozen as a signature request's snapshot, so
 * it is a deliberate whitelist: everything the client is agreeing to (legs,
 * price, VAT, terms text) and nothing internal (no operator, no tail /
 * registration, no internal ids beyond the contract's own).
 */
class ContractDocument
{
    public const VERSION = 1;

    public static function fromContract(Contract $contract): array
    {
        $contract->loadMissing(['client', 'aircraft', 'legs.departureAirport', 'legs.arrivalAirport']);

        return [
            'version' => self::VERSION,
            'contract_id' => $contract->id,
            // The reference shown on the PDF, signing page, email and file
            // name: ours ("K7QX-C"), or the old contract number for a
            // contract from before trips existed. Kept under this key so
            // snapshots already frozen for signing still read the same.
            'reference_number' => $contract->displayReference(),
            'generated_at' => now()->utc()->toIso8601String(),
            'client' => [
                'name' => $contract->client->company_name ?? 'Untitled client',
                'vat_code' => $contract->client->vat_code ?: null,
                'address' => $contract->client->address ?: null,
            ],
            'aircraft_type' => $contract->aircraft?->type_name,
            // Shown on the signing page only; the PDF ignores them. Absent
            // from snapshots frozen before they were added.
            'aircraft_category' => self::aircraftCategory($contract->aircraft_speed_reference_id),
            'aircraft_seats' => $contract->aircraft?->seating_capacity ?: null,
            'currency' => $contract->currency,
            'price' => number_format((float) $contract->price, 2, '.', ''),
            'vat_percentage' => number_format((float) $contract->vat_percentage, 2, '.', ''),
            'legs' => $contract->legs->values()->map(fn (ContractLeg $leg, int $i) => [
                'leg_number' => $i + 1,
                'flight_date' => $leg->flight_date->format('Y-m-d'),
                'departure' => self::airport($leg->departureAirport),
                'arrival' => self::airport($leg->arrivalAirport),
                // Both wall-clock local times at their own airports.
                'departure_time' => substr($leg->departure_time, 0, 5),
                'arrival_date' => $leg->arrival_datetime->format('Y-m-d'),
                'arrival_time' => $leg->arrival_datetime->format('H:i'),
                'flight_duration_minutes' => (int) $leg->flight_duration_minutes,
                'pax' => (int) $leg->pax,
            ])->all(),
            'special_information' => $contract->special_information ?: null,
            'cancellation_policy' => $contract->cancellation_policy ?: null,
            'terms_text' => self::termsText(),
        ];
    }

    /**
     * A contract names an aircraft type, not a tail, so its category is the
     * most common one among tails of that type (ties broken alphabetically,
     * as on the quote PDF). Null if no tail of the type has one.
     */
    private static function aircraftCategory(?int $typeId): ?string
    {
        if ($typeId === null) {
            return null;
        }

        $counts = Tail::query()
            ->where('aircraft_speed_reference_id', $typeId)
            ->whereNotNull('category')
            ->pluck('category')
            ->countBy()
            ->all();

        if ($counts === []) {
            return null;
        }

        uksort($counts, fn ($a, $b) => [$counts[$b], $a] <=> [$counts[$a], $b]);

        return array_key_first($counts);
    }

    /**
     * Deterministic JSON encoding (keys sorted recursively) — the exact bytes
     * stored and covered by the snapshot's SHA-256.
     */
    public static function canonicalJson(array $data): string
    {
        return json_encode(
            self::sortKeys($data),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    public static function termsText(): ?string
    {
        $path = app_path('terms/terms_and_conditions.txt');

        return is_file($path) ? trim(file_get_contents($path)) : null;
    }

    /**
     * Split the T&C text into headed blocks — the same rules the PDF has
     * always used, shared so the web page and the PDF stay identical.
     *
     * @return array<int, array{heading: ?string, isTitle: bool, lines: array<int, string>}>
     */
    public static function termsParagraphs(?string $termsText): array
    {
        if (! $termsText) {
            return [];
        }

        $paragraphs = [];
        foreach (preg_split('/\n\s*\n/', $termsText) as $block) {
            $block = trim($block, "\n");
            if ($block === '') {
                continue;
            }
            $lines = explode("\n", $block);
            $firstLine = trim($lines[0]);
            $isTitle = (bool) preg_match('/^[A-Z][A-Z0-9 ,.\'&\-]{3,}$/', $firstLine);
            $isSectionHeading = (bool) preg_match('/^\d+\.\s+\S.*$/', $firstLine);
            $isHeading = $isTitle || $isSectionHeading;
            $paragraphs[] = [
                'heading' => $isHeading ? $firstLine : null,
                'isTitle' => $isTitle,
                'lines' => array_values(array_filter(
                    array_map('trim', $isHeading ? array_slice($lines, 1) : $lines),
                    fn ($line) => $line !== ''
                )),
            ];
        }

        return $paragraphs;
    }

    /** Whole-number money with thousands separators, e.g. "12,500". */
    public static function formatAmount(float $amount): string
    {
        return number_format($amount, 0);
    }

    /** "2" for 2.00, "9.5" for 9.50. */
    public static function formatPercentage(float $percentage): string
    {
        return rtrim(rtrim(number_format($percentage, 2), '0'), '.');
    }

    public static function totalWithVat(array $doc): float
    {
        return (float) $doc['price'] * (1 + (float) $doc['vat_percentage'] / 100);
    }

    public static function formatDuration(int $minutes): string
    {
        return sprintf('%dh %02dm', intdiv($minutes, 60), $minutes % 60);
    }

    public static function airportLabel(array $airport): string
    {
        return $airport['name'].' ('.($airport['iata'] ?: $airport['icao']).')';
    }

    private static function airport($airport): array
    {
        return [
            'name' => $airport->name,
            'iata' => $airport->iata_code ?: null,
            'icao' => $airport->icao_code ?: null,
            'country' => $airport->country ?: null,
        ];
    }

    private static function sortKeys(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::sortKeys($value);
            }
        }

        return $data;
    }
}
