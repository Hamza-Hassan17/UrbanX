<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserWorkspace;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminUserCreationWorkspacesTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        Permission::firstOrCreate(['name' => 'create user', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'view role', 'guard_name' => 'web']);

        foreach (['super-admin', 'admin', 'dispatcher', 'operator', 'finance'] as $roleName) {
            Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }

        $this->superAdmin = User::factory()->create([
            'username' => 'superadmin_test_' . time(),
            'phone' => '+923000000001',
            'is_active' => 'active',
        ]);
        $this->superAdmin->assignRole('super-admin');
        $this->superAdmin->givePermissionTo(['create user', 'view role']);
    }

    public function test_creating_accounts_for_all_roles_and_workspace_combinations(): void
    {
        $roles = ['super-admin', 'admin', 'dispatcher', 'operator', 'finance'];
        $workspaceCombos = [
            'rides_only' => ['rides'],
            'rides_and_delivery' => ['rides', 'delivery'],
            'all_three' => ['rides', 'delivery', 'platform'],
        ];

        $counter = 1;
        foreach ($roles as $role) {
            foreach ($workspaceCombos as $label => $workspaces) {
                $email = "test_{$role}_{$label}_{$counter}@urban.test";
                $counter++;

                $response = $this->actingAs($this->superAdmin)
                    ->post(route('dashboard.user.store'), [
                        'first_name' => 'Test',
                        'last_name' => ucfirst($role),
                        'email' => $email,
                        'password' => 'Urban@1234',
                        'confirm-password' => 'Urban@1234',
                        'role' => $role,
                        'workspaces' => $workspaces,
                        'from_roles_page' => '1',
                    ]);

                $response->assertRedirect(route('dashboard.roles.index', ['tab' => 'users']));
                $response->assertSessionHas('success');
                $response->assertSessionMissing('error');

                $created = User::where('email', $email)->first();
                $this->assertNotNull($created, "Failed to create user for role={$role}, combo={$label}");
                $this->assertTrue($created->hasRole($role), "Role mismatch for {$email}");
                $this->assertNotEmpty($created->phone, "Phone should be non-empty for {$email}");

                $savedWorkspaces = UserWorkspace::where('user_id', $created->id)
                    ->pluck('workspace')
                    ->sort()
                    ->values()
                    ->all();

                $expectedSorted = collect($workspaces)->sort()->values()->all();
                $this->assertSame($expectedSorted, $savedWorkspaces, "Saved workspaces mismatch for {$email}");

                // Super Admin always has access to all workspaces by design; other roles are strictly scoped.
                if ($role === 'super-admin') {
                    $this->assertCount(count(config('workspaces.workspaces')), $created->allowedWorkspaces());
                } else {
                    $allowedSorted = collect($created->allowedWorkspaces())->sort()->values()->all();
                    $this->assertSame($expectedSorted, $allowedSorted, "Allowed workspaces mismatch for {$email}");
                }
            }
        }
    }
}
