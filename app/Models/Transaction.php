<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Transaction extends Model
{
    protected $fillable = [
        'user_id',
        'total_price',
        'payment_method',
        'status',
        'from_cart',
        'receipt',
        'link_payment',
    ];

    protected $casts = [
        'total_price' => 'decimal:2',
        'from_cart' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }
}
