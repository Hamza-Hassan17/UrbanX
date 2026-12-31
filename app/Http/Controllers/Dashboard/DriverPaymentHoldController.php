<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\AdminActivityLog;
use App\Models\User;
use App\Services\TaxiBalanceService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class DriverPaymentHoldController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('export payroll');

        $filter = $request->input('status', 'all');
        $search = trim((string) $request->input('search', ''));

        $driversQuery = User::role('driver')
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'rider'))
            ->orderBy('name');

        if ($search !== '') {
            $driversQuery->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $cutoff = TaxiBalanceService::latestWeeklyCutoff();
        $nextCutoff = TaxiBalanceService::nextWeeklyCutoff();

        $rows = $driversQuery->get()->map(function (User $driver) {
            $hold = TaxiBalanceService::paymentHoldStatus($driver);
            return [
                'driver' => $driver,
                'hold' => $hold,
            ];
        })->filter(function (array $row) use ($filter) {
            if ($filter === 'on_hold') {
                return $row['hold']['status'] === 'on_hold';
            }
            if ($filter === 'extended') {
                return $row['hold']['status'] === 'extended';
            }
            if ($filter === 'unfrozen') {
                return $row['hold']['status'] === 'unfrozen';
            }
            if ($filter === 'with_dues') {
                return $row['hold']['amount_due'] > 0;
            }
            return true;
        })->sortByDesc(function (array $row) {
            $priority = match ($row['hold']['status']) {
                'on_hold' => 4,
                'extended' => 3,
                'unfrozen' => 2,
                'active' => 1,
                default => 0,
            };
            return [$priority, $row['hold']['overdue_amount'], $row['hold']['amount_due']];
        })->values();

        $summary = [
            'on_hold' => $rows->where('hold.status', 'on_hold')->count(),
            'extended' => $rows->where('hold.status', 'extended')->count(),
            'unfrozen' => $rows->where('hold.status', 'unfrozen')->count(),
            'total_overdue' => round($rows->sum('hold.overdue_amount'), 2),
        ];

        return view('dashboard.finance.payment-holds', compact('rows', 'summary', 'cutoff', 'nextCutoff', 'filter', 'search'));
    }

    public function extend(Request $request, int $driverId)
    {
        $this->authorize('export payroll');

        $validated = $request->validate([
            'extend_hours' => 'nullable|integer|min:1|max:336',
            'extended_until' => 'nullable|date|after:now',
            'note' => 'nullable|string|max:500',
        ]);

        $driver = User::role('driver')->findOrFail($driverId);

        if (!empty($validated['extended_until'])) {
            $until = Carbon::parse($validated['extended_until'], 'Asia/Karachi');
        } else {
            $hours = (int) ($validated['extend_hours'] ?? 24);
            $until = now('Asia/Karachi')->addHours($hours);
        }

        $driver->payment_hold_extended_until = $until->copy()->timezone(config('app.timezone', 'UTC'));
        $driver->payment_hold_note = $validated['note'] ?? ('Extended until ' . $until->format('d M Y, h:i A') . ' PKT');
        $driver->save();

        $this->logAction($request->user()->id, $driver, 'driver_payment_hold_extended', [
            'extended_until' => $until->toIso8601String(),
            'note' => $driver->payment_hold_note,
        ]);

        $this->notifyDriver($driver, 'Payment Deadline Extended', 'Your payment deadline has been extended until ' . $until->format('d M Y, h:i A') . '. You can continue accepting rides.');

        return redirect()->back()->with('success', "Deadline extended for {$driver->name} until " . $until->format('d M Y, h:i A') . ' PKT.');
    }

    public function unfreeze(Request $request, int $driverId)
    {
        $this->authorize('export payroll');

        $validated = $request->validate([
            'note' => 'nullable|string|max:500',
        ]);

        $driver = User::role('driver')->findOrFail($driverId);
        $cutoff = TaxiBalanceService::latestWeeklyCutoff();

        $driver->payment_hold_waived_cutoff_at = $cutoff->copy()->timezone(config('app.timezone', 'UTC'));
        $driver->payment_hold_note = $validated['note'] ?? 'Manually unfrozen by Finance for current weekly cycle';
        $driver->save();

        $this->logAction($request->user()->id, $driver, 'driver_payment_hold_unfrozen', [
            'waived_cutoff_at' => $cutoff->toIso8601String(),
            'note' => $driver->payment_hold_note,
        ]);

        $this->notifyDriver($driver, 'Account Unfrozen', 'Your account payment hold has been lifted by Admin. You can continue accepting rides.');

        return redirect()->back()->with('success', "{$driver->name} has been unfrozen and allowed to continue for this cycle.");
    }

    public function reapply(Request $request, int $driverId)
    {
        $this->authorize('export payroll');

        $driver = User::role('driver')->findOrFail($driverId);
        $driver->payment_hold_extended_until = null;
        $driver->payment_hold_waived_cutoff_at = null;
        $driver->payment_hold_note = 'Payment hold re-applied by Admin';
        $driver->save();

        $this->logAction($request->user()->id, $driver, 'driver_payment_hold_reapplied', []);

        return redirect()->back()->with('success', "Payment hold re-applied for {$driver->name}.");
    }

    private function logAction(int $adminId, User $driver, string $action, array $changes): void
    {
        try {
            AdminActivityLog::create([
                'admin_id' => $adminId,
                'action' => $action,
                'subject_type' => User::class,
                'subject_id' => $driver->id,
                'changes' => $changes,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Payment hold activity log failed', ['error' => $e->getMessage()]);
        }
    }

    private function notifyDriver(User $driver, string $title, string $body): void
    {
        try {
            app('notificationService')->notifyUsers([$driver], $title, $body);
        } catch (\Throwable $e) {
            Log::warning('Payment hold driver notification failed', ['driver_id' => $driver->id, 'error' => $e->getMessage()]);
        }
    }
}
