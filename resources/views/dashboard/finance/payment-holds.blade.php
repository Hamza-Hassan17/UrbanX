@extends('layouts.master')

@section('title', __('Driver Payment Holds'))

@section('breadcrumb-items')
    <li class="breadcrumb-item"><a href="{{ route('dashboard.finance.index') }}">{{ __('Finance') }}</a></li>
    <li class="breadcrumb-item active">{{ __('Driver Payment Holds') }}</li>
@endsection

@section('content')
    <div class="container-xxl flex-grow-1 container-p-y">
        @include('dashboard.finance.partials.tabs')

        <div class="alert alert-info d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <strong>{{ __('Weekly Settlement Cutoff:') }}</strong>
                {{ __('Every Tuesday 12:00 PM (PKT).') }}
                <span class="ms-2">{{ __('Latest cutoff:') }} <strong>{{ $cutoff->format('D, d M Y h:i A') }}</strong></span>
                <span class="ms-2">{{ __('Next cutoff:') }} <strong>{{ $nextCutoff->format('D, d M Y h:i A') }}</strong></span>
            </div>
        </div>

        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="card">
                    <div class="card-body">
                        <span class="text-muted small">{{ __('On Hold') }}</span>
                        <h4 class="mb-0 text-danger">{{ $summary['on_hold'] }}</h4>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card">
                    <div class="card-body">
                        <span class="text-muted small">{{ __('Extended') }}</span>
                        <h4 class="mb-0 text-warning">{{ $summary['extended'] }}</h4>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card">
                    <div class="card-body">
                        <span class="text-muted small">{{ __('Manually Unfrozen') }}</span>
                        <h4 class="mb-0 text-info">{{ $summary['unfrozen'] }}</h4>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card">
                    <div class="card-body">
                        <span class="text-muted small">{{ __('Total Overdue Dues') }}</span>
                        <h4 class="mb-0">PKR {{ number_format($summary['total_overdue'], 2) }}</h4>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="mb-0">{{ __('Taxi Driver Weekly Payment Holds') }}</h5>
                <form method="GET" class="d-flex gap-2 flex-wrap">
                    <input type="text" name="search" value="{{ $search }}" class="form-control form-control-sm" style="width: 220px;" placeholder="{{ __('Search name, phone, email...') }}">
                    <select name="status" class="form-select form-select-sm" style="width: 170px;" onchange="this.form.submit()">
                        <option value="all" {{ $filter === 'all' ? 'selected' : '' }}>{{ __('All Drivers') }}</option>
                        <option value="on_hold" {{ $filter === 'on_hold' ? 'selected' : '' }}>{{ __('On Hold') }}</option>
                        <option value="extended" {{ $filter === 'extended' ? 'selected' : '' }}>{{ __('Extended') }}</option>
                        <option value="unfrozen" {{ $filter === 'unfrozen' ? 'selected' : '' }}>{{ __('Unfrozen') }}</option>
                        <option value="with_dues" {{ $filter === 'with_dues' ? 'selected' : '' }}>{{ __('Any Dues > 0') }}</option>
                    </select>
                    <button type="submit" class="btn btn-sm btn-primary">{{ __('Filter') }}</button>
                </form>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>{{ __('Driver') }}</th>
                            <th>{{ __('Total Due') }}</th>
                            <th>{{ __('Overdue (Pre-Tue 12 PM)') }}</th>
                            <th>{{ __('Status') }}</th>
                            <th>{{ __('Extension / Note') }}</th>
                            <th class="text-end">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            @php
                                $driver = $row['driver'];
                                $hold = $row['hold'];
                                $badgeClass = match ($hold['status']) {
                                    'on_hold' => 'bg-danger',
                                    'extended' => 'bg-warning text-dark',
                                    'unfrozen' => 'bg-info text-dark',
                                    'active' => 'bg-label-primary',
                                    default => 'bg-success',
                                };
                                $statusLabel = match ($hold['status']) {
                                    'on_hold' => 'On Hold',
                                    'extended' => 'Extended',
                                    'unfrozen' => 'Unfrozen',
                                    'active' => 'Active (Not Overdue)',
                                    default => 'Clear',
                                };
                            @endphp
                            <tr>
                                <td>
                                    <div class="fw-semibold">{{ $driver->name }}</div>
                                    <small class="text-muted">{{ $driver->phone ?? $driver->email }}</small>
                                </td>
                                <td>PKR {{ number_format($hold['amount_due'], 2) }}</td>
                                <td class="{{ $hold['overdue_amount'] > 0 ? 'text-danger fw-semibold' : '' }}">
                                    PKR {{ number_format($hold['overdue_amount'], 2) }}
                                </td>
                                <td><span class="badge {{ $badgeClass }}">{{ $statusLabel }}</span></td>
                                <td>
                                    @if ($hold['extended_until'])
                                        <div class="small fw-semibold">
                                            {{ __('Until:') }} {{ \Illuminate\Support\Carbon::parse($hold['extended_until'])->timezone('Asia/Karachi')->format('d M Y, h:i A') }}
                                        </div>
                                    @endif
                                    @if ($hold['note'])
                                        <small class="text-muted">{{ $hold['note'] }}</small>
                                    @else
                                        <span class="text-muted small">—</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex gap-1 flex-wrap justify-content-end">
                                        @if ($hold['overdue_amount'] > 0)
                                            <form method="POST" action="{{ route('dashboard.finance.payment-holds.extend', $driver->id) }}" class="d-inline-flex gap-1">
                                                @csrf
                                                <select name="extend_hours" class="form-select form-select-sm" style="width: 105px;">
                                                    <option value="24">+24 hrs</option>
                                                    <option value="48">+48 hrs</option>
                                                    <option value="72">+72 hrs</option>
                                                </select>
                                                <button type="submit" class="btn btn-sm btn-outline-warning">{{ __('Extend') }}</button>
                                            </form>

                                            @if ($hold['status'] !== 'unfrozen')
                                                <form method="POST" action="{{ route('dashboard.finance.payment-holds.unfreeze', $driver->id) }}" class="d-inline">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-outline-success">{{ __('Unfreeze') }}</button>
                                                </form>
                                            @endif

                                            @if (in_array($hold['status'], ['extended', 'unfrozen'], true))
                                                <form method="POST" action="{{ route('dashboard.finance.payment-holds.reapply', $driver->id) }}" class="d-inline">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-outline-danger">{{ __('Re-Hold') }}</button>
                                                </form>
                                            @endif
                                        @else
                                            <span class="text-muted small">{{ __('No action needed') }}</span>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center text-muted py-4">{{ __('No taxi drivers found.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection
