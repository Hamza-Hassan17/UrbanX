<?php

namespace App\Services;

use App\Models\SystemSetting;

/**
 * Splits a ride's gross fare into platform commission, SST (sales tax),
 * and the driver's net income, per the accounting breakdown:
 *
 *   Commission              = Gross x commission%
 *   SST on Commission       = Commission x sst commission%
 *   Remaining               = Gross - Commission - SST on Commission
 *   Driver's Income         = Remaining / (1 + sst ride fare%)  -- Remaining is
 *                             treated as tax-inclusive, so this backs the SST
 *                             on ride fare out of it
 *   SST on Ride Fare        = Remaining - Driver's Income
 */
class FareBreakdownService
{
    public static function commissionPercent(): float
    {
        return (float) (SystemSetting::first()?->driver_commission_percent ?? 7.63);
    }

    public static function sstCommissionPercent(): float
    {
        return (float) (SystemSetting::first()?->sst_percent ?? 5.00);
    }

    public static function sstRideFarePercent(): float
    {
        return (float) (SystemSetting::first()?->sst_ride_fare_percent ?? 5.00);
    }

    /**
     * Review follow-up -- 'inclusive' (default, current behaviour) treats
     * the driver/rider's remaining share as tax-inclusive and backs the
     * SST out of it (divide by 1+rate). 'exclusive' adds the SST on top
     * of the share instead, as its own straight percentage deduction.
     * Not yet confirmed with the client which one is correct -- kept
     * switchable here rather than hardcoded.
     */
    public static function sstRideFareMethod(): string
    {
        return (string) (SystemSetting::first()?->sst_ride_fare_method ?? 'inclusive');
    }

    public static function restaurantCommissionPercent(): float
    {
        return (float) (SystemSetting::first()?->restaurant_commission_percent ?? 15.00);
    }

    /**
     * Platform's flat PKR cut of a delivery fee (the delivery-rider
     * equivalent of commissionPercent(), which is taxi-ride-fare specific
     * and percent-based). This one is a fixed amount, not a rate.
     */
    public static function platformShareAmount(): float
    {
        return (float) (SystemSetting::first()?->platform_share_amount ?? 50.00);
    }

    public static function riderCashLimit(): float
    {
        return (float) (SystemSetting::first()?->rider_cash_limit ?? 5000.00);
    }

    public static function foodDeliveryFeeSettings(): array
    {
        $settings = SystemSetting::first();
        return [
            'first_km_fee' => (float) ($settings?->food_first_km_fee ?? 150.00),
            'per_km_fee' => (float) ($settings?->food_per_km_fee ?? 45.00),
            'max_distance_km' => (int) ($settings?->food_max_distance_km ?? 4),
            // How far from the customer's location restaurants are shown & food may be delivered (0 = no limit).
            'max_delivery_km' => (int) ($settings?->food_max_delivery_km ?? 4),
        ];
    }

    public static function parcelDeliveryFeeSettings(): array
    {
        $settings = SystemSetting::first();
        return [
            'first_km_fee' => (float) ($settings?->parcel_first_km_fee ?? 150.00),
            'per_km_fee' => (float) ($settings?->parcel_per_km_fee ?? 45.00),
            'max_distance_km' => (int) ($settings?->parcel_max_distance_km ?? 4),
        ];
    }

    /**
     * $commissionPercent lets callers swap in a different percent rate for
     * delivery riders instead of the taxi-specific commissionPercent().
     * $commissionAmount instead takes platformShareAmount() as a flat PKR
     * cut rather than a rate. Either way, the rest of the breakdown (SST on
     * commission, SST on remaining income) is identical math, per the
     * brief's shared SST rate. $commissionAmount is capped at $grossFare so
     * a flat fee never exceeds a very small delivery fee.
     */
    public static function calculate(float $grossFare, ?float $commissionPercent = null, ?float $commissionAmount = null, ?array $rates = null): array
    {
        $sstCommissionRate = ($rates['sst_commission'] ?? self::sstCommissionPercent()) / 100;
        $sstRideFareRate = ($rates['sst_fare'] ?? self::sstRideFarePercent()) / 100;

        if ($commissionAmount !== null) {
            $commission = round(min($commissionAmount, $grossFare), 2);
        } else {
            $commissionRate = ($commissionPercent ?? self::commissionPercent()) / 100;
            $commission = round($grossFare * $commissionRate, 2);
        }
        $sstOnCommission = round($commission * $sstCommissionRate, 2);
        $remaining = round($grossFare - $commission - $sstOnCommission, 2);

        $sstMethod = $rates['sst_method'] ?? self::sstRideFareMethod();
        if ($sstMethod === 'exclusive') {
            // SST added on top of the share, as its own deduction.
            $sstOnRideFare = round($remaining * $sstRideFareRate, 2);
            $driverIncome = round($remaining - $sstOnRideFare, 2);
        } else {
            // 'inclusive' (default) -- remaining is treated as
            // tax-inclusive, so SST is backed out of it.
            $driverIncome = round($remaining / (1 + $sstRideFareRate), 2);
            $sstOnRideFare = round($remaining - $driverIncome, 2);
        }

        return [
            'gross_fare' => $grossFare,
            'commission' => $commission,
            'sst_on_commission' => $sstOnCommission,
            'remaining' => $remaining,
            'driver_income' => $driverIncome,
            'sst_on_ride_fare' => $sstOnRideFare,
            'sst_method' => $sstMethod,
            'income_percent' => $grossFare > 0 ? round($driverIncome / $grossFare * 100, 2) : 0,
        ];
    }

