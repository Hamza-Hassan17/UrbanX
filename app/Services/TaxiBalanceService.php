<?php

namespace App\Services;

use App\Models\RestaurantOrder;
use App\Models\Ride;
use App\Models\RiderCashLedger;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Batch 2 Part 5 -- taxi driver outstanding balance. Reuses the Batch 1
 * Part 8 rider_cash_ledgers table (entry_type='owed', see the migration)
 * rather than a separate ledger system -- RiderCashService::
 * currentBalance()/recordSettlement() are already entry-type-agnostic
 * (a plain running total by rider_id), so only the "driver now owes
 * commission+SST on a cash fare" write and the taxi-specific limit are
 * new here. OfferDispatchService::findNextEligibleDriver references this
 * class by name (guarded with class_exists() until this file existed).
 */
class TaxiBalanceService
{
    public static function currentBalance(int $driverId): float
    {
        return RiderCashService::currentBalance($driverId);
    }

    /**
     * Split the driver's or delivery rider's current unpaid balance into
     * SST, Commission, and Total Owed portions by walking ledger debits
     * in FIFO order against total settled payments, reading each ride's
     * or food order's fare_breakdown snapshot.
     *
     * @return array{sst_owed: float, commission_owed: float, delivery_sst_owed: float, total_owed: float}
     */
    public static function owedBreakdown(int $driverId): array
    {
        $totalOwed = round(max(0.0, self::currentBalance($driverId)), 2);
        if ($totalOwed <= 0) {
            return [
                'sst_owed' => 0.0,
                'commission_owed' => 0.0,
                'delivery_sst_owed' => 0.0,
                'total_owed' => 0.0,
            ];
        }

        $remainingSettled = (float) RiderCashLedger::where('rider_id', $driverId)
            ->where('entry_type', 'settled')
            ->sum('amount');

        $debits = RiderCashLedger::where('rider_id', $driverId)
            ->whereIn('entry_type', ['owed', 'collected'])
            ->orderBy('id')
            ->get(['id', 'entry_type', 'amount', 'reference_type', 'reference_id']);

        $rideIds = $debits
            ->where('reference_type', Ride::class)
            ->pluck('reference_id')
            ->filter()
            ->unique()
            ->values();

        $orderIds = $debits
            ->where('reference_type', RestaurantOrder::class)
            ->pluck('reference_id')
            ->filter()
            ->unique()
            ->values();

        $ridesById = $rideIds->isNotEmpty()
            ? Ride::whereIn('id', $rideIds)->get(['id', 'fare_breakdown'])->keyBy('id')
            : collect();

        $ordersById = $orderIds->isNotEmpty()
            ? RestaurantOrder::whereIn('id', $orderIds)->get(['id', 'fare_breakdown'])->keyBy('id')
            : collect();

        $sstOwed = 0.0;
        $deliverySstOwed = 0.0;
        $commissionOwed = 0.0;
        $otherOwed = 0.0;

        foreach ($debits as $entry) {
            $amount = (float) $entry->amount;
            if ($amount <= 0) {
                continue;
            }

            if ($remainingSettled >= $amount) {
                $remainingSettled -= $amount;
                continue;
            }

            $unpaid = $amount - $remainingSettled;
            $unpaidRatio = $unpaid / $amount;
            $remainingSettled = 0.0;

            if ($entry->reference_type === Ride::class && $entry->reference_id) {
                $fb = $ridesById->get($entry->reference_id)?->fare_breakdown ?? [];
                $rideSst = (float) ($fb['customer_sst'] ?? 0) + (float) ($fb['sst_amount'] ?? 0);
                $rideComm = (float) ($fb['customer_platform_fee'] ?? 0) + (float) ($fb['commission_amount'] ?? 0);
                $fbTotal = $rideSst + $rideComm;

                if ($entry->entry_type === 'owed' && $fbTotal > 0) {
                    $sstOwed += $unpaid * ($rideSst / $fbTotal);
                    $commissionOwed += $unpaid * ($rideComm / $fbTotal);
                    continue;
                } elseif ($entry->entry_type === 'collected' && $rideSst > 0) {
                    $partSst = min($unpaid, $rideSst * $unpaidRatio);
                    $sstOwed += $partSst;
                    $deliverySstOwed += $partSst;
                    $otherOwed += max(0.0, $unpaid - $partSst);
                    continue;
                }
            } elseif ($entry->reference_type === RestaurantOrder::class && $entry->reference_id) {
                $fb = $ordersById->get($entry->reference_id)?->fare_breakdown ?? [];
                $orderSst = (float) ($fb['sst_amount'] ?? 0)
                    + (float) ($fb['delivery_sst'] ?? 0)
                    + (float) ($fb['restaurant_sst_amount'] ?? 0);

                if ($orderSst > 0) {
                    $partSst = min($unpaid, $orderSst * $unpaidRatio);
                    $sstOwed += $partSst;
                    $deliverySstOwed += $partSst;
                    $otherOwed += max(0.0, $unpaid - $partSst);
                    continue;
                }
            }

            $otherOwed += $unpaid;
        }

        $sstOwed = round(min($sstOwed, $totalOwed), 2);
        $deliverySstOwed = round(min($deliverySstOwed, $totalOwed), 2);
        $commissionOwed = round($commissionOwed, 2);
        $splitSum = round($sstOwed + $commissionOwed, 2);

        if ($splitSum > $totalOwed && $splitSum > 0) {
            $scale = $totalOwed / $splitSum;
            $sstOwed = round($sstOwed * $scale, 2);
            $commissionOwed = round(max(0.0, $totalOwed - $sstOwed), 2);
        } elseif ($otherOwed <= 0.001 && $splitSum > 0 && abs($totalOwed - $splitSum) <= 0.05) {
            // Reconcile tiny rounding differences so sst_owed + commission_owed === total_owed.
            $commissionOwed = round(max(0.0, $totalOwed - $sstOwed), 2);
        }

        return [
            'sst_owed' => $sstOwed,
            'commission_owed' => $commissionOwed,
            'delivery_sst_owed' => $deliverySstOwed,
            'total_owed' => $totalOwed,
        ];
    }

