<?php

use App\Http\Controllers\V1\ActivityLogController;
use App\Http\Controllers\V1\AuthController;
use App\Http\Controllers\V1\CountryController;
use App\Http\Controllers\V1\InvestmentController;
use App\Http\Controllers\V1\PermissionController;
use App\Http\Controllers\V1\ProvinceController;
use App\Http\Controllers\V1\RegionController;
use App\Http\Controllers\V1\RoleController;
use App\Http\Controllers\V1\ZoneController;
use App\Http\Controllers\V1\BranchController;
use App\Http\Controllers\V1\CustomerController;
use App\Http\Controllers\V1\UserController;
use App\Http\Controllers\V1\InvestmentProductController;
use App\Http\Controllers\V1\LevelController;
use App\Http\Controllers\V1\TargetController;
use App\Http\Controllers\V1\TargetProgressController;
use App\Http\Controllers\V1\QuotationController;
use App\Http\Controllers\V1\ReceiptController;
use App\Http\Controllers\V1\DashboardController;
use App\Http\Controllers\V1\ProfileController;
use App\Http\Controllers\V1\ReportController;
use App\Http\Controllers\V1\ImportController;
use App\Http\Controllers\V1\DatabaseController;
use App\Http\Controllers\V1\SmsController;
use App\Http\Controllers\V1\MaintenanceController;
use App\Http\Controllers\V1\InvestmentPayoutController;
use App\Http\Controllers\V1\WelcomeCallController;
use App\Http\Controllers\V1\LegalController;
use App\Http\Controllers\V1\BillingController;
use App\Http\Controllers\V1\ExpiredBusinessController;
use App\Http\Controllers\V1\InvestmentNocController;
use App\Http\Controllers\V1\ChannelController;
use App\Http\Controllers\V1\RenewalController;
use App\Http\Controllers\V1\SystemSettingController;
use Illuminate\Support\Facades\Route;

/* public routes */

Route::prefix('v1')->group(function () {
    Route::post('login', [AuthController::class, 'login']);
});


