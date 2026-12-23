<?php

namespace App\Http\Controllers\Dashboard\RolePermission;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    use AuthorizesRequests;

    public const SYSTEM_ROLES = [
        'super-admin',
        'admin',
        'operator',
        'dispatcher',
        'finance',
        'driver',
        'rider',
        'restaurant',
        'user',
    ];

    public const APP_ONLY_ROLES = ['driver', 'rider', 'restaurant', 'user'];

    /**
     * Unified Roles & Permissions page with Roles and User Accounts tabs.
     */
    public function index(Request $request)
    {
        $this->authorize('view role');
        try {
            $tab = $request->query('tab') === 'users' ? 'users' : 'roles';

            $allRoles = Role::withCount('users')
                ->whereNotIn('name', self::APP_ONLY_ROLES)
                ->orderByRaw("FIELD(name, 'super-admin', 'admin', 'dispatcher', 'operator', 'finance') DESC")
                ->orderBy('name')
                ->get();

            $assignableRoles = Role::whereNotIn('name', self::APP_ONLY_ROLES)
                ->when(!auth()->user()->hasRole('super-admin'), fn ($q) => $q->where('name', '!=', 'super-admin'))
                ->orderBy('name')
                ->get();

            $adminUsers = User::with('roles')
                ->whereHas('roles', fn ($q) => $q->whereNotIn('name', self::APP_ONLY_ROLES))
                ->orderBy('name')
                ->get();

            $systemRoles = self::SYSTEM_ROLES;

            return view('dashboard.role-permission.role.index', compact(
                'tab',
                'allRoles',
                'assignableRoles',
                'adminUsers',
                'systemRoles'
            ));
        } catch (\Throwable $th) {
            Log::error('Roles Index Failed:' . $th->getMessage());
            return redirect()->back()->with('error', 'Something went wrong! Please try again later');
        }
    }

    /**
     * Full-page Create Role form with grouped permissions.
     */
    public function create()
    {
        $this->authorize('create role');
        $groupedPermissions = $this->groupedPermissions();
        $role = null;
        $rolePermissions = [];
        $isSystemRole = false;

        return view('dashboard.role-permission.role.form', compact(
            'role',
            'rolePermissions',
            'groupedPermissions',
            'isSystemRole'
        ));
    }

    /**
     * Store a newly created role.
     */
    public function store(Request $request)
    {
        $this->authorize('create role');
        $slug = Str::slug((string) $request->input('role_name'));

        $validate = Validator::make([
            'role_name' => $slug,
            'permission' => $request->input('permission', []),
        ], [
            'role_name' => 'required|string|max:255|unique:roles,name',
            'permission' => 'nullable|array',
            'permission.*' => 'exists:permissions,name',
        ]);

        if ($validate->fails()) {
            return back()->withErrors($validate)->withInput($request->all())->with('error', $validate->errors()->first());
        }

        try {
            DB::beginTransaction();
            $role = new Role();
            $role->name = $slug;
            $role->save();

            $role->syncPermissions($request->input('permission', []));

            DB::commit();
            return redirect()->route('dashboard.roles.index')->with('success', 'Role created successfully');
        } catch (\Throwable $th) {
            DB::rollBack();
            Log::error('Roles store Failed:' . $th->getMessage());
            return redirect()->back()->withInput($request->all())->with('error', 'Something went wrong! Please try again later');
        }
    }

    public function show(string $id)
    {
        return redirect()->route('dashboard.roles.edit', $id);
    }

    /**
     * Full-page Edit Role form with grouped permissions.
     */
    public function edit(string $id)
    {
        $this->authorize('update role');
        try {
            $role = Role::findOrFail($id);
            $rolePermissions = $role->permissions()->pluck('name')->all();
            $groupedPermissions = $this->groupedPermissions();
            $isSystemRole = in_array($role->name, self::SYSTEM_ROLES, true);

            if (request()->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'role' => $role,
                    'rolePermissions' => $rolePermissions,
                ]);
            }

            return view('dashboard.role-permission.role.form', compact(
                'role',
                'rolePermissions',
                'groupedPermissions',
                'isSystemRole'
            ));
        } catch (\Throwable $th) {
            Log::error('Roles edit Failed:' . $th->getMessage());
            return redirect()->route('dashboard.roles.index')->with('error', 'Role not found.');
        }
    }

    /**
     * Update role name (custom roles only) and permissions.
     */
    public function update(Request $request, string $id)
    {
        $this->authorize('update role');
        $role = Role::findOrFail($id);
        $isSystemRole = in_array($role->name, self::SYSTEM_ROLES, true);

        $rawName = $request->input('role_name', $request->input('edit_role_name', $role->name));
        $slug = $isSystemRole ? $role->name : Str::slug((string) $rawName);
        $perms = $request->has('permission')
            ? $request->input('permission', [])
            : $request->input('edit_permission', []);

        $validate = Validator::make([
            'role_name' => $slug,
            'permission' => $perms,
        ], [
            'role_name' => 'required|string|max:255|unique:roles,name,' . $role->id,
            'permission' => 'nullable|array',
            'permission.*' => 'exists:permissions,name',
        ]);

        if ($validate->fails()) {
            return back()->withErrors($validate)->withInput($request->all())->with('error', $validate->errors()->first());
        }

        try {
            DB::beginTransaction();
            if (!$isSystemRole) {
                $role->name = $slug;
                $role->save();
            }

            $role->syncPermissions($perms);

            DB::commit();
            return redirect()->route('dashboard.roles.index')->with('success', 'Role updated successfully');
        } catch (\Throwable $th) {
            DB::rollBack();
            Log::error('Roles update Failed:' . $th->getMessage());
            return redirect()->back()->withInput($request->all())->with('error', 'Something went wrong! Please try again later');
        }
    }

    /**
     * Delete a custom role (system roles cannot be deleted).
     */
    public function destroy(string $id)
    {
        $this->authorize('delete role');
        try {
            $role = Role::withCount('users')->findOrFail($id);
            if (in_array($role->name, self::SYSTEM_ROLES, true)) {
                return redirect()->route('dashboard.roles.index')->with('error', 'System roles cannot be deleted.');
            }
            if ($role->users_count > 0) {
                return redirect()->route('dashboard.roles.index')->with('error', 'Reassign users from this role before deleting it.');
            }
            $role->delete();
            return redirect()->route('dashboard.roles.index')->with('success', 'Role deleted successfully');
        } catch (\Throwable $th) {
            Log::error('Roles destroy Failed:' . $th->getMessage());
            return redirect()->back()->with('error', 'Something went wrong! Please try again later');
        }
    }

    /**
     * Group Spatie permissions into clean module cards.
     */
    private function groupedPermissions(): array
    {
        $permissions = Permission::orderBy('name')->get();
        $groups = [];

        foreach ($permissions as $permission) {
            $name = $permission->name;
            $module = preg_replace('/^(view|create|update|delete|manage|assign|export|approve|reject|edit|add)\s+/i', '', $name);
            $moduleLabel = Str::title(str_replace(['_', '-'], ' ', trim((string) $module) ?: 'General'));
            $actionLabel = Str::title(str_replace(['_', '-'], ' ', $name));

            $groups[$moduleLabel][] = [
                'name' => $name,
                'label' => $actionLabel,
            ];
        }

        ksort($groups);
        return $groups;
    }
}
