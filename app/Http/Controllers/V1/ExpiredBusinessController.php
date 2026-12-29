<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\CustomerBankDetail;
use App\Models\CustomerOtp;
use App\Models\ExpiredInvestment;
use App\Models\Investment;
use App\Models\InvestmentNoc;
use App\Services\SmsService;
use App\Traits\ActivityLogTrait;
use App\Traits\FileUploadTrait;
use App\Traits\InvestmentCalculationTrait;
use App\Utilities\NumberToWords;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ExpiredBusinessController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, FileUploadTrait, InvestmentCalculationTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Expired Investment Index', only: ['index', 'show']),
            new Middleware('permission:Expired Investment Verify', only: ['sendOtp', 'verifyInvestment', 'getNocCertificate']),
            new Middleware('permission:Expired Investment Update', only: ['updatePayment']),
            new Middleware('permission:Expired Investment Sync', only: ['syncExpiredBusiness']),
        ];
    }

    /**
     * Display a listing of expired business (expired investments) along with complete related data.
     */
    public function index(Request $request)
    {
        try {
            $user = Auth::guard('api')->user();
            $perPage = (int) $request->get('per_page', 15);

            // 1. Auto-sync any investments with status = 'expired' missing a settlement record
            $this->ensureExpiredInvestmentsSynchronized();

            // 2. Base Query with along data
            $query = ExpiredInvestment::with([
                'investment' => function ($q) {
                    $q->select(
                        'id',
                        'policy_number',
                        'application_number',
                        'sales_code',
                        'reservation_date',
                        'investment_amount',
                        'business_type',
                        'payment_type',
                        'status',
                        'customer_id',
                        'branch_id',
                        'investment_product_id',
                        'beneficiary_id',
                        'customer_bank_detail_id',
                        'created_by',
                        'unit_head_id'
                    );
                },
                'investment.customer' => function ($q) {
                    $q->select('id', 'full_name', 'customer_code', 'id_number', 'phone_primary', 'phone_secondary')
                        ->with(['bankDetails' => function ($bq) {
                            $bq->select('id', 'customer_id', 'bank_name', 'branch_name', 'account_number');
                        }]);
                },
                'investment.branch' => function ($q) {
                    $q->select('id', 'name', 'code');
                },
                'investment.investmentProduct' => function ($q) {
                    $q->select('id', 'name', 'code', 'duration_months', 'roi_percentage');
                },
                'investment.beneficiary' => function ($q) {
                    $q->select('id', 'full_name', 'relationship', 'phone_primary');
                },
                'investment.bankDetail' => function ($q) {
                    $q->select('id', 'customer_id', 'bank_name', 'branch_name', 'account_number');
                },
                'investment.creator' => function ($q) {
                    $q->select('id', 'name', 'email');
                },
                'investment.unitHead' => function ($q) {
                    $q->select('id', 'name', 'email');
                },
                'branch' => function ($q) {
                    $q->select('id', 'name', 'code');
                },
                'paidBy' => function ($q) {
                    $q->select('id', 'name', 'email');
                },
                'verifiedBy' => function ($q) {
                    $q->select('id', 'name', 'email');
                },
            ]);

            // Only consider records whose investment is expired and not renewed
            $query->where('is_renewed', false)
                ->whereHas('investment', function ($q) {
                    $q->where('status', 'expired');
                });

            // 3. Hierarchy Visibility Logic
            if ($user->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $user->assignedBranches()->pluck('branches.id')->toArray();
                $query->whereIn('branch_id', $assignedBranchIds);
            } elseif (! $user->hasRole('Super Admin') && ($user->user_type !== 'admin')) {
                $descendantIds = $user->getAllDescendantIds();
                $accessibleUserIds = array_merge([$user->id], $descendantIds);
                $query->whereHas('investment', function ($q) use ($accessibleUserIds) {
                    $q->whereIn('created_by', $accessibleUserIds);
                });
            }

            // 4. Branch Filter
            if ($request->filled('branch_id')) {
                if ($user->hasRole('Branch Coordinator')) {
                    $assignedBranchIds = $user->assignedBranches()->pluck('branches.id')->toArray();
                    if (! in_array($request->branch_id, $assignedBranchIds)) {
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Unauthorized access to this branch data.',
                        ], 403);
                    }
                }
                $query->where('branch_id', $request->branch_id);
            }

            // 5. Settlement Status Filter (paid/unpaid)
            $statusFilter = $request->get('settlement_status', $request->get('status'));
            if ($statusFilter && in_array($statusFilter, ['paid', 'unpaid'])) {
                $query->where('status', $statusFilter);
            }

            // 6. Date Range Filters
            if ($request->filled('from_date') && $request->filled('to_date')) {
                $query->whereBetween('created_at', [$request->from_date, $request->to_date]);
            } elseif ($request->filled('from_date')) {
                $query->whereDate('created_at', '>=', $request->from_date);
            } elseif ($request->filled('to_date')) {
                $query->whereDate('created_at', '<=', $request->to_date);
            }

            // 7. Search Filter
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('transaction_number', 'like', "%{$search}%")
                        ->orWhereHas('investment', function ($iq) use ($search) {
                            $iq->where('policy_number', 'like', "%{$search}%")
                                ->orWhere('application_number', 'like', "%{$search}%")
                                ->orWhere('sales_code', 'like', "%{$search}%")
                                ->orWhereHas('customer', function ($cq) use ($search) {
                                    $cq->where('full_name', 'like', "%{$search}%")
                                        ->orWhere('customer_code', 'like', "%{$search}%")
                                        ->orWhere('id_number', 'like', "%{$search}%");
                                });
                        });
                });
            }

            // 8. Calculate Summary Statistics before pagination
            $statsQuery = clone $query;
            $stats = [
                'total_expired_count' => (clone $statsQuery)->count(),
                'total_unpaid_count' => (clone $statsQuery)->where('status', 'unpaid')->count(),
                'total_paid_count' => (clone $statsQuery)->where('status', 'paid')->count(),
                'total_expired_amount' => round((float) (clone $statsQuery)->sum('investment_amount'), 2),
                'total_unpaid_amount' => round((float) (clone $statsQuery)->where('status', 'unpaid')->sum('investment_amount'), 2),
                'total_paid_amount' => round((float) (clone $statsQuery)->where('status', 'paid')->sum('investment_amount'), 2),
            ];

            // 9. Execute Pagination
            $expiredInvestments = $query->orderBy('created_at', 'desc')->paginate($perPage);

            // 10. Transform Collection for fallback bank details and image URLs
            $expiredInvestments->getCollection()->transform(function ($item) {
                $investment = $item->investment;
                if ($investment) {
                    if (! $investment->bankDetail && $investment->customer && $investment->customer->bankDetails->isNotEmpty()) {
                        $investment->setRelation('bankDetail', $investment->customer->bankDetails->first());
                    }
                    if ($investment->customer) {
                        $investment->customer->unsetRelation('bankDetails');
                    }
                }
                if ($item->image) {
                    $item->image_url = asset($item->image);
                } else {
                    $item->image_url = null;
                }
                return $item;
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Expired business records retrieved successfully',
                'stats' => $stats,
                'data' => $expiredInvestments,
            ], 200);

        } catch (\Throwable $th) {
            $this->logActivity('Error', 'ExpiredBusiness', 'Failed to retrieve expired business records', [
                'error' => $th->getMessage(),
                'user_id' => Auth::id(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve expired business records',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Display the specified expired business record.
     */
    public function show($id)
    {
        try {
            $user = Auth::guard('api')->user();

            $query = ExpiredInvestment::with([
                'investment.customer' => function ($q) {
                    $q->with('bankDetails');
                },
                'investment.branch',
                'investment.investmentProduct',
                'investment.beneficiary',
                'investment.bankDetail',
                'investment.creator',
                'investment.unitHead',
                'branch',
                'paidBy',
                'verifiedBy',
            ]);

            // Query by ExpiredInvestment id or Investment id
            $item = $query->where(function ($q) use ($id) {
                $q->where('id', $id)
                    ->orWhere('investment_id', $id);
            })->first();

            if (! $item) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Expired business record not found.',
                ], 404);
            }

            // Hierarchy verification
            if ($user->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $user->assignedBranches()->pluck('branches.id')->toArray();
                if (! in_array($item->branch_id, $assignedBranchIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized access to this branch data.',
                    ], 403);
                }
            } elseif (! $user->hasRole('Super Admin') && ($user->user_type !== 'admin')) {
                $descendantIds = $user->getAllDescendantIds();
                $accessibleUserIds = array_merge([$user->id], $descendantIds);
                if (! in_array($item->investment->created_by ?? null, $accessibleUserIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized access to this investment data.',
                    ], 403);
                }
            }

            // Fallback bank details
            $investment = $item->investment;
            if ($investment) {
                if (! $investment->bankDetail && $investment->customer && $investment->customer->bankDetails->isNotEmpty()) {
                    $investment->setRelation('bankDetail', $investment->customer->bankDetails->first());
                }
            }

            if ($item->image) {
                $item->image_url = asset($item->image);
            } else {
                $item->image_url = null;
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Expired business details retrieved successfully',
                'data' => $item,
            ], 200);

        } catch (\Throwable $th) {
            $this->logActivity('Error', 'ExpiredBusiness', 'Failed to retrieve expired business details', [
                'id' => $id,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve expired business details',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Send 6-digit OTP to customer for expired investment verification.
     */
    public function sendOtp(Request $request, $id)
    {
        try {
            $user = Auth::guard('api')->user();

            $item = ExpiredInvestment::with(['investment.customer', 'branch'])
                ->where('id', $id)
                ->orWhere('investment_id', $id)
                ->first();

            if (! $item) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Expired business record not found.',
                ], 404);
            }

            // Hierarchy verification
            if ($user->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $user->assignedBranches()->pluck('branches.id')->toArray();
                if (! in_array($item->branch_id, $assignedBranchIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized access to this branch data.',
                    ], 403);
                }
            } elseif (! $user->hasRole('Super Admin') && ($user->user_type !== 'admin')) {
                $descendantIds = $user->getAllDescendantIds();
                $accessibleUserIds = array_merge([$user->id], $descendantIds);
                if (! in_array($item->investment->created_by ?? null, $accessibleUserIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized access to this investment data.',
                    ], 403);
                }
            }

            // Critical check: Investment must be expired and not already renewed
            if (! $item->investment || $item->investment->status !== 'expired') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Only expired investments can be verified and settled.',
                ], 422);
            }

            if ($item->is_renewed) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This expired investment has already been renewed.',
                ], 422);
            }

            $customer = $item->investment->customer ?? null;
            if (! $customer) {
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

            // Rate-limiting: 3 minutes (180 seconds) cooldown per customer
            $recentOtp = CustomerOtp::where('customer_id', $customer->id)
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

            // Rate-limiting: Maximum 5 OTP requests per hour
            $hourlyCount = CustomerOtp::where('customer_id', $customer->id)
                ->where('created_at', '>=', Carbon::now()->subHour())
                ->count();

            if ($hourlyCount >= 5) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Maximum OTP request limit reached for this hour. Please try again later.',
                ], 429);
            }

            // Invalidate existing active unverified OTPs for this customer
            CustomerOtp::where('customer_id', $customer->id)
                ->whereNull('verified_at')
                ->update(['expires_at' => Carbon::now()]);

            // Generate secure 6-digit OTP
            $otpCode = (string) random_int(100000, 999999);

            // Store OTP record (valid for 10 minutes)
            $otpRecord = CustomerOtp::create([
                'customer_id' => $customer->id,
                'id_number' => $customer->id_number ?? 'N/A',
                'otp' => $otpCode,
                'expires_at' => Carbon::now()->addMinutes(10),
                'attempts' => 0,
            ]);

            // Send SMS via SmsService
            $policyNumber = $item->investment->policy_number ?? 'N/A';
            $smsMessage = "Your CDP verification code for settlement of Policy {$policyNumber} is: {$otpCode}. Valid for 10 minutes. Do not share this code.";
            $smsSent = false;
            try {
                $smsService = app(SmsService::class);
                $smsSent = $smsService->sendSms($phone, $smsMessage);
            } catch (\Throwable $e) {
                Log::error("Failed to send settlement OTP SMS to {$phone}: " . $e->getMessage());
            }

            $maskedPhone = (strlen($phone) > 6) ? substr($phone, 0, 3) . '****' . substr($phone, -3) : $phone;

            $this->logActivity('OTP Requested', 'ExpiredBusiness', "Settlement OTP requested for investment #{$item->investment_id}", [
                'expired_investment_id' => $item->id,
                'customer_id' => $customer->id,
                'phone' => $phone,
                'sms_sent' => $smsSent,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'OTP has been sent successfully to customer registered mobile number.',
                'data' => [
                    'expired_investment_id' => $item->id,
                    'phone_masked' => $maskedPhone,
                    'expires_in_seconds' => 600,
                    'resend_available_in_seconds' => 180,
                    'otp' => config('app.debug') ? $otpCode : null,
                ],
            ], 200);

        } catch (\Throwable $th) {
            $this->logActivity('Error', 'ExpiredBusiness', 'Failed to send settlement OTP: ' . $th->getMessage(), [
                'id' => $id,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to send OTP. Please try again later.',
                'error' => config('app.debug') ? $th->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Verify customer OTP for expired investment settlement and handle bank account change validation.
     */
    public function verifyInvestment(Request $request, $id)
    {
        $request->validate([
            'otp' => 'required|digits:6',
            'witness_one_name' => 'required|string|max:255',
            'witness_one_nic' => 'required|string|max:50',
            'witness_two_name' => 'required|string|max:255',
            'witness_two_nic' => 'required|string|max:50',
            'remarks' => 'nullable|string|max:1000',
            'send_sms' => 'nullable|boolean',
            'change_account_number' => 'nullable|boolean',
            'send_capital_to_old_account' => 'exclude_unless:change_account_number,true|required|accepted',
            'new_account_number' => 'exclude_unless:change_account_number,true|required|string|max:50',
            'new_bank_name' => 'nullable|string|max:100',
            'new_branch_name' => 'nullable|string|max:100',
        ]);

        try {
            $user = Auth::guard('api')->user();

            $item = ExpiredInvestment::with([
                'investment.customer.bankDetails',
                'investment.bankDetail',
                'investment.investmentProduct',
                'branch',
                'noc',
            ])
            ->where('id', $id)
            ->orWhere('investment_id', $id)
            ->first();

            if (! $item) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Expired business record not found.',
                ], 404);
            }

            // Hierarchy verification
            if ($user->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $user->assignedBranches()->pluck('branches.id')->toArray();
                if (! in_array($item->branch_id, $assignedBranchIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized access to this branch data.',
                    ], 403);
                }
            } elseif (! $user->hasRole('Super Admin') && ($user->user_type !== 'admin')) {
                $descendantIds = $user->getAllDescendantIds();
                $accessibleUserIds = array_merge([$user->id], $descendantIds);
                if (! in_array($item->investment->created_by ?? null, $accessibleUserIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized access to this investment data.',
                    ], 403);
                }
            }

            // Critical check: Investment must be expired and not already renewed
            if (! $item->investment || $item->investment->status !== 'expired') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Only expired investments can be verified and settled.',
                ], 422);
            }

            if ($item->is_renewed) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This expired investment has already been renewed.',
                ], 422);
            }

            $customer = $item->investment->customer ?? null;
            if (! $customer) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Customer record not found for this investment.',
                ], 404);
            }

            // Verify OTP code
            $otpCode = trim((string) $request->input('otp'));
            $otpRecord = CustomerOtp::where('customer_id', $customer->id)
                ->active()
                ->where('otp', $otpCode)
                ->latest('created_at')
                ->first();

            if (! $otpRecord) {
                // Increment attempts on active OTP
                $pendingOtp = CustomerOtp::where('customer_id', $customer->id)
                    ->active()
                    ->latest('created_at')
                    ->first();

                if ($pendingOtp) {
                    $pendingOtp->incrementAttempts();
                    if ($pendingOtp->hasMaxAttemptsReached(5)) {
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Maximum verification attempts exceeded. Please request a new OTP.',
                        ], 422);
                    }
                }

                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid or expired OTP code.',
                ], 422);
            }

            // Retrieve old existing bank account
            $existingBankDetail = $item->investment->bankDetail ?? ($customer->bankDetails ? $customer->bankDetails->first() : null);
            $oldAccountNumber = $existingBankDetail ? $existingBankDetail->account_number : null;
            $oldBankName = $existingBankDetail ? $existingBankDetail->bank_name : null;
            $oldBranchName = $existingBankDetail ? $existingBankDetail->branch_name : null;

            $isAccountChanged = $request->boolean('change_account_number');
            $newAccountNumber = null;

            if ($isAccountChanged) {
                $newAccountNumber = trim((string) $request->input('new_account_number'));
                $newBankName = $request->input('new_bank_name', $oldBankName);
                $newBranchName = $request->input('new_branch_name', $oldBranchName);

                // Update existing customer main bank detail or create a new bank detail record
                if ($existingBankDetail) {
                    $existingBankDetail->update([
                        'bank_name' => $newBankName,
                        'branch_name' => $newBranchName,
                        'account_number' => $newAccountNumber,
                    ]);
                } else {
                    CustomerBankDetail::create([
                        'customer_id' => $customer->id,
                        'bank_name' => $newBankName,
                        'branch_name' => $newBranchName,
                        'account_number' => $newAccountNumber,
                        'payment_method' => 'bank_transfer',
                    ]);
                }
            }

            // Mark OTP as verified
            $otpRecord->markAsVerified();

            // Calculate investment maturity details and dates for No Claim Certificate (NOC)
            $investment = $item->investment;
            $product = $investment->investmentProduct;
            $durationMonths = (int) ($product->duration_months ?? 12);
            $reservationDate = $investment->reservation_date ? Carbon::parse($investment->reservation_date) : Carbon::now();
            $expiredDate = $reservationDate->copy()->addMonths($durationMonths)->format('Y-m-d');

            $maturityAmount = (float) $investment->investment_amount;
            if ($product) {
                $roiCalculations = $this->calculateInvestmentROI((float) $investment->investment_amount, $product);
                $maturityAmount = (float) ($roiCalculations['maturity_amount'] ?? $investment->investment_amount);
            }
            $totalAmount = $maturityAmount;

            $nocNumber = 'NOC-' . Carbon::now()->format('Ym') . '-' . str_pad((string) $investment->id, 5, '0', STR_PAD_LEFT);
            $amountInWords = NumberToWords::convert($investment->investment_amount);

            // Create or update dedicated No Claim Certificate (NOC) record
            $noc = InvestmentNoc::updateOrCreate(
                ['investment_id' => $investment->id],
                [
                    'expired_investment_id' => $item->id,
                    'customer_id' => $customer->id,
                    'noc_number' => $nocNumber,
                    'witness_one_name' => trim((string) $request->input('witness_one_name')),
                    'witness_one_nic' => trim((string) $request->input('witness_one_nic')),
                    'witness_two_name' => trim((string) $request->input('witness_two_name')),
                    'witness_two_nic' => trim((string) $request->input('witness_two_nic')),
                    'investment_amount' => $investment->investment_amount,
                    'investment_amount_in_words' => $amountInWords,
                    'reservation_date' => $reservationDate->format('Y-m-d'),
                    'expired_date' => $expiredDate,
                    'maturity_amount' => $maturityAmount,
                    'total_amount' => $totalAmount,
                    'verification_status' => 'verified',
                    'verified_at' => Carbon::now(),
                    'verified_by' => $user->id,
                    'remarks' => $request->input('remarks'),
                ]
            );

            // Update ExpiredInvestment record with verified status and bank snapshots
            // The capital amount destination is locked to old_account_number
            $item->update([
                'verification_status' => 'verified',
                'verified_at' => Carbon::now(),
                'verified_by' => $user->id,
                'is_account_changed' => $isAccountChanged,
                'old_account_number' => $oldAccountNumber,
                'new_account_number' => $newAccountNumber,
                'bank_name' => $oldBankName,
                'branch_name' => $oldBranchName,
            ]);

            $this->logActivity('Verify', 'ExpiredBusiness', "Expired investment #{$item->id} verified and NOC #{$noc->noc_number} generated successfully via OTP", [
                'expired_investment_id' => $item->id,
                'investment_id' => $investment->id,
                'noc_id' => $noc->id,
                'noc_number' => $noc->noc_number,
                'customer_id' => $customer->id,
                'is_account_changed' => $isAccountChanged,
                'capital_destination_account' => $oldAccountNumber,
                'new_account_number' => $newAccountNumber,
                'verified_by' => $user->id,
            ]);

            $item->load(['investment.customer', 'branch', 'verifiedBy', 'paidBy', 'noc']);

            // Send verification confirmation SMS if requested
            if ($request->boolean('send_sms')) {
                try {
                    $customer = $item->investment->customer ?? null;
                    if ($customer) {
                        $phone = $customer->phone_primary ?? $customer->phone_secondary;
                        if ($phone) {
                            $customerName = $customer->full_name ?? 'Valued Client';
                            $policyNumber = $item->investment->policy_number ?? 'N/A';

                            $smsMessage = "Dear {$customerName},\n\n" .
                                "VERIFICATION COMPLETED: Your settlement verification for Investment Policy [{$policyNumber}] has been completed successfully.\n\n" .
                                "Your maturity payout is now queued for disbursement.\n\n" .
                                "Thank you for choosing CDP Empire (Pvt) Ltd.\n" .
                                "Hotline: +94 114 007 007\n" .
                                "Website: https://cdp.lk/";

                            $smsService = app(SmsService::class);
                            $smsService->sendSms($phone, $smsMessage);

                            $this->logActivity('Info', 'ExpiredBusiness', "SMS confirmation sent for verified investment #{$item->id}", [
                                'expired_investment_id' => $item->id,
                                'customer_id' => $customer->id,
                                'phone' => $phone,
                                'policy_number' => $policyNumber,
                            ]);
                        }
                    }
                } catch (\Throwable $smsEx) {
                    $this->logActivity('Warning', 'ExpiredBusiness', 'Failed to dispatch verification SMS: ' . $smsEx->getMessage(), [
                        'expired_investment_id' => $item->id,
                    ]);
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Investment verified and No Claim Certificate (NOC) generated successfully.',
                'data' => $item,
                'noc' => $noc,
            ], 200);

        } catch (\Throwable $th) {
            $this->logActivity('Error', 'ExpiredBusiness', 'Failed to verify investment: ' . $th->getMessage(), [
                'id' => $id,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to verify investment',
                'error' => config('app.debug') ? $th->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Retrieve the No Claim Certificate (NOC) details for an expired investment.
     */
    public function getNocCertificate($id)
    {
        try {
            $item = ExpiredInvestment::with([
                'investment.customer',
                'investment.investmentProduct',
                'investment.branch',
                'noc.verifiedBy:id,name',
            ])
            ->where('id', $id)
            ->orWhere('investment_id', $id)
            ->first();

            if (! $item) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Expired business record not found.',
                ], 404);
            }

            $noc = $item->noc ?? InvestmentNoc::where('investment_id', $item->investment_id)->first();
            if (! $noc) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No Claim Certificate (NOC) has not been generated for this investment yet. Verification is required first.',
                ], 404);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'No Claim Certificate (NOC) retrieved successfully.',
                'data' => [
                    'noc' => $noc,
                    'expired_investment' => $item,
                ],
            ], 200);

        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve No Claim Certificate',
                'error' => config('app.debug') ? $th->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Process / Update the settlement payment for an expired business record.
     */
    public function updatePayment(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:paid,unpaid',
            'investment_amount' => 'nullable|numeric|min:0',
            'payment_method' => 'required_if:status,paid|nullable|string|max:100',
            'transaction_number' => 'required_if:status,paid|nullable|string|max:100',
            'remarks' => 'nullable|string|max:1000',
            'image' => 'nullable|file|mimes:jpg,jpeg,png,pdf,webp|max:10240',
            'paid_at' => 'nullable|date',
            'send_sms' => 'nullable|boolean',
        ]);

        try {
            $user = Auth::guard('api')->user();

            $item = ExpiredInvestment::with(['investment.customer', 'branch'])
                ->where('id', $id)
                ->orWhere('investment_id', $id)
                ->firstOrFail();

            // Hierarchy verification
            if ($user->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $user->assignedBranches()->pluck('branches.id')->toArray();
                if (! in_array($item->branch_id, $assignedBranchIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized access to this branch data.',
                    ], 403);
                }
            } elseif (! $user->hasRole('Super Admin') && ($user->user_type !== 'admin')) {
                $descendantIds = $user->getAllDescendantIds();
                $accessibleUserIds = array_merge([$user->id], $descendantIds);
                if (! in_array($item->investment->created_by ?? null, $accessibleUserIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized access to this investment data.',
                    ], 403);
                }
            }

            // Critical check: Investment must be expired
            if (! $item->investment || $item->investment->status !== 'expired') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Only expired investments can be settled.',
                ], 422);
            }

            if ($item->is_renewed) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This expired investment has already been renewed.',
                ], 422);
            }

            // Verification status check
            if ($request->status === 'paid' && $item->verification_status !== 'verified') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This expired investment must be verified with customer OTP before payment can be marked as paid.',
                ], 422);
            }

            $updateData = [
                'status' => $request->status,
                'remarks' => $request->remarks ?? $item->remarks,
            ];

            if ($request->filled('investment_amount')) {
                $updateData['investment_amount'] = $request->investment_amount;
            }

            if ($request->status === 'paid') {
                $updateData['payment_method'] = $request->payment_method;
                $updateData['transaction_number'] = $request->transaction_number;
                $updateData['paid_at'] = $request->paid_at ? Carbon::parse($request->paid_at) : now();
                $updateData['paid_by'] = $user->id;
            } else {
                $updateData['paid_at'] = null;
                $updateData['paid_by'] = null;
                if ($request->has('payment_method')) {
                    $updateData['payment_method'] = $request->payment_method;
                }
                if ($request->has('transaction_number')) {
                    $updateData['transaction_number'] = $request->transaction_number;
                }
            }

            // Handle file upload
            if ($request->hasFile('image')) {
                $uploadedImagePath = $this->handleFileUpload(
                    $request,
                    'image',
                    $item->image,
                    'expired_investments',
                    'settlement_' . $item->id . '_' . time()
                );
                if ($uploadedImagePath) {
                    $updateData['image'] = $uploadedImagePath;
                }
            }

            $item->update($updateData);
            $item->load(['investment.customer', 'branch', 'paidBy', 'verifiedBy']);

            // Send SMS notification if requested and status is paid
            if ($request->status === 'paid' && $request->boolean('send_sms')) {
                try {
                    $customer = $item->investment->customer ?? null;
                    if ($customer) {
                        $phone = $customer->phone_primary ?? $customer->phone_secondary;
                        if ($phone) {
                            $paidAmount = number_format((float) $item->investment_amount, 2);
                            $policyNumber = $item->investment->policy_number ?? 'N/A';
                            $method = $item->payment_method ? strtoupper(str_replace('_', ' ', $item->payment_method)) : 'Bank';

                            $smsMessage = "Dear {$customer->full_name},\n\n" .
                                "Policy No: {$policyNumber}\n" .
                                "Your matured investment settlement of LKR {$paidAmount} has been processed via {$method}.\n" .
                                "Ref: {$item->transaction_number}\n\n" .
                                "Thank you for choosing CDP Empire (Pvt) Ltd.\n" .
                                "Hotline: +94 114 007 007";

                            $smsService = app(SmsService::class);
                            $smsService->sendSms($phone, $smsMessage);

                            $this->logActivity('Info', 'ExpiredBusiness', 'SMS notification sent for expired investment payout', [
                                'expired_investment_id' => $item->id,
                                'phone' => $phone,
                            ]);
                        }
                    }
                } catch (\Throwable $smsEx) {
                    $this->logActivity('Warning', 'ExpiredBusiness', 'Failed to dispatch SMS notification for settlement: ' . $smsEx->getMessage(), [
                        'expired_investment_id' => $item->id,
                    ]);
                }
            }

            $this->logActivity('Update', 'ExpiredBusiness', 'Expired investment settlement updated successfully', [
                'expired_investment_id' => $item->id,
                'status' => $item->status,
                'amount' => $item->investment_amount,
                'updated_by' => $user->id,
            ]);

            if ($item->image) {
                $item->image_url = asset($item->image);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Expired business settlement updated successfully',
                'data' => $item,
            ], 200);

        } catch (\Throwable $th) {
            $this->logActivity('Error', 'ExpiredBusiness', 'Failed to update expired business settlement', [
                'id' => $id,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update expired business settlement',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Bulk sync all expired investments missing settlement records.
     */
    public function syncExpiredBusiness()
    {
        try {
            $count = $this->ensureExpiredInvestmentsSynchronized();

            return response()->json([
                'status' => 'success',
                'message' => "Successfully synchronized {$count} expired business record(s).",
                'synced_count' => $count,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to synchronize expired business records',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Helper to auto-create missing ExpiredInvestment records.
     */
    protected function ensureExpiredInvestmentsSynchronized(): int
    {
        $missingInvestments = Investment::where('status', 'expired')
            ->whereDoesntHave('expiredSettlement')
            ->get();

        if ($missingInvestments->isEmpty()) {
            return 0;
        }

        $records = [];
        $now = now();
        foreach ($missingInvestments as $inv) {
            $records[] = [
                'investment_id' => $inv->id,
                'customer_id' => $inv->customer_id,
                'branch_id' => $inv->branch_id,
                'investment_amount' => $inv->investment_amount,
                'status' => 'unpaid',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        ExpiredInvestment::insert($records);

        return count($records);
    }
}