    /**
     * Distance is always charged rounded UP to the next whole km (3.4 km
     * bills as 4 km) -- see Pricing & Fees.
     */
    public static function roundUpToKm(float $distanceKm): int
    {
        return (int) ceil($distanceKm);
    }

    /**
     * Batch 1 Part 2 snapshot for a restaurant_orders row -- called once,
     * at order creation, and stored on fare_breakdown so later rate
     * changes never alter this order's history. Commission is always on
     * the full food price (subtotal), before any discount, per the brief.
     * The delivery leg (platform share / rider net) is split out
     * separately from the food leg (restaurant payable), since they're
     * paid to two different parties.
     */
    public static function foodDeliveryCustomerCharges(float $deliveryFee): array
    {
        $split = self::calculate(max(0, $deliveryFee), null, self::platformShareAmount());

        return [
            'delivery_platform_share' => $deliveryFee > 0 ? $split['commission'] : 0.0,
            'delivery_sst' => $split['sst_on_commission'],
        ];
    }

    public static function foodRiderEarnings(float $deliveryFee, array $rates): array
    {
        $split = self::calculate($deliveryFee, 0, null, [
            'sst_commission' => 0,
            'sst_fare' => $rates['sst_rate'],
            'sst_method' => $rates['sst_method'],
        ]);

        return [
            'rider_gross' => $deliveryFee,
            'sst_amount' => $split['sst_on_ride_fare'],
            'rider_net' => $split['driver_income'],
        ];
    }