    /**
     * Called once, when a cash-paid taxi ride completes. $commissionPlusSst
     * comes straight from that ride's fare_breakdown snapshot (commission_
     * amount + sst_amount) -- never recalculated from current rates, same
     * "the snapshot is the only source of truth for a finished job"
     * principle every other part of this app follows.
     */
    public static function recordOwed(int $driverId, float $commissionPlusSst, string $referenceType, int $referenceId): RiderCashLedger
    {
        return DB::transaction(function () use ($driverId, $commissionPlusSst, $referenceType, $referenceId) {
            $driver = User::lockForUpdate()->find($driverId);
            $balance = RiderCashService::currentBalance($driverId, true);
            $entry = RiderCashLedger::create([
                'rider_id' => $driverId,
                'entry_type' => 'owed',
                'amount' => $commissionPlusSst,
                'balance_after' => round($balance + $commissionPlusSst, 2),
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
            ]);

            $limit = DispatchSettingsService::taxiOutstandingLimit();
            if ($driver && $balance < $limit && (float) $entry->balance_after >= $limit) {
                DB::afterCommit(function () use ($driver) {
                    try {
                        self::sendPaymentReminder($driver);
                    } catch (\Throwable $e) {
                        Log::error('Driver balance reminder failed', ['driver_id' => $driver->id, 'error' => $e->getMessage()]);
                    }
                });
            }

            return $entry;
        });
    }

    public static function sendPaymentReminder(User $driver): bool
    {
        $balance = self::currentBalance($driver->id);
        $limit = DispatchSettingsService::taxiOutstandingLimit();
        if ($balance < $limit) {
            return false;
        }

        app('notificationService')->notifyUsers(
            [$driver],
            'New ride offers paused',
            'Your outstanding balance is PKR ' . number_format($balance, 2)
                . '. To receive new ride offers, bring your balance below PKR ' . number_format($limit, 2)
                . '. Open Wallet to review your balance.'
        );

        return true;
    }

    public static function isOverLimit(int $driverId): bool
    {
        return self::currentBalance($driverId) >= DispatchSettingsService::taxiOutstandingLimit();
    }

    /**
     * Most recent Tuesday 12:00 PM (Asia/Karachi) cutoff at or before $now.
     * Drivers who have unpaid dues accrued before this cutoff and haven't
     * cleared them are placed on temporary payment hold unless admin has
     * extended their deadline or manually unfrozen them for this cycle.
     */
    public static function latestWeeklyCutoff(?Carbon $now = null): Carbon
    {
        $nowKarachi = ($now ? $now->copy() : now())->timezone('Asia/Karachi');
        $tuesdayNoon = $nowKarachi->copy()->startOfWeek(Carbon::MONDAY)->addDay()->setTime(12, 0, 0);

        if ($nowKarachi->lt($tuesdayNoon)) {
            $tuesdayNoon->subWeek();
        }

        return $tuesdayNoon;
    }

