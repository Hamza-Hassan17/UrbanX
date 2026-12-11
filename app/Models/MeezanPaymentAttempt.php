<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MeezanPaymentAttempt extends Model
{
    protected $fillable = [
        'user_id', 'purpose', 'payable_type', 'payable_id', 'merchant_order_number',
        'gateway_order_id', 'form_url', 'amount_minor', 'currency', 'status',
        'gateway_error_code', 'gateway_error_message', 'verified_at', 'gateway_response',
    ];

    protected $casts = [
        'amount_minor' => 'integer',
        'verified_at' => 'datetime',
        'gateway_response' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
