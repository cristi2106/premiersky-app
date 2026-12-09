<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Comparable keys for an operator's name, so "CTR Atmospherica Jets s.r.o."
 * (a Tails import) and "CTR Atmospherica Jets" (a parsed Avinode offer) are
 * recognised as the same operator.
 *
 * A name is lowercased, stripped of accents and punctuation, and has legal
 * suffixes removed (s.r.o., a.s., Ltd, LLC, GmbH, Inc …) — so VistaJet Ltd,
 * VistaJet GmbH and VistaJet are one operator. Names of the form
 * "X (Operated by Y)" give two keys, X and Y, since either may be what the
 * other side calls it. Names are only ever compared for equality, never
 * partial matches — "Air" must not match "Air Bohemia".
 */
class OperatorName
{
    private const LEGAL_SUFFIXES = [
        'sro', 'as', 'ltd', 'limited', 'llc', 'inc', 'gmbh', 'ag', 'srl', 'sa', 'bv', 'oy', 'ab',
        'spa', 'sl', 'kft', 'zoo', 'co', 'corp', 'plc', 'ou', 'sarl', 'sas', 'doo', 'uab', 'aps',
    ];

    /**
     * @return list<string> empty when the name has nothing comparable left
     *                      (e.g. just "LLC") — which never matches anything
     */
    public static function keys(?string $name): array
    {
        if ($name === null || trim($name) === '') {
            return [];
        }

        $parts = preg_match('/^(.*?)\(\s*operated by\s+(.*?)\)?\s*$/i', $name, $m)
            ? [$m[1], $m[2]]
            : [$name];

        return array_values(array_unique(array_filter(array_map(self::normalize(...), $parts))));
    }

    public static function sameOperator(?string $a, ?string $b): bool
    {
        return array_intersect(self::keys($a), self::keys($b)) !== [];
    }

    private static function normalize(string $name): string
    {
        $name = mb_strtolower(Str::ascii($name));
        $name = preg_replace('/[^a-z0-9 ]+/', ' ', str_replace('.', '', $name));

        $words = array_filter(
            explode(' ', $name),
            fn (string $word) => $word !== '' && ! in_array($word, self::LEGAL_SUFFIXES, true)
        );

        return implode(' ', $words);
    }
}
