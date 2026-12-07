<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use SoftDeletes;

    protected $fillable = ['name', 'type', 'category', 'quantity', 'price', 'description', 'status', 'user_id', 'image1', 'image2', 'image3'];
    public function user()
    {
        return $this->belongsTo(User::class);
    }
    public function orders()
    {
        return $this->hasMany(Order::class);
    }
    public function nego()
    {
        return $this->hasMany(Nego::class);
    }
    public function isNegotiable()
    {
        return $this->quantity > 0;
    }
    public function ratings()
    {
        return $this->hasMany(Rating::class);
    }
    protected $casts = [
        'price' => 'decimal:2'
    ];
    public function getRattingAttribute()
    {
        if ($this->relationLoaded('ratings') && $this->ratings->isNotEmpty()) {
            return (float) $this->ratings->avg('rating');
        }
        return 0.0;
    }
    public function favorites()
    {
        return $this->hasMany(Favorite::class);
    }
    public function isFavoritedByAuthUser(): bool
    {
        if (!auth()->check()) {
            return false;
        }

        return $this->favorites()
            ->where('user_id', auth()->id())
            ->exists();
    }
    public function carts()
    {
        return $this->hasMany(Cart::class);
    }
}
