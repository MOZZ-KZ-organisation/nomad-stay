<?php

namespace Tests\Unit;

use App\Services\DateRanges;
use PHPUnit\Framework\TestCase;

class DateRangesTest extends TestCase
{
    private function added(string $from, string $to): array
    {
        return DateRanges::added('2026-12-10', '2026-12-15', $from, $to);
    }

    public function test_same_or_shorter_stay_adds_nothing(): void
    {
        $this->assertSame([], $this->added('2026-12-10', '2026-12-15'));
        $this->assertSame([], $this->added('2026-12-11', '2026-12-13'));
    }

    public function test_extension_on_both_sides(): void
    {
        $this->assertSame(
            [['2026-12-08', '2026-12-10'], ['2026-12-15', '2026-12-17']],
            $this->added('2026-12-08', '2026-12-17')
        );
    }

    public function test_completely_new_dates_are_checked_whole(): void
    {
        $this->assertSame([['2026-12-01', '2026-12-04']], $this->added('2026-12-01', '2026-12-04'));
        $this->assertSame([['2026-12-20', '2026-12-22']], $this->added('2026-12-20', '2026-12-22'));
    }
}
