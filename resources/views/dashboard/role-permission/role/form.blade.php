@extends('layouts.master')

@section('title', $role ? 'Edit Role — Urban' : 'Create Role — Urban')

@section('content')
<div class="container-xxl flex-grow-1 container-p-y">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3 class="fw-bold mb-0">Urban Roles &amp; Permissions</h3>
        <a href="{{ route('dashboard.roles.index') }}" class="btn btn-outline-secondary btn-sm">
            &larr; Back to Roles
        </a>
    </div>

    <div class="card border-top border-primary border-3">
        <div class="card-body p-4">
            <form method="POST" action="{{ $role ? route('dashboard.roles.update', $role->id) : route('dashboard.roles.store') }}">
                @csrf
                @if($role)
                    @method('PUT')
                @endif

                <div class="mb-4" style="max-width: 520px;">
                    <label class="form-label fw-semibold">Role Name</label>
                    <input type="text"
                           name="role_name"
                           class="form-control"
                           value="{{ old('role_name', $role ? \Illuminate\Support\Str::title(str_replace('-', ' ', $role->name)) : '') }}"
                           {{ $isSystemRole ? 'readonly' : 'required' }}
                           placeholder="e.g. Support Manager">
                    @if($isSystemRole)
                        <small class="text-muted">System role names are fixed, but you can customize its permissions below.</small>
                    @endif
                </div>

                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="fw-bold mb-0">Permissions</h5>
                    <div>
                        <button type="button" class="btn btn-sm btn-outline-primary me-1" onclick="toggleAllPermissions(true)">Select All</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="toggleAllPermissions(false)">Clear All</button>
                    </div>
                </div>

                @foreach($groupedPermissions as $module => $items)
                    <div class="border rounded p-3 mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-semibold text-dark">{{ $module }}</span>
                            <a href="javascript:void(0)" class="small text-primary" onclick="toggleGroup(this)">Toggle group</a>
                        </div>
                        <div class="d-flex flex-wrap gap-3">
                            @foreach($items as $perm)
                                @php
                                    $checked = in_array($perm['name'], old('permission', $rolePermissions), true);
                                @endphp
                                <label class="form-check form-check-inline m-0 d-flex align-items-center gap-1" style="cursor:pointer;">
                                    <input type="checkbox"
                                           name="permission[]"
                                           value="{{ $perm['name'] }}"
                                           class="form-check-input perm-checkbox"
                                           {{ $checked ? 'checked' : '' }}>
                                    <span class="form-check-label small">{{ $perm['label'] }}</span>
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endforeach

                <div class="mt-4 d-flex gap-2">
                    <button type="submit" class="btn btn-primary">
                        {{ $role ? 'Save Changes' : 'Create Role' }}
                    </button>
                    <a href="{{ route('dashboard.roles.index') }}" class="btn btn-outline-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function toggleAllPermissions(state) {
    document.querySelectorAll('.perm-checkbox').forEach(cb => cb.checked = state);
}
function toggleGroup(link) {
    const boxes = link.closest('.border').querySelectorAll('.perm-checkbox');
    const allChecked = Array.from(boxes).every(cb => cb.checked);
    boxes.forEach(cb => cb.checked = !allChecked);
}
</script>
@endsection
