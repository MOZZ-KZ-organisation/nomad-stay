<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Room;
use App\Models\RoomPeriod;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Единая проверка занятости номера: активные брони (с учётом stock) и периоды
 * уборки/ремонта. Период закрывает номер целиком — количества мест в нём нет.
 */
class RoomAvailability
{
    public const BOOKED = 'booked';
    public const PERIOD = 'period';

    private const ACTIVE = ['booked', 'checked_in'];

    /**
     * Свободные места по номерам на даты.
     *
     * @param Collection<int,Room> $rooms
     * @return array<int,int> room_id => сколько мест свободно
     */
    public static function freeUnits(Collection $rooms, $start, $end): array
    {
        $start = Carbon::parse($start)->toDateString();
        $end = Carbon::parse($end)->toDateString();
        $ids = $rooms->pluck('id')->all();

        $occupied = Booking::occupiedCounts($ids, $start, $end);
        $closed = RoomPeriod::whereIn('room_id', $ids)->blocking($start, $end)->pluck('room_id')->flip();

        return $rooms->mapWithKeys(fn (Room $r) => [
            $r->id => $closed->has($r->id) ? 0 : max(0, $r->stock - ($occupied[$r->id] ?? 0)),
        ])->all();
    }

    /**
     * Почему номер нельзя занять на даты; null — можно.
     *
     * Для изменения существующей активной брони в том же номере проверяются только
     * добавляемые ночи: сократить бронь можно всегда. Состояние брони берётся из БД,
     * поэтому метод работает и после fill() новых значений.
     *
     * @return self::BOOKED|self::PERIOD|null
     */
    public static function conflict(Room $room, $start, $end, ?Booking $existing = null): ?string
    {
        $start = Carbon::parse($start)->toDateString();
        $end = Carbon::parse($end)->toDateString();

        $ranges = [[$start, $end]];
        if (
            $existing
            && (int) $existing->getRawOriginal('room_id') === $room->id
            && in_array($existing->getRawOriginal('status'), self::ACTIVE, true)
        ) {
            $ranges = DateRanges::added(
                substr($existing->getRawOriginal('start_date'), 0, 10),
                substr($existing->getRawOriginal('end_date'), 0, 10),
                $start,
                $end
            );
        }

        foreach ($ranges as [$from, $to]) {
            if (RoomPeriod::where('room_id', $room->id)->blocking($from, $to)->exists()) {
                return self::PERIOD;
            }
            $booked = Booking::where('room_id', $room->id)
                ->whereIn('status', self::ACTIVE)
                ->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))
                ->overlapping($from, $to)
                ->count();
            if ($booked >= $room->stock) {
                return self::BOOKED;
            }
        }

        return null;
    }

    public static function message(string $conflict): string
    {
        return $conflict === self::PERIOD
            ? 'На выбранные даты у номера уборка или ремонт'
            : 'Номер недоступен на выбранные даты';
    }
}
