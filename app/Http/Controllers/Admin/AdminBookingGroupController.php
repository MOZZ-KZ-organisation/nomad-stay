<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingGroup;
use App\Models\Payment;
use App\Models\Room;
use App\Models\User;
use App\Services\BookingPriceCalculator;
use App\Services\MoneySplit;
use App\Services\RoomAvailability;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Групповое бронирование: несколько номеров на одного гостя и общие даты.
 */
class AdminBookingGroupController extends Controller
{
    /**
     * POST /admin-api/booking-groups/price-preview
     * Разбивка по номерам и общий итог — тем же калькулятором, что и сохранение.
     */
    public function pricePreview(Request $request, BookingPriceCalculator $calculator)
    {
        $data = $request->validate($this->stayRules() + [
            'items' => 'required|array|min:1|max:100',
            'items.*.room_id' => 'required|integer|exists:rooms,id',
        ]);

        $rooms = $this->resolveRooms($request, $data['items']);
        $unavailable = $this->unavailableRooms($rooms, $data['items'], $data['start_date'], $data['end_date']);

        $items = [];
        $total = 0.0;
        $tax = 0.0;
        foreach ($data['items'] as $item) {
            $room = $rooms[$item['room_id']];
            [, , $breakdown] = $this->price($calculator, $room, $data);
            $payload = $calculator->previewPayload($room, $breakdown);
            $items[] = $payload + [
                'room_title' => $room->title,
                'available' => !isset($unavailable[$room->id]),
            ];
            $total += $breakdown['total'];
            $tax += $breakdown['tax'];
        }

        return response()->json([
            'available' => !$unavailable,
            'unavailable_rooms' => array_values($unavailable),
            'items' => $items,
            'tax' => round($tax, 2),
            'total_price' => round($total, 2),
            'currency' => 'KZT',
        ]);
    }

    /**
     * POST /admin-api/booking-groups
     * Группа и все брони создаются одной транзакцией: занят хотя бы один номер — не создаётся ничего.
     */
    public function store(Request $request, BookingPriceCalculator $calculator)
    {
        // array_merge, а не «+»: правило start_date здесь строже общего и должно его заменить.
        $data = $request->validate(array_merge($this->stayRules(), [
            'start_date' => 'required|date|after_or_equal:today',
            'items' => 'required|array|min:1|max:100',
            'items.*.room_id' => 'required|integer|exists:rooms,id',
            'items.*.guests' => 'required|integer|min:1|max:255',
            'items.*.residents' => 'nullable|string|max:1000',
            'user_id' => 'nullable|exists:users,id',
            'first_name' => 'required_without:user_id|string|max:100',
            'last_name' => 'required_without:user_id|string|max:100',
            'email' => 'nullable|email|max:255',
            'phone' => 'required_without:user_id|nullable|string|max:30',
            'country' => 'nullable|string|max:100',
            'is_business_trip' => 'boolean',
            'special_requests' => 'nullable|string|max:1000',
            'name' => 'nullable|string|max:255',
            'comment' => 'nullable|string|max:1000',
            'payment_mode' => 'nullable|in:group,per_booking',
            'source' => 'nullable|string|in:site,booking.com,manual,phone',
            'status' => 'nullable|string|in:booked,checked_in',
            'prepayment' => 'nullable|array',
            'prepayment.amount' => 'required_with:prepayment|numeric|gt:0',
            'prepayment.method' => 'required_with:prepayment|in:cash,card,transfer,online,other',
            'prepayment.operation_number' => 'nullable|string|max:100',
            'prepayment.comment' => 'nullable|string|max:255',
            'prepayment.paid_at' => 'nullable|date',
        ]));

        $guest = $this->guestData($data);
        $rooms = $this->resolveRooms($request, $data['items']);
        $hotelId = $rooms->first()->hotel_id;

        $group = DB::transaction(function () use ($data, $guest, $rooms, $hotelId, $request, $calculator) {
            // Блокируем номера, чтобы две группы не заняли один номер одновременно.
            Room::whereIn('id', $rooms->keys())->orderBy('id')->lockForUpdate()->get();

            $unavailable = $this->unavailableRooms($rooms, $data['items'], $data['start_date'], $data['end_date']);
            if ($unavailable) {
                throw new HttpResponseException(response()->json([
                    'message' => 'Номера недоступны на выбранные даты: '
                        . collect($unavailable)->pluck('title')->implode(', '),
                    'errors' => ['items' => ['Часть номеров занята на выбранные даты']],
                    'unavailable_rooms' => array_values($unavailable),
                ], 422));
            }

            $group = BookingGroup::create([
                'hotel_id' => $hotelId,
                'user_id' => $guest['user_id'],
                'first_name' => $guest['first_name'],
                'last_name' => $guest['last_name'],
                'name' => $data['name'] ?? null,
                'comment' => $data['comment'] ?? null,
                'payment_mode' => $data['payment_mode'] ?? BookingGroup::MODE_GROUP,
            ]);

            $bookings = [];
            foreach ($data['items'] as $item) {
                $room = $rooms[$item['room_id']];
                [$checkIn, $checkOut, $breakdown] = $this->price($calculator, $room, $data);

                $booking = new Booking($guest + [
                    'group_id' => $group->id,
                    'hotel_id' => $hotelId,
                    'room_id' => $room->id,
                    'start_date' => $data['start_date'],
                    'end_date' => $data['end_date'],
                    'guests' => $item['guests'],
                    'residents' => $item['residents'] ?? null,
                    'is_business_trip' => $data['is_business_trip'] ?? false,
                    'special_requests' => $data['special_requests'] ?? null,
                    'arrival_time' => $data['arrival_time'] ?? null,
                    'services_amount' => 0,
                    'status' => $data['status'] ?? 'booked',
                    'source' => $data['source'] ?? 'manual',
                    'type' => 'booking',
                ]);
                $calculator->applyToBooking($booking, $breakdown, $checkIn, $checkOut);
                $booking->save();
                $bookings[$booking->id] = $booking;
            }

            if (!empty($data['prepayment'])) {
                $this->createPrepayment($group, $bookings, $data['prepayment'], $request->user()->id);
            }

            return $group;
        });

        return response()->json([
            'message' => 'Групповая бронь создана',
            'data' => $this->format($group->fresh()),
        ], 201);
    }

