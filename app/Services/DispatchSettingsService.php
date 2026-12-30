<?php

namespace App\Services;

use App\Models\SystemSetting;

/**
 * Batch 2 Part 1 -- Dispatch settings (offer timeout, re-offer, stale
 * thresholds, taxi outstanding limit). Same single-settings-row pattern
 * as FareBreakdownService's getters.
 */
class DispatchSettingsService
{
    public static function offerAcceptanceTimeoutSeconds(): int
    {
        return (int) (SystemSetting::first()?->offer_acceptance_timeout_seconds ?? 30);
    }

    public static function maxReofferAttempts(): int
    {
        return (int) (SystemSetting::first()?->max_reoffer_attempts ?? 5);
    }

    public static function staleUnassignedMinutes(): int
    {
        return (int) (SystemSetting::first()?->stale_unassigned_minutes ?? 5);
    }

    public static function staleRestaurantAcceptMinutes(): int
    {
        return (int) (SystemSetting::first()?->stale_restaurant_accept_minutes ?? 5);
    }

    public static function staleReadyForPickupMinutes(): int
    {
        return (int) (SystemSetting::first()?->stale_ready_for_pickup_minutes ?? 10);
    }

    /**
     * Batch 3 Part 4 -- drivers using the online toggle are switched
     * offline after this many minutes without a location update.
     */
    public static function autoOfflineMinutes(): int
    {
        return (int) (SystemSetting::first()?->auto_offline_minutes ?? 10);
    }

    /**
     * Batch 3 Part 6 -- "No-driver handling". SWITCHED OFF (default) until
     * the client confirms. Off = current behaviour: a job nobody takes
     * stays 'requested' and only raises a stale alert.
     */
    public static function noDriverHandlingEnabled(): bool
    {
        return (bool) (SystemSetting::first()?->no_driver_handling ?? false);
    }

    /**
     * The taxi vehicle type that receives parcel jobs (Driver app). Null
     * until an admin picks one in Pricing & Fees -- parcels then keep the
     * old behaviour (delivery riders) so booking never breaks.
     */
    public static function parcelVehicleTypeId(): ?int
    {
        $id = SystemSetting::first()?->parcel_vehicle_type_id;
        if (!$id) {
            return null;
        }

        $isTaxiType = \App\Models\VehicleType::whereKey($id)
            ->where('is_active', 'active')
            ->exists();

        return $isTaxiType ? (int) $id : null;
    }

    public static function taxiOutstandingLimit(): float
    {
        return (float) (SystemSetting::first()?->taxi_outstanding_limit ?? 5000.00);
    }

    public static function offlineSettlementEnabled(): bool
    {
        $setting = SystemSetting::first();
        if (!$setting || $setting->offline_settlement_enabled === null) {
            return true;
        }

        return (bool) $setting->offline_settlement_enabled;
    }

    /**
     * Single switch for every driver-verification gate in the app --
     * flip this one line to `true` to re-enable all of them at once:
     *   - Customer\RideController::notifyNearbyDrivers() (taxi push)
     *   - Driver\RideController::notifyNearbyDrivers() (parcel/delivery push)
     *   - Driver\RideController::getLatestRides() (poll)
     *   - Driver\RideController::acceptRide() (direct accept)
     *   - DriverDetailsController::updateDriverStatus() (go-online)
     *   - OfferDispatchService::findNextEligibleDriver() (Batch 2 Part 2
     *     automatic re-offer -- added alongside this switch, not a
     *     separate TEMP comment, so it can never drift out of sync with
     *     the other five)
     *
     * Disabled since 2026-09-19 (see the TEMP comments at each site
     * above) to isolate a mobile-testing issue. DO NOT ship to
     * production with this still false -- unverified drivers/riders
     * must not be reachable by customers or offered jobs, per the KYC
     * requirement. See docs/mobile-handoff-batch2.md's deploy steps for
     * the exact pre-launch checklist.
     */
    public static function driverVerificationEnabled(): bool
    {
        return false;
    }

    /**
     * Review follow-up -- default true (on), so accept-ride keeps
     * accepting a direct tap with no prior poll (e.g. straight from a
     * push notification), same as it always has. Switch off once
     * updated app builds -- which actually poll and see the pending
     * offer -- are rolled out; see the migration's own comment.
     */
    public static function allowLegacyDirectAccept(): bool
    {
        return (bool) (SystemSetting::first()?->allow_legacy_direct_accept ?? true);
    }
}