/* protected routes */
Route::middleware(['auth:api'])->prefix('v1')->group(function () {

    Route::post('logout', [AuthController::class, 'logout']);
    Route::get('me', [AuthController::class, 'me']);

    // Profile Routes
    Route::get('profile', [ProfileController::class, 'show']);
    Route::patch('profile', [ProfileController::class, 'update']);
    // Alias for PUT if preferred
    Route::put('profile', [ProfileController::class, 'update']);
    Route::patch('profile/change-password', [ProfileController::class, 'changePassword']);

    Route::get('dashboard', [DashboardController::class, 'index']);
    Route::get('dashboard/top-performance', [DashboardController::class, 'topPerformance']);

    Route::get('permissions/list', [PermissionController::class, 'getAvailablePermissions']);
    Route::apiResource('permissions', PermissionController::class);

    Route::get('roles/list/', [RoleController::class, 'getAvailableRoles']);
    Route::apiResource('roles', RoleController::class);

    Route::get('levels/list', [LevelController::class, 'getAvailableLevels']);
    Route::apiResource('levels', LevelController::class);

    Route::get('countries/list', [CountryController::class, 'getAvailableCountries']);
    Route::apiResource('countries', CountryController::class);
    Route::patch('countries/{id}/toggle-status', [CountryController::class, 'toggleStatus']);

    Route::get('provinces/list', [ProvinceController::class, 'getAvailableProvinces']);
    Route::apiResource('provinces', ProvinceController::class);
    Route::patch('provinces/{id}/toggle-status', [ProvinceController::class, 'toggleStatus']);

    Route::get('regions/list', [RegionController::class, 'getAvailableRegions']);
    Route::apiResource('regions', RegionController::class);
    Route::patch('regions/{id}/toggle-status', [RegionController::class, 'toggleStatus']);

    Route::get('zones/list', [ZoneController::class, 'getAvailableZones']);
    Route::apiResource('zones', ZoneController::class);
    Route::patch('zones/{id}/toggle-status', [ZoneController::class, 'toggleStatus']);

    Route::get('branches/list', [BranchController::class, 'getAvailableBranches']);
    Route::apiResource('branches', BranchController::class);
    Route::patch('branches/{id}/toggle-status', [BranchController::class, 'toggleStatus']);

    Route::get('channels/list', [ChannelController::class, 'getAvailableChannels']);
    Route::get('channels/available-heads', [ChannelController::class, 'getAvailableHeads']);
    Route::apiResource('channels', ChannelController::class);
    Route::patch('channels/{id}/toggle-status', [ChannelController::class, 'toggleStatus']);
    Route::patch('channels/{id}/channel-head', [ChannelController::class, 'changeHead']);

    Route::get('users/hierarchy-list', [UserController::class, 'getHierarchyUsersByBranch']);
    Route::get('users/list', [UserController::class, 'getAvailableUsers']);
    Route::apiResource('users', UserController::class);
    Route::patch('users/{id}/toggle-status', [UserController::class, 'toggleStatus']);
    Route::get('users/{id}/employee-history', [UserController::class, 'employeeHistory']);
    Route::get('employee-histories', [UserController::class, 'allEmployeeHistories']);

    Route::get('investment-products/list', [InvestmentProductController::class, 'getAvailableInvestmentProducts']);
    Route::apiResource('investment-products', InvestmentProductController::class);
    Route::patch('investment-products/{id}/toggle-status', [InvestmentProductController::class, 'toggleStatus']);

    Route::apiResource('targets', TargetController::class);
    Route::get('my-targets', [TargetController::class, 'myTargets']);
    Route::post('targets/bulk-setup', [TargetController::class, 'bulkSetup']);
    Route::patch('targets/{id}/active', [TargetController::class, 'markActive']);
    Route::patch('targets/{id}/achieved', [TargetController::class, 'markAchieved']);
    Route::patch('targets/{id}/expired', [TargetController::class, 'markExpired']);

    Route::apiResource('customers', CustomerController::class);
    Route::patch('customers/{id}/restore', [CustomerController::class, 'restore']);
    Route::delete('customers/{id}/force', [CustomerController::class, 'forceDelete']);
    Route::patch('customers/{id}/toggle-status', [CustomerController::class, 'toggleStatus']);

    Route::apiResource('quotations', QuotationController::class);
    Route::patch('quotations/{id}/restore', [QuotationController::class, 'restore']);
    Route::delete('quotations/{id}/force', [QuotationController::class, 'forceDelete']);
    Route::patch('quotations/{id}/toggle-status', [QuotationController::class, 'toggleStatus']);

    Route::get('investments/maturity-report', [InvestmentController::class, 'investorMaturity']);
    Route::apiResource('investments', InvestmentController::class);
    Route::post('investments/recalculate-payouts', [InvestmentController::class, 'recalculatePayouts']);
    Route::patch('investments/{id}/approve', [InvestmentController::class, 'approve']);
    Route::post('investments/{id}/cancel', [InvestmentController::class, 'cancel']);
    Route::post('investments/{id}/terminate', [InvestmentController::class, 'terminate']);
    Route::delete('investments/{id}/approved-delete', [InvestmentController::class, 'destroyApprovedInvestement']);
    Route::get('investments/{id}/certificate', [InvestmentController::class, 'printCertificate']);

    Route::get('legals-investments', [LegalController::class, 'invesmentIndex']);
    Route::get('legals-investments/{id}', [LegalController::class, 'invesmentShow']);
    Route::apiResource('legals', LegalController::class);

    // Welcome Call Routes
    Route::get('welcome-calls', [WelcomeCallController::class, 'index']);
    Route::get('welcome-calls/{id}', [WelcomeCallController::class, 'show']);
    Route::patch('welcome-calls/{id}/status', [WelcomeCallController::class, 'updateStatus']);

    // Billing Routes
    Route::get('billings', [BillingController::class, 'index']);
    Route::get('billings/{id}', [BillingController::class, 'show']);
    Route::patch('billings/{id}/status', [BillingController::class, 'updateStatus']);

    // Renewal Routes
    Route::get('renewals', [RenewalController::class, 'index']);
    Route::get('renewals/{id}', [RenewalController::class, 'show']);
    Route::post('renewals/{id}/send-otp', [RenewalController::class, 'sendOtp']);
    Route::post('renewals/{id}/resend-otp', [RenewalController::class, 'resendOtp']);
    Route::post('renewals/{id}/verify', [RenewalController::class, 'verifyAndRenew']);

    // System Settings Routes
    Route::get('system-settings', [SystemSettingController::class, 'index']);
    Route::put('system-settings', [SystemSettingController::class, 'update']);

    // Investment Payouts
    Route::get('investment-payouts', [InvestmentPayoutController::class, 'index']);
    Route::post('investment-payouts/sync-legacy', [InvestmentPayoutController::class, 'generateLegacyPayouts']);
    Route::post('investment-payouts/send-bulk-sms', [InvestmentPayoutController::class, 'sendBulkSms']);
    Route::patch('investment-payouts/{id}/status', [InvestmentPayoutController::class, 'updateStatus']);

    // Expired Business Routes
    Route::get('expired-business', [ExpiredBusinessController::class, 'index']);
    Route::post('expired-business/sync', [ExpiredBusinessController::class, 'syncExpiredBusiness']);
    Route::get('expired-business/{id}', [ExpiredBusinessController::class, 'show']);
    Route::post('expired-business/{id}/send-otp', [ExpiredBusinessController::class, 'sendOtp']);
    Route::post('expired-business/{id}/verify-investment', [ExpiredBusinessController::class, 'verifyInvestment']);
    Route::get('expired-business/{id}/noc', [ExpiredBusinessController::class, 'getNocCertificate']);
    Route::post('expired-business/{id}/payment', [ExpiredBusinessController::class, 'updatePayment']);
    Route::patch('expired-business/{id}/status', [ExpiredBusinessController::class, 'updatePayment']);

    // Investment NOC Routes
    Route::get('investment-nocs', [InvestmentNocController::class, 'index']);
    Route::get('investment-nocs/{id}', [InvestmentNocController::class, 'show']);

    Route::get('target-progress', [TargetProgressController::class, 'index']);
    Route::get('target-progress/{period_key}', [TargetProgressController::class, 'show']);

    Route::apiResource('receipts', ReceiptController::class)->only(['store', 'show']);
    Route::get('investments/{investmentId}/receipts', [ReceiptController::class, 'indexByInvestment']);

    Route::get('reports/hierarchy', [ReportController::class, 'index']);
    Route::get('reports/agent-performance', [ReportController::class, 'agentPerformance']);
    Route::get('reports/hierarchy-performance', [ReportController::class, 'hierarchyPerformance']);
    Route::get('reports/hierarchy-detailed', [ReportController::class, 'hierarchyDetailedReport']);
    Route::get('reports/hierarchy-date-wise', [ReportController::class, 'hierarchyDateWiseReport']);
    Route::get('reports/investor-maturity', [ReportController::class, 'investorMaturity']);
    Route::get('reports/plan-wise-hierarchy', [ReportController::class, 'planWiseHierarchyReport']);
    Route::get('reports/plan-wise-admin', [ReportController::class, 'planWiseAdminReport']);
    Route::get('reports/channel-wise', [ReportController::class, 'channelWiseReport']);
    Route::get('reports/customer-investments-maturity', [ReportController::class, 'customerInvestmentsMaturityReport']);
    Route::get('reports/welcome-call', [ReportController::class, 'welcomeCallReport']);
    Route::get('reports/hierarchy/{id}', [ReportController::class, 'show']);

    // Report Snapshots Management (The "Common Button" endpoints)
    Route::get('reports/snapshots', [ReportController::class, 'listSnapshots']);
    Route::post('reports/snapshots/generate', [ReportController::class, 'generateSnapshots']);
    Route::delete('reports/snapshots/{id}', [ReportController::class, 'deleteSnapshot']);

    Route::get('imports/tables/list', [ImportController::class, 'listTables']);
    Route::get('imports', [ImportController::class, 'index']);
    Route::post('imports/{table}', [ImportController::class, 'import']);

    // Database Management
    Route::get('database/export', [DatabaseController::class, 'export']);
    Route::post('database/import', [DatabaseController::class, 'import']);

    // Bulk SMS Public API
    Route::post('sms/send', [SmsController::class, 'send']);
    Route::post('sms/import-send', [SmsController::class, 'importAndSend']);
    Route::post('sms/send-to-all', [SmsController::class, 'sendToAllCustomers']);

    // Maintenance Routes
    Route::post('maintenance/recalculate-targets', [MaintenanceController::class, 'recalculateTargets']);

    // Activity Log Routes
    Route::get('activity-logs', [ActivityLogController::class, 'index']);
    Route::get('activity-logs/{id}', [ActivityLogController::class, 'show']);
});
