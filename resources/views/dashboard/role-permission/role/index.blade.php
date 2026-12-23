@extends('layouts.master')

@section('title', 'Urban Roles & Permissions')

@section('content')
<div class="container-xxl flex-grow-1 container-p-y">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3 class="fw-bold mb-0">Urban Roles &amp; Permissions</h3>
        <a href="{{ route('dashboard') }}" class="btn btn-outline-secondary btn-sm">
            &larr; Back to Dashboard
        </a>
    </div>

    <div class="card border-top border-primary border-3">
        <div class="card-header pb-0 border-bottom">
            <ul class="nav nav-tabs card-header-tabs" role="tablist">
                <li class="nav-item">
                    <a class="nav-link {{ $tab === 'roles' ? 'active fw-semibold' : '' }}"
                       href="{{ route('dashboard.roles.index', ['tab' => 'roles']) }}">
                        Roles
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link {{ $tab === 'users' ? 'active fw-semibold' : '' }}"
                       href="{{ route('dashboard.roles.index', ['tab' => 'users']) }}">
                        User Accounts
                    </a>
                </li>
            </ul>
        </div>

        <div class="card-body pt-4">
            @if($tab === 'roles')
                @can('create role')
                    <div class="mb-3">
                        <a href="{{ route('dashboard.roles.create') }}" class="btn btn-primary btn-sm">
                            + New Role
                        </a>
                    </div>
                @endcan

                <div class="table-responsive">
                    <table class="table table-bordered table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Role</th>
                                <th>Type</th>
                                <th>Users Assigned</th>
                                <th style="width: 130px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($allRoles as $role)
                                @php
                                    $isSystem = in_array($role->name, $systemRoles, true);
                                    $displayName = \Illuminate\Support\Str::title(str_replace('-', ' ', $role->name));
                                @endphp
                                <tr>
                                    <td class="fw-medium">{{ $displayName }}</td>
                                    <td>
                                        @if($isSystem)
                                            <span class="badge bg-label-info">System</span>
                                        @else
                                            <span class="badge bg-label-secondary">Custom</span>
                                        @endif
                                    </td>
                                    <td>{{ $role->users_count }}</td>
                                    <td>
                                        <div class="d-flex gap-2">
                                            @can('update role')
                                                <a href="{{ route('dashboard.roles.edit', $role->id) }}"
                                                   class="btn btn-sm btn-icon btn-label-warning rounded-circle"
                                                   title="Edit Role & Permissions">
                                                    <i class="ti ti-pencil"></i>
                                                </a>
                                            @endcan
                                            @can('delete role')
                                                @if(!$isSystem)
                                                    <form method="POST" action="{{ route('dashboard.roles.destroy', $role->id) }}"
                                                          onsubmit="return confirm('Delete role {{ $displayName }}?');">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit"
                                                                class="btn btn-sm btn-icon btn-label-danger rounded-circle"
                                                                title="Delete Role">
                                                            <i class="ti ti-trash"></i>
                                                        </button>
                                                    </form>
                                                @endif
                                            @endcan
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="text-center py-4 text-muted">No roles found.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @else
                @can('create user')
                    <div class="mb-3">
                        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#newLoginModal">
                            + New Login
                        </button>
                    </div>
                @endcan

                <div class="table-responsive">
                    <table class="table table-bordered table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Name</th>
                                <th>Email</th>
                                <th>Role</th>
                                <th>Workspaces</th>
                                <th>Status</th>
                                <th style="width: 170px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($adminUsers as $account)
                                @php
                                    $roleName = $account->roles->first()?->name ?? '—';
                                    $roleLabel = \Illuminate\Support\Str::title(str_replace('-', ' ', $roleName));
                                    $isActive = ($account->is_active ?? 'active') === 'active';
                                @endphp
                                <tr>
                                    <td class="fw-medium">{{ $account->name }}</td>
                                    <td>{{ $account->email }}</td>
                                    <td>{{ $roleLabel }}</td>
                                    <td>
                                        @foreach($account->allowedWorkspaces() as $ws)
                                            <span class="badge bg-label-info me-1">{{ \Illuminate\Support\Str::title($ws) }}</span>
                                        @endforeach
                                    </td>
                                    <td>
                                        @if($isActive)
                                            <span class="badge bg-label-success">Active</span>
                                        @else
                                            <span class="badge bg-label-danger">Inactive</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($account->id === auth()->id())
                                            <span class="text-muted small">This is you</span>
                                        @else
                                            <div class="d-flex gap-2">
                                                @can('update user')
                                                    <button type="button"
                                                            class="btn btn-sm btn-icon btn-label-warning rounded-circle"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#editUserModal{{ $account->id }}"
                                                            title="Edit User & Role">
                                                        <i class="ti ti-pencil"></i>
                                                    </button>
                                                    <a href="{{ route('dashboard.user.status.update', $account->id) }}"
                                                       class="btn btn-sm btn-icon btn-label-info rounded-circle"
                                                       title="{{ $isActive ? 'Deactivate' : 'Activate' }}">
                                                        <i class="ti ti-power"></i>
                                                    </a>
                                                @endcan
                                                @can('delete user')
                                                    <form method="POST" action="{{ route('dashboard.user.destroy', $account->id) }}"
                                                          onsubmit="return confirm('Delete user {{ $account->name }}?');">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit"
                                                                class="btn btn-sm btn-icon btn-label-danger rounded-circle"
                                                                title="Delete User">
                                                            <i class="ti ti-trash"></i>
                                                        </button>
                                                    </form>
                                                @endcan
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-center py-4 text-muted">No admin user accounts found.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @can('update user')
                    @foreach($adminUsers as $account)
                        @if($account->id !== auth()->id())
                            @php
                                $accRole = $account->roles->first()?->name;
                                $accWorkspaces = $account->allowedWorkspaces();
                                $nameParts = explode(' ', trim((string) $account->name), 2);
                                $firstName = $account->profile?->first_name ?: ($nameParts[0] ?? '');
                                $lastName = $account->profile?->last_name ?? ($nameParts[1] ?? '');
                            @endphp
                            <div class="modal fade" id="editUserModal{{ $account->id }}" tabindex="-1" aria-hidden="true">
                                <div class="modal-dialog">
                                    <form method="POST" action="{{ route('dashboard.user.update', $account->id) }}" class="modal-content">
                                        @csrf
                                        @method('PUT')
                                        <input type="hidden" name="from_roles_page" value="1">
                                        <div class="modal-header">
                                            <h5 class="modal-title">Edit Login — {{ $account->name }}</h5>
                                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                        </div>
                                        <div class="modal-body">
                                            <div class="row g-3">
                                                <div class="col-md-6">
                                                    <label class="form-label">First Name</label>
                                                    <input type="text" name="edit_first_name" class="form-control" value="{{ $firstName }}" required>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label">Last Name</label>
                                                    <input type="text" name="edit_last_name" class="form-control" value="{{ $lastName }}">
                                                </div>
                                                <div class="col-12">
                                                    <label class="form-label">Email</label>
                                                    <input type="email" class="form-control" value="{{ $account->email }}" disabled>
                                                </div>
                                                <div class="col-12">
                                                    <label class="form-label">Role</label>
                                                    <select name="edit_role" class="form-select" required>
                                                        @foreach($assignableRoles as $r)
                                                            <option value="{{ $r->name }}" {{ $accRole === $r->name ? 'selected' : '' }}>
                                                                {{ \Illuminate\Support\Str::title(str_replace('-', ' ', $r->name)) }}
                                                            </option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <div class="col-12">
                                                    <label class="form-label d-block">Workspaces</label>
                                                    @foreach(array_keys(config('workspaces.workspaces', [])) as $ws)
                                                        <label class="form-check form-check-inline">
                                                            <input type="checkbox" name="workspaces[]" value="{{ $ws }}" class="form-check-input" {{ in_array($ws, $accWorkspaces, true) ? 'checked' : '' }}>
                                                            <span class="form-check-label">{{ \Illuminate\Support\Str::title($ws) }}</span>
                                                        </label>
                                                    @endforeach
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label">New Password <small class="text-muted">(optional)</small></label>
                                                    <input type="password" name="edit_password" class="form-control" placeholder="Leave blank to keep current">
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label">Confirm Password</label>
                                                    <input type="password" name="edit_confirm_password" class="form-control" placeholder="Repeat new password">
                                                </div>
                                            </div>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-primary">Save Changes</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        @endif
                    @endforeach
                @endcan

                @can('create user')
                    <div class="modal fade" id="newLoginModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog">
                            <form method="POST" action="{{ route('dashboard.user.store') }}" class="modal-content">
                                @csrf
                                <input type="hidden" name="from_roles_page" value="1">
                                <div class="modal-header">
                                    <h5 class="modal-title">Add New Login</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body">
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <label class="form-label">First Name</label>
                                            <input type="text" name="first_name" class="form-control" value="{{ old('first_name') }}" required>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Last Name</label>
                                            <input type="text" name="last_name" class="form-control" value="{{ old('last_name') }}" required>
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label">Email</label>
                                            <input type="email" name="email" class="form-control" value="{{ old('email') }}" required>
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label">Phone <small class="text-muted">(optional)</small></label>
                                            <input type="text" name="phone" class="form-control" value="{{ old('phone') }}" placeholder="e.g. +923001234567">
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Password</label>
                                            <input type="password" name="password" class="form-control" required placeholder="8+ chars, Aa1!">
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Confirm Password</label>
                                            <input type="password" name="confirm-password" class="form-control" required>
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label">Role</label>
                                            <select name="role" class="form-select" required>
                                                <option value="">Select Role</option>
                                                @foreach($assignableRoles as $r)
                                                    <option value="{{ $r->name }}" {{ old('role') === $r->name ? 'selected' : '' }}>
                                                        {{ \Illuminate\Support\Str::title(str_replace('-', ' ', $r->name)) }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label d-block">Workspaces</label>
                                            @foreach(array_keys(config('workspaces.workspaces', [])) as $ws)
                                                <label class="form-check form-check-inline">
                                                    <input type="checkbox" name="workspaces[]" value="{{ $ws }}" class="form-check-input" checked>
                                                    <span class="form-check-label">{{ \Illuminate\Support\Str::title($ws) }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                    <button type="submit" class="btn btn-primary">Create Login</button>
                                </div>
                            </form>
                        </div>
                    </div>
                @endcan
            @endif
        </div>
    </div>
</div>
@endsection
