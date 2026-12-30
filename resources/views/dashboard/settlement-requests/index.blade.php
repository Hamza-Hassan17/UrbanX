@extends('layouts.master')

@section('title', $scope === 'delivery' ? 'Rider Settlement Requests' : 'Driver Settlement Requests')

@section('content')
<div class="container-xxl flex-grow-1 container-p-y">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <h4 class="fw-bold mb-0">
            {{ $scope === 'delivery' ? 'Delivery Rider Settlement Requests' : 'Driver Settlement Requests' }}
        </h4>

        <form method="POST" action="{{ route('dashboard.settlement-requests.toggle') }}" class="d-flex align-items-center gap-2 bg-white border rounded px-3 py-2 shadow-sm">
            @csrf
            <input type="hidden" name="scope" value="{{ $scope }}">
            <input type="hidden" name="enabled" value="{{ ($offlineEnabled ?? true) ? '0' : '1' }}">
            <div class="form-check form-switch mb-0">
                <input class="form-check-input" type="checkbox" role="switch" id="offlineSettlementToggle"
                       {{ ($offlineEnabled ?? true) ? 'checked' : '' }} onchange="this.form.submit()">
                <label class="form-check-label fw-semibold" for="offlineSettlementToggle">
                    Offline Settlement in Apps:
                    @if($offlineEnabled ?? true)
                        <span class="badge bg-label-success ms-1">Enabled (Unlocked)</span>
                    @else
                        <span class="badge bg-label-warning ms-1"><i class="ti ti-lock me-1"></i>Disabled (Locked)</span>
                    @endif
                </label>
            </div>
        </form>
    </div>

    @if(session('success'))
        <div class="alert alert-success alert-dismissible" role="alert">
            {{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger alert-dismissible" role="alert">
            {{ session('error') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    <div class="card mb-4">
        <div class="card-body">
            <ul class="nav nav-pills mb-3">
                @foreach(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'all' => 'All'] as $key => $label)
                    <li class="nav-item">
                        <a class="nav-link {{ $status === $key ? 'active' : '' }}"
                           href="{{ route('dashboard.settlement-requests.index', array_filter(['scope' => $scope === 'delivery' ? 'delivery' : null, 'status' => $key, 'method' => $method ?: null, 'search' => $search ?: null])) }}">
                            {{ $label }}
                            @if(isset($counts[$key]))
                                <span class="badge bg-label-secondary ms-1">{{ $counts[$key] }}</span>
                            @endif
                        </a>
                    </li>
                @endforeach
            </ul>

            <form method="GET" action="{{ route('dashboard.settlement-requests.index') }}" class="row g-2">
                @if($scope === 'delivery')
                    <input type="hidden" name="scope" value="delivery">
                @endif
                <input type="hidden" name="status" value="{{ $status }}">
                <div class="col-md-5">
                    <input type="text" name="search" value="{{ $search }}" class="form-control" placeholder="Search by name, email, or reference...">
                </div>
                <div class="col-md-3">
                    <select name="method" class="form-select">
                        <option value="">All Methods</option>
                        @foreach($methods as $mKey => $mLabel)
                            <option value="{{ $mKey }}" {{ $method === $mKey ? 'selected' : '' }}>{{ $mLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100">Filter</button>
                </div>
                <div class="col-md-2">
                    <a href="{{ route('dashboard.settlement-requests.index', $scope === 'delivery' ? ['scope' => 'delivery'] : []) }}" class="btn btn-outline-secondary w-100">Reset</a>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>{{ $scope === 'delivery' ? 'Rider' : 'Driver' }}</th>
                        <th>Amount</th>
                        <th>Method</th>
                        <th>Reference</th>
                        <th>Receipt</th>
                        <th>Status</th>
                        <th>Submitted</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($requests as $req)
                        <tr>
                            <td>{{ $req->id }}</td>
                            <td>
                                <div class="fw-semibold">{{ $req->user?->name ?? 'Unknown' }}</div>
                                <small class="text-muted">{{ $req->user?->email }}</small>
                            </td>
                            <td class="fw-bold">Rs. {{ number_format((float) $req->amount, 2) }}</td>
                            <td>{{ $methods[$req->method] ?? $req->method }}</td>
                            <td>
                                {{ $req->reference_number ?? '—' }}
                                @if($req->note)
                                    <div><small class="text-muted">{{ $req->note }}</small></div>
                                @endif
                            </td>
                            <td>
                                @if($req->receipt_url)
                                    <a href="{{ $req->receipt_url }}" target="_blank" class="btn btn-sm btn-outline-info">View Slip</a>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td>
                                @if($req->status === 'pending')
                                    <span class="badge bg-label-warning">Pending</span>
                                @elseif($req->status === 'approved')
                                    <span class="badge bg-label-success">Approved</span>
                                @else
                                    <span class="badge bg-label-danger">Rejected</span>
                                    @if($req->rejection_reason)
                                        <div><small class="text-danger">{{ $req->rejection_reason }}</small></div>
                                    @endif
                                @endif
                            </td>
                            <td><small>{{ $req->created_at?->format('d M Y H:i') }}</small></td>
                            <td>
                                @if($req->status === 'pending')
                                    <div class="d-flex gap-1">
                                        <form method="POST" action="{{ route('dashboard.settlement-requests.approve', $req) }}" onsubmit="return confirm('Approve Rs. {{ number_format((float) $req->amount, 2) }} and deduct from balance?');">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-success">Approve</button>
                                        </form>
                                        <button type="button" class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#rejectModal{{ $req->id }}">Reject</button>
                                    </div>

                                    <div class="modal fade" id="rejectModal{{ $req->id }}" tabindex="-1" aria-hidden="true">
                                        <div class="modal-dialog">
                                            <form method="POST" action="{{ route('dashboard.settlement-requests.reject', $req) }}" class="modal-content">
                                                @csrf
                                                <div class="modal-header">
                                                    <h5 class="modal-title">Reject Settlement #{{ $req->id }}</h5>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                </div>
                                                <div class="modal-body">
                                                    <label class="form-label">Rejection Reason</label>
                                                    <textarea name="rejection_reason" class="form-control" rows="3" required placeholder="e.g. Receipt unclear or amount not received"></textarea>
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                                    <button type="submit" class="btn btn-danger">Confirm Reject</button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                @else
                                    <small class="text-muted">
                                        By {{ $req->reviewer?->name ?? 'Admin' }}<br>
                                        {{ $req->reviewed_at?->format('d M Y H:i') }}
                                    </small>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="text-center py-4 text-muted">No settlement requests found.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($requests->hasPages())
            <div class="card-footer">
                {{ $requests->links() }}
            </div>
        @endif
    </div>
</div>
@endsection
