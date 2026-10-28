<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Country;
use App\Models\Customer;
use App\Models\CustomerBankDetail;
use App\Models\ExpiredInvestment;
use App\Models\Investment;
use App\Models\InvestmentNoc;
use App\Models\InvestmentProduct;
use App\Models\Province;
use App\Models\Region;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvestmentNocModuleTest extends TestCase
{
    use RefreshDatabase;

    protected $adminUser;
    protected $adminToken;
    protected $normalUser;
    protected $customer;
    protected $product;
    protected $branch;

    protected function setUp(): void
    {
        parent::setUp();

        // Create permissions
        $permissions = [
            'NOC Index',
            'NOC Show',
        ];
        foreach ($permissions as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'api'], ['group_name' => 'NOC Management Permissions']);
        }

        $superAdminRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'api']);
        $superAdminRole->syncPermissions($permissions);

        // Create admin user
        $this->adminUser = User::create([
            'name' => 'Admin User',
            'username' => 'admin_user',
            'email' => 'admin@cdp.lk',
            'password' => bcrypt('password'),
            'user_type' => 'admin',
            'is_active' => true,
            'can_login' => true,
        ]);
        $this->adminUser->assignRole($superAdminRole);
        $this->adminToken = auth('api')->login($this->adminUser);

        // Create normal user without permissions
        $this->normalUser = User::create([
            'name' => 'Hierarchy User',
            'username' => 'hierarchy_user',
            'email' => 'hierarchy@cdp.lk',
            'password' => bcrypt('password'),
            'user_type' => 'hierarchy',
            'is_active' => true,
            'can_login' => true,
        ]);

        // Create geolocation models
        $country = Country::create([
            'name' => 'Sri Lanka',
            'code' => 'LK',
            'is_active' => true,
        ]);

        $province = Province::create([
            'name' => 'Western Province',
            'code' => 'WP',
            'country_id' => $country->id,
            'is_active' => true,
        ]);

        $zone = Zone::create([
            'name' => 'Colombo Zone',
            'code' => 'ZONE-COL',
            'province_id' => $province->id,
            'is_active' => true,
        ]);

        $region = Region::create([
            'name' => 'Colombo Region',
            'code' => 'REG-COL',
            'zone_id' => $zone->id,
            'is_active' => true,
        ]);

        $this->branch = Branch::create([
            'name' => 'Colombo Central',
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

        $this->customer = Customer::create([
            'full_name' => 'Kamal Perera',
            'name_with_initials' => 'K. Perera',
            'customer_code' => 'CUST0099',
            'id_type' => 'nic',
            'id_number' => '199012345678',
            'date_of_birth' => '1990-01-01',
            'phone_primary' => '0771234567',
        ]);

        CustomerBankDetail::create([
            'customer_id' => $this->customer->id,
            'bank_name' => 'Commercial Bank',
            'branch_name' => 'Kollupitiya',
            'account_number' => '1234567890',
        ]);

        $this->product = InvestmentProduct::create([
            'name' => 'Gold Maturity Plan',
            'code' => 'GMP-12',
            'roi_percentage' => 15.00,
            'duration_months' => 12,
            'is_active' => true,
        ]);
    }

    protected function adminHeaders(): array
    {
        return ['Authorization' => "Bearer {$this->adminToken}"];
    }

    protected function createNoc(float $amount = 500000.00, string $status = 'verified'): InvestmentNoc
    {
        $investment = Investment::create([
            'policy_number' => 'POL-' . uniqid(),
            'application_number' => 'APP-' . uniqid(),
            'sales_code' => 'SC-' . uniqid(),
            'reservation_date' => now()->subMonths(13)->format('Y-m-d'),
            'target_period_key' => now()->subMonths(13)->format('Y-m'),
            'customer_id' => $this->customer->id,
            'branch_id' => $this->branch->id,
            'investment_product_id' => $this->product->id,
            'investment_amount' => $amount,
            'initial_payment' => $amount,
            'unit_head_id' => $this->adminUser->id,
            'status' => 'expired',
            'created_by' => $this->adminUser->id,
        ]);

        $expired = ExpiredInvestment::create([
            'investment_id' => $investment->id,
            'customer_id' => $this->customer->id,
            'branch_id' => $this->branch->id,
            'investment_amount' => $amount,
            'status' => 'unpaid',
            'verification_status' => $status,
        ]);

        return InvestmentNoc::create([
            'investment_id' => $investment->id,
            'expired_investment_id' => $expired->id,
            'customer_id' => $this->customer->id,
            'noc_number' => 'NOC-' . now()->format('Ym') . '-' . str_pad((string) $investment->id, 5, '0', STR_PAD_LEFT),
            'witness_one_name' => 'Witness One',
            'witness_one_nic' => '198511112222',
            'witness_two_name' => 'Witness Two',
            'witness_two_nic' => '198633334444',
            'investment_amount' => $amount,
            'investment_amount_in_words' => 'Five Hundred Thousand Rupees Only',
            'reservation_date' => now()->subMonths(13)->format('Y-m-d'),
            'expired_date' => now()->subMonth()->format('Y-m-d'),
            'maturity_amount' => $amount * 1.15,
            'total_amount' => $amount * 1.15,
            'verification_status' => $status,
            'verified_at' => now(),
            'verified_by' => $this->adminUser->id,
            'remarks' => 'Settlement NOC issued',
        ]);
    }

    /** @test */
    public function test_it_lists_all_noc_records_with_summary_statistics()
    {
        $noc1 = $this->createNoc(500000.00, 'verified');
        $noc2 = $this->createNoc(300000.00, 'pending');

        $response = $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v1/investment-nocs');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'message',
                'stats' => [
                    'total_noc_count',
                    'total_verified_count',
                    'total_pending_count',
                    'total_rejected_count',
                    'total_investment_amount',
                    'total_maturity_amount',
                    'total_amount',
                ],
                'data' => [
                    'data' => [
                        '*' => [
                            'id',
                            'noc_number',
                            'investment_amount',
                            'maturity_amount',
                            'verification_status',
                            'witness_one_name',
                            'witness_two_name',
                            'customer' => [
                                'full_name',
                                'customer_code',
                            ],
                            'investment' => [
                                'policy_number',
                                'branch',
                                'investment_product',
                            ],
                        ],
                    ],
                ],
            ]);

        $responseData = $response->json();
        $this->assertEquals(2, $responseData['stats']['total_noc_count']);
        $this->assertEquals(1, $responseData['stats']['total_verified_count']);
        $this->assertEquals(1, $responseData['stats']['total_pending_count']);
        $this->assertEquals(800000.00, $responseData['stats']['total_investment_amount']);
    }

    /** @test */
    public function test_it_filters_noc_by_verification_status()
    {
        $this->createNoc(500000.00, 'verified');
        $this->createNoc(300000.00, 'pending');

        $response = $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v1/investment-nocs?verification_status=verified');

        $response->assertStatus(200);
        $items = $response->json('data.data');
        $this->assertCount(1, $items);
        $this->assertEquals('verified', $items[0]['verification_status']);
    }

    /** @test */
    public function test_it_filters_noc_by_search_query()
    {
        $noc = $this->createNoc(500000.00, 'verified');

        // Search by noc_number
        $response = $this->withHeaders($this->adminHeaders())
            ->getJson("/api/v1/investment-nocs?search={$noc->noc_number}");

        $response->assertStatus(200);
        $items = $response->json('data.data');
        $this->assertCount(1, $items);
        $this->assertEquals($noc->noc_number, $items[0]['noc_number']);

        // Search by customer full name
        $responseCustomer = $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v1/investment-nocs?search=Kamal');

        $responseCustomer->assertStatus(200);
        $this->assertCount(1, $responseCustomer->json('data.data'));
    }

    /** @test */
    public function test_it_shows_complete_noc_details_by_id_or_noc_number()
    {
        $noc = $this->createNoc(600000.00, 'verified');

        // By ID
        $responseById = $this->withHeaders($this->adminHeaders())
            ->getJson("/api/v1/investment-nocs/{$noc->id}");

        $responseById->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.noc_number', $noc->noc_number)
            ->assertJsonPath('data.customer.full_name', $this->customer->full_name)
            ->assertJsonPath('data.witness_one_name', 'Witness One')
            ->assertJsonPath('data.witness_two_name', 'Witness Two');

        // By noc_number
        $responseByNumber = $this->withHeaders($this->adminHeaders())
            ->getJson("/api/v1/investment-nocs/{$noc->noc_number}");

        $responseByNumber->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.id', $noc->id);
    }

    /** @test */
    public function test_it_returns_404_when_noc_not_found()
    {
        $response = $this->withHeaders($this->adminHeaders())
            ->getJson('/api/v1/investment-nocs/999999');

        $response->assertStatus(404)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', 'NOC record not found.');
    }

    /** @test */
    public function test_it_denies_access_without_proper_permissions()
    {
        $token = auth('api')->login($this->normalUser);

        $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/investment-nocs');

        $response->assertStatus(403);
    }
}
