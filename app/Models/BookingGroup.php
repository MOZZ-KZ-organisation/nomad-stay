<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Services\MoneySplit;
use Illuminate\Database\Eloquent\Model;

/**
 * Групповая бронь: несколько обычных броней на одного плательщика.
 * Каждая бронь остаётся самостоятельной (номер, даты, статус).
 *
 * Режимы оплаты:
 *  - group       — общий счёт: платежи привязаны к группе (payments.booking_group_id);
 *  - per_booking — платежи привязаны к броням, группа показывает сумму по ним.
 */
class BookingGroup extends Model
{
    public const MODE_GROUP = 'group';
    public const MODE_PER_BOOKING = 'per_booking';

    protected $fillable = [
        'hotel_id', 'user_id', 'first_name', 'last_name', 'name', 'comment', 'payment_mode',
    ];

    /** Кеш долей оплаты по броням на время жизни экземпляра. */
    private ?array $shares = null;

    public function hotel()
    {
        return $this->belongsTo(Hotel::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function bookings()
    {
        return $this->hasMany(Booking::class, 'group_id');
    }

    /** Платежи на общий счёт группы. */
    public function payments()
    {
        return $this->hasMany(Payment::class, 'booking_group_id');
    }

    /** Платежи, привязанные к броням группы (режим per_booking). */
    public function bookingPayments()
    {
        return $this->hasManyThrough(Payment::class, Booking::class, 'group_id', 'booking_id');
    }

    public function isSharedAccount(): bool
    {
        return $this->payment_mode === self::MODE_GROUP;
    }

    public function hasPayments(): bool
    {
        return $this->payments()->exists() || $this->bookingPayments()->exists();
    }

    /** Неотменённые брони — из них складывается итог группы. */
    public function activeBookings()
    {
        return $this->bookings->where('status', '!=', 'cancelled')->sortBy('id')->values();
    }

    /**
     * @return array{total_price:float,paid_amount:float,balance_due:float,payment_status:string,cancelled_paid_amount:float}
     */
    public function summary(): array
    {
        $active = $this->activeBookings();
        $total = round((float) $active->sum(fn ($b) => (float) $b->total_price), 2);
        $cancelledPaid = 0.0;

        if ($this->isSharedAccount()) {
            $paid = (float) $this->payments->where('status', 'completed')->sum('amount');
        } else {
            $completed = $this->bookingPayments->where('status', 'completed');
            $activeIds = $active->pluck('id')->all();
            $paid = (float) $completed->whereIn('booking_id', $activeIds)->sum('amount');
            // Деньги по отменённым броням не гасят долг по остальным — показываем отдельно.
            $cancelledPaid = (float) $completed->whereNotIn('booking_id', $activeIds)->sum('amount');
        }
        $paid = round($paid, 2);

        return [
            'total_price' => $total,
            'paid_amount' => $paid,
            'balance_due' => round($total - $paid, 2),
            'payment_status' => PaymentStatus::resolve($total, $paid)->value,
            'cancelled_paid_amount' => round($cancelledPaid, 2),
        ];
    }

    /**
     * Доля общей оплаты, приходящаяся на бронь (пропорционально её стоимости).
     * Только для режима group: чтобы остатки по броням в списке и календаре
     * в сумме давали остаток группы.
     */
    public function shareFor(int $bookingId): float
    {
        $this->shares ??= MoneySplit::proportional(
            $this->summary()['paid_amount'],
            $this->activeBookings()->mapWithKeys(fn ($b) => [$b->id => (float) $b->total_price])->all()
        );

        return $this->shares[$bookingId] ?? 0.0;
    }

    /**
     * Обновляет флаг is_paid («оплачено полностью») у броней общего счёта.
     * $force — после операции с платежом; без него (изменились суммы) флаги,
     * выставленные вручную у группы без платежей, не трогаем.
     */
    public function syncPaidFlags(bool $force = false): void
    {
        if (!$this->isSharedAccount() || (!$force && !$this->payments()->exists())) {
            return;
        }

        $this->unsetRelation('bookings')->unsetRelation('payments');
        $this->shares = null;

        $summary = $this->summary();
        $this->bookings()
            ->where('status', '!=', 'cancelled')
            ->update(['is_paid' => $summary['paid_amount'] > 0 && $summary['balance_due'] <= 0]);
    }
}