    /**
     * Next upcoming Tuesday 12:00 PM (Asia/Karachi) deadline.
     */
    public static function nextWeeklyCutoff(?Carbon $now = null): Carbon
    {
        return self::latestWeeklyCutoff($now)->copy()->addWeek();
    }

    /**
     * Compute the full weekly payment-hold status for a taxi driver.
     *
     * @return array{
     *   is_on_hold: bool,
     *   status: string,
     *   message: ?string,
     *   amount_due: float,
     *   overdue_amount: float,
     *   deadline_at: string,
     *   next_deadline_at: string,
     *   extended_until: ?string,
     *   waived_for_cycle: bool,
     *   note: ?string
     * }
     */
    public static function paymentHoldStatus(User|int $driverOrId, ?Carbon $now = null): array
    {
        $driver = $driverOrId instanceof User ? $driverOrId : User::find($driverOrId);
        $nowKarachi = ($now ? $now->copy() : now())->timezone('Asia/Karachi');
        $cutoff = self::latestWeeklyCutoff($nowKarachi);
        $nextCutoff = $cutoff->copy()->addWeek();

        if (!$driver) {
            return [
                'is_on_hold' => false,
                'status' => 'clear',
                'message' => null,
                'amount_due' => 0.0,
                'overdue_amount' => 0.0,
                'deadline_at' => $cutoff->toIso8601String(),
                'next_deadline_at' => $nextCutoff->toIso8601String(),
                'extended_until' => null,
                'waived_for_cycle' => false,
                'note' => null,
            ];
        }

        $currentBalance = round(max(0.0, self::currentBalance($driver->id)), 2);
        $cutoffUtc = $cutoff->copy()->timezone(config('app.timezone', 'UTC'));

        // Overdue dues = debits created before the Tuesday 12:00 PM cutoff
        // minus all settlements recorded up to now (capped at currentBalance).
        $debitsBeforeCutoff = (float) RiderCashLedger::where('rider_id', $driver->id)
            ->whereIn('entry_type', ['owed', 'collected'])
            ->where('created_at', '<=', $cutoffUtc)
            ->sum('amount');

        $totalSettled = (float) RiderCashLedger::where('rider_id', $driver->id)
            ->where('entry_type', 'settled')
            ->sum('amount');

        $overdueAmount = round(min($currentBalance, max(0.0, $debitsBeforeCutoff - $totalSettled)), 2);

        $extendedUntil = $driver->payment_hold_extended_until
            ? $driver->payment_hold_extended_until->copy()->timezone('Asia/Karachi')
            : null;
        $isExtended = $extendedUntil !== null && $extendedUntil->gt($nowKarachi);

        $waivedCutoff = $driver->payment_hold_waived_cutoff_at
            ? $driver->payment_hold_waived_cutoff_at->copy()->timezone('Asia/Karachi')
            : null;
        $waivedForCycle = $waivedCutoff !== null && $waivedCutoff->gte($cutoff);

        $isOnHold = $overdueAmount > 0 && !$isExtended && !$waivedForCycle;

        if ($currentBalance <= 0) {
            $status = 'clear';
        } elseif ($isOnHold) {
            $status = 'on_hold';
        } elseif ($overdueAmount > 0 && $isExtended) {
            $status = 'extended';
        } elseif ($overdueAmount > 0 && $waivedForCycle) {
            $status = 'unfrozen';
        } else {
            $status = 'active';
        }

        return [
            'is_on_hold' => $isOnHold,
            'status' => $status,
            'message' => $isOnHold ? 'Clear your dues/payment' : null,
            'amount_due' => $currentBalance,
            'overdue_amount' => $overdueAmount,
            'deadline_at' => $cutoff->toIso8601String(),
            'next_deadline_at' => $nextCutoff->toIso8601String(),
            'extended_until' => $isExtended ? $extendedUntil->toIso8601String() : null,
            'waived_for_cycle' => $waivedForCycle,
            'note' => $driver->payment_hold_note,
        ];
    }

    public static function isPaymentHoldActive(User|int $driverOrId, ?Carbon $now = null): bool
    {
        return self::paymentHoldStatus($driverOrId, $now)['is_on_hold'];
    }
}
