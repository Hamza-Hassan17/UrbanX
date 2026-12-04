@extends('layouts.master')

@section('title', __('Driver Balance Ledger'))

@section('breadcrumb-items')
    <li class="breadcrumb-item"><a href="{{ route('dashboard.driver-balances.index') }}">{{ __('Driver Balances') }}</a></li>
    <li class="breadcrumb-item active">{{ $driver->name }}</li>
@endsection

@section('content')
    <div class="container-xxl flex-grow-1 container-p-y">
        <div class="row">
            <div class="col-md-4">
                <div class="card mb-6">
                    <div class="card-header">
                        <h5 class="mb-0">{{ __('Record Settlement') }}</h5>
                        <small class="text-muted">{{ __('Current balance') }}: <strong>{{ \App\Helpers\Helper::formatCurrency($currentBalance) }}</strong> ({{ __('limit') }} {{ \App\Helpers\Helper::formatCurrency($outstandingLimit) }})</small>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="{{ route('dashboard.driver-balances.settle', $driver->id) }}">
                            @csrf
                            <div class="mb-3">
                                <label for="amount" class="form-label">{{ __('Amount') }}</label><span class="text-danger">*</span>
                                <input class="form-control @error('amount') is-invalid @enderror" type="number" step="0.01" min="0.01"
                                    id="amount" name="amount" required value="{{ old('amount') }}" />
                                @error('amount')<span class="invalid-feedback">{{ $message }}</span>@enderror
                            </div>
                            <div class="mb-3">
                                <label for="method" class="form-label">{{ __('Method') }}</label><span class="text-danger">*</span>
                                <select id="method" name="method" class="form-select @error('method') is-invalid @enderror" required>
                                    <option value="cash" {{ old('method') == 'cash' ? 'selected' : '' }}>{{ __('Cash') }}</option>
                                    <option value="bank_transfer" {{ old('method') == 'bank_transfer' ? 'selected' : '' }}>{{ __('Bank Transfer') }}</option>
                                    <option value="easypaisa" {{ old('method') == 'easypaisa' ? 'selected' : '' }}>{{ __('Easypaisa') }}</option>
                                    <option value="jazzcash" {{ old('method') == 'jazzcash' ? 'selected' : '' }}>{{ __('JazzCash') }}</option>
                                </select>
                                @error('method')<span class="invalid-feedback">{{ $message }}</span>@enderror
                            </div>
                            <div class="mb-3">
                                <label for="note" class="form-label">{{ __('Note') }}</label>
                                <textarea class="form-control @error('note') is-invalid @enderror" id="note" name="note" rows="3">{{ old('note') }}</textarea>
                                @error('note')<span class="invalid-feedback">{{ $message }}</span>@enderror
                            </div>
                            <button type="submit" class="btn btn-primary w-100">{{ __('Record Settlement') }}</button>
                        </form>
                        @if ($currentBalance >= $outstandingLimit && $driver->hasRole('driver'))
                            <form method="POST" action="{{ route('dashboard.driver-balances.remind', $driver->id) }}" class="mt-3">
                                @csrf
                                <button type="submit" class="btn btn-outline-warning w-100">{{ __('Send Payment Reminder') }}</button>
                            </form>
                        @endif
                    </div>
                </div>
                @if ($currentBalance > 0 && $driver->hasRole('driver') && auth()->user()->hasRole('super-admin'))
                    <div class="card mb-6">
                        <div class="card-body">
                            <h5>{{ __('Clear Test Balance') }}</h5>
                            <p>{{ __('Use for test balances only. This records a ledger adjustment.') }}</p>
                            <p>{{ __('Current amount to confirm') }} <strong>{{ number_format($currentBalance, 2, '.', '') }}</strong></p>
                            <form method="POST" action="{{ route('dashboard.driver-balances.clear-test-balance', $driver->id) }}">
                                @csrf
                                <label for="confirm_balance" class="form-label">{{ __('Enter the full outstanding amount to confirm') }}</label>
                                <input class="form-control mb-2" id="confirm_balance" name="confirm_balance" type="number" step="0.01" min="0.01" required
                                    value="{{ old('confirm_balance') }}">
                                @error('confirm_balance')<p class="text-danger">{{ $message }}</p>@enderror
                                <label for="reason" class="form-label">{{ __('Reason') }}</label>
                                <textarea class="form-control mb-2" id="reason" name="reason" maxlength="500" required>{{ old('reason') }}</textarea>
                                @error('reason')<p class="text-danger">{{ $message }}</p>@enderror
                                <button type="submit" class="btn btn-outline-danger w-100">{{ __('Clear Test Balance') }}</button>
                            </form>
                        </div>
                    </div>
                @endif
            </div>
            <div class="col-md-8">
                <div class="card">
                    <div class="card-header">
                        <h5 class="mb-0">{{ __('Ledger') }} -- {{ $driver->name }}</h5>
                    </div>
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>{{ __('Date') }}</th>
                                    <th>{{ __('Type') }}</th>
                                    <th>{{ __('Amount') }}</th>
                                    <th>{{ __('Balance After') }}</th>
                                    <th>{{ __('Method / Reference') }}</th>
                                    <th>{{ __('Recorded By') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($ledger as $entry)
                                    <tr>
                                        <td>{{ $entry->created_at->format('d M, Y h:i A') }}</td>
                                        <td>
                                            @if ($entry->method === \App\Services\RiderCashService::TEST_ADJUSTMENT)
                                                <span class="badge bg-label-info">{{ __('Test balance adjustment') }}</span>
                                            @elseif ($entry->entry_type === 'owed')
                                                <span class="badge bg-label-danger">{{ __('Owed') }}</span>
                                            @elseif ($entry->entry_type === 'collected')
                                                <span class="badge bg-label-success">{{ __('Collected') }}</span>
                                            @else
                                                <span class="badge bg-label-warning">{{ __('Settled') }}</span>
                                            @endif
                                        </td>
                                        <td>{{ $entry->entry_type === 'settled' ? '-' : '+' }}{{ \App\Helpers\Helper::formatCurrency($entry->amount) }}</td>
                                        <td>{{ \App\Helpers\Helper::formatCurrency($entry->balance_after) }}</td>
                                        <td>
                                            @if ($entry->method === \App\Services\RiderCashService::TEST_ADJUSTMENT)
                                                {{ $entry->note }}
                                            @else
                                                {{ $entry->method ?? ($entry->reference_type ? class_basename($entry->reference_type) . ' #' . $entry->reference_id : '--') }}
                                            @endif
                                        </td>
                                        <td>{{ $entry->recordedBy->name ?? '--' }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="text-center text-muted">{{ __('No ledger entries yet') }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