    /** GET /admin-api/booking-groups/{id} */
    public function show(Request $request, $id)
    {
        return response()->json(['data' => $this->format($this->findGroup($request, $id))]);
    }

    /**
     * PATCH /admin-api/booking-groups/{id}
     * Название, комментарий и режим оплаты (режим — только пока нет платежей).
     */
    public function update(Request $request, $id)
    {
        $group = $this->findGroup($request, $id);
        $data = $request->validate([
            'name' => 'sometimes|nullable|string|max:255',
            'comment' => 'sometimes|nullable|string|max:1000',
            'payment_mode' => 'sometimes|required|in:group,per_booking',
        ]);

        if (isset($data['payment_mode']) && $data['payment_mode'] !== $group->payment_mode && $group->hasPayments()) {
            throw ValidationException::withMessages([
                'payment_mode' => ['Нельзя сменить режим оплаты: по группе уже есть платежи'],
            ]);
        }

        $group->update($data);

        return response()->json(['message' => 'Группа обновлена', 'data' => $this->format($group->fresh())]);
    }

    /** POST /admin-api/booking-groups/{id}/cancel — отменяет брони, по которым гость ещё не заселён. */
    public function cancel(Request $request, $id)
    {
        return $this->changeStatus($request, $id, 'booked', ['status' => 'cancelled'], 'Группа отменена');
    }

    /** POST /admin-api/booking-groups/{id}/check-in */
    public function checkIn(Request $request, $id)
    {
        return $this->changeStatus(
            $request, $id, 'booked',
            ['status' => 'checked_in', 'actual_check_in_at' => now()],
            'Заселение группы выполнено'
        );
    }

    /** POST /admin-api/booking-groups/{id}/check-out */
    public function checkOut(Request $request, $id)
    {
        return $this->changeStatus(
            $request, $id, 'checked_in',
            ['status' => 'checked_out', 'actual_check_out_at' => now()],
            'Выселение группы выполнено'
        );
    }

    /** GET /admin-api/booking-groups/{id}/payments */
    public function payments(Request $request, $id)
    {
        $group = $this->findGroup($request, $id);

        return response()->json(
            ['data' => $this->paymentList($group), 'payment_mode' => $group->payment_mode] + $group->summary()
        );
    }

