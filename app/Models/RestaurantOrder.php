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
        'prep_time_minutes',
        'estimated_ready_at',
        'rider_dispatch_at',
        'rider_dispatched_at',
        'delivery_lat',
        'delivery_lang',
        'rider_latitude',
        'rider_longitude',
        'rider_location_updated_at',
        'rider_arrived_restaurant_at',
        'rider_arrived_customer_at',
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
        'estimated_ready_at' => 'datetime',
        'rider_dispatch_at' => 'datetime',
        'rider_dispatched_at' => 'datetime',
        'rider_location_updated_at' => 'datetime',
        'rider_arrived_restaurant_at' => 'datetime',
        'rider_arrived_customer_at' => 'datetime',
        'fare_breakdown' => 'array',
        'cancelled_at' => 'datetime',
        'delivery_code_locked' => 'boolean',
        'delivery_override_at' => 'datetime',
    ];

    protected $appends = [
        'remaining_prep_minutes',
        'estimated_delivery_minutes',
        'estimated_total_minutes',
    ];

    public function getRemainingPrepMinutesAttribute(): int
    {
        if (in_array($this->status, ['ready', 'picked_up', 'on_the_way', 'delivered', 'cancelled', 'rejected'], true)) {
            return 0;
        }
        if ($this->estimated_ready_at) {
            return max(0, (int) ceil(now()->diffInSeconds($this->estimated_ready_at, false) / 60));
        }
        return (int) ($this->prep_time_minutes ?? 0);
    }

    public function getEstimatedDeliveryMinutesAttribute(): int
    {
        if (in_array($this->status, ['delivered', 'cancelled', 'rejected'], true)) {
            return 0;
        }
        $duration = $this->relationLoaded('ride')
            ? $this->ride?->duration_minutes
            : ($this->ride_id ? Ride::whereKey($this->ride_id)->value('duration_minutes') : null);

        return $duration && (int) $duration > 0 ? (int) $duration : 15;
    }

    public function getEstimatedTotalMinutesAttribute(): int
    {
        if (in_array($this->status, ['delivered', 'cancelled', 'rejected'], true)) {
            return 0;
        }
        return $this->remaining_prep_minutes + $this->estimated_delivery_minutes;
    }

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
