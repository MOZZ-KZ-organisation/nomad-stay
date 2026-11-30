<?php

namespace Tests\Unit;

use App\Services\MoneySplit;
use PHPUnit\Framework\TestCase;

class MoneySplitTest extends TestCase
{
    public function test_splits_proportionally(): void
    {
        $this->assertSame([5 => 100.0, 9 => 300.0], MoneySplit::proportional(400, [5 => 10000, 9 => 30000]));
    }

    public function test_parts_add_up_to_amount(): void
    {
        $parts = MoneySplit::proportional(100, [1 => 1, 2 => 1, 3 => 1]);

        $this->assertSame(10000, (int) round(array_sum($parts) * 100));
        $this->assertSame([1, 2, 3], array_keys($parts));
        $this->assertLessThanOrEqual(0.011, max($parts) - min($parts));
    }

    public function test_zero_weights_split_equally_and_empty_is_empty(): void
    {
        $this->assertSame([1 => 50.0, 2 => 50.0], MoneySplit::proportional(100, [1 => 0, 2 => 0]));
        $this->assertSame([], MoneySplit::proportional(100, []));
    }
}