    /** POST /admin-api/booking-groups/{id}/payments — только режим общего счёта. */
    public function storePayment(Request $request, $id)
    {
        $group = $this->findGroup($request, $id);
        if (!$group->isSharedAccount()) {
            return response()->json(['message' => 'Оплата этой группы вносится по броням'], 422);
        }

        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'method' => 'required|in:cash,card,transfer,online,other',
            'paid_at' => 'nullable|date',
            'status' => 'nullable|in:pending,completed,refunded,failed',
            'operation_number' => 'nullable|string|max:100',
            'comment' => 'nullable|string|max:255',
        ]);

        $payment = Payment::create([
            ...$data,
            'booking_group_id' => $group->id,
            'paid_at' => $data['paid_at'] ?? now(),
            'status' => $data['status'] ?? 'completed',
            'user_id' => $request->user()->id,
        ]);
        $group->syncPaidFlags(true);

        return response()->json(
            ['message' => 'Оплата зафиксирована', 'data' => $this->formatPayment($payment->load('user:id,name'))]
            + $group->fresh()->summary(),
            201
        );
    }

    /** PATCH /admin-api/booking-groups/{id}/payments/{paymentId} — например, возврат. */
    public function updatePayment(Request $request, $id, $paymentId)
    {
        $group = $this->findGroup($request, $id);
        $payment = $group->payments()->findOrFail($paymentId);

        $data = $request->validate([
            'status' => 'sometimes|in:pending,completed,refunded,failed',
            'comment' => 'nullable|string|max:255',
            'operation_number' => 'nullable|string|max:100',
        ]);
        $payment->update($data);
        $group->syncPaidFlags(true);

        return response()->json(
            ['message' => 'Платёж обновлён', 'data' => $this->formatPayment($payment->fresh('user:id,name'))]
            + $group->fresh()->summary()
        );
    }

    // -------------------------------------------------------------------------

    protected function stayRules(): array
    {
        return [
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date',
            'arrival_time' => 'nullable|date_format:H:i',
            'planned_check_in_time' => 'nullable|date_format:H:i',
            'planned_check_out_time' => 'nullable|date_format:H:i',
        ];
    }

    /** @return array{0:\Carbon\Carbon,1:\Carbon\Carbon,2:array} */
    protected function price(BookingPriceCalculator $calculator, Room $room, array $data): array
    {
        [$checkIn, $checkOut] = $calculator->plannedMoments(
            $room,
            $data['start_date'],
            $data['end_date'],
            $data['planned_check_in_time'] ?? $data['arrival_time'] ?? null,
            $data['planned_check_out_time'] ?? null
        );

        return [$checkIn, $checkOut, $calculator->calculate($room, $checkIn, $checkOut)];
    }

    /** Данные плательщика — так же, как при создании одиночной брони. */
    protected function guestData(array $data): array
    {
        $blank = fn (?string $v) => trim((string) $v) === '' ? null : trim($v);
        $guest = [
            'user_id' => $data['user_id'] ?? null,
            'first_name' => $data['first_name'] ?? null,
            'last_name' => $data['last_name'] ?? null,
            'email' => $blank($data['email'] ?? null),
            'phone' => $blank($data['phone'] ?? null),
            'country' => $data['country'] ?? '', // колонка bookings.country не nullable
        ];

        if ($guest['user_id']) {
            $user = User::findOrFail($guest['user_id']);
            $parts = explode(' ', (string) $user->name, 2);
            $guest['first_name'] ??= $parts[0];
            $guest['last_name'] ??= $parts[1] ?? '';
            $guest['email'] ??= $blank($user->email);
            $guest['phone'] ??= $blank($user->phone);
        }

        return $guest;
    }

    /**
     * Все номера должны быть из одного отеля, доступного пользователю.
     *
     * @return Collection<int,Room> по id
     */
    protected function resolveRooms(Request $request, array $items): Collection
    {
        $rooms = Room::with('hotel')->whereIn('id', array_column($items, 'room_id'))->get()->keyBy('id');

        if ($rooms->pluck('hotel_id')->unique()->count() !== 1) {
            throw ValidationException::withMessages(['items' => ['Все номера должны быть из одного отеля']]);
        }
        $this->authorizeHotel($request->user(), $rooms->first()->hotel_id);

        return $rooms;
    }

    /**
     * Номер с stock > 1 можно указать в items несколько раз — по строке на каждое место.
     *
     * @return array<int,array{room_id:int,title:string,requested:int,available_count:int}> по id номера
     */
    protected function unavailableRooms(Collection $rooms, array $items, string $start, string $end): array
    {
        $requested = array_count_values(array_column($items, 'room_id'));
        $freeUnits = RoomAvailability::freeUnits($rooms->values(), $start, $end);

        $result = [];
        foreach ($requested as $roomId => $count) {
            $room = $rooms[$roomId];
            $free = $freeUnits[$room->id];
            if ($count > $free) {
                $result[$roomId] = [
                    'room_id' => $room->id,
                    'title' => $room->title,
                    'requested' => $count,
                    'available_count' => $free,
                ];
            }
        }

        return $result;
    }

    /** @param array<int,Booking> $bookings по id */
    protected function createPrepayment(BookingGroup $group, array $bookings, array $prepayment, int $staffId): void
    {
        $base = [
            'method' => $prepayment['method'],
            'status' => 'completed',
            'paid_at' => $prepayment['paid_at'] ?? now(),
            'user_id' => $staffId,
            'operation_number' => $prepayment['operation_number'] ?? null,
            'comment' => $prepayment['comment'] ?? 'Предоплата',
        ];

        if ($group->isSharedAccount()) {
            Payment::create($base + ['booking_group_id' => $group->id, 'amount' => $prepayment['amount']]);
            $group->syncPaidFlags(true);
            return;
        }

        // По броням — пропорционально стоимости.
        $parts = MoneySplit::proportional(
            (float) $prepayment['amount'],
            array_map(fn (Booking $b) => (float) $b->total_price, $bookings)
        );
        foreach ($parts as $bookingId => $amount) {
            if ($amount <= 0) {
                continue;
            }
            Payment::create($base + ['booking_id' => $bookingId, 'amount' => $amount]);

            $booking = $bookings[$bookingId]->refresh();
            $booking->is_paid = $booking->balance_due <= 0;
            $booking->saveQuietly();
        }
    }

    /** Меняет статус броней в состоянии $from; остальные пропускает и перечисляет. */
    protected function changeStatus(Request $request, $id, string $from, array $changes, string $message)
    {
        $group = $this->findGroup($request, $id);
        $done = [];
        $skipped = [];
        $reasons = [
            'booked' => 'гость ещё не заселён',
            'checked_in' => 'гость уже заселён',
            'checked_out' => 'гость уже выселен',
            'cancelled' => 'бронь отменена',
        ];

        DB::transaction(function () use ($group, $from, $changes, $reasons, &$done, &$skipped) {
            foreach ($group->bookings()->with('room:id,title')->orderBy('id')->lockForUpdate()->get() as $booking) {
                $row = [
                    'id' => $booking->id,
                    'booking_number' => $booking->booking_number,
                    'room' => $booking->room?->title,
                ];
                if ($booking->status !== $from) {
                    $skipped[] = $row + [
                        'status' => $booking->status,
                        'reason' => $reasons[$booking->status] ?? 'неподходящий статус',
                    ];
                    continue;
                }
                $booking->update($changes);
                $done[] = $row;
            }
        });
        $group->syncPaidFlags();

        return response()->json([
            'message' => $done ? $message : 'Нет броней в подходящем статусе',
            'done' => $done,
            'skipped' => $skipped,
            'data' => $this->format($group->fresh()),
        ]);
    }

    protected function format(BookingGroup $group): array
    {
        $group->load(['bookings.room:id,title,category_id', 'payments', 'bookingPayments']);
        $bookings = $group->bookings->sortBy('id')->values();
        // Чтобы расчёт долей по броням не запрашивал группу заново.
        $bookings->each(fn (Booking $b) => $b->setRelation('group', $group));

        return [
            'id' => $group->id,
            'hotel_id' => $group->hotel_id,
            'name' => $group->name,
            'comment' => $group->comment,
            'payment_mode' => $group->payment_mode,
            'user_id' => $group->user_id,
            'guest' => ['first_name' => $group->first_name, 'last_name' => $group->last_name],
            'bookings_count' => $group->activeBookings()->count(),
            'bookings' => $bookings->map(fn (Booking $b) => [
                'id' => $b->id,
                'booking_number' => $b->booking_number,
                'status' => $b->status,
                'room' => $b->room ? ['id' => $b->room->id, 'title' => $b->room->title] : null,
                'start_date' => $b->start_date->format('Y-m-d'),
                'end_date' => $b->end_date->format('Y-m-d'),
                'guests' => $b->guests,
                'residents' => $b->residents,
                'total_price' => (float) $b->total_price,
                'paid_amount' => $b->paid_amount,
                'balance_due' => $b->balance_due,
                'payment_status' => $b->payment_status,
            ]),
            'payments' => $this->paymentList($group),
        ] + $group->summary();
    }

    /** group — платежи общего счёта; per_booking — платежи всех броней группы. */
    protected function paymentList(BookingGroup $group): Collection
    {
        $relation = $group->isSharedAccount() ? $group->payments() : $group->bookingPayments();

        return $relation->with('user:id,name')->orderByDesc('paid_at')->get()
            ->map(fn (Payment $p) => $this->formatPayment($p));
    }

    protected function formatPayment(Payment $p): array
    {
        return [
            'id' => $p->id,
            'booking_id' => $p->booking_id,
            'amount' => (float) $p->amount,
            'method' => $p->method,
            'status' => $p->status,
            'paid_at' => $p->paid_at?->format('Y-m-d H:i'),
            'operation_number' => $p->operation_number,
            'comment' => $p->comment,
            'user' => $p->user ? ['id' => $p->user->id, 'name' => $p->user->name] : null,
        ];
    }

    protected function findGroup(Request $request, $id): BookingGroup
    {
        $group = BookingGroup::findOrFail($id);
        $this->authorizeHotel($request->user(), $group->hotel_id);

        return $group;
    }

    protected function authorizeHotel($user, int $hotelId): void
    {
        if ($user->isHotelManager() && $user->managedHotel?->id !== $hotelId) {
            abort(403, 'Нет доступа к этому отелю');
        }
    }
}