    public static function buildOrderSnapshot(array $input): array
    {
        $subtotal = (float) $input['subtotal'];
        $discount = (float) ($input['discount'] ?? 0);
        $fundedBy = $input['discount_funded_by'] ?? null; // 'platform' | 'restaurant' | null
        $deliveryFee = (float) ($input['delivery_fee'] ?? 0);

        // Per-restaurant rates (admin restaurant page). Empty commission
        // falls back to the Pricing & Fees default; empty SST / tax = 0.
        // SST is on the commission, tax is on the food subtotal; both are
        // deducted from what the restaurant is paid.
        $restaurant = $input['restaurant'] ?? null;
        $commissionRate = $restaurant?->commission_percent !== null && $restaurant?->commission_percent !== ''
            ? (float) $restaurant->commission_percent
            : self::restaurantCommissionPercent();
        $restaurantSstRate = (float) ($restaurant?->sst_percent ?? 0);
        $restaurantTaxRate = (float) ($restaurant?->tax_percent ?? 0);

        $commissionAmount = round($subtotal * $commissionRate / 100, 2);
        $restaurantSstAmount = round($commissionAmount * $restaurantSstRate / 100, 2);
        $restaurantTaxAmount = round($subtotal * $restaurantTaxRate / 100, 2);
        $restaurantFundedDiscount = $fundedBy === 'restaurant' ? $discount : 0;
        $restaurantPayable = round($subtotal - $commissionAmount - $restaurantSstAmount - $restaurantTaxAmount - $restaurantFundedDiscount, 2);

        $charges = self::foodDeliveryCustomerCharges($deliveryFee);
        $platformFee = round((float) ($input['platform_fee'] ?? 0) + array_sum($charges), 2);
        $riderTaxRates = ['sst_rate' => self::sstRideFarePercent(), 'sst_method' => self::sstRideFareMethod()];

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'discount_funded_by' => $fundedBy,
            'distance_actual_km' => $input['distance_actual_km'] ?? null,
            'distance_charged_km' => $input['distance_charged_km'] ?? null,
            'delivery_fee' => $deliveryFee,
            'platform_fee' => $platformFee,
            'delivery_charges_paid_by' => 'customer',
            'delivery_fare_sst_paid_by' => 'rider',
            ...$charges,
            'small_order_fee' => (float) ($input['small_order_fee'] ?? 0),
            'tip_amount' => (float) ($input['tip_amount'] ?? 0),
            'total_payable_by_customer' => round($subtotal - $discount + $deliveryFee + $platformFee + (float) ($input['tax'] ?? 0) + (float) ($input['small_order_fee'] ?? 0) + (float) ($input['tip_amount'] ?? 0), 2),
            'commission_rate' => $commissionRate,
            'commission_amount' => $commissionAmount,
            'restaurant_sst_rate' => $restaurantSstRate,
            'restaurant_sst_amount' => $restaurantSstAmount,
            'restaurant_tax_rate' => $restaurantTaxRate,
            'restaurant_tax_amount' => $restaurantTaxAmount,
            'restaurant_payable' => $restaurantPayable,
            'platform_share_flat_pkr' => self::platformShareAmount(),
            'platform_share_amount' => $charges['delivery_platform_share'],
            ...$riderTaxRates,
            ...self::foodRiderEarnings($deliveryFee, $riderTaxRates),
            'calculated_at' => now()->toDateTimeString(),
        ];
    }

    /** Taxi rates and charge policy are saved with the booking. */
    public static function taxiFare(float $baseFare, ?array $rates = null, bool $driverPays = true): array
    {
        $rates ??= [
            'commission' => self::commissionPercent(),
            'sst_commission' => self::sstCommissionPercent(),
            'sst_fare' => self::sstRideFarePercent(),
            'sst_method' => self::sstRideFareMethod(),
        ];
        $split = self::calculate($baseFare, $rates['commission'], null, $rates);
        $sst = round($split['sst_on_commission'] + $split['sst_on_ride_fare'], 2);

        return [
            'taxi_charge_rates' => $rates,
            'taxi_charges_paid_by' => $driverPays ? 'driver' : 'customer',
            'subtotal' => $baseFare,
            'rider_gross' => $baseFare,
            'rider_net' => $driverPays ? $split['driver_income'] : $baseFare,
            'commission_amount' => $driverPays ? $split['commission'] : 0.0,
            'sst_amount' => $driverPays ? $sst : 0.0,
            'sst_on_commission' => $driverPays ? $split['sst_on_commission'] : 0.0,
            'sst_on_ride_fare' => $driverPays ? $split['sst_on_ride_fare'] : 0.0,
            'customer_platform_fee' => $driverPays ? 0.0 : $split['commission'],
            'customer_sst' => $driverPays ? 0.0 : $sst,
            'customer_sst_on_commission' => $driverPays ? 0.0 : $split['sst_on_commission'],
            'customer_sst_on_fare' => $driverPays ? 0.0 : $split['sst_on_ride_fare'],
            'total_payable_by_customer' => $driverPays ? $baseFare : round($baseFare + $split['commission'] + $sst, 2),
        ];
    }

    public static function buildRideSnapshot(array $input): array
    {
        $subtotal = (float) $input['subtotal'];
        $isDelivery = (bool) ($input['is_delivery'] ?? false);
        $breakdown = $isDelivery
            ? self::calculate($subtotal, null, self::platformShareAmount())
            : self::calculate($subtotal, self::commissionPercent());

        $customerPaysDeliveryCharges = $isDelivery && ($input['delivery_charges_paid_by'] ?? null) === 'customer';

        return [
            'subtotal' => $subtotal,
            'distance_actual_km' => $input['distance_actual_km'] ?? null,
            'distance_charged_km' => $input['distance_charged_km'] ?? null,
            'total_payable_by_customer' => $subtotal,
            'commission_rate' => $isDelivery ? null : self::commissionPercent(),
            'commission_flat_pkr' => $isDelivery ? self::platformShareAmount() : null,
            'commission_amount' => $customerPaysDeliveryCharges ? 0.0 : $breakdown['commission'],
            'rider_gross' => $subtotal,
            'sst_rate' => self::sstRideFarePercent(),
            'sst_method' => $breakdown['sst_method'],
            'sst_amount' => $customerPaysDeliveryCharges ? 0.0 : round($breakdown['sst_on_commission'] + $breakdown['sst_on_ride_fare'], 2),
            'rider_net' => $customerPaysDeliveryCharges ? $subtotal : $breakdown['driver_income'],
            'calculated_at' => now()->toDateTimeString(),
        ];
    }
}
