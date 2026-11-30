<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Models\RoomCategory;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Категории номеров («Двухместный», «Люкс»). Только группируют существующие номера.
 */
class AdminRoomCategoryController extends Controller
{
    /** GET /admin-api/room-categories */
    public function index(Request $request)
    {
        $categories = RoomCategory::where('hotel_id', $this->resolveHotelId($request))
            ->withCount('rooms')
            ->orderBy('sort')
            ->orderBy('title')
            ->get();

        return response()->json(['data' => $categories->map(fn ($c) => $this->format($c))]);
    }

    /** POST /admin-api/room-categories */
    public function store(Request $request)
    {
        $hotelId = $this->resolveHotelId($request);
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'sort' => 'nullable|integer|min:0',
        ]);

        $category = RoomCategory::create([...$data, 'sort' => $data['sort'] ?? 0, 'hotel_id' => $hotelId]);

        return response()->json([
            'message' => 'Категория создана',
            'data' => $this->format($category->loadCount('rooms')),
        ], 201);
    }

    /** PATCH /admin-api/room-categories/{id} */
    public function update(Request $request, $id)
    {
        $category = $this->findCategory($request, $id);
        $data = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'sort' => 'sometimes|nullable|integer|min:0',
        ]);
        if (array_key_exists('sort', $data)) {
            $data['sort'] ??= 0;
        }
        $category->update($data);

        return response()->json([
            'message' => 'Категория обновлена',
            'data' => $this->format($category->loadCount('rooms')),
        ]);
    }

    /** DELETE /admin-api/room-categories/{id} — номера остаются, у них category_id = null. */
    public function destroy(Request $request, $id)
    {
        $this->findCategory($request, $id)->delete();

        return response()->json(['message' => 'Категория удалена']);
    }

    /** POST /admin-api/room-categories/{id}/rooms — массовая привязка номеров. */
    public function attachRooms(Request $request, $id)
    {
        $category = $this->findCategory($request, $id);
        $data = $request->validate([
            'room_ids' => 'required|array|min:1',
            'room_ids.*' => 'integer|distinct',
        ]);

        $found = Room::where('hotel_id', $category->hotel_id)->whereIn('id', $data['room_ids'])->pluck('id')->all();
        $missing = array_diff($data['room_ids'], $found);
        if ($missing) {
            throw ValidationException::withMessages([
                'room_ids' => ['Номера не найдены в этом отеле: ' . implode(', ', $missing)],
            ]);
        }

        // Номер из другой категории переходит в эту.
        Room::whereIn('id', $found)->update(['category_id' => $category->id]);

        return response()->json([
            'message' => 'Номера добавлены в категорию',
            'data' => $this->format($category->loadCount('rooms')),
        ]);
    }

    /** DELETE /admin-api/room-categories/{id}/rooms/{roomId} */
    public function detachRoom(Request $request, $id, $roomId)
    {
        $category = $this->findCategory($request, $id);
        $room = $category->rooms()->findOrFail($roomId);
        Room::whereKey($room->id)->update(['category_id' => null]);

        return response()->json([
            'message' => 'Номер убран из категории',
            'data' => $this->format($category->loadCount('rooms')),
        ]);
    }

    protected function format(RoomCategory $c): array
    {
        return [
            'id' => $c->id,
            'hotel_id' => $c->hotel_id,
            'title' => $c->title,
            'description' => $c->description,
            'sort' => $c->sort,
            'rooms_count' => (int) $c->rooms_count,
        ];
    }

    /** Чужая категория для менеджера — 404. */
    protected function findCategory(Request $request, $id): RoomCategory
    {
        $user = $request->user();

        return RoomCategory::when(
            $user->isHotelManager(),
            fn ($q) => $q->where('hotel_id', $user->managedHotel?->id ?? 0)
        )->findOrFail($id);
    }

    /** Менеджер — свой отель, админ передаёт hotel_id. */
    protected function resolveHotelId(Request $request): int
    {
        $user = $request->user();
        if ($user->isHotelManager()) {
            abort_if(!$user->managedHotel, 403, 'Отель не назначен');
            return $user->managedHotel->id;
        }
        $request->validate(['hotel_id' => 'required|integer|exists:hotels,id']);

        return (int) $request->hotel_id;
    }
}
