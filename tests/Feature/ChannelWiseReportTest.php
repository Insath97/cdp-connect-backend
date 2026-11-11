<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Channel;
use App\Models\Country;
use App\Models\Customer;
use App\Models\Investment;
use App\Models\InvestmentProduct;
use App\Models\Level;
use App\Models\Province;
use App\Models\Region;
use App\Models\Target;
use App\Models\User;
use App\Models\Zone;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ChannelWiseReportTest extends TestCase
{
    use RefreshDatabase;

    protected $adminUser;
    protected $channelHead;
    protected $subordinate1;
    protected $subordinate2;
    protected $nonHierarchyUser;
    protected $channel1;
    protected $channel2;
    protected $branch;
    protected $product;
    protected $customer;
    protected $level;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        // Seed all permissions and levels
        $this->seed(\Database\Seeders\PermissionsSeeder::class);
        $this->seed(\Database\Seeders\LevelSeeder::class);

        // Setup Super Admin role
        $adminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'api']);
        $adminRole->syncPermissions(Permission::all());

        $this->adminUser = User::create([
            'name' => 'Super Admin User',
            'username' => 'super_admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('password'),
            'user_type' => 'admin',
            'is_head_office_user' => true,
            'employee_code' => 'ADM001',
            'id_type' => 'nic',
            'id_number' => '111111111V',
            'is_active' => true,
        ]);
        $this->adminUser->assignRole('Super Admin');

        // Geolocation setup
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
        $subLevel = Level::skip(1)->first();

        // Channel Head (Hierarchy User)
        $this->channelHead = User::create([
            'name' => 'Kamal Silva',
            'username' => 'kamal_head',
            'email' => 'kamal@example.com',
            'password' => bcrypt('password'),
            'user_type' => 'hierarchy',
            'level_id' => $this->level->id,
            'branch_id' => $this->branch->id,
            'employee_code' => 'CH001',
            'id_type' => 'nic',
            'id_number' => '222222222V',
            'is_active' => true,
        ]);

        // Subordinate 1 (Hierarchy User under Channel Head)
        $this->subordinate1 = User::create([
            'name' => 'Nimal Sub',
            'username' => 'nimal_sub',
            'email' => 'nimal@example.com',
            'password' => bcrypt('password'),
            'user_type' => 'hierarchy',
            'parent_user_id' => $this->channelHead->id,
            'level_id' => $subLevel->id,
            'branch_id' => $this->branch->id,
            'employee_code' => 'SUB001',
            'id_type' => 'nic',
            'id_number' => '333333333V',
            'is_active' => true,
        ]);

        // Subordinate 2 (Hierarchy User under Subordinate 1)
        $this->subordinate2 = User::create([
            'name' => 'Sunil Agent',
            'username' => 'sunil_agent',
            'email' => 'sunil@example.com',
            'password' => bcrypt('password'),
            'user_type' => 'hierarchy',
            'parent_user_id' => $this->subordinate1->id,
            'level_id' => $subLevel->id,
            'branch_id' => $this->branch->id,
            'employee_code' => 'SUB002',
            'id_type' => 'nic',
            'id_number' => '444444444V',
            'is_active' => true,
        ]);

        // Non-hierarchy user under Channel Head (e.g. staff/admin - should be excluded)
        $this->nonHierarchyUser = User::create([
            'name' => 'Staff Admin User',
            'username' => 'staff_user',
            'email' => 'staff@example.com',
            'password' => bcrypt('password'),
            'user_type' => 'admin',
            'parent_user_id' => $this->channelHead->id,
            'branch_id' => $this->branch->id,
            'employee_code' => 'STF001',
            'id_type' => 'nic',
            'id_number' => '555555555V',
            'is_active' => true,
        ]);

        // Channels
        $this->channel1 = Channel::create([
            'name' => 'Direct Sales Channel',
            'code' => 'DSC-01',
            'description' => 'Direct sales network',
            'is_active' => true,
            'channel_head_id' => $this->channelHead->id,
        ]);

        $this->channel2 = Channel::create([
            'name' => 'Corporate Channel',
            'code' => 'CORP-01',
            'description' => 'Corporate business channel',
            'is_active' => true,
            'channel_head_id' => null, // No head assigned
        ]);

        $this->product = InvestmentProduct::create([
            'name' => 'Fixed Growth Plan',
            'code' => 'FGP001',
            'duration_months' => 12,
            'roi_percentage' => 12.5,
            'unit_head_commission_pct' => 5.0,
            'parent_commission_pct' => 2.0,
            'is_active' => true,
            'plan_type' => 'normal',
        ]);

        $this->customer = Customer::create([
            'full_name' => 'Saman Perera',
            'name_with_initials' => 'S. Perera',
            'customer_code' => 'CUST001',
            'email' => 'saman@example.com',
            'phone_primary' => '0771234567',
            'date_of_birth' => '1995-01-01',
            'id_type' => 'nic',
            'id_number' => '666666666V',
            'is_active' => true,
        ]);
    }

    public function test_channel_wise_report_denies_unauthorized_access()
    {
        $response = $this->getJson('/api/v1/reports/channel-wise');
        $response->assertStatus(401);
    }

    public function test_channel_wise_report_defaults_to_all_active_channels_with_hierarchy_users_only()
    {
        $currentMonth = Carbon::now()->format('Y-m');

        // Create target for channel head and subordinate 1
        Target::create([
            'user_id' => $this->channelHead->id,
            'period_type' => 'month',
            'period_key' => $currentMonth,
            'target_amount' => 1000000,
            'achieved_amount' => 500000,
            'achievement_percentage' => 50,
            'remaining_amount' => 500000,
            'assigned_by' => $this->adminUser->id,
            'created_by' => $this->adminUser->id,
        ]);

        Target::create([
            'user_id' => $this->subordinate1->id,
            'period_type' => 'month',
            'period_key' => $currentMonth,
            'target_amount' => 500000,
            'achieved_amount' => 300000,
            'achievement_percentage' => 60,
            'remaining_amount' => 200000,
            'assigned_by' => $this->adminUser->id,
            'created_by' => $this->adminUser->id,
        ]);

        // Create investment for subordinate 2
        Investment::create([
            'policy_number' => 'POL0001',
            'application_number' => 'APP0001',
            'sales_code' => 'SC0001',
            'customer_id' => $this->customer->id,
            'investment_product_id' => $this->product->id,
            'branch_id' => $this->branch->id,
            'unit_head_id' => $this->subordinate2->id,
            'investment_amount' => 250000,
            'payment_proof' => 'proof.jpg',
            'reservation_date' => Carbon::now()->format('Y-m-d'),
            'target_period_key' => $currentMonth,
            'status' => 'approved',
            'created_by' => $this->adminUser->id,
        ]);

        $token = auth('api')->login($this->adminUser);

        $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/reports/channel-wise');

        $response->assertStatus(200);
        $response->assertJson([
            'status' => 'success',
            'message' => 'Channel-wise hierarchy report retrieved successfully',
        ]);

        $data = $response->json('data');
        $this->assertArrayHasKey('overall_summary', $data);
        $this->assertArrayHasKey('channels', $data);
        $this->assertCount(2, $data['channels']);

        // First channel: Direct Sales Channel with head
        $channel1Data = collect($data['channels'])->firstWhere('channel_id', $this->channel1->id);
        $this->assertNotNull($channel1Data);
        $this->assertEquals('Direct Sales Channel', $channel1Data['channel_name']);
        $this->assertNotNull($channel1Data['channel_head']);
        $this->assertEquals('Kamal Silva', $channel1Data['channel_head']['name']);
        $this->assertEquals('hierarchy', $channel1Data['channel_head']['user_type']);

        // Verify hierarchy only includes user_type = hierarchy (nonHierarchyUser must be excluded)
        $subordinatesList = $channel1Data['hierarchy_list'];
        $subordinateIds = array_column($subordinatesList, 'id');
        $this->assertContains($this->subordinate1->id, $subordinateIds);
        $this->assertContains($this->subordinate2->id, $subordinateIds);
        $this->assertNotContains($this->nonHierarchyUser->id, $subordinateIds);

        // Verify tree has subordinates
        $this->assertNotEmpty($channel1Data['hierarchy_tree']);
        $rootNode = $channel1Data['hierarchy_tree'][0];
        $this->assertEquals($this->channelHead->id, $rootNode['id']);
        $this->assertCount(1, $rootNode['subordinates']); // Subordinate 1 (nonHierarchyUser excluded)
        $this->assertEquals($this->subordinate1->id, $rootNode['subordinates'][0]['id']);
        $this->assertCount(1, $rootNode['subordinates'][0]['subordinates']); // Subordinate 2
        $this->assertEquals($this->subordinate2->id, $rootNode['subordinates'][0]['subordinates'][0]['id']);

        // Second channel: Corporate Channel (No Head)
        $channel2Data = collect($data['channels'])->firstWhere('channel_id', $this->channel2->id);
        $this->assertNotNull($channel2Data);
        $this->assertNull($channel2Data['channel_head']);
        $this->assertEquals('No Channel Head assigned.', $channel2Data['status_message']);
        $this->assertEmpty($channel2Data['hierarchy_tree']);
        $this->assertEmpty($channel2Data['hierarchy_list']);
    }

    public function test_channel_wise_report_filters_by_specific_channel()
    {
        $token = auth('api')->login($this->adminUser);

        $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson("/api/v1/reports/channel-wise?channel_id={$this->channel1->id}");

        $response->assertStatus(200);
        $data = $response->json('data');

        // When filtered by channel 1, only 1 channel should be in the array
        $this->assertCount(1, $data['channels']);
        $this->assertEquals($this->channel1->id, $data['channels'][0]['channel_id']);
        $this->assertEquals($this->channel1->id, $response->json('meta.applied_channel_id'));
    }

    public function test_channel_wise_report_returns_404_for_non_existent_channel()
    {
        $token = auth('api')->login($this->adminUser);

        $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/reports/channel-wise?channel_id=99999');

        $response->assertStatus(404);
        $response->assertJson([
            'status' => 'error',
            'message' => 'Selected channel not found.',
        ]);
    }
}
