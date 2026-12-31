<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\ExpiredInvestment;
use App\Models\Investment;
use App\Models\RenewalOtp;
use App\Models\SystemSetting;
use App\Models\Target;
use App\Models\User;
use App\Services\SmsService;
use App\Traits\ActivityLogTrait;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RenewalController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Renewal Index', only: ['index', 'show']),
            new Middleware('permission:Renewal Create', only: ['sendOtp', 'resendOtp', 'verifyAndRenew']),
        ];
    }

    /**
     * List eligible expired investments for renewal.
     * Excludes already renewed or already paid expired investments.
     */
    public function index(Request $request)
    {
        try {
            $user = Auth::guard('api')->user();
            $perPage = (int) $request->get('per_page', 15);

            // 1. Ensure any expired investments missing an ExpiredInvestment record are synced
            $this->ensureExpiredInvestmentsSynchronized();

            // 2. Base query
            $query = ExpiredInvestment::with([
                'investment:id,policy_number,application_number,sales_code,reservation_date,investment_amount,business_type,payment_type,status,customer_id,branch_id,investment_product_id,beneficiary_id,customer_bank_detail_id,created_by,unit_head_id,investment_type',
                'investment.customer:id,full_name,customer_code,id_number,phone_primary,phone_secondary',
                'investment.branch:id,name,code',
                'investment.investmentProduct:id,name,code,duration_months,roi_percentage',
                'investment.unitHead:id,name,employee_code,is_active',
                'branch:id,name,code',
            ])
                ->where('is_renewed', false)
                ->where('status', '!=', 'paid')
                ->whereHas('investment', function ($q) {
                    $q->where('status', 'expired');
                });

            // 3. Hierarchy / Branch Visibility Logic (same as InvestmentController / ExpiredBusinessController)
            if ($user->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $user->assignedBranches()->pluck('branches.id')->toArray();
                $query->whereIn('branch_id', $assignedBranchIds);
            } elseif (!$user->hasRole('Super Admin') && ($user->user_type !== 'admin')) {
                $descendantIds = $user->getAllDescendantIds();
                $accessibleUserIds = array_merge([$user->id], $descendantIds);
                $query->whereHas('investment', function ($q) use ($accessibleUserIds) {
                    $q->whereIn('created_by', $accessibleUserIds);
                });
            }

            // 4. Filters
            if ($request->filled('branch_id')) {
                $query->where('branch_id', $request->branch_id);
            }

            if ($request->filled('search')) {
                $search = $request->search;
                $query->whereHas('investment', function ($q) use ($search) {
                    $q->where('policy_number', 'like', "%{$search}%")
                        ->orWhere('application_number', 'like', "%{$search}%")
                        ->orWhereHas('customer', function ($cq) use ($search) {
                            $cq->where('full_name', 'like', "%{$search}%")
                                ->orWhere('id_number', 'like', "%{$search}%")
                                ->orWhere('customer_code', 'like', "%{$search}%");
                        });
                });
            }

            $bonusPct = (float) SystemSetting::getSetting('renewal_bonus_percentage', 0);
            $commissionPct = (float) SystemSetting::getSetting('renewal_commission_percentage', 0);
            $overrideCommissionPct = (float) SystemSetting::getSetting('renewal_override_commission_percentage', 0);

            $records = $query->orderBy('id', 'desc')->paginate($perPage);

            $records->getCollection()->transform(function ($item) use ($bonusPct, $commissionPct, $overrideCommissionPct) {
                $originalAmount = (float) ($item->investment->investment_amount ?? $item->investment_amount ?? 0);
                $item->renewal_preview = [
                    'original_investment_amount' => round($originalAmount, 2),
                    'renewal_bonus_percentage' => $bonusPct,
                    'renewal_bonus_amount' => round(($originalAmount * $bonusPct) / 100, 2),
                    'renewal_commission_percentage' => $commissionPct,
                    'renewal_override_commission_percentage' => $overrideCommissionPct,
                ];
                return $item;
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Eligible investments for renewal retrieved successfully',
                'data' => $records,
            ], 200);
        } catch (\Throwable $th) {
            $this->logActivity('Error', 'Renewal', 'Failed to retrieve eligible renewal investments', [
                'error' => $th->getMessage(),
                'user_id' => Auth::id(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve eligible renewal investments',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Show single eligible expired investment with renewal preview.
     */
    public function show($id)
    {
        try {
            $user = Auth::guard('api')->user();

            $item = $this->findEligibleRecord($id);
            if (!$item) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Expired investment record not found.',
                ], 404);
            }

            if ($authError = $this->authorizeAccess($user, $item)) {
                return $authError;
            }

            $bonusPct = (float) SystemSetting::getSetting('renewal_bonus_percentage', 0);
            $commissionPct = (float) SystemSetting::getSetting('renewal_commission_percentage', 0);
            $overrideCommissionPct = (float) SystemSetting::getSetting('renewal_override_commission_percentage', 0);
            $originalAmount = (float) ($item->investment->investment_amount ?? $item->investment_amount ?? 0);

            $item->renewal_preview = [
                'original_investment_amount' => round($originalAmount, 2),
                'renewal_bonus_percentage' => $bonusPct,
                'renewal_bonus_amount' => round(($originalAmount * $bonusPct) / 100, 2),
                'renewal_commission_percentage' => $commissionPct,
                'renewal_override_commission_percentage' => $overrideCommissionPct,
            ];

            return response()->json([
                'status' => 'success',
                'message' => 'Renewal investment details retrieved successfully',
                'data' => $item,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve renewal details',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Step 1: Validate renewal request (optional agent change) and send OTP to investor.
     */
    public function sendOtp(Request $request, SmsService $smsService, $id)
    {
        return $this->dispatchRenewalOtp($request, $smsService, $id, false);
    }

    /**
     * Step 1b: Resend renewal verification OTP for an eligible expired investment.
     */
    public function resendOtp(Request $request, SmsService $smsService, $id)
    {
        return $this->dispatchRenewalOtp($request, $smsService, $id, true);
    }

    /**
     * Shared helper to validate and dispatch (or resend) renewal OTP via renewal_otps table.
     */
    private function dispatchRenewalOtp(Request $request, SmsService $smsService, $id, bool $isResent)
    {
        try {
            $user = Auth::guard('api')->user();
            $request->validate($this->renewalSetupRules($user));

            $item = $this->findEligibleRecord($id);

            if (!$item) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Expired investment record not found.',
                ], 404);
            }

            if ($authError = $this->authorizeAccess($user, $item)) {
                return $authError;
            }

            if ($eligibilityError = $this->validateRenewalEligibility($item)) {
                return $eligibilityError;
            }

            // Validate agent target for the reservation date's period if non-admin
            $selectedUnitHeadId = $request->input('unit_head_id') ?: $item->investment->unit_head_id;
            $selectedAgent = User::find($selectedUnitHeadId);
            if (!$selectedAgent || !$selectedAgent->is_active) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'The assigned sales agent is inactive. Please select an active sales agent.',
                ], 422);
            }

            $reservationDate = $request->filled('reservation_date')
                ? Carbon::parse($request->reservation_date)
                : Carbon::now();
            $targetPeriodKey = $reservationDate->format('Y-m');

            if ($selectedAgent->user_type !== 'admin') {
                $targetExists = Target::where('user_id', $selectedAgent->id)
                    ->where('period_key', $targetPeriodKey)
                    ->exists();

                if (!$targetExists) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "The selected sales agent does not have a target assigned for the period {$targetPeriodKey}. Please assign a target first.",
                    ], 422);
                }
            }

            $customer = $item->investment->customer;
            if (!$customer) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Customer record not found for this investment.',
                ], 404);
            }

            $phone = trim($customer->phone_primary ?? $customer->phone_secondary ?? '');
            if (empty($phone)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No mobile phone number found on file for this customer.',
                ], 422);
            }

            // Rate-limiting: 3 minutes cooldown per renewal (expired_investment_id)
            $recentOtp = RenewalOtp::where('expired_investment_id', $item->id)
                ->latest('created_at')
                ->first();

            if ($recentOtp && $recentOtp->created_at->gt(Carbon::now()->subMinutes(3))) {
                $secondsRemaining = 180 - (int) Carbon::now()->diffInSeconds($recentOtp->created_at);
                return response()->json([
                    'status' => 'error',
                    'message' => "Please wait {$secondsRemaining} seconds before requesting a new OTP.",
                    'data' => [
                        'retry_after_seconds' => $secondsRemaining,
                    ],
                ], 429);
            }

            // Rate-limiting: Maximum 5 OTP requests per hour per renewal
            $hourlyCount = RenewalOtp::where('expired_investment_id', $item->id)
                ->where('created_at', '>=', Carbon::now()->subHour())
                ->count();

            if ($hourlyCount >= 5) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Maximum OTP request limit reached for this hour. Please try again later.',
                ], 429);
            }

            // Invalidate existing active unverified OTPs for this renewal
            RenewalOtp::where('expired_investment_id', $item->id)
                ->whereNull('verified_at')
                ->update(['expires_at' => Carbon::now()]);

            $otpCode = (string) random_int(100000, 999999);

            RenewalOtp::create([
                'expired_investment_id' => $item->id,
                'customer_id' => $customer->id,
                'requested_by' => $user->id,
                'phone' => $phone,
                'otp' => $otpCode,
                'expires_at' => Carbon::now()->addMinutes(10),
                'attempts' => 0,
                'is_resent' => $isResent,
            ]);

            $policyNumber = $item->investment->policy_number ?? 'N/A';
            $smsMessage = "Your CDP verification code for renewal of Policy {$policyNumber} is: {$otpCode}. Valid for 10 minutes. Do not share this code.";
            $smsSent = false;

            try {
                $smsSent = $smsService->sendSms($phone, $smsMessage);
            } catch (\Throwable $e) {
                Log::error("Failed to send renewal OTP SMS to {$phone}: " . $e->getMessage());
            }

            $maskedPhone = (strlen($phone) > 6) ? substr($phone, 0, 3) . '****' . substr($phone, -3) : $phone;
            $actionLabel = $isResent ? 'OTP Resent' : 'OTP Requested';

            $this->logActivity($actionLabel, 'Renewal', "Renewal OTP " . ($isResent ? 'resent' : 'requested') . " for investment #{$item->investment_id}", [
                'expired_investment_id' => $item->id,
                'customer_id' => $customer->id,
                'phone' => $phone,
                'is_resent' => $isResent,
                'sms_sent' => $smsSent,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => $isResent
                    ? 'Renewal verification OTP resent successfully.'
                    : 'Renewal verification OTP sent successfully.',
                'data' => [
                    'masked_phone' => $maskedPhone,
                    'expires_in_minutes' => 10,
                    'is_resent' => $isResent,
                    'sms_sent' => $smsSent,
                ],
            ], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to send renewal OTP',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Step 2: Verify OTP & customer approval, clone investment as 'pending' for approval,
     * and mark the expired investment as renewed.
     */
    public function verifyAndRenew(Request $request, $id)
    {
        DB::beginTransaction();
        try {
            $user = Auth::guard('api')->user();
            $request->validate($this->renewalSetupRules($user, true));

            $item = $this->findEligibleRecord($id);

            if (!$item) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Expired investment record not found.',
                ], 404);
            }

            if ($authError = $this->authorizeAccess($user, $item)) {
                DB::rollBack();
                return $authError;
            }

            if ($eligibilityError = $this->validateRenewalEligibility($item)) {
                DB::rollBack();
                return $eligibilityError;
            }

            $oldInvestment = $item->investment;
            $customer = $oldInvestment->customer;

            if (!$customer) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Customer record not found for this investment.',
                ], 404);
            }

            // Verify OTP from renewal_otps table
            $otpCode = trim((string) $request->input('otp'));
            $otpRecord = RenewalOtp::where('expired_investment_id', $item->id)
                ->active()
                ->where('otp', $otpCode)
                ->latest('created_at')
                ->first();

            if (!$otpRecord) {
                $pendingOtp = RenewalOtp::where('expired_investment_id', $item->id)
                    ->active()
                    ->latest('created_at')
                    ->first();

                if ($pendingOtp) {
                    $pendingOtp->incrementAttempts();
                    if ($pendingOtp->hasMaxAttemptsReached(5)) {
                        DB::commit();
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Maximum verification attempts exceeded. Please request a new OTP.',
                        ], 422);
                    }
                }

                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid or expired OTP code.',
                ], 422);
            }

            // Determine Sales Agent (allow changing sales agent, must be active)
            $selectedUnitHeadId = $request->input('unit_head_id') ?: $oldInvestment->unit_head_id;
            $selectedAgent = User::find($selectedUnitHeadId);

            if (!$selectedAgent || !$selectedAgent->is_active) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'The assigned sales agent is inactive. Please select an active sales agent.',
                ], 422);
            }

            $reservationDate = $request->filled('reservation_date')
                ? Carbon::parse($request->reservation_date)
                : Carbon::now();
            $targetPeriodKey = $reservationDate->format('Y-m');

            if ($selectedAgent->user_type !== 'admin') {
                $targetExists = Target::where('user_id', $selectedAgent->id)
                    ->where('period_key', $targetPeriodKey)
                    ->exists();

                if (!$targetExists) {
                    DB::rollBack();
                    return response()->json([
                        'status' => 'error',
                        'message' => "The selected sales agent does not have a target assigned for the period {$targetPeriodKey}. Please assign a target first.",
                    ], 422);
                }
            }

            // Mark OTP as verified
            $otpRecord->update(['verified_at' => now()]);

            // Generate Application Number & Sales Code using selected branch & reservation date
            $selectedBranchId = $request->input('branch_id') ?: $oldInvestment->branch_id;
            $branch = Branch::findOrFail($selectedBranchId);
            $yymm = $reservationDate->format('ym');
            $appPrefix = 'APP-' . $branch->code . '-' . $yymm;

            $lastApp = Investment::withTrashed()
                ->where('application_number', 'like', $appPrefix . '%')
                ->orderBy('application_number', 'desc')
                ->first();

            $appSequence = $lastApp ? (int) substr($lastApp->application_number, -4) + 1 : 1;
            $applicationNumber = $appPrefix . str_pad((string) $appSequence, 4, '0', STR_PAD_LEFT);

            $salesPrefix = $branch->code . '-';
            $lastSales = Investment::withTrashed()
                ->where('sales_code', 'like', $salesPrefix . '%')
                ->orderBy('sales_code', 'desc')
                ->first();

            $salesSequence = $lastSales ? (int) substr($lastSales->sales_code, -4) + 1 : 1;
            $salesCode = $salesPrefix . str_pad((string) $salesSequence, 4, '0', STR_PAD_LEFT);

            // Calculate Renewal Bonus (investment_amount remains the original amount ONLY)
            $originalAmount = (float) $oldInvestment->investment_amount;
            $bonusPct = (float) SystemSetting::getSetting('renewal_bonus_percentage', 0);
            $bonusAmount = round(($originalAmount * $bonusPct) / 100, 2);

            // Clone Investment as 'pending' waiting for standard investment approval
            $newInvestment = Investment::create([
                'application_number' => $applicationNumber,
                'sales_code' => $salesCode,
                'reservation_date' => $reservationDate->toDateString(),
                'target_period_key' => $targetPeriodKey,
                'customer_id' => $oldInvestment->customer_id,
                'branch_id' => $selectedBranchId,
                'investment_product_id' => $request->input('investment_product_id', $oldInvestment->investment_product_id),
                'beneficiary_id' => $oldInvestment->beneficiary_id,
                'customer_bank_detail_id' => $oldInvestment->customer_bank_detail_id,
                'investment_amount' => $originalAmount,
                'bank' => $oldInvestment->bank,
                'payment_type' => $oldInvestment->payment_type,
                'payment_description' => $oldInvestment->payment_description,
                'special_business_description' => $oldInvestment->special_business_description,
                'initial_payment' => $originalAmount,
                'initial_payment_date' => $reservationDate->toDateString(),
                'monthly_payment_amount' => $oldInvestment->monthly_payment_amount,
                'monthly_payment_date' => $reservationDate->toDateString(),
                'business_type' => $oldInvestment->business_type,
                'investment_type' => $oldInvestment->investment_type,
                'is_renewal' => true,
                'renewed_from_investment_id' => $oldInvestment->id,
                'renewal_bonus_percentage' => $bonusPct,
                'renewal_bonus_amount' => $bonusAmount,
                'status' => 'pending',
                'created_by' => $user->id,
                'unit_head_id' => $selectedUnitHeadId,
                'notes' => $request->input('notes', "Renewed from Policy {$oldInvestment->policy_number}"),
            ]);

            // Mark ExpiredInvestment as renewed so it no longer appears in Expired Business
            $item->update([
                'is_renewed' => true,
                'renewed_investment_id' => $newInvestment->id,
                'renewed_at' => now(),
                'renewed_by' => $user->id,
            ]);

            DB::commit();

            $this->logActivity('Create', 'Renewal', 'Expired investment verified and cloned for renewal approval', [
                'user_id' => $user->id,
                'expired_investment_id' => $item->id,
                'old_investment_id' => $oldInvestment->id,
                'new_investment_id' => $newInvestment->id,
                'unit_head_id' => $selectedUnitHeadId,
                'original_amount' => $originalAmount,
                'renewal_bonus_percentage' => $bonusPct,
                'renewal_bonus_amount' => $bonusAmount,
            ]);

            $newInvestment->load([
                'customer:id,full_name,customer_code,id_number',
                'branch:id,name,code',
                'investmentProduct:id,name,code,duration_months,roi_percentage',
                'unitHead:id,name,employee_code',
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Renewal verified and submitted for investment approval.',
                'data' => [
                    'expired_investment_id' => $item->id,
                    'renewed_from_investment_id' => $oldInvestment->id,
                    'new_investment' => $newInvestment,
                    'renewal_bonus_percentage' => $bonusPct,
                    'renewal_bonus_amount' => $bonusAmount,
                ],
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            DB::rollBack();
            $this->logActivity('Error', 'Renewal', 'Renewal verification failed', [
                'error' => $th->getMessage(),
                'expired_investment_id' => $id,
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to process investment renewal',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Build shared validation rules for renewal setup (agent, branch, reservation date, product, and optional OTP).
     */
    private function renewalSetupRules($user, bool $requireOtp = false): array
    {
        $rules = [
            'unit_head_id' => [
                'nullable',
                'exists:users,id',
                function ($attribute, $value, $fail) {
                    $agent = User::find($value);
                    if ($agent && !$agent->is_active) {
                        $fail('The selected sales agent is inactive. Please select an active agent.');
                    }
                },
            ],
            'branch_id' => [
                'nullable',
                'exists:branches,id',
                function ($attribute, $value, $fail) use ($user) {
                    $branch = Branch::find($value);
                    if ($branch && !$branch->is_active) {
                        $fail('The selected branch is inactive. Please select an active branch.');
                        return;
                    }
                    if ($user && $user->hasRole('Branch Coordinator')) {
                        $assignedBranchIds = $user->assignedBranches()->pluck('branches.id')->toArray();
                        if (!in_array($value, $assignedBranchIds)) {
                            $fail('The selected branch is not assigned to you.');
                        }
                    }
                },
            ],
            'reservation_date' => 'nullable|date',
            'investment_product_id' => 'nullable|exists:investment_products,id',
        ];

        if ($requireOtp) {
            $rules['otp'] = 'required|string|size:6';
            $rules['notes'] = 'nullable|string|max:1000';
        }

        return $rules;
    }

    /**
     * Find ExpiredInvestment record by id or investment_id.
     */
    private function findEligibleRecord($id): ?ExpiredInvestment
    {
        return ExpiredInvestment::with([
            'investment.customer',
            'investment.branch',
            'investment.investmentProduct',
            'investment.unitHead',
            'branch',
        ])
            ->where('id', $id)
            ->orWhere('investment_id', $id)
            ->first();
    }

    /**
     * Check role/branch/hierarchy visibility.
     */
    private function authorizeAccess($user, ExpiredInvestment $item)
    {
        if ($user->hasRole('Branch Coordinator')) {
            $assignedBranchIds = $user->assignedBranches()->pluck('branches.id')->toArray();
            if (!in_array($item->branch_id, $assignedBranchIds)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized access to this branch data.',
                ], 403);
            }
        } elseif (!$user->hasRole('Super Admin') && ($user->user_type !== 'admin')) {
            $descendantIds = $user->getAllDescendantIds();
            $accessibleUserIds = array_merge([$user->id], $descendantIds);
            if (!in_array($item->investment->created_by ?? null, $accessibleUserIds)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized access to this investment data.',
                ], 403);
            }
        }

        return null;
    }

    /**
     * Validate that the expired investment is eligible for renewal.
     */
    private function validateRenewalEligibility(ExpiredInvestment $item)
    {
        if (!$item->investment || $item->investment->status !== 'expired') {
            return response()->json([
                'status' => 'error',
                'message' => 'Only expired investments can be renewed.',
            ], 422);
        }

        if ($item->is_renewed) {
            return response()->json([
                'status' => 'error',
                'message' => 'This expired investment has already been renewed.',
            ], 422);
        }

        if ($item->status === 'paid') {
            return response()->json([
                'status' => 'error',
                'message' => 'This expired investment has already been settled/paid and cannot be renewed.',
            ], 422);
        }

        return null;
    }

    /**
     * Sync any expired investments missing an ExpiredInvestment record.
     */
    private function ensureExpiredInvestmentsSynchronized(): void
    {
        $expiredInvestments = Investment::where('status', 'expired')
            ->whereDoesntHave('expiredInvestment')
            ->get();

        foreach ($expiredInvestments as $investment) {
            ExpiredInvestment::firstOrCreate(
                ['investment_id' => $investment->id],
                [
                    'customer_id' => $investment->customer_id,
                    'branch_id' => $investment->branch_id,
                    'investment_amount' => $investment->investment_amount,
                    'status' => 'unpaid',
                    'verification_status' => 'unverified',
                ]
            );
        }
    }
}
