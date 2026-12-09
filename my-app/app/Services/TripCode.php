<?php

namespace App\Services;

use Closure;

/**
 * Generates the 4-character internal Trip ID ("K7QX").
 *
 * Uppercase letters and digits without the ones easy to confuse when read
 * or said on the phone: 0/O, 1/I/L. 31 characters, so 923,521 codes.
 * Codes containing an obvious rude word are skipped. Whether a code is
 * still free is the caller's job (see App\Models\Trip::open()), backed
 * by the unique index on trips.code.
 */
class TripCode
{
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const LENGTH = 4;

    /**
     * Rejected anywhere inside a code. Short on purpose: words that need
     * O, I or L can't be formed anyway. English and Romanian.
     */
    public const BLOCKED = [
        'FUCK', 'FUK', 'FCK', 'FUQ', 'CUNT', 'TWAT', 'WANK', 'CRAP', 'SHAT', 'ASS', 'ARSE', 'ANUS',
        'FAG', 'CUM', 'SEX', 'RAPE', 'NUDE', 'DYKE', 'JEW', 'KKK', 'NAZ', 'WTF', 'STFU', 'SUCK',
        'PUSS', 'PUTA', 'CUR', 'FUT', 'SUGE', 'CACA', 'MUE', 'PZD', 'GAY', 'HUMP', 'PEE', 'XXX', '666',
    ];

    /** @param  (Closure(): string)|null  $random  Returns one raw candidate; for tests. */
    public function __construct(private ?Closure $random = null) {}

    /** A random code that passes the block list (not yet checked as free). */
    public function candidate(): string
    {
        do {
            $code = $this->random !== null ? strtoupper(($this->random)()) : $this->randomCode();
        } while (! self::isAllowed($code));

        return $code;
    }

    public static function isAllowed(string $code): bool
    {
        if (strlen($code) !== self::LENGTH || strspn($code, self::ALPHABET) !== self::LENGTH) {
            return false;
        }

        foreach (self::BLOCKED as $word) {
            if (str_contains($code, $word)) {
                return false;
            }
        }

        return true;
    }

    private function randomCode(): string
    {
        $code = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }
}
