<?php

namespace App\Http\Controllers\API\Frontend;

use App\Http\Controllers\Controller;
use App\Models\DriverVehicle;
use App\Models\SettlementRequest;
use App\Models\User;
use App\Models\VehicleType;
use App\Services\DispatchSettingsService;
use App\Services\RiderCashService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class SettlementRequestController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        if (!$user->hasAnyRole(['driver', 'rider'])) {
            return response()->json([
                'message' => 'Only drivers and delivery riders can access settlement requests.',
            ], Response::HTTP_FORBIDDEN);
        }

        $currentBalance = round((float) RiderCashService::currentBalance((int) $user->id), 2);
        $pendingTotal = round((float) SettlementRequest::where('user_id', $user->id)
            ->where('status', 'pending')
            ->sum('amount'), 2);

        $requests = SettlementRequest::where('user_id', $user->id)
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (SettlementRequest $item) => $this->serializeRequest($item))
            ->values();

        $offlineEnabled = DispatchSettingsService::offlineSettlementEnabled();

        return response()->json([
            'offline_settlement_enabled' => $offlineEnabled,
            'offline_settlement_locked' => !$offlineEnabled,
            'current_balance' => $currentBalance,
            'pending_total' => $pendingTotal,
            'methods' => SettlementRequest::METHODS,
            'requests' => $requests,
        ], Response::HTTP_OK);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        if (!$user->hasAnyRole(['driver', 'rider'])) {
            return response()->json([
                'message' => 'Only drivers and delivery riders can submit settlement requests.',
            ], Response::HTTP_FORBIDDEN);
        }

        if (!DispatchSettingsService::offlineSettlementEnabled()) {
            return response()->json([
                'message' => 'Offline settlement is temporarily disabled by admin.',
                'offline_settlement_enabled' => false,
                'offline_settlement_locked' => true,
            ], Response::HTTP_FORBIDDEN);
        }

        $validator = Validator::make($request->all(), [
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'method' => ['required', 'string', Rule::in(array_keys(SettlementRequest::METHODS))],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
            'receipt_image' => [
                Rule::requiredIf(fn () => $request->input('method') !== 'office_cash'),
                'nullable',
                'image',
                'mimes:jpeg,png,jpg,webp',
                'max:5120',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $amount = round((float) $request->input('amount'), 2);
        $currentBalance = round((float) RiderCashService::currentBalance((int) $user->id), 2);

        if ($currentBalance <= 0) {
            return response()->json([
                'message' => 'You have no outstanding balance to settle.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($amount > $currentBalance) {
            return response()->json([
                'message' => 'Settlement amount cannot exceed your current outstanding balance.',
                'current_balance' => $currentBalance,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $pendingTotal = round((float) SettlementRequest::where('user_id', $user->id)
            ->where('status', 'pending')
            ->sum('amount'), 2);

        if (round($pendingTotal + $amount, 2) > $currentBalance) {
            return response()->json([
                'message' => 'Your pending settlement requests plus this amount exceed your current outstanding balance.',
                'current_balance' => $currentBalance,
                'pending_total' => $pendingTotal,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $receiptPath = null;
        if ($request->hasFile('receipt_image')) {
            $receiptPath = $request->file('receipt_image')->store('uploads/settlement-receipts', 'public');
        }

        $scope = $this->resolveScope($user, $request);

        $settlement = SettlementRequest::create([
            'user_id' => $user->id,
            'scope' => $scope,
            'amount' => $amount,
            'method' => (string) $request->input('method'),
            'reference_number' => $request->filled('reference_number') ? trim((string) $request->input('reference_number')) : null,
            'receipt_image' => $receiptPath,
            'note' => $request->filled('note') ? trim((string) $request->input('note')) : null,
            'status' => 'pending',
        ]);

        try {
            $admins = User::whereHas('roles', fn ($q) => $q->whereIn('name', ['super-admin', 'admin', 'finance', 'operator']))->get();
            if ($admins->isNotEmpty()) {
                $who = $scope === 'delivery' ? 'Rider' : 'Driver';
                app('notificationService')->notifyUsers(
                    $admins,
                    "New {$who} Settlement Request",
                    "{$user->name} submitted a Rs. " . number_format($amount, 2) . ' settlement request for approval.',
                    'settlement_requests',
                    $settlement->id,
                    'settlement_requests'
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Settlement request admin notification failed', [
                'settlement_request_id' => $settlement->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'message' => 'Settlement request submitted and pending admin approval.',
            'request' => $this->serializeRequest($settlement),
        ], Response::HTTP_CREATED);
    }

    private function resolveScope(User $user, ?Request $request = null): string
    {
        if ($request) {
            if ($request->is('api/restaurant/delivery/*')) {
                return 'delivery';
            }
            if ($request->is('api/driver/*')) {
                return 'taxi';
            }
        }

        if ($user->hasRole('rider')) {
            return 'delivery';
        }

        $vehicleTypeId = DriverVehicle::where('driver_id', $user->id)->value('vehicle_type_id');
        if ($vehicleTypeId && VehicleType::where('id', $vehicleTypeId)->where('is_delivery', '1')->exists()) {
            return 'delivery';
        }

        return 'taxi';
    }

    private function serializeRequest(SettlementRequest $item): array
    {
        return [
            'id' => $item->id,
            'scope' => $item->scope,
            'amount' => number_format((float) $item->amount, 2, '.', ''),
            'method' => $item->method,
            'method_label' => SettlementRequest::METHODS[$item->method] ?? $item->method,
            'reference_number' => $item->reference_number,
            'receipt_url' => $item->receipt_url,
            'note' => $item->note,
            'status' => $item->status,
            'rejection_reason' => $item->rejection_reason,
            'reviewed_at' => $item->reviewed_at?->toIso8601String(),
            'created_at' => $item->created_at?->toIso8601String(),
        ];
    }
}
