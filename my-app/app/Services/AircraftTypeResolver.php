<?php

namespace App\Services;

use App\Models\AircraftSpeedReference;
use Illuminate\Support\Collection;

/**
 * Resolves an offer's free-text aircraft type ("Praetor 600", "PLATOON
 * PC-24") to an aircraft_speed_reference row. Moved out of
 * QuoteRequestController unchanged so the quote PDF's cabin lookup and the
 * photo resolver (OfferPhotoResolver) always agree on what type an offer is.
 */
class AircraftTypeResolver
{
    /**
     * Operators occasionally list their floating fleet in Avinode under
     * their own brand instead of the manufacturer — Platoon Aviation's
     * quotes read "PLATOON PC-24" for what is actually a Pilatus PC-24
     * (see tests/fixtures/avinode-emails/sample-5-platoon-entity-in-name.txt
     * — that's the literal text in the source email, so the parser
     * extracting it verbatim isn't a bug to fix there). Corrected once,
     * here, rather than at parse time, so the raw offer keeps recording
     * exactly what the operator sent; only the client-facing PDF (and the
     * aircraft_speed_reference lookup, which needs the real manufacturer
     * name to match at all) ever see the corrected form. Keyed on the
     * type string's first word, lowercased.
     */
    private const OPERATOR_BRAND_ALIASES = [
        'platoon' => 'Pilatus',
    ];

    /** Lazy cache for all() — see its own doc comment. */
    private ?Collection $aircraftSpeedReferences = null;

    /**
     * Swaps a known operator-brand first word for the real manufacturer —
     * "PLATOON PC-24" becomes "Pilatus PC-24" — leaving everything else
     * about the string untouched. A no-op for every type that doesn't
     * start with one of OPERATOR_BRAND_ALIASES' keys, which is the vast
     * majority.
     */
    public function correctBrand(string $aircraftType): string
    {
        $firstSpace = strpos($aircraftType, ' ');
        $firstWord = $firstSpace === false ? $aircraftType : substr($aircraftType, 0, $firstSpace);
        $manufacturer = self::OPERATOR_BRAND_ALIASES[mb_strtolower($firstWord)] ?? null;

        if ($manufacturer === null) {
            return $aircraftType;
        }

        return $manufacturer.substr($aircraftType, strlen($firstWord));
    }

    /**
     * Looks up aircraft_speed_reference by aircraft type name.
     *
     * An exact (even case-insensitive) match almost never fires in
     * practice: offer aircraft_type comes free-text from a parsed Avinode
     * email and is consistently just the model — "Challenger 604",
     * "Legacy 650", "Phenom 300E" — while aircraft_speed_reference.type_name
     * (imported from the CSV) always carries the manufacturer prefix —
     * "Bombardier Challenger 604", "Embraer Legacy 650", "Embraer Phenom
     * 300E" — sometimes with extra spacing/hyphen differences on top of
     * that ("Gulfstream G-200" vs "Gulfstream G200", "Falcon 900 LX" vs
     * "Falcon 900LX"). So instead: strip whitespace/hyphens from both
     * sides and check whether the reference name *ends with* the offer's
     * (normalized) type — the manufacturer prefix, if any, just falls
     * before the match. Matching on a full trailing token this way
     * (rather than a loose substring search) avoids "Legacy 650" wrongly
     * matching "Legacy 650E" and similar near-miss model names.
     *
     * If that still turns up more than one row (or none), that's treated
     * as no match — showing no cabin line beats guessing wrong — which is
     * also what correctly happens for a type that isn't in the table at
     * all under any manufacturer, e.g. a typo'd "PLATOON PC-24".
     */
    public function match(string $aircraftType): ?AircraftSpeedReference
    {
        $needle = $this->normalize($aircraftType);

        if ($needle === '') {
            return null;
        }

        $matches = $this->all()->filter(
            fn (AircraftSpeedReference $reference) => str_ends_with($this->normalize($reference->type_name), $needle)
        );

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * Lowercased with all whitespace and hyphens removed, so "Falcon 900
     * LX", "Falcon 900-LX", and "Falcon900LX" all compare equal — see
     * match().
     */
    private function normalize(string $value): string
    {
        return mb_strtolower(preg_replace('/[\s\-]+/', '', trim($value)));
    }

    /**
     * The full aircraft_speed_reference table, fetched once per instance
     * and reused across every lookup — there's no indexed way to run
     * match()'s normalized suffix comparison in SQL (SQLite has no
     * built-in regex function), and at ~150 rows loading it once is
     * cheaper than N queries anyway.
     */
    private function all(): Collection
    {
        return $this->aircraftSpeedReferences ??= AircraftSpeedReference::all();
    }
}
