<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Hotel;
use App\Models\Room;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminRoomController extends Controller
{
    /**
     * GET /admin-api/rooms
     * Список номеров (с фильтром по hotel_id).
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $query = Room::with(['hotel:id,title', 'category:id,title', 'images'])->withCount('bookings');

        if ($user->isHotelManager()) {
            $query->where('hotel_id', $user->managedHotel?->id);
        } elseif ($request->filled('hotel_id')) {
            $query->where('hotel_id', $request->hotel_id);
        }

        if ($request->filled('category_id')) {
            $query->inCategory($request->category_id);
        }

        $rooms = $query->paginate($request->get('per_page', 20));

        return response()->json([
            'data' => $rooms->map(fn($r) => $this->formatRoom($r)),
            'meta' => [
                'total'        => $rooms->total(),
                'current_page' => $rooms->currentPage(),
                'last_page'    => $rooms->lastPage(),
            ],
        ]);
    }

    /**
     * GET /admin-api/rooms/{id}
     * Детали номера.
     */
    public function show(Request $request, $id)
    {
        $room = Room::with(['hotel:id,title', 'images'])->findOrFail($id);
        $user = $request->user();

        if ($user->isHotelManager() && $user->managedHotel?->id !== $room->hotel_id) {
            abort(403);
        }

        return response()->json(['data' => $this->formatRoom($room, true)]);
    }

    /**
     * POST /admin-api/rooms
     * Создать номер.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'hotel_id'    => 'required|exists:hotels,id',
            'title'       => 'required|string|max:255',
            'description' => 'nullable|string',
            'capacity'    => 'required|integer|min:1',
            'beds'        => 'required|integer|min:1',
            'bathrooms'   => 'required|integer|min:0',
            'price'       => 'required|integer|min:0',
            'stock'       => 'required|integer|min:1',
        ]);
        $data += $this->validateCategory($request, (int) $data['hotel_id']);

        if ($user->isHotelManager() && $user->managedHotel?->id !== (int) $data['hotel_id']) {
            abort(403);
        }

        $room = Room::create([
            ...$data,
            'slug' => Str::slug($data['title']),
        ]);

        return response()->json([
            'message' => 'Номер создан',
            'data'    => $this->formatRoom($room->load(['hotel:id,title', 'images']), true),
        ], 201);
    }

    /**
     * PATCH /admin-api/rooms/{id}
     * Обновить номер (в т.ч. цену — раздел "Цены").
     */
    public function update(Request $request, $id)
    {
        $room = Room::findOrFail($id);
        $user = $request->user();

        if ($user->isHotelManager() && $user->managedHotel?->id !== $room->hotel_id) {
            abort(403);
        }

        $data = $request->validate([
            'title'       => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'capacity'    => 'sometimes|integer|min:1',
            'beds'        => 'sometimes|integer|min:1',
            'bathrooms'   => 'sometimes|integer|min:0',
            'price'       => 'sometimes|integer|min:0',
            'stock'       => 'sometimes|integer|min:1',
        ]);
        $data += $this->validateCategory($request, $room->hotel_id);

        $room->update($data);

        return response()->json([
            'message' => 'Номер обновлён',
            'data'    => $this->formatRoom($room->fresh(['hotel:id,title', 'images']), true),
        ]);
    }

    /**
     * DELETE /admin-api/rooms/{id}
     * Удалить номер.
     */
    public function destroy(Request $request, $id)
    {
        $room = Room::findOrFail($id);
        $user = $request->user();

        if ($user->isHotelManager() && $user->managedHotel?->id !== $room->hotel_id) {
            abort(403);
        }

        $room->delete();
        return response()->json(['message' => 'Номер удалён']);
    }

    /**
     * POST /admin-api/rooms/{id}/images
     * Загрузить фото номера.
     */
    public function uploadImages(Request $request, $id)
    {
        $room = Room::findOrFail($id);
        $user = $request->user();

        if ($user->isHotelManager() && $user->managedHotel?->id !== $room->hotel_id) {
            abort(403);
        }

        $request->validate([
            'images'     => 'required|array|min:1',
            'images.*'   => 'image|mimes:jpeg,png,webp|max:5120',
            'main_index' => 'nullable|integer',
        ]);

        $mainIndex = $request->get('main_index', 0);
        $uploaded  = [];

        foreach ($request->file('images') as $idx => $file) {
            $path  = $file->store('rooms', 'public');
            $image = $room->images()->create([
                'path'    => $path,
                'is_main' => ($idx === (int) $mainIndex),
            ]);
            $uploaded[] = [
                'id'      => $image->id,
                'url'     => url(Storage::url($path)),
                'is_main' => $image->is_main,
            ];
        }

        return response()->json(['message' => 'Фото загружены', 'data' => $uploaded], 201);
    }

    /**
     * DELETE /admin-api/rooms/{roomId}/images/{imageId}
     * Удалить фото номера.
     */
    public function deleteImage(Request $request, $roomId, $imageId)
    {
        $room  = Room::findOrFail($roomId);
        $user  = $request->user();

        if ($user->isHotelManager() && $user->managedHotel?->id !== $room->hotel_id) {
            abort(403);
        }

        $image = $room->images()->findOrFail($imageId);

        if ($image->path && Storage::disk('public')->exists($image->path)) {
            Storage::disk('public')->delete($image->path);
        }
        $image->delete();

        return response()->json(['message' => 'Фото удалено']);
    }

    // -------------------------------------------------------------------------

    /** category_id необязателен; категория должна быть того же отеля. */
    protected function validateCategory(Request $request, int $hotelId): array
    {
        return $request->validate([
            'category_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('room_categories', 'id')->where('hotel_id', $hotelId),
            ],
        ]);
    }

    /**
     * GET /admin-api/rooms/available?start_date&end_date&category_id=
     * Номера со свободными местами на даты — для выбора в групповой брони.
     */
    public function available(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'start_date'  => 'required|date',
            'end_date'    => 'required|date|after:start_date',
            'hotel_id'    => [Rule::requiredIf(fn () => !$user->isHotelManager()), 'integer'],
            'category_id' => 'nullable',
        ]);
        $hotelId = $user->isHotelManager() ? ($user->managedHotel?->id ?? 0) : (int) $data['hotel_id'];

        $rooms = Room::with(['category:id,title,sort'])
            ->where('hotel_id', $hotelId)
            ->when($request->filled('category_id'), fn ($q) => $q->inCategory($request->category_id))
            ->get();
        $occupied = Booking::occupiedCounts($rooms->pluck('id')->all(), $data['start_date'], $data['end_date']);

        $free = $rooms
            ->map(fn (Room $r) => [
                'id'              => $r->id,
                'title'           => $r->title,
                'price'           => $r->price,
                'capacity'        => $r->capacity,
                'beds'            => $r->beds,
                'stock'           => $r->stock,
                'available_count' => max(0, $r->stock - ($occupied[$r->id] ?? 0)),
                'category_id'     => $r->category_id,
                'category'        => $r->category ? ['id' => $r->category->id, 'title' => $r->category->title] : null,
            ])
            ->filter(fn ($r) => $r['available_count'] > 0)
            ->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return response()->json(['data' => $free]);
    }

    protected function formatRoom(Room $r, bool $full = false): array
    {
        return [
            'id'          => $r->id,
            'hotel_id'    => $r->hotel_id,
            'hotel'       => $r->hotel ? ['id' => $r->hotel->id, 'title' => $r->hotel->title] : null,
            'title'       => $r->title,
            'category_id' => $r->category_id,
            'category'    => $r->category ? ['id' => $r->category->id, 'title' => $r->category->title] : null,
            'slug'        => $r->slug,
            'description' => $full ? $r->description : null,
            'capacity'    => $r->capacity,
            'beds'        => $r->beds,
            'bathrooms'   => $r->bathrooms,
            'price'       => $r->price,
            'stock'       => $r->stock,
            'images'      => $r->images?->map(fn($i) => [
                'id'      => $i->id,
                'url'     => url(Storage::url($i->path)),
                'is_main' => $i->is_main,
            ]),
            'bookings_count' => $r->bookings_count ?? null,
            'created_at'  => $r->created_at?->format('d.m.Y'),
        ];
    }
}