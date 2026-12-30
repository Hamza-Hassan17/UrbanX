<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SettlementRequest extends Model
{
    public const METHODS = [
        'bank_transfer' => 'Bank Transfer',
        'easypaisa' => 'Easypaisa',
        'jazzcash' => 'JazzCash',
        'office_cash' => 'Office Cash',
    ];

    protected $fillable = [
        'user_id',
        'scope',
        'amount',
        'method',
        'reference_number',
        'receipt_image',
        'note',
        'status',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'reviewed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function getReceiptUrlAttribute(): ?string
    {
        return $this->receipt_image ? url('storage/' . $this->receipt_image) : null;
    }
}
