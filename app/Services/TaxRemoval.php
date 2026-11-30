<?php

namespace App\Services;

/**
 * Как убрать налог из уже посчитанной брони. Без зависимостей от Eloquent —
 * чтобы правило можно было проверить тестом.
 */
final class TaxRemoval
{
    /**
     * @param int|float $total      bookings.total_price
     * @param int|float $tax        bookings.tax
     * @param int|float $components проживание + ранний заезд + поздний выезд + услуги
     * @return float|null новый total_price без налога; null — суммы брони не сходятся,
     *                    автоматически править нельзя
     */
    public static function totalWithoutTax(int|float $total, int|float $tax, int|float $components): ?float
    {
        $total = (int) round($total * 100);
        $tax = (int) round($tax * 100);
        $components = (int) round($components * 100);

        // Обычный случай: налог входит в итог.
        if ($total === $components + $tax) {
            return $components / 100;
        }

        // Налог записан в брони, но в итог не добавлен — итог не трогаем.
        if ($total === $components) {
            return $total / 100;
        }

        return null;
    }
}
