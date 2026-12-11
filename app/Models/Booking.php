<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Booking extends Model
{
    use HasFactory;

    protected $fillable = [
        'booking_id',
        'user_id',
        'vehicle_id',
        'name',
        'email',
        'phone',
        'rent_type',
        'with_driver',
        'start_time',
        'end_time',
        'pickup_location',
        'dropoff_location',
        'subtotal',
        'discount',
        'tax',
        'total_amount',
        'security_deposit_amount',
        'security_deposit_status',
        'security_deposit_collected_at',
        'security_deposit_resolved_at',
        'security_deposit_note',
        'notes',
        'status',
        'cancel_reason',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($booking) {
            $lastBooking = Booking::orderBy('id', 'desc')->first();
            $nextNumber = $lastBooking ? $lastBooking->id + 1 : 1;
            $padded = str_pad($nextNumber, 6, '0', STR_PAD_LEFT);
            $booking->booking_id = 'BK-' . $padded;
        });
    }

    protected $casts = [
        'security_deposit_amount' => 'decimal:2',
        'security_deposit_collected_at' => 'datetime',
        'security_deposit_resolved_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    /**
     * A booking can accumulate multiple transaction attempts (e.g. the
     * customer's app calls createTransaction more than once, or a failed
     * attempt is followed by a successful one) -- the data confirms this
     * actually happens, so this is hasMany, not hasOne.
     */
    public function transactions()
    {
        return $this->hasMany(Transaction::class, 'booking_id');
    }
}
