<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Models\BookingGroup;
use App\Services\TaxRemoval;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Разовый пересчёт созданных броней отелей с выключенным налогом: tax = 0,
 * total_price без налога. Платежи не меняются. Повторный запуск безопасен.
 */
class RemoveBookingTax extends Command
{
    protected $signature = 'bookings:remove-tax {--hotel= : id отеля} {--dry-run : только показать, ничего не менять}';

    protected $description = 'Убирает налог из броней отелей, у которых налог выключен';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $changed = 0;
        $overpaid = [];
        $manual = [];
        // Общий счёт группы: group_id => на сколько уменьшается итог группы
        $groupReductions = [];

        $query = Booking::query()
            ->where('tax', '>', 0)
            ->whereHas('hotel', fn ($q) => $q->where('tax_enabled', false))
            ->when($this->option('hotel'), fn ($q, $id) => $q->where('hotel_id', $id));

        DB::transaction(function () use ($query, $dryRun, &$changed, &$overpaid, &$manual, &$groupReductions) {
            $query->chunkById(200, function ($bookings) use ($dryRun, &$changed, &$overpaid, &$manual, &$groupReductions) {
                foreach ($bookings as $booking) {
                    $components = (float) $booking->price_for_period
                        + (float) $booking->early_check_in_amount
                        + (float) $booking->late_check_out_amount
                        + (float) $booking->services_amount;

                    $total = TaxRemoval::totalWithoutTax(
                        (float) $booking->total_price,
                        (float) $booking->tax,
                        $components
                    );

                    if ($total === null) {
                        $manual[] = [$booking->id, $booking->booking_number, $booking->total_price, $booking->tax, $components];
                        continue;
                    }

                    $paid = (float) $booking->payments()->where('status', 'completed')->sum('amount');
                    if (round($paid - $total, 2) > 0) {
                        $overpaid[] = [$booking->id, $booking->booking_number, $total, $paid, round($total - $paid, 2)];
                    }

                    $changed++;
                    if ($booking->group_id && $booking->status !== 'cancelled') {
                        $groupReductions[$booking->group_id] = ($groupReductions[$booking->group_id] ?? 0)
                            + (float) $booking->total_price - $total;
                    }
                    if ($dryRun) {
                        continue;
                    }

                    $booking->tax = 0;
                    $booking->total_price = $total;
                    // Флаг «оплачено полностью» пересчитываем только там, где есть платежи:
                    // выставленный вручную без платежей не трогаем.
                    if ($paid > 0) {
                        $booking->is_paid = round($total - $paid, 2) <= 0;
                    }
                    $booking->saveQuietly();
                }
            });
        });

        $overpaidGroups = [];
        foreach (BookingGroup::whereIn('id', array_keys($groupReductions))->get() as $group) {
            if (!$group->isSharedAccount()) {
                continue;
            }
            $summary = $group->summary();
            // При --dry-run суммы в базе ещё старые.
            $total = round($summary['total_price'] - ($dryRun ? $groupReductions[$group->id] : 0), 2);
            if (round($summary['paid_amount'] - $total, 2) > 0) {
                $overpaidGroups[] = [$group->id, $group->name, $total, $summary['paid_amount'], round($total - $summary['paid_amount'], 2)];
            }
            if (!$dryRun) {
                $group->syncPaidFlags();
            }
        }

        $this->info(($dryRun ? 'Будет пересчитано' : 'Пересчитано') . " броней: {$changed}");

        if ($overpaid) {
            $this->warn('Переплата (оплачено больше нового итога):');
            $this->table(['ID', 'Бронь', 'Новый итог', 'Оплачено', 'Остаток'], $overpaid);
        }

        if ($overpaidGroups) {
            $this->warn('Переплата по общему счёту групп:');
            $this->table(['ID группы', 'Название', 'Новый итог', 'Оплачено', 'Остаток'], $overpaidGroups);
        }

        if ($manual) {
            $this->warn('Не изменены — суммы не сходятся, проверьте вручную:');
            $this->table(['ID', 'Бронь', 'Итог', 'Налог', 'Сумма составляющих'], $manual);
        }

        return self::SUCCESS;
    }
}
