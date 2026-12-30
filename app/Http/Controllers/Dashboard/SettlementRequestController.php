<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\SettlementRequest;
use App\Models\SystemSetting;
use App\Services\DispatchSettingsService;
use App\Services\RiderCashService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SettlementRequestController extends Controller
{
    public function index(Request $request)
    {
        $scope = $request->query('scope') === 'delivery' ? 'delivery' : 'taxi';
        $this->authorizeScope($scope);

        $status = (string) $request->query('status', 'pending');
        $method = (string) $request->query('method', '');
        $search = trim((string) $request->query('search', ''));

        $query = SettlementRequest::with(['user', 'reviewer'])
            ->where('scope', $scope);

        if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $query->where('status', $status);
        }

        if ($method !== '' && array_key_exists($method, SettlementRequest::METHODS)) {
            $query->where('method', $method);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('reference_number', 'like', '%' . $search . '%')
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('name', 'like', '%' . $search . '%')
                            ->orWhere('email', 'like', '%' . $search . '%');
                    });
            });
        }

        $requests = $query->latest('id')->paginate(25)->withQueryString();

        $counts = [
            'pending' => SettlementRequest::where('scope', $scope)->where('status', 'pending')->count(),
            'approved' => SettlementRequest::where('scope', $scope)->where('status', 'approved')->count(),
            'rejected' => SettlementRequest::where('scope', $scope)->where('status', 'rejected')->count(),
        ];

        return view('dashboard.settlement-requests.index', [
            'requests' => $requests,
            'scope' => $scope,
            'status' => $status,
            'method' => $method,
            'search' => $search,
            'counts' => $counts,
            'methods' => SettlementRequest::METHODS,
            'offlineEnabled' => DispatchSettingsService::offlineSettlementEnabled(),
        ]);
    }

    public function toggleAvailability(Request $request)
    {
        $scope = $request->input('scope') === 'delivery' ? 'delivery' : 'taxi';
        $this->authorizeScope($scope);

        $setting = SystemSetting::first();
        if (!$setting) {
            return redirect()->back()->with('error', 'System settings record not found.');
        }

        $newState = $request->has('enabled')
            ? $request->boolean('enabled')
            : !DispatchSettingsService::offlineSettlementEnabled();

        $setting->offline_settlement_enabled = $newState;
        $setting->save();

        return redirect()->back()->with(
            'success',
            $newState
                ? 'Offline settlement enabled — lock icon is now hidden in mobile apps.'
                : 'Offline settlement disabled — lock icon is now shown in mobile apps.'
        );
    }

    public function approve(Request $request, SettlementRequest $settlementRequest)
    {
        $this->authorizeScope($settlementRequest->scope);

        try {
            DB::transaction(function () use ($settlementRequest) {
                $locked = SettlementRequest::whereKey($settlementRequest->id)->lockForUpdate()->firstOrFail();

                if ($locked->status !== 'pending') {
                    throw new \RuntimeException('This settlement request has already been processed.');
                }

                $currentBalance = round((float) RiderCashService::currentBalance((int) $locked->user_id, true), 2);
                $amount = round((float) $locked->amount, 2);

                if ($amount > $currentBalance) {
                    throw new \RuntimeException(
                        "Cannot approve Rs. {$amount}: current outstanding balance is only Rs. {$currentBalance}."
                    );
                }

                $noteParts = array_filter([
                    'Approved settlement request #' . $locked->id,
                    $locked->reference_number ? 'Ref: ' . $locked->reference_number : null,
                    $locked->note,
                ]);

                RiderCashService::recordSettlement(
                    (int) $locked->user_id,
                    $amount,
                    $locked->method,
                    implode(' — ', $noteParts),
                    (int) auth()->id()
                );

                $locked->update([
                    'status' => 'approved',
                    'reviewed_by' => auth()->id(),
                    'reviewed_at' => now(),
                    'rejection_reason' => null,
                ]);
            });

            if ($settlementRequest->user) {
                try {
                    app('notificationService')->notifyUsers(
                        [$settlementRequest->user],
                        'Settlement Approved',
                        'Your settlement request of Rs. ' . number_format((float) $settlementRequest->amount, 2) . ' has been approved and deducted from your balance.',
                        'settlement_requests',
                        $settlementRequest->id,
                        'settlement_requests'
                    );
                } catch (\Throwable $e) {
                    Log::warning('Settlement approval notification failed', ['id' => $settlementRequest->id, 'error' => $e->getMessage()]);
                }
            }

            return redirect()->back()->with('success', 'Settlement request approved and balance updated.');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function reject(Request $request, SettlementRequest $settlementRequest)
    {
        $this->authorizeScope($settlementRequest->scope);

        $data = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:500'],
        ]);

        if ($settlementRequest->status !== 'pending') {
            return redirect()->back()->with('error', 'This settlement request has already been processed.');
        }

        $settlementRequest->update([
            'status' => 'rejected',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
            'rejection_reason' => trim($data['rejection_reason']),
        ]);

        if ($settlementRequest->user) {
            try {
                app('notificationService')->notifyUsers(
                    [$settlementRequest->user],
                    'Settlement Rejected',
                    'Your settlement request of Rs. ' . number_format((float) $settlementRequest->amount, 2) . ' was rejected: ' . $settlementRequest->rejection_reason,
                    'settlement_requests',
                    $settlementRequest->id,
                    'settlement_requests'
                );
            } catch (\Throwable $e) {
                Log::warning('Settlement rejection notification failed', ['id' => $settlementRequest->id, 'error' => $e->getMessage()]);
            }
        }

        return redirect()->back()->with('success', 'Settlement request rejected.');
    }

    private function authorizeScope(string $scope): void
    {
        $permission = $scope === 'delivery' ? 'manage rider cash' : 'manage driver balances';
        if (!auth()->user()?->can($permission)) {
            abort(403, 'Unauthorized.');
        }
    }
}
