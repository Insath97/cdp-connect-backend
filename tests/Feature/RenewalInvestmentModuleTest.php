<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Commission;
use App\Models\Country;
use App\Models\Customer;
use App\Models\ExpiredInvestment;
use App\Models\Investment;
use App\Models\InvestmentProduct;
use App\Models\Level;
use App\Models\Province;
use App\Models\Region;
use App\Models\RenewalOtp;
use App\Models\SystemSetting;
use App\Models\Target;
use App\Models\User;
use App\Models\Zone;
use App\Services\SmsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RenewalInvestmentModuleTest extends TestCase
{
    use RefreshDatabase;

    protected $adminUser;
    protected $parentAgent;
    protected $originalAgent;
    protected $newAgent;
    protected $inactiveAgent;
    protected $branch;
    protected $newBranch;
    protected $product;
    protected $customer;
    protected $expiredInvestmentRecord;
    protected $oldInvestment;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->seed(\Database\Seeders\PermissionsSeeder::class);
        $this->seed(\Database\Seeders\LevelSeeder::class);
        $this->seed(\Database\Seeders\SystemSettingSeeder::class);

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

        $this->newBranch = Branch::create([
            'name' => 'Kandy Branch',
            'code' => 'KDY',
            'address_line1' => 'No. 45, Peradeniya Road',
            'city' => 'Kandy',
            'zone_id' => $zone->id,
            'region_id' => $region->id,
            'province_id' => $province->id,
            'phone_primary' => '0812345678',
            'opening_date' => '2026-01-01',
            'is_active' => true,
        ]);

        // Use eligible hierarchy levels (e.g. 23=TL, 26=C)
        $tlLevel = Level::find(23) ?? Level::first();
        $cLevel = Level::find(26) ?? Level::first();

        $this->parentAgent = User::create([
            'name' => 'Parent Leader',
            'username' => 'parent_leader',
            'email' => 'parent@example.com',
            'password' => bcrypt('password'),
            'user_type' => 'hierarchy',
            'level_id' => $tlLevel->id,
            'branch_id' => $this->branch->id,
            'employee_code' => 'TL001',
            'id_type' => 'nic',
            'id_number' => '111111111V',
            'is_active' => true,
        ]);

        $this->originalAgent = User::create([
            'name' => 'Original Agent',
            'username' => 'orig_agent',
            'email' => 'orig@example.com',
            'password' => bcrypt('password'),
            'user_type' => 'hierarchy',
            'parent_user_id' => $this->parentAgent->id,
            'level_id' => $cLevel->id,
            'branch_id' => $this->branch->id,
            'employee_code' => 'AG001',
            'id_type' => 'nic',
            'id_number' => '222222222V',
            'is_active' => true,
        ]);

        $this->newAgent = User::create([
            'name' => 'New Active Agent',
            'username' => 'new_agent',
            'email' => 'new@example.com',
            'password' => bcrypt('password'),
            'user_type' => 'hierarchy',
            'parent_user_id' => $this->parentAgent->id,
            'level_id' => $cLevel->id,
            'branch_id' => $this->branch->id,
            'employee_code' => 'AG002',
            'id_type' => 'nic',
            'id_number' => '333333333V',
            'is_active' => true,
        ]);

        $this->inactiveAgent = User::create([
            'name' => 'Inactive Agent',
            'username' => 'inact_agent',
            'email' => 'inact@example.com',
            'password' => bcrypt('password'),
            'user_type' => 'hierarchy',
            'level_id' => $cLevel->id,
            'branch_id' => $this->branch->id,
            'employee_code' => 'AG003',
            'id_type' => 'nic',
            'id_number' => '444444444V',
            'is_active' => false,
        ]);

        $customReservationDate = Carbon::now()->addMonth()->startOfMonth()->addDays(14);
        $customPeriodKey = $customReservationDate->format('Y-m');
        foreach ([$this->parentAgent, $this->originalAgent, $this->newAgent] as $agent) {
            Target::create([
                'user_id' => $agent->id,
                'period_type' => 'month',
                'period_key' => $customPeriodKey,
                'target_amount' => 1000000,
                'achieved_amount' => 0,
                'current_amount' => 1000000,
                'achievement_percentage' => 0,
                'assigned_by' => $this->adminUser->id,
                'created_by' => $this->adminUser->id,
            ]);
        }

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

        $this->customer = Customer::create([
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

        $this->oldInvestment = Investment::create([
            'policy_number' => 'CDP-COL-00000001',
            'application_number' => 'APP-COL-25010001',
            'sales_code' => 'COL-0001',
            'customer_id' => $this->customer->id,
            'investment_product_id' => $this->product->id,
            'branch_id' => $this->branch->id,
            'unit_head_id' => $this->originalAgent->id,
            'investment_amount' => 100000.00,
            'bank' => 'Commercial Bank',
            'payment_type' => 'full_payment',
            'business_type' => 'bank_deposit',
            'payment_proof' => 'proof.jpg',
            'reservation_date' => '2025-01-01',
            'target_period_key' => '2025-01',
            'status' => 'expired',
            'created_by' => $this->adminUser->id,
        ]);

        $this->expiredInvestmentRecord = ExpiredInvestment::create([
            'investment_id' => $this->oldInvestment->id,
            'customer_id' => $this->customer->id,
            'branch_id' => $this->branch->id,
            'investment_amount' => 100000.00,
            'status' => 'unpaid',
            'verification_status' => 'unverified',
        ]);
    }

    public function test_system_settings_can_be_retrieved_and_updated()
    {
        $token = auth('api')->login($this->adminUser);

        $updateResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson('/api/v1/system-settings', [
                'settings' => [
                    'renewal_bonus_percentage' => '3.50',
                    'renewal_commission_percentage' => '1.50',
                    'renewal_override_commission_percentage' => '10.00',
                ],
            ]);

        $updateResp->assertStatus(200);
        $this->assertEquals('3.50', SystemSetting::getSetting('renewal_bonus_percentage'));
        $this->assertEquals('1.50', SystemSetting::getSetting('renewal_commission_percentage'));
        $this->assertEquals('10.00', SystemSetting::getSetting('renewal_override_commission_percentage'));
    }

    public function test_full_renewal_otp_clone_hide_from_expired_and_approve_flow()
    {
        $token = auth('api')->login($this->adminUser);

        // 1. Configure system settings: 2.5% renewal bonus, 1.5% renewal commission, 10% renewal override commission (ORC)
        SystemSetting::setSetting('renewal_bonus_percentage', '2.50');
        SystemSetting::setSetting('renewal_commission_percentage', '1.50');
        SystemSetting::setSetting('renewal_override_commission_percentage', '10.00');

        // 2. Inactive agent blocked on send-otp
        $inactiveResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/renewals/{$this->expiredInvestmentRecord->id}/send-otp", [
                'unit_head_id' => $this->inactiveAgent->id,
            ]);
        $inactiveResp->assertStatus(422);

        // 3. Mock SmsService & send OTP with new active agent
        $smsMock = Mockery::mock(SmsService::class);
        $smsMock->shouldReceive('sendSms')->twice()->andReturn(true);
        $this->app->instance(SmsService::class, $smsMock);

        $customReservationDate = Carbon::now()->addMonth()->startOfMonth()->addDays(14);
        $customReservationDateStr = $customReservationDate->toDateString();
        $customPeriodKey = $customReservationDate->format('Y-m');

        $otpResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/renewals/{$this->expiredInvestmentRecord->id}/send-otp", [
                'unit_head_id' => $this->newAgent->id,
                'branch_id' => $this->newBranch->id,
                'reservation_date' => $customReservationDateStr,
            ]);
        $otpResp->assertStatus(200);

        // Immediate resend before 3 minutes should be rate-limited (429)
        $cooldownResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/renewals/{$this->expiredInvestmentRecord->id}/resend-otp", [
                'unit_head_id' => $this->newAgent->id,
                'branch_id' => $this->newBranch->id,
                'reservation_date' => $customReservationDateStr,
            ]);
        $cooldownResp->assertStatus(429);

        // Simulate 4 minutes elapsed and resend OTP
        RenewalOtp::where('expired_investment_id', $this->expiredInvestmentRecord->id)
            ->update(['created_at' => Carbon::now()->subMinutes(4)]);

        $resendResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/renewals/{$this->expiredInvestmentRecord->id}/resend-otp", [
                'unit_head_id' => $this->newAgent->id,
                'branch_id' => $this->newBranch->id,
                'reservation_date' => $customReservationDateStr,
            ]);
        $resendResp->assertStatus(200);
        $this->assertTrue($resendResp->json('data.is_resent'));

        $otpRecord = RenewalOtp::where('expired_investment_id', $this->expiredInvestmentRecord->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($otpRecord);
        $this->assertTrue($otpRecord->is_resent);

        // 4. Verify OTP & clone investment with new branch & custom reservation_date
        $verifyResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/renewals/{$this->expiredInvestmentRecord->id}/verify", [
                'otp' => $otpRecord->otp,
                'unit_head_id' => $this->newAgent->id,
                'branch_id' => $this->newBranch->id,
                'reservation_date' => $customReservationDateStr,
            ]);

        $verifyResp->assertStatus(201);
        $newInvId = $verifyResp->json('data.new_investment.id');

        // Original amount only! Bonus stored separately; new branch & reservation_date applied
        $this->assertEquals(100000.00, (float) $verifyResp->json('data.new_investment.investment_amount'));
        $this->assertTrue($verifyResp->json('data.new_investment.is_renewal'));
        $this->assertEquals('pending', $verifyResp->json('data.new_investment.status'));
        $this->assertEquals($this->newAgent->id, $verifyResp->json('data.new_investment.unit_head_id'));
        $this->assertEquals($this->newBranch->id, $verifyResp->json('data.new_investment.branch_id'));
        $this->assertEquals($customPeriodKey, $verifyResp->json('data.new_investment.target_period_key'));
        $this->assertStringStartsWith('APP-KDY-', $verifyResp->json('data.new_investment.application_number'));
        $this->assertStringStartsWith('KDY-', $verifyResp->json('data.new_investment.sales_code'));
        $this->assertEquals(2500.00, (float) $verifyResp->json('data.renewal_bonus_amount'));

        // 5. Verify renewed investment is hidden from Expired Business AND Renewals eligible list
        $expiredListResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/expired-business');
        $expiredListResp->assertStatus(200);
        $this->assertCount(0, $expiredListResp->json('data.data'));

        $renewalsListResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/renewals');
        $renewalsListResp->assertStatus(200);
        $this->assertCount(0, $renewalsListResp->json('data.data'));

        // 6. Approve the cloned renewal investment via standard InvestmentController::approve
        $approveResp = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->patchJson("/api/v1/investments/{$newInvId}/approve");
        $approveResp->assertStatus(200);

        // 7. Verify Commissions: renewal commission for newAgent (1.5% of 100,000 = 1,500) + parent ORC (10% of 1,500 = 150)
        $commissions = Commission::where('investment_id', $newInvId)->get();
        $this->assertCount(2, $commissions);

        $unitHeadComm = $commissions->firstWhere('tier', 'unit_head');
        $parentComm = $commissions->firstWhere('tier', 'parent');

        $this->assertNotNull($unitHeadComm);
        $this->assertEquals($this->newAgent->id, $unitHeadComm->user_id);
        $this->assertEquals(1500.00, (float) $unitHeadComm->commission_amount);

        $this->assertNotNull($parentComm);
        $this->assertEquals($this->parentAgent->id, $parentComm->user_id);
        $this->assertEquals(150.00, (float) $parentComm->commission_amount);

        // 8. Verify Hierarchy Targets reduced as usual for the custom reservation_date's period
        $newAgentTarget = Target::where('user_id', $this->newAgent->id)->where('period_key', $customPeriodKey)->first();
        $parentTarget = Target::where('user_id', $this->parentAgent->id)->where('period_key', $customPeriodKey)->first();

        $this->assertEquals(100000.00, (float) $newAgentTarget->achieved_amount);
        $this->assertEquals(900000.00, (float) $newAgentTarget->current_amount);
        $this->assertEquals(100000.00, (float) $parentTarget->achieved_amount);
        $this->assertEquals(900000.00, (float) $parentTarget->current_amount);
    }
}
