<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Country;
use App\Models\Customer;
use App\Models\Investment;
use App\Models\InvestmentPayout;
use App\Models\InvestmentProduct;
use App\Models\Province;
use App\Models\Region;
use App\Models\User;
use App\Models\Zone;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvestmentPayoutBulkSmsTest extends TestCase
{
    use RefreshDatabase;

    protected $adminUser;
    protected $branch;
    protected $product;
    protected $customerWithPhone;
    protected $customerWithoutPhone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\PermissionsSeeder::class);

        $superAdminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'api']);
        $superAdminRole->syncPermissions(Permission::all());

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

        $this->product = InvestmentProduct::create([
            'name' => 'Fixed Growth Plan',
            'code' => 'FGP001',
            'duration_months' => 12,
            'roi_percentage' => 12.0,
            'unit_head_commission_pct' => 5.0,
            'parent_commission_pct' => 2.0,
            'is_active' => true,
            'plan_type' => 'normal',
        ]);

        $this->customerWithPhone = Customer::create([
            'full_name' => 'Kamal Perera',
            'name_with_initials' => 'K. Perera',
            'customer_code' => 'CUST001',
            'email' => 'kamal@example.com',
            'phone_primary' => '0771234567',
            'date_of_birth' => '1990-01-01',
            'id_type' => 'nic',
            'id_number' => '901234567V',
            'is_active' => true,
            'branch_id' => $this->branch->id,
        ]);

        $this->customerWithoutPhone = Customer::create([
            'full_name' => 'Nimal Silva',
            'name_with_initials' => 'N. Silva',
            'customer_code' => 'CUST002',
            'email' => 'nimal@example.com',
            'phone_primary' => '',
            'date_of_birth' => '1991-01-01',
            'id_type' => 'nic',
            'id_number' => '911234567V',
            'is_active' => true,
            'branch_id' => $this->branch->id,
        ]);
    }

    public function test_send_bulk_sms_filters_by_date_range_and_sends_personalized_sms()
    {
        $inv1 = Investment::create([
            'policy_number' => 'CDP-HO-0001',
            'application_number' => 'APP-0001',
            'sales_code' => 'SC-0001',
            'customer_id' => $this->customerWithPhone->id,
            'investment_product_id' => $this->product->id,
            'branch_id' => $this->branch->id,
            'unit_head_id' => $this->adminUser->id,
            'investment_amount' => 100000,
            'payment_proof' => 'proof.jpg',
            'reservation_date' => '2026-11-27',
            'target_period_key' => '2026-11',
            'status' => 'approved',
            'created_by' => $this->adminUser->id,
        ]);

        $inv2 = Investment::create([
            'policy_number' => 'CDP-HO-0002',
            'application_number' => 'APP-0002',
            'sales_code' => 'SC-0002',
            'customer_id' => $this->customerWithoutPhone->id,
            'investment_product_id' => $this->product->id,
            'branch_id' => $this->branch->id,
            'unit_head_id' => $this->adminUser->id,
            'investment_amount' => 100000,
            'payment_proof' => 'proof.jpg',
            'reservation_date' => '2026-11-27',
            'target_period_key' => '2026-11',
            'status' => 'approved',
            'created_by' => $this->adminUser->id,
        ]);

        // Inside date range (unpaid)
        InvestmentPayout::create([
            'investment_id' => $inv1->id,
            'scheduled_date' => '2026-12-27',
            'amount' => 1000,
            'status' => 'unpaid',
        ]);

        // Inside date range (unpaid, no phone)
        InvestmentPayout::create([
            'investment_id' => $inv2->id,
            'scheduled_date' => '2026-12-28',
            'amount' => 1000,
            'status' => 'unpaid',
        ]);

        // Outside date range (should be excluded)
        InvestmentPayout::create([
            'investment_id' => $inv1->id,
            'scheduled_date' => '2027-01-27',
            'amount' => 1000,
            'status' => 'unpaid',
        ]);

        $smsMock = Mockery::mock(SmsService::class);
        $smsMock->shouldReceive('sendSms')
            ->once()
            ->withArgs(function ($phone, $message) {
                return $phone === '0771234567'
                    && str_contains($message, 'Dear Kamal Perera,')
                    && str_contains($message, 'Policy No: CDP-HO-0001')
                    && str_contains($message, 'Wednesday (2026.12.30)')
                    && str_contains($message, 'We apologize for any inconvenience caused.');
            })
            ->andReturn(true);

        $this->app->instance(SmsService::class, $smsMock);

        $token = auth('api')->login($this->adminUser);

        $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('/api/v1/investment-payouts/send-bulk-sms', [
                'start_date' => '2026-12-26',
                'end_date' => '2026-12-29',
                'credit_date' => 'Wednesday (2026.12.30)',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'status' => 'success',
            'data' => [
                'total_matched' => 2,
                'sent_count' => 1,
                'skipped_no_phone' => 1,
                'failed_count' => 0,
            ],
        ]);
    }
}
