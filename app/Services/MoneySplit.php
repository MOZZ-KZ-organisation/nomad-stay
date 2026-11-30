<?php

namespace App\Services;

/**
 * Делит сумму пропорционально весам с точностью до тиына: части в сумме дают
 * ровно исходную сумму. Без зависимостей — проверяется тестом.
 */
final class MoneySplit
{
    /**
     * @param int|float $amount
     * @param array<int|string,int|float> $weights ключ => вес (например, итог брони)
     * @return array<int|string,float> те же ключи => часть суммы
     */
    public static function proportional(int|float $amount, array $weights): array
    {
        if (!$weights) {
            return [];
        }

        $total = (int) round($amount * 100);
        $weights = array_map(fn ($w) => max(0, (int) round($w * 100)), $weights);
        if (array_sum($weights) === 0) {
            $weights = array_map(fn () => 1, $weights);
        }
        $sum = array_sum($weights);

        $parts = [];
        $remainders = [];
        foreach ($weights as $key => $weight) {
            $exact = $total * $weight / $sum;
            $parts[$key] = (int) floor($exact);
            $remainders[$key] = $exact - $parts[$key];
        }

        // Оставшиеся тиыны — тем, у кого отброшенный остаток больше.
        $left = $total - array_sum($parts);
        arsort($remainders);
        foreach (array_keys($remainders) as $key) {
            if ($left <= 0) {
                break;
            }
            $parts[$key]++;
            $left--;
        }

        return array_map(fn ($p) => (float) ($p / 100), $parts);
    }
}
