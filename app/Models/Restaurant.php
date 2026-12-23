<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Restaurant extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'restaurant_category_id',
        'name',
        'description',
        'logo',
        'cover_image',
        'address',
        'latitude',
        'longitude',
        'weekly_schedule',
        'special_opening_hours',
        'is_open',
        'is_active',
        'auto_accept_orders',
        'is_approved',
        'minimum_order_amount',
        'commission_percent',
        'sst_percent',
        'tax_percent',
    ];

    protected $casts = [
        'auto_accept_orders' => 'boolean',
        'minimum_order_amount' => 'decimal:2',
        'commission_percent' => 'decimal:2',
        'sst_percent' => 'decimal:2',
        'tax_percent' => 'decimal:2',
    ];

    /**
     * Customer-facing shortfall message if $foodSubtotal is below this
     * restaurant's minimum order, else null. Food subtotal only -- before
     * delivery fee and discounts.
     */
    public function minimumOrderShortfallMessage(float $foodSubtotal): ?string
    {
        $minimum = $this->minimum_order_amount !== null ? (float) $this->minimum_order_amount : null;
        if ($minimum === null || $minimum <= 0 || $foodSubtotal >= $minimum) {
            return null;
        }

        $shortfall = $minimum - $foodSubtotal;

        return 'Add Rs ' . number_format(ceil($shortfall)) . ' more to reach the minimum order of Rs ' . number_format($minimum) . '.';
    }

    public function category()
    {
        return $this->belongsTo(RestaurantCategory::class, 'restaurant_category_id');
    }

    /**
     * Batch 2 Part 4 -- the submitted-documents row (overwritten each
     * submit/review cycle, not a history table -- see the migration).
     */
    public function verification()
    {
        return $this->hasOne(RestaurantVerification::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function orders()
    {
        return $this->hasMany(RestaurantOrder::class, 'restaurant_id');
    }

    public function menus()
    {
        return $this->hasMany(RestaurantMenu::class, 'restaurant_id');
    }

    public function items()
    {
        return $this->hasMany(RestaurantItem::class, 'restaurant_id');
    }

    public function reviews()
    {
        return $this->hasMany(RestaurantReview::class, 'restaurant_id');
    }
}
