<?php

namespace App\Services;

use App\Models\RiderCashLedger;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Batch 1 Part 8 -- cash-in-hand tracking. All writes go through here so
 * balance_after is always computed from the rider's actual last balance,
 * never passed in by a caller.
 */
class RiderCashService
{
    public const TEST_ADJUSTMENT = 'test_balance_adjustment';

    public static function currentBalance(int $riderId, bool $forUpdate = false): float
    {
        $last = RiderCashLedger::where('rider_id', $riderId)->latest('id')
            ->when($forUpdate, fn ($query) => $query->lockForUpdate())->first();
        return $last ? (float) $last->balance_after : 0.0;
    }

    public static function recordCollected(int $riderId, float $amount, ?string $referenceType = null, ?int $referenceId = null): RiderCashLedger
    {
        return self::recordChange($riderId, $amount, [
            'rider_id' => $riderId,
            'entry_type' => 'collected',
            'amount' => $amount,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
        ]);
    }

    public static function recordSettlement(int $riderId, float $amount, string $method, ?string $note, int $recordedBy): RiderCashLedger
    {
        return self::recordChange($riderId, -$amount, [
            'rider_id' => $riderId,
            'entry_type' => 'settled',
            'amount' => $amount,
            'method' => $method,
            'note' => $note,
            'recorded_by' => $recordedBy,
        ]);
    }

    public static function clearTestBalance(int $riderId, float $expectedBalance, string $reason, int $recordedBy): bool
    {
        return DB::transaction(function () use ($riderId, $expectedBalance, $reason, $recordedBy) {
            User::role('driver')->lockForUpdate()->findOrFail($riderId);
            $balance = self::currentBalance($riderId, true);
            if ($balance <= 0 || $balance !== $expectedBalance) {
                return false;
            }

            RiderCashLedger::create([
                'rider_id' => $riderId,
                'entry_type' => 'settled',
                'amount' => $balance,
                'balance_after' => 0,
                'method' => self::TEST_ADJUSTMENT,
                'note' => $reason,
                'recorded_by' => $recordedBy,
            ]);

            return true;
        });
    }

    private static function recordChange(int $riderId, float $change, array $attributes): RiderCashLedger
    {
        return DB::transaction(function () use ($riderId, $change, $attributes) {
            User::lockForUpdate()->findOrFail($riderId);

            return RiderCashLedger::create($attributes + [
                'balance_after' => round(self::currentBalance($riderId, true) + $change, 2),
            ]);
        });
    }

    public static function isOverLimit(int $riderId): bool
    {
        return self::currentBalance($riderId) >= FareBreakdownService::riderCashLimit();
    }
}
