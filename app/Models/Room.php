<?php

namespace App\Models;

use App\Models\Traits\HandlesImages;
use Illuminate\Database\Eloquent\Model;
use TCG\Voyager\Facades\Voyager;

class Room extends Model
{
    use HandlesImages;
    protected $fillable = ['hotel_id','title','slug','description','capacity','beds','bathrooms','price','stock','category_id'];

    public function hotel(){ return $this->belongsTo(Hotel::class); }
    public function category(){ return $this->belongsTo(RoomCategory::class, 'category_id'); }
    public function images(){ return $this->hasMany(RoomImage::class); }
    public function periodRates(){ return $this->belongsToMany(PeriodRate::class, 'period_rate_room'); }
    /** Фильтр по категории: id или 'none' — номера без категории. */
    public function scopeInCategory($query, $categoryId)
    {
        return $categoryId === 'none'
            ? $query->whereNull('rooms.category_id')
            : $query->where('rooms.category_id', (int) $categoryId);
    }
    public function scopeFilterByHotel($query)
    {
        if (request()->has('hotel_id')) {
            $query->where('hotel_id', request('hotel_id'));
        }
    }
    protected static function booted()
    {
        static::saving(function ($room) {
            if (empty($room->slug)) {
                $room->slug = \Str::slug($room->title);
            }
        });
        static::saved(function ($room) {
            $hotel = $room->hotel;
            if ($hotel) {
                $hotel->update([
                    'min_price' => $room->hotel->rooms()->min('price')
                ]);
                $hotel->discount?->touch();
            }
        });
        static::deleted(function ($room) {
            $hotel = $room->hotel;
            if ($hotel) {
                $hotel->update([
                    'min_price' => $hotel->rooms()->min('price') ?? 0
                ]);
                $hotel->discount?->touch();
            }
        });
        static::deleting(function ($room) {
            $room->images()->each(function ($image) {
                if ($image->path) {
                    $filePath = public_path('storage/' . $image->path);
                    if (file_exists($filePath)) {
                        @unlink($filePath);
                    }
                }
                $image->delete();
            });
        });
    }

    public function bookings()
    {
        return $this->hasMany(Booking::class);
    }

    public function getAvailableStockAttribute()
    {
        $start = request('start_date');
        $end = request('end_date');
        if (!$start || !$end) {
            return $this->stock;
        }
        // Уборка или ремонт закрывают номер целиком.
        if (RoomPeriod::where('room_id', $this->id)->blocking(substr($start, 0, 10), substr($end, 0, 10))->exists()) {
            return 0;
        }
        $bookedCount = Booking::where('room_id', $this->id)
            // ->where('status', 'confirmed')
            ->where('end_date', '>', $start)
            ->where('start_date', '<', $end)
            ->count();
        return max(0, $this->stock - $bookedCount);
    }
}
