<?php

namespace Tests\Unit;

use App\Services\OperatorName;
use PHPUnit\Framework\TestCase;

class OperatorNameTest extends TestCase
{
    public function test_legal_suffixes_punctuation_and_case_are_ignored(): void
    {
        $this->assertTrue(OperatorName::sameOperator('CTR Atmospherica Jets s.r.o.', 'ctr atmospherica jets'));
        $this->assertTrue(OperatorName::sameOperator('VistaJet Ltd', 'VistaJet GmbH'));
        $this->assertTrue(OperatorName::sameOperator('VistaJet', 'VISTAJET LIMITED'));
        $this->assertTrue(OperatorName::sameOperator('AEROPARTNER a.s.', 'Aeropartner'));
    }

    public function test_operated_by_gives_both_names(): void
    {
        $this->assertSame(['a aviation', 'proair aviation'], OperatorName::keys('A-Aviation GmbH (Operated by ProAir Aviation GmbH)'));
        $this->assertTrue(OperatorName::sameOperator('ProAir Aviation GmbH', 'A-Aviation GmbH (Operated by ProAir Aviation GmbH)'));
        $this->assertTrue(OperatorName::sameOperator('DSA a.s.', 'ABS Jets (Operated by DSA as)'));
    }

    public function test_names_are_never_matched_partially(): void
    {
        $this->assertFalse(OperatorName::sameOperator('Air', 'Air Bohemia s.r.o.'));
        $this->assertFalse(OperatorName::sameOperator('Elio Jet a.s.', 'Elio Jet Slovakia'));
    }

    public function test_a_name_with_nothing_comparable_matches_nothing(): void
    {
        $this->assertSame([], OperatorName::keys('LLC'));
        $this->assertFalse(OperatorName::sameOperator('LLC', 'LLC'));
        $this->assertFalse(OperatorName::sameOperator(null, 'Anything'));
    }
}
