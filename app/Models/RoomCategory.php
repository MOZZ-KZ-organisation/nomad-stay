<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RoomCategory extends Model
{
    protected $fillable = ['hotel_id', 'title', 'description', 'sort'];

    protected $casts = ['sort' => 'integer'];

    public function hotel()
    {
        return $this->belongsTo(Hotel::class);
    }

    public function rooms()
    {
        return $this->hasMany(Room::class, 'category_id');
    }
}
