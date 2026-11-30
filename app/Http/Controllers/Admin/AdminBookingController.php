<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Room;
use App\Models\RoomPeriod;
use App\Services\BookingPriceCalculator;
use App\Services\RoomAvailability;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminBookingController extends Controller
{
    public function show(Request $request, $id)
    {
        $booking = Booking::with([
            'hotel:id,title,slug,address,email',
            'room:id,title,price',
            'user:id,name,email,phone',
            'services.service:id,title,unit',
            'payments.user:id,name',
        ])->withGroupSummary()->findOrFail($id);
        $this->authorizeHotel($request->user(), $booking->hotel_id);
        return response()->json(['data' => $this->formatBooking($booking, true)]);
    }

    public function store(Request $request, BookingPriceCalculator $calculator)
    {
        $data = $request->validate([
            'room_id'          => 'required|exists:rooms,id',
            'start_date'       => 'required|date|after_or_equal:today',
            'end_date'         => 'required|date|after:start_date',
            'guests'           => 'required|integer|min:1',
            // Если передан user_id — данные гостя подтянутся автоматически
            'user_id'          => 'nullable|exists:users,id',
            'first_name'       => 'required_without:user_id|string|max:100',
            'last_name'        => 'required_without:user_id|string|max:100',
            // email необязателен: если передан — проверяем формат, пустой/отсутствующий допустим
            'email'            => 'nullable|email|max:255',
            // телефон обязателен для нового гостя (когда нет user_id)
            'phone'            => 'required_without:user_id|nullable|string|max:30',
            'country'          => 'nullable|string|max:100',
            'is_business_trip' => 'boolean',
            'special_requests' => 'nullable|string|max:1000',
            'arrival_time'     => 'nullable|date_format:H:i',
            // --- новое: точное плановое время заезда/выезда для расчёта доплат ---
            'planned_check_in_time'  => 'nullable|date_format:H:i',
            'planned_check_out_time' => 'nullable|date_format:H:i',
            'source'           => 'nullable|string|in:site,booking.com,manual,phone',
            'status'           => 'nullable|string|in:booked,checked_in',
            'is_paid'          => 'boolean',
            // Предоплата, вносимая вместе с созданием брони (бронь и платёж — в одной транзакции)
            'prepayment'                  => 'nullable|array',
            'prepayment.amount'           => 'required_with:prepayment|numeric|gt:0',
            'prepayment.method'           => 'required_with:prepayment|in:cash,card,transfer,online,other',
            'prepayment.operation_number' => 'nullable|string|max:100',
            'prepayment.comment'          => 'nullable|string|max:255',
            'prepayment.paid_at'          => 'nullable|date',
        ]);

        $prepayment = $data['prepayment'] ?? null;
        unset($data['prepayment']);

        // Пустой email = «email не указан»
        $data['email'] = $this->blankToNull($data['email'] ?? null);
        $data['phone'] = $this->blankToNull($data['phone'] ?? null);

        // Колонка bookings.country не nullable, а поле необязательное
        $data['country'] = $data['country'] ?? '';

        // Если выбран существующий гость — подтягиваем его данные
        if (!empty($data['user_id'])) {
            $guest = \App\Models\User::findOrFail($data['user_id']);
            $nameParts = explode(' ', $guest->name, 2);
            $data['first_name'] = $data['first_name'] ?? $nameParts[0];
            $data['last_name']  = $data['last_name']  ?? ($nameParts[1] ?? '');
            $data['email']      = $data['email']       ?? $this->blankToNull($guest->email);
            $data['phone']      = $data['phone']       ?? $this->blankToNull($guest->phone);
        }
        $room = Room::findOrFail($data['room_id']);
        $user = $request->user();
        // Менеджер может создавать только для своего отеля
        if ($user->isHotelManager()) {
            $this->authorizeHotel($user, $room->hotel_id);
        }
        // Проверка доступности: брони и периоды уборки/ремонта
        if ($conflict = RoomAvailability::conflict($room, $data['start_date'], $data['end_date'])) {
            return response()->json(['message' => RoomAvailability::message($conflict)], 422);
        }

        [$plannedCheckIn, $plannedCheckOut] = $calculator->plannedMoments(
            $room,
            $data['start_date'],
            $data['end_date'],
            $data['planned_check_in_time'] ?? $data['arrival_time'] ?? null,
            $data['planned_check_out_time'] ?? null
        );

        // Проживание считается по ночам с учётом тарифов на период; расшифровка
        // сохраняется в брони (price_breakdown), чтобы изменение тарифов её не трогало.
        $breakdown = $calculator->calculate($room, $plannedCheckIn, $plannedCheckOut);

        // Бронь и предоплата создаются атомарно: если платёж не записался — брони тоже не будет.
        $booking = DB::transaction(function () use ($data, $room, $breakdown, $plannedCheckIn, $plannedCheckOut, $prepayment, $request, $calculator) {
            $booking = new Booking(array_merge($data, [
                'hotel_id'         => $room->hotel_id,
                'services_amount'  => 0,
                'status'           => $data['status'] ?? 'booked',
                'source'           => $data['source'] ?? 'manual',
                'type'             => 'booking',
            ]));
            $calculator->applyToBooking($booking, $breakdown, $plannedCheckIn, $plannedCheckOut);
            $booking->save();

            if ($prepayment) {
                Payment::create([
                    'booking_id'       => $booking->id,
                    'amount'           => $prepayment['amount'],
                    'method'           => $prepayment['method'],
                    'status'           => 'completed',
                    'paid_at'          => $prepayment['paid_at'] ?? now(),
                    'user_id'          => $request->user()->id,
                    'operation_number' => $prepayment['operation_number'] ?? null,
                    'comment'          => $prepayment['comment'] ?? 'Предоплата',
                ]);

                // Как и в AdminPaymentController: is_paid = «оплачено полностью».
                $booking->refresh();
                $booking->is_paid = $booking->balance_due <= 0;
                $booking->saveQuietly();
            }

            return $booking;
        });

        return response()->json([
            'message' => 'Бронирование создано',
            'data'    => $this->formatBooking($booking->load(['hotel', 'room', 'payments.user:id,name']), true),
        ], 201);
    }

    public function update(Request $request, $id, BookingPriceCalculator $calculator)
    {
        $booking = Booking::findOrFail($id);
        $this->authorizeHotel($request->user(), $booking->hotel_id);
        $data = $request->validate([
            'status'     => 'sometimes|string|in:booked,checked_in,checked_out,cancelled',
            'is_paid'    => 'sometimes|boolean',
            'start_date' => 'sometimes|date',
            'end_date'   => 'sometimes|date|after:start_date',
            'special_requests' => 'sometimes|nullable|string|max:1000',
            'residents' => 'sometimes|nullable|string|max:1000',
            // ФИО — только для гостя, введённого вручную (проверка ниже)
            'first_name' => 'sometimes|required|string|max:100',
            'last_name'  => 'sometimes|required|string|max:100',
            // --- новое ---
            'planned_check_in_time'  => 'nullable|date_format:H:i',
            'planned_check_out_time' => 'nullable|date_format:H:i',
            'actual_check_in_at'  => 'nullable|date',
            'actual_check_out_at' => 'nullable|date',
            // --- контакты гостя ---
            // email необязателен (можно очистить, передав null/пустую строку); если есть — проверяем формат
            'email' => 'sometimes|nullable|email|max:255',
            // если phone передан, для брони без привязанного пользователя он не может быть пустым
            'phone' => [
                Rule::requiredIf(fn () => $request->has('phone') && !$booking->user_id),
                'nullable', 'string', 'max:30',
            ],
        ]);

        if ($booking->user_id && $request->hasAny(['first_name', 'last_name'])) {
            throw ValidationException::withMessages([
                $request->has('first_name') ? 'first_name' : 'last_name' => [
                    'Данные зарегистрированного гостя меняются в его профиле',
                ],
            ]);
        }

        foreach (['email', 'phone'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = $this->blankToNull($data[$field]);
            }
        }

        $recalcDates = $request->hasAny(['start_date', 'end_date', 'planned_check_in_time', 'planned_check_out_time']);

        $booking->fill($data);

        // Занятость проверяем при смене дат и при возврате брони в активный статус.
        $active = ['booked', 'checked_in'];
        $datesChanged = $booking->isDirty(['start_date', 'end_date']);
        if ($datesChanged && $booking->end_date->lte($booking->start_date)) {
            throw ValidationException::withMessages([
                'end_date' => ['Дата выезда должна быть позже даты заезда'],
            ]);
        }
        if (
            in_array($booking->status, $active, true)
            && ($datesChanged || !in_array($booking->getRawOriginal('status'), $active, true))
        ) {
            $conflict = RoomAvailability::conflict($booking->room, $booking->start_date, $booking->end_date, $booking);
            if ($conflict) {
                return response()->json(['message' => RoomAvailability::message($conflict)], 422);
            }
        }

        if ($recalcDates) {
            [$plannedCheckIn, $plannedCheckOut] = $calculator->plannedMoments(
                $booking->room,
                $booking->start_date,
                $booking->end_date,
                $request->input('planned_check_in_time'),
                $request->input('planned_check_out_time'),
                $booking
            );
            // Ночи, которые уже были в брони, сохраняют свою цену из снимка: правка или
            // удаление тарифа задним числом не меняет цену созданной брони. По текущим
            // тарифам считаются только новые ночи (если даты изменили).
            $breakdown = $calculator->calculate(
                $booking->room,
                $plannedCheckIn,
                $plannedCheckOut,
                null,
                $booking->lockedNights()
            );
            $calculator->applyToBooking($booking, $breakdown, $plannedCheckIn, $plannedCheckOut);
        }

        DB::transaction(function () use ($booking) {
            $renamed = $booking->isDirty(['first_name', 'last_name']);
            $booking->save();

            // ФИО плательщика одно на группу — меняем у группы и всех её броней.
            if ($renamed && $booking->group_id) {
                $name = $booking->only(['first_name', 'last_name']);
                $booking->group()->update($name);
                Booking::where('group_id', $booking->group_id)->whereNull('user_id')->update($name);
            }
        });
        // Итог брони мог измениться или бронь отменили — обновляем флаги общего счёта.
        $booking->group()->first()?->syncPaidFlags();

        return response()->json([
            'message' => 'Бронирование обновлено',
            'data'    => $this->formatBooking($booking->fresh(['hotel', 'room']), true),
        ]);
    }

    /**
     * GET /admin-api/bookings/price-preview
     * Сколько будет стоить бронь и из чего складывается сумма — до сохранения.
     * Считает тот же BookingPriceCalculator, что и создание/редактирование брони,
     * поэтому сумма в превью совпадает с сохранённой.
     *
     * Для существующей брони передайте booking_id: уже оплаченные ночи сохранят свою
     * цену из снимка, а доступность проверится без учёта самой брони.
     */
    public function pricePreview(Request $request, BookingPriceCalculator $calculator)
    {
        $data = $request->validate([
            'room_id'    => 'required|exists:rooms,id',
            'start_date' => ['required', 'date', Rule::when(!$request->filled('booking_id'), ['after_or_equal:today'])],
            'end_date'   => 'required|date|after:start_date',
            'booking_id' => 'nullable|exists:bookings,id',
            'planned_check_in_time'  => 'nullable|date_format:H:i',
            'planned_check_out_time' => 'nullable|date_format:H:i',
            'arrival_time'           => 'nullable|date_format:H:i',
        ]);

        $room = Room::with('hotel')->findOrFail($data['room_id']);
        $this->authorizeHotel($request->user(), $room->hotel_id);

        $booking = null;
        if (!empty($data['booking_id'])) {
            $booking = Booking::with('services')->findOrFail($data['booking_id']);
            $this->authorizeHotel($request->user(), $booking->hotel_id);
        }

        $available = RoomAvailability::conflict($room, $data['start_date'], $data['end_date'], $booking) === null;

        [$plannedCheckIn, $plannedCheckOut] = $calculator->plannedMoments(
            $room,
            $data['start_date'],
            $data['end_date'],
            $data['planned_check_in_time'] ?? $data['arrival_time'] ?? null,
            $data['planned_check_out_time'] ?? null,
            $booking
        );

        $sameRoom = $booking && $booking->room_id === $room->id;
        $breakdown = $calculator->calculate(
            $room,
            $plannedCheckIn,
            $plannedCheckOut,
            $sameRoom ? $booking->services->map(fn ($s) => ['price' => $s->price, 'quantity' => $s->quantity]) : null,
            $sameRoom ? $booking->lockedNights() : []
        );

        return response()->json(array_merge(
            ['available' => $available],
            $calculator->previewPayload($room, $breakdown),
            [
                'planned_check_in_at'  => $plannedCheckIn->format('Y-m-d H:i'),
                'planned_check_out_at' => $plannedCheckOut->format('Y-m-d H:i'),
            ]
        ));
    }

    /**
     * GET /admin-api/bookings
     * Список бронирований с пагинацией для табличного вида.
     */
    public function index(Request $request)
    {
        $user      = $request->user();
        $isManager = $user->isHotelManager();
 
        $query = Booking::with(['hotel:id,title', 'room:id,title'])
            ->withPaidSum()
            ->withGroupSummary()
            ->latest();
 
        if ($isManager) {
            $query->where('hotel_id', $user->managedHotel?->id);
        } elseif ($request->filled('hotel_id')) {
            $query->where('hotel_id', $request->hotel_id);
        }
 
        if ($request->filled('status')) {
            $query->whereIn('status', explode(',', $request->status));
        }
        if ($request->filled('source')) {
            $query->where('source', $request->source);
        }
        if ($request->filled('is_paid')) {
            $query->where('is_paid', filter_var($request->is_paid, FILTER_VALIDATE_BOOLEAN));
        }
        if ($request->filled('date_from')) {
            $query->whereDate('start_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('start_date', '<=', $request->date_to);
        }
        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(fn($q) => $q
                ->where('booking_number', 'like', "%{$s}%")
                ->orWhere('first_name',   'like', "%{$s}%")
                ->orWhere('last_name',    'like', "%{$s}%")
                ->orWhere('email',        'like', "%{$s}%")
                ->orWhere('phone',        'like', "%{$s}%")
            );
        }
 
        $bookings = $query->paginate($request->get('per_page', 20));
 
        return response()->json([
            'data' => $bookings->map(fn($b) => $this->formatBooking($b)),
            'meta' => [
                'total'        => $bookings->total(),
                'current_page' => $bookings->currentPage(),
                'last_page'    => $bookings->lastPage(),
                'per_page'     => $bookings->perPage(),
            ],
        ]);
    }

    public function calendar(Request $request)
    {
        $user = $request->user();
        $isManager = $user->isHotelManager();
        $start = Carbon::parse($request->get('start', Carbon::today()))->startOfDay();
        $end   = Carbon::parse($request->get('end', $start->copy()->addDays(30)))->endOfDay();
        $roomsQuery = Room::with(['hotel:id,title', 'category:id,title,sort']);
        if ($isManager) {
            $roomsQuery->where('hotel_id', $user->managedHotel?->id);
        } elseif ($request->filled('hotel_id')) {
            $roomsQuery->where('hotel_id', $request->hotel_id);
        }
        if ($request->filled('room_type')) {
            $roomsQuery->where('title', 'like', '%' . $request->room_type . '%');
        }
        if ($request->filled('category_id')) {
            $roomsQuery->inCategory($request->category_id);
        }
        // Порядок: отель → категория (sort, название) → номер; без категории — в конце.
        $rooms = $roomsQuery->get()->sort(fn (Room $a, Room $b) =>
            [$a->hotel_id, $a->category ? 0 : 1, $a->category?->sort] <=> [$b->hotel_id, $b->category ? 0 : 1, $b->category?->sort]
            ?: strnatcasecmp($a->category?->title ?? '', $b->category?->title ?? '')
            ?: $a->category_id <=> $b->category_id
            ?: strnatcasecmp($a->title, $b->title)
        )->values();
        $bookings = Booking::whereIn('room_id', $rooms->pluck('id'))
            ->where('end_date', '>=', $start)
            ->where('start_date', '<=', $end)
            ->whereNotIn('status', ['cancelled'])
            ->when($request->filled('source'), fn($q) => $q->where('source', $request->source))
            ->when($request->filled('is_paid'), fn($q) => $q->where('is_paid', (bool) $request->is_paid))
            ->withPaidSum()
            ->withGroupSummary()
            ->get();
        $periods = RoomPeriod::whereIn('room_id', $rooms->pluck('id'))
            ->where('end_date', '>=', $start)
            ->where('start_date', '<=', $end)
            ->get();
        return response()->json([
            'rooms' => $rooms->map(fn($room) => [
                'id'       => $room->id,
                'title'    => $room->title,
                'category_id'    => $room->category_id,
                'category_title' => $room->category?->title,
                'hotel_id' => $room->hotel_id,
                'hotel'    => $room->hotel?->title,
                'stock'    => $room->stock,
            ]),
            'bookings' => $bookings->map(fn($b) => [
                'id'             => $b->id,
                'booking_number' => $b->booking_number,
                'room_id'        => $b->room_id,
                'guest_name'     => trim("{$b->first_name} {$b->last_name}"),
                'start_date'     => $b->start_date->format('Y-m-d'),
                'end_date'       => $b->end_date->format('Y-m-d'),
                'status'         => $b->status,
                'is_paid'        => $b->is_paid,
                'payment_status' => $b->payment_status,
                'total_price'    => $b->total_price,
                'paid_amount'    => $b->paid_amount,
                'balance_due'    => $b->balance_due,
                'color'          => $b->color,
                'source'         => $b->source,
                'guests'         => $b->guests,
                'group_id'             => $b->group_id,
                'group_name'           => $b->group?->name,
                'group_bookings_count' => $b->group?->activeBookings()->count(),
                'arrival_time'   => $b->arrival_time?->format('H:i'),
                'special_requests' => $b->special_requests,
            ]),
            'periods' => $periods->map(fn($p) => [
                'id'         => $p->id,
                'room_id'    => $p->room_id,
                'status'     => $p->status,
                'color'      => $p->color,
                'start_date' => $p->start_date->format('Y-m-d'),
                'end_date'   => $p->end_date->format('Y-m-d'),
                'comment'    => $p->comment,
            ]),
        ]);
    }

    protected function formatBooking(Booking $b, bool $full = false): array
    {
        $data = [
            'id'             => $b->id,
            'booking_number' => $b->booking_number,
            'status'         => $b->status,
            'is_paid'        => (bool) $b->is_paid,
            'payment_status' => $b->payment_status,
            'source'         => $b->source,
            'type'           => $b->type,
            'color'          => $b->color,
            'start_date'     => $b->start_date?->format('Y-m-d'),
            'end_date'       => $b->end_date?->format('Y-m-d'),
            'nights'         => $b->start_date && $b->end_date
                ? $b->start_date->diffInDays($b->end_date) : null,
            'guests'         => $b->guests,
            'residents'      => $b->residents,
            'group_id'       => $b->group_id,
            'group'          => $b->group ? [
                'id'             => $b->group->id,
                'name'           => $b->group->name,
                'payment_mode'   => $b->group->payment_mode,
                'bookings_count' => $b->group->activeBookings()->count(),
            ] : null,
            'price_for_period' => $b->price_for_period,
            'tax'            => $b->tax,
            // --- новое: расшифровка суммы ---
            'early_check_in_amount' => $b->early_check_in_amount,
            'late_check_out_amount' => $b->late_check_out_amount,
            'services_amount'       => $b->services_amount,
            'total_price'    => $b->total_price,
            'paid_amount'    => $b->paid_amount,
            'balance_due'    => $b->balance_due,
            'planned_check_in_at'  => $b->planned_check_in_at?->format('Y-m-d H:i'),
            'planned_check_out_at' => $b->planned_check_out_at?->format('Y-m-d H:i'),
            'actual_check_in_at'   => $b->actual_check_in_at?->format('Y-m-d H:i'),
            'actual_check_out_at'  => $b->actual_check_out_at?->format('Y-m-d H:i'),
            'hotel'          => $b->hotel ? ['id' => $b->hotel->id, 'title' => $b->hotel->title] : null,
            'room'           => $b->room  ? ['id' => $b->room->id,  'title' => $b->room->title]  : null,
            'guest' => [
                'first_name'       => $b->first_name,
                'last_name'        => $b->last_name,
                'email'            => $b->email,
                'phone'            => $b->phone,
                'country'          => $b->country,
                'is_business_trip' => (bool) $b->is_business_trip,
                'special_requests' => $b->special_requests,
                'arrival_time'     => $b->arrival_time?->format('H:i'),
            ],
            'created_at' => $b->created_at?->format('d.m.Y H:i'),
        ];
        if ($full) {
            // Счёт группы (итог, оплачено, остаток) — для блока «Группа» в карточке
            if ($b->group) {
                $data['group'] += $b->group->summary();
            }
            // Посуточная расшифровка проживания: по какой цене и тарифу посчитана каждая ночь
            $data['price_breakdown'] = $b->priceBreakdownLines();
            $data['user'] = $b->user ? [
                'id'    => $b->user->id,
                'name'  => $b->user->name,
                'email' => $b->user->email,
                'phone' => $b->user->phone,
            ] : null;
            if ($b->relationLoaded('services')) {
                $data['services'] = $b->services->map(fn($s) => [
                    'id' => $s->id,
                    'service' => $s->service?->title,
                    'quantity' => $s->quantity,
                    'price' => $s->price,
                    'amount' => $s->amount,
                ]);
            }
            if ($b->relationLoaded('payments')) {
                $data['payments'] = $b->payments->map(fn($p) => [
                    'id' => $p->id,
                    'amount' => (float) $p->amount,
                    'method' => $p->method,
                    'status' => $p->status,
                    'paid_at' => $p->paid_at?->format('Y-m-d H:i'),
                ]);
            }
        }
        return $data;
    }

    /** Пустую строку / пробелы превращает в null. */
    protected function blankToNull(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }

    protected function authorizeHotel($user, int $hotelId): void
    {
        if ($user->isHotelManager() && $user->managedHotel?->id !== $hotelId) {
            abort(403, 'Нет доступа к этому отелю');
        }
    }
}