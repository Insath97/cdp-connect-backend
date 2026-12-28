<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Country;
use App\Models\EmployeeHistory;
use App\Models\Level;
use App\Models\Province;
use App\Models\Region;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeHistoryModuleTest extends TestCase
{
    use RefreshDatabase;

    protected $adminUser;
    protected $branch;
    protected $level;
    protected $role;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->seed(\Database\Seeders\PermissionsSeeder::class);
        $this->seed(\Database\Seeders\LevelSeeder::class);

        $superAdminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'api']);
        $superAdminRole->syncPermissions(Permission::all());

        $this->role = Role::firstOrCreate(['name' => 'Consultant', 'guard_name' => 'api']);

        $this->adminUser = User::create([
            'name' => 'Admin User',
            'username' => 'admin_user',
            'email' => 'admin@example.com',
            'password' => bcrypt('password'),
            'user_type' => 'admin',
            'is_active' => true,
        ]);
        $this->adminUser->assignRole($superAdminRole);

        $country = Country::create(['name' => 'Sri Lanka', 'code' => 'LK', 'is_active' => true]);
        $province = Province::create(['name' => 'Western Province', 'code' => 'WP', 'country_id' => $country->id, 'is_active' => true]);
        $zone = Zone::create(['name' => 'Colombo Zone', 'code' => 'ZONE-COL', 'province_id' => $province->id, 'is_active' => true]);
        $region = Region::create(['name' => 'Colombo Region', 'code' => 'REG-COL', 'zone_id' => $zone->id, 'is_active' => true]);

        $this->branch = Branch::create([
            'name' => 'Colombo Branch',
            'code' => 'COL',
            'address_line1' => 'No. 123, Galle Road',
            'city' => 'Colombo',
            'zone_id' => $zone->id,
            'region_id' => $region->id,
            'province_id' => $province->id,
            'phone_primary' => '0112345678',
            'opening_date' => '2026-01-01',
            'is_active' => true,
        ]);

        $this->level = Level::first();
    }

    public function test_creating_hierarchy_user_requires_join_date_and_logs_initial_history()
    {
        $token = auth('api')->login($this->adminUser);

        $payload = [
            'name' => 'Kamal Silva',
            'username' => 'kamal_silva',
            'email' => 'kamal@example.com',
            'password' => 'password123',
            'user_type' => 'hierarchy',
            'role' => $this->role->name,
            'employee_code' => 'EMP-100',
            'join_date' => '2026-01-15',
            'level_id' => $this->level->id,
            'branch_id' => $this->branch->id,
            'id_type' => 'nic',
            'id_number' => '901234567V',
        ];

        $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('/api/v1/users', $payload);

        $response->assertStatus(201);
        $userId = $response->json('data.id');

        $this->assertDatabaseHas('employee_histories', [
            'user_id' => $userId,
            'employee_code' => 'EMP-100',
            'action_type' => 'joined',
            'join_date' => '2026-01-15 00:00:00',
        ]);
    }

    public function test_temporary_deactivation_and_reactivation_keeps_same_employee_code()
    {
        $token = auth('api')->login($this->adminUser);

        $employee = User::create([
            'name' => 'Nimal Perera',
            'username' => 'nimal_perera',
            'email' => 'nimal@example.com',
            'password' => bcrypt('password123'),
            'user_type' => 'hierarchy',
            'employee_code' => 'EMP-200',
            'join_date' => '2026-02-01',
            'level_id' => $this->level->id,
            'branch_id' => $this->branch->id,
            'id_type' => 'nic',
            'id_number' => '911234567V',
            'is_active' => true,
            'can_login' => true,
        ]);

        // 1. Deactivate without deactivation_type or reason -> 422
        $failResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->patchJson("/api/v1/users/{$employee->id}/toggle-status", []);
        $failResp->assertStatus(422);

        // 2. Temporary deactivation
        $tempResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->patchJson("/api/v1/users/{$employee->id}/toggle-status", [
                'deactivation_type' => 'temporary',
                'reason' => 'Medical leave for 2 months',
            ]);

        $tempResp->assertStatus(200);
        $this->assertFalse($tempResp->json('data.is_active'));
        $this->assertEquals('temporary', $tempResp->json('data.deactivation_type'));

        // 3. Reactivate temporary employee (requires reason, keeps EMP-200)
        $reactivateResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->patchJson("/api/v1/users/{$employee->id}/toggle-status", [
                'reason' => 'Returned from medical leave',
            ]);

        $reactivateResp->assertStatus(200);
        $this->assertTrue($reactivateResp->json('data.is_active'));
        $this->assertEquals('EMP-200', $reactivateResp->json('data.employee_code'));
        $this->assertNull($reactivateResp->json('data.deactivation_type'));

        $this->assertDatabaseHas('employee_histories', [
            'user_id' => $employee->id,
            'employee_code' => 'EMP-200',
            'action_type' => 'temporary_inactive',
            'deactivation_type' => 'temporary',
        ]);

        $this->assertDatabaseHas('employee_histories', [
            'user_id' => $employee->id,
            'employee_code' => 'EMP-200',
            'action_type' => 'reactivated',
        ]);
    }

    public function test_permanent_deactivation_and_rejoin_requires_new_employee_code_and_join_date()
    {
        $token = auth('api')->login($this->adminUser);

        $employee = User::create([
            'name' => 'Sunil Fernando',
            'username' => 'sunil_fernando',
            'email' => 'sunil@example.com',
            'password' => bcrypt('password123'),
            'user_type' => 'hierarchy',
            'employee_code' => 'EMP-300',
            'join_date' => '2026-01-01',
            'level_id' => $this->level->id,
            'branch_id' => $this->branch->id,
            'id_type' => 'nic',
            'id_number' => '921234567V',
            'is_active' => true,
            'can_login' => true,
        ]);

        EmployeeHistory::create([
            'user_id' => $employee->id,
            'employee_code' => 'EMP-300',
            'action_type' => 'joined',
            'join_date' => '2026-01-01',
            'reason' => 'Initial joining',
        ]);

        // 1. Permanent deactivation requires end_date & reason
        $missingEndDate = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->patchJson("/api/v1/users/{$employee->id}/toggle-status", [
                'deactivation_type' => 'permanent',
                'reason' => 'Resigned',
            ]);
        $missingEndDate->assertStatus(422);

        // 2. Permanent deactivation succeeds with end_date & reason
        $permResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->patchJson("/api/v1/users/{$employee->id}/toggle-status", [
                'deactivation_type' => 'permanent',
                'end_date' => '2026-06-30',
                'reason' => 'Resigned for personal reasons',
            ]);

        $permResp->assertStatus(200);
        $this->assertFalse($permResp->json('data.is_active'));
        $this->assertEquals('permanent', $permResp->json('data.deactivation_type'));
        $this->assertEquals('2026-06-30', $permResp->json('data.end_date'));

        // 3. Rejoin attempt reusing old employee_code EMP-300 -> 422
        $reuseCodeResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->patchJson("/api/v1/users/{$employee->id}/toggle-status", [
                'employee_code' => 'EMP-300',
                'join_date' => '2026-09-01',
                'reason' => 'Rejoined company',
            ]);
        $reuseCodeResp->assertStatus(422);

        // 4. Rejoin with new employee_code & new join_date -> 200
        $rejoinResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->patchJson("/api/v1/users/{$employee->id}/toggle-status", [
                'employee_code' => 'EMP-301',
                'join_date' => '2026-09-01',
                'reason' => 'Rejoined as Senior Consultant',
            ]);

        $rejoinResp->assertStatus(200);
        $this->assertTrue($rejoinResp->json('data.is_active'));
        $this->assertEquals('EMP-301', $rejoinResp->json('data.employee_code'));
        $this->assertEquals('2026-09-01', $rejoinResp->json('data.join_date'));
        $this->assertNull($rejoinResp->json('data.end_date'));
        $this->assertNull($rejoinResp->json('data.deactivation_type'));

        // 5. Verify full history endpoint
        $historyResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson("/api/v1/users/{$employee->id}/employee-history");

        $historyResp->assertStatus(200);
        $this->assertCount(3, $historyResp->json('data.histories'));
        $this->assertEquals('rejoined', $historyResp->json('data.histories.0.action_type'));
        $this->assertEquals('permanent_inactive', $historyResp->json('data.histories.1.action_type'));
        $this->assertEquals('joined', $historyResp->json('data.histories.2.action_type'));
    }
}
