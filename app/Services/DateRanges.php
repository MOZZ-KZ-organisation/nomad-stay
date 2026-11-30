<?php

namespace App\Services;

/**
 * Работа с диапазонами ночей [заезд, выезд). Даты — строки Y-m-d.
 */
final class DateRanges
{
    /**
     * Ночи, которые появляются при смене дат брони: их и нужно проверять на занятость.
     * Ночи, уже принадлежащие брони, повторно не проверяются.
     *
     * @return array<int,array{0:string,1:string}> диапазоны [с, по) — пусто, если новых ночей нет
     */
    public static function added(string $oldStart, string $oldEnd, string $newStart, string $newEnd): array
    {
        $ranges = [];
        // Новые ночи раньше прежнего заезда.
        if ($newStart < $oldStart) {
            $ranges[] = [$newStart, min($newEnd, $oldStart)];
        }
        // Новые ночи начиная с прежнего выезда.
        if ($newEnd > $oldEnd) {
            $ranges[] = [max($newStart, $oldEnd), $newEnd];
        }

        return $ranges;
    }
}
