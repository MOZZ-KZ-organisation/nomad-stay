<?php

namespace App\Http\Controllers;

use App\Events\NewNotification;
use App\Http\Requests\StoreBookingRequest;
use App\Http\Requests\UpdateBookingDatesRequest;
use App\Http\Resources\BookingMiniResource;
use App\Http\Resources\BookingResource;
use App\Models\Booking;
use App\Models\BookingService;
use App\Models\Notification;
use App\Models\Room;
use App\Models\Service;
use App\Services\BookingPriceCalculator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingController extends Controller
{
    public function store(StoreBookingRequest $request, BookingPriceCalculator $calculator)
    {
        $data = $request->validated();
        $room = Room::findOrFail($data['room_id']);
        $bookedCount = Booking::where('room_id', $room->id)
            ->whereIn('status', ['booked', 'checked_in'])
            ->where('end_date', '>', $data['start_date'])
            ->where('start_date', '<', $data['end_date'])
            ->count();
        if ($bookedCount >= $room->stock) {
            return response()->json(['message' => 'No rooms left for selected dates'], 422);
        }
        $servicesInput = $data['services'] ?? [];
        $departureTime = $data['departure_time'] ?? null;
        unset($data['services'], $data['departure_time']);

        // Тот же расчёт, что и в /bookings/price-details: проживание по ночам с учётом
        // тарифов на период, доплаты за ранний заезд/поздний выезд, налог. Поэтому сумма,
        // показанная гостю перед бронированием, совпадает с сохранённой.
        [$plannedCheckIn, $plannedCheckOut] = $calculator->plannedMoments(
            $room,
            $data['start_date'],
            $data['end_date'],
            $data['arrival_time'] ?? null,
            $departureTime
        );
        $breakdown = $calculator->calculate($room, $plannedCheckIn, $plannedCheckOut);

        $booking = DB::transaction(function () use ($data, $servicesInput, $room, $request, $calculator, $breakdown, $plannedCheckIn, $plannedCheckOut) {
            $booking = new Booking(array_merge($data, [
                'user_id' => $request->user()->id,
                'hotel_id' => $room->hotel_id,
                'services_amount' => 0,
                'status' => 'booked',
                'type' => 'booking',
                'source' => 'site',
            ]));
            // Цена каждой ночи фиксируется в брони (снимок): изменение тарифов позже на неё не влияет.
            $calculator->applyToBooking($booking, $breakdown, $plannedCheckIn, $plannedCheckOut);
            $booking->save();

            if (!empty($servicesInput)) {
                foreach ($servicesInput as $item) {
                    // Услуга должна принадлежать тому же отелю, что и номер, и быть активной.
                    $service = Service::where('hotel_id', $room->hotel_id)
                        ->where('id', $item['service_id'])
                        ->first();

                    if (!$service || !$service->is_active) {
                        throw ValidationException::withMessages([
                            'services' => ["Услуга с id {$item['service_id']} недоступна или неактивна"],
                        ]);
                    }

                    BookingService::create([
                        'booking_id' => $booking->id,
                        'service_id' => $service->id,
                        'quantity' => $item['quantity'],
                        // Цена фиксируется на момент брони — снимок из справочника,
                        // изменение services.price в будущем на неё не влияет.
                        'price' => $service->price,
                        'comment' => $item['comment'] ?? null,
                    ]);
                }

                $this->recalcServicesAmount($booking);
            }

            return $booking;
        });

        $notification = Notification::create([
            'type' => 'booking_created',
            'title' => 'Новая бронь',
            'booking_id' => $booking->id,
            'hotel_id' => $booking->hotel_id,
            'source' => $booking->source
        ]);
        broadcast(new NewNotification($notification))->toOthers();
        return new BookingResource($booking->load(['hotel', 'room', 'services.service']));
    }

    /**
     * Пересчитывает services_amount и total_price брони после добавления услуг.
     */
    protected function recalcServicesAmount(Booking $booking): void
    {
        $servicesAmount = (int) $booking->services()->sum('amount');
        $booking->services_amount = $servicesAmount;
        $booking->total_price = $booking->price_for_period + $booking->tax
            + $booking->early_check_in_amount + $booking->late_check_out_amount
            + $servicesAmount;
        $booking->saveQuietly();
    }

    public function userBookings(Request $request)
    {
        $allowedStatuses = ['booked', 'checked_in', 'checked_out', 'cancelled'];
        $query = $request->user()->bookings()->with('hotel')->latest();
        if ($request->filled('status')) {
            $statuses = array_filter(
                explode(',', $request->query('status')),
                fn($s) => in_array(trim($s), $allowedStatuses)
            );
            if (!empty($statuses)) {
                $query->whereIn('status', $statuses);
            }
        }
        return BookingMiniResource::collection($query->paginate(10));
    }

    public function show(Booking $booking)
    {
        $booking->load(['hotel', 'room.hotel.amenities', 'services.service']);
        return new BookingResource($booking);
    }

    public function cancel(Request $request, Booking $booking)
    {
        if ($booking->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Вы не можете отменить эту бронь'], 403);
        }
        if (now()->greaterThanOrEqualTo($booking->start_date)) {
            return response()->json(['message' => 'Нельзя отменить начавшееся бронирование'], 422);
        }
        $booking->update(['status' => 'cancelled']);
        $booking->group()->first()?->syncPaidFlags();
        $notification = Notification::create([
            'type' => 'booking_cancelled',
            'title' => 'Отменена бронь',
            'booking_id' => $booking->id,
            'hotel_id' => $booking->hotel_id,
            'source' => $booking->source
        ]);
        broadcast(new NewNotification($notification))->toOthers();
        return response()->json([
            'message' => 'Бронирование успешно отменено',
            'booking' => new BookingMiniResource($booking->load('hotel'))
        ]);
    }

    public function updateDates(UpdateBookingDatesRequest $request, Booking $booking, BookingPriceCalculator $calculator)
    {
        if ($booking->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if (!in_array($booking->status, ['booked'])) {
            return response()->json([
                'message' => 'Эту бронь нельзя изменить в текущем статусе'
            ], 422);
        }
        $startDate = $request->start_date;
        $endDate   = $request->end_date;
        $room = $booking->room;
        $bookedCount = Booking::where('room_id', $room->id)
            ->whereIn('status', ['booked', 'checked_in'])
            ->where('id', '!=', $booking->id)
            ->where('end_date', '>', $startDate)
            ->where('start_date', '<', $endDate)
            ->count();
        if ($bookedCount >= $room->stock) {
            return response()->json([
                'message' => 'Номер недоступен на выбранные даты'
            ], 422);
        }
        [$plannedCheckIn, $plannedCheckOut] = $calculator->plannedMoments(
            $room,
            $startDate,
            $endDate,
            null,
            null,
            $booking
        );
        // Ночи, которые остались в брони, сохраняют прежнюю цену; по текущим тарифам
        // считаются только добавленные ночи.
        $breakdown = $calculator->calculate($room, $plannedCheckIn, $plannedCheckOut, null, $booking->lockedNights());
        $booking->fill([
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]);
        $calculator->applyToBooking($booking, $breakdown, $plannedCheckIn, $plannedCheckOut);
        $booking->save();
        $booking->group()->first()?->syncPaidFlags();
        $notification = Notification::create([
            'type' => 'booking_dates_updated',
            'title' => 'Даты брони изменены',
            'booking_id' => $booking->id,
            'hotel_id' => $booking->hotel_id,
            'source' => $booking->source
        ]);
        broadcast(new NewNotification($notification))->toOthers();
        return new BookingResource(
            $booking->load(['hotel', 'room'])
        );
    }

    public function quickUpdate(Request $request, $id)
    {
        $booking = Booking::findOrFail($id);
        $booking->update([
            'status' => $request->status ?? $booking->status,
            'is_paid' => $request->is_paid ?? $booking->is_paid,
        ]);
        return response()->json([
            'success' => true,
            'status' => $booking->status,
            'is_paid' => $booking->is_paid,
        ]);
    }
}