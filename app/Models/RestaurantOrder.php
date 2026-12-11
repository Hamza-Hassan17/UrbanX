<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RestaurantOrder extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_number',
        'restaurant_id',
        'customer_id',
        'voucher_code_id',
        'subtotal',
        'discount',
        'tax',
        'platform_fee',
        'delivery_fee',
        'total_price',
        'status',
        'delivery_lat',
        'delivery_lang',
        'rider_latitude',
        'rider_longitude',
        'rider_location_updated_at',
        'rider_note',
        'payment_method',
        'payment_status',
        'refund_status',
        'ride_id',
        'discount_funded_by',
        'fare_breakdown',
        'cancelled_by',
        'cancel_reason',
        'cancelled_at',
        'delivery_code',
        'delivery_code_attempts',
        'delivery_code_locked',
        'delivery_override_by',
        'delivery_override_reason',
        'delivery_override_at',
    ];

    protected $casts = [
        'rider_location_updated_at' => 'datetime',
        'fare_breakdown' => 'array',
        'cancelled_at' => 'datetime',
        'delivery_code_locked' => 'boolean',
        'delivery_override_at' => 'datetime',
    ];

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function customer()
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function voucherCode()
    {
        return $this->belongsTo(VoucherCode::class, 'voucher_code_id');
    }

    public function items()
    {
        return $this->hasMany(RestaurantOrderItem::class, 'order_id');
    }

    public function restaurantReview()
    {
        return $this->hasOne(RestaurantReview::class, 'order_id');
    }

    public function riderReview()
    {
        return $this->hasOne(DriverReview::class, 'order_id');
    }
}
