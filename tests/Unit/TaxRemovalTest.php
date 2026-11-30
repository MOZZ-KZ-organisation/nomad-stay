<?php

namespace Tests\Unit;

use App\Services\TaxRemoval;
use PHPUnit\Framework\TestCase;

class TaxRemovalTest extends TestCase
{
    public function test_tax_included_in_total_is_removed(): void
    {
        $this->assertSame(55000.0, TaxRemoval::totalWithoutTax(61000, 6000, 55000));
    }

    public function test_total_that_never_included_tax_stays(): void
    {
        $this->assertSame(55000.0, TaxRemoval::totalWithoutTax(55000, 6000, 55000));
    }

    public function test_inconsistent_amounts_are_left_for_manual_check(): void
    {
        $this->assertNull(TaxRemoval::totalWithoutTax(70000, 6000, 55000));
    }
}
