<?php

namespace App\Http\Controllers\V1;

use App\Traits\ActivityLogTrait;

use App\Http\Controllers\Controller;
use App\Models\InvestmentPayout;
use App\Models\Investment;
use App\Traits\InvestmentCalculationTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use App\Services\SmsService;

class InvestmentPayoutController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    use InvestmentCalculationTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Investment Payout Index', only: ['index']),
            new Middleware('permission:Investment Payout Update', only: ['updateStatus', 'generateLegacyPayouts', 'sendBulkSms']),
        ];
    }

    /**
     * Display a listing of investment payouts with filters.
     */
    public function index(Request $request)
    {
        try {
            $perPage = $request->get('per_page', 15);
            $user = Auth::guard('api')->user();

            $query = InvestmentPayout::with([
                'investment' => function($q) {
                    $q->select('id', 'policy_number', 'customer_id', 'branch_id', 'investment_product_id', 'target_period_key', 'created_by', 'customer_bank_detail_id');
                },
                'investment.customer' => function($q) {
                    $q->select('id', 'full_name', 'customer_code', 'id_number', 'phone_primary')->with(['bankDetails' => function($bq) {
                        $bq->select('id', 'customer_id', 'bank_name', 'branch_name', 'account_number');
                    }]);
                },
                'investment.branch' => function($q) {
                    $q->select('id', 'name', 'code');
                },
                'investment.investmentProduct' => function($q) {
                    $q->select('id', 'name', 'code', 'duration_months', 'roi_percentage');
                },
                'investment.bankDetail' => function($q) {
                    $q->select('id', 'customer_id', 'bank_name', 'branch_name', 'account_number');
                }
            ]);

            // 1. Hierarchy Visibility Logic
            if ($user->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $user->assignedBranches()->pluck('branches.id')->toArray();
                $query->whereHas('investment', function ($q) use ($assignedBranchIds) {
                    $q->whereIn('branch_id', $assignedBranchIds);
                });
            } elseif (!$user->hasRole('Super Admin') && ($user->user_type !== 'admin')) {
                $descendantIds = $user->getAllDescendantIds();
                $accessibleUserIds = array_merge([$user->id], $descendantIds);
                $query->whereHas('investment', function ($q) use ($accessibleUserIds) {
                    $q->whereIn('created_by', $accessibleUserIds);
                });
            }

            // 2. Filters
            if ($request->has('from_date') && $request->has('to_date')) {
                $query->whereBetween('scheduled_date', [$request->from_date, $request->to_date]);
            }

            if ($request->has('status')) {
                $query->where('status', $request->status);
            }

            if ($request->has('branch_id')) {
                $query->whereHas('investment', function ($q) use ($request) {
                    $q->where('branch_id', $request->branch_id);
                });
            }

            if ($request->has('period_key')) {
                $query->whereHas('investment', function ($q) use ($request) {
                    $q->where('target_period_key', $request->period_key);
                });
            }

            if ($request->has('search')) {
                $search = $request->search;
                $query->whereHas('investment', function ($q) use ($search) {
                    $q->where('policy_number', 'like', "%{$search}%")
                      ->orWhereHas('customer', function ($cq) use ($search) {
                          $cq->where('full_name', 'like', "%{$search}%")
                             ->orWhere('phone_primary', 'like', "%{$search}%");
                      });
                });
            }

            // 3. Execution & Pagination
            $payouts = $query->orderBy('scheduled_date', 'asc')->paginate($perPage);

            // 4. Transform for Fallback Bank Details
            $payouts->getCollection()->transform(function ($payout) {
                $investment = $payout->investment;
                if ($investment) {
                    // If specific bank detail is missing, fallback to first customer bank detail
                    if (!$investment->bankDetail && $investment->customer && $investment->customer->bankDetails->isNotEmpty()) {
                        $investment->setRelation('bankDetail', $investment->customer->bankDetails->first());
                    }
                    // Clean up: hide the redundant bankDetails collection from customer
                    if ($investment->customer) {
                        $investment->customer->unsetRelation('bankDetails');
                    }
                }
                return $payout;
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Investment payouts retrieved successfully',
                'data' => $payouts
            ], 200);

        } catch (\Throwable $th) {
            $this->logActivity('Error', 'InvestmentPayout', 'Failed to retrieve investment payouts', [
                'error' => $th->getMessage(),
                'user_id' => Auth::id()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve investment payouts',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Update the status of a payout (Payment Verification).
     */
    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:paid,unpaid,hold',
            'reference_number' => 'nullable|string',
            'remarks' => 'nullable|string',
            'paid_at' => 'nullable|date',
            'send_sms' => 'required|boolean',
        ]);

        try {
            $payout = InvestmentPayout::findOrFail($id);
            
            $updateData = [
                'status' => $request->status,
                'reference_number' => $request->reference_number,
                'remarks' => $request->remarks,
            ];

            if ($request->status === 'paid') {
                $updateData['paid_at'] = $request->paid_at ?? now();
            } else {
                $updateData['paid_at'] = null;
            }

            $payout->update($updateData);

            // Send SMS if status is paid and send_sms is true
            if ($request->status === 'paid' && $request->send_sms) {
                try {
                    $payout->load(['investment.customer', 'investment.investmentProduct']);
                    $investment = $payout->investment;
                    $customer = $investment->customer;

                    if ($customer) {
                        $recipientPhone = $customer->phone_primary ?? $customer->phone_secondary;

                        if ($recipientPhone) {
                            $paidDate = Carbon::parse($payout->paid_at)->format('Y-m-d');
                            $monthYear = Carbon::parse($payout->scheduled_date)->format('F Y');
                            $payoutAmount = $payout->amount;

                            $smsMessage = "Dear {$customer->full_name},\n\n" .
                                "Policy No: {$investment->policy_number}\n" .
                                "Month: {$monthYear}\n" .
                                "Paid Date: {$paidDate}\n" .
                                "Paid Amount: LKR " . number_format($payoutAmount, 2) . "\n\n" .
                                "Your monthly return has been successfully paid.\n\n" .
                                "Thank you for choosing CDP Empire (Pvt) Ltd.\n" .
                                "Hotline: +94 114 007 007";

                            $smsService = app(SmsService::class);
                            $smsService->sendSms($recipientPhone, $smsMessage);

                            $this->logActivity('Info', 'InvestmentPayout', "SMS notification sent for payout update", [
                                'payout_id' => $payout->id,
                                'phone' => $recipientPhone
                            ]);
                        } else {
                            $this->logActivity('Warning', 'InvestmentPayout', "Could not send SMS for payout update: customer phone is missing", [
                                'payout_id' => $payout->id,
                                'customer_id' => $customer->id
                            ]);
                        }
                    } else {
                        $this->logActivity('Warning', 'InvestmentPayout', "Could not send SMS for payout update: customer relation is missing", [
                            'payout_id' => $payout->id
                        ]);
                    }
                } catch (\Throwable $smsTh) {
                    $this->logActivity('Error', 'InvestmentPayout', "Failed to send payout SMS notification", [
                        'payout_id' => $payout->id,
                        'error' => $smsTh->getMessage()
                    ]);
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Payout status updated successfully',
                'data' => $payout
            ], 200);

        } catch (\Throwable $th) {
            $this->logActivity('Error', 'InvestmentPayout', 'Failed to update payout status', [
                'payout_id' => $id,
                'error' => $th->getMessage()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update payout status',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Generate payout schedules for legacy approved investments via frontend button.
     */
    public function generateLegacyPayouts(Request $request)
    {
        try {
            $investments = Investment::where('status', 'approved')
                ->whereDoesntHave('payouts')
                ->with('investmentProduct.annualRates')
                ->get();

            if ($investments->isEmpty()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'No legacy approved investments without payouts found.'
                ], 200);
            }

            $count = 0;
            foreach ($investments as $investment) {
                $this->generatePayoutSchedule($investment);
                $count++;
            }

            return response()->json([
                'status' => 'success',
                'message' => "Successfully generated payout schedules for {$count} legacy investments."
            ], 200);

        } catch (\Throwable $th) {
            $this->logActivity('Error', 'InvestmentPayout', 'Legacy payout generation via controller failed', [
                'error' => $th->getMessage()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate legacy payout schedules',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Helper to generate payout schedule (consistent with InvestmentController).
     */
    protected function generatePayoutSchedule(Investment $investment)
    {
        $product = $investment->investmentProduct;
        if (!$product) return;

        $calculations = $this->calculateInvestmentROI((float)$investment->investment_amount, $product);
        
        $startDate = $investment->reservation_date ?? $investment->created_at;
        $payoutDate = Carbon::parse($startDate);

        $payouts = [];
        foreach ($calculations['yearly_breakdown'] ?? [] as $yearData) {
            $monthlyPayout = $yearData['monthly_payout'];
            $monthsInYear = $yearData['duration_months'];

            for ($i = 0; $i < $monthsInYear; $i++) {
                $payoutDate->addMonth();
                $payouts[] = [
                    'investment_id' => $investment->id,
                    'scheduled_date' => $payoutDate->format('Y-m-d'),
                    'amount' => round($monthlyPayout, 2),
                    'status' => 'unpaid',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        if (!empty($payouts)) {
            InvestmentPayout::insert($payouts);
        }
    }

    /**
     * Fetch monthly payouts within a date range and send bulk personalized SMS to customers.
     */
    public function sendBulkSms(Request $request, SmsService $smsService)
    {
        try {
            $request->validate([
                'start_date' => 'required|date',
                'end_date' => 'required|date|after_or_equal:start_date',
                'status' => 'nullable|string|in:unpaid,paid,all',
                'branch_id' => 'nullable|exists:branches,id',
                'credit_date' => 'nullable|string|max:100',
                'message' => 'nullable|string|max:1000',
                'dry_run' => 'nullable|boolean',
            ]);

            $user = Auth::guard('api')->user();
            $startDate = Carbon::parse($request->start_date)->toDateString();
            $endDate = Carbon::parse($request->end_date)->toDateString();
            $status = $request->get('status', 'unpaid');
            $creditDate = $request->get('credit_date', 'Wednesday (2026.12.30)');
            $customTemplate = $request->get('message');
            $dryRun = $request->boolean('dry_run', false);

            $query = InvestmentPayout::with([
                'investment:id,policy_number,customer_id,branch_id,status',
                'investment.customer:id,full_name,customer_code,phone_primary,phone_secondary',
            ])
                ->whereBetween('scheduled_date', [$startDate, $endDate])
                ->whereHas('investment', function ($iq) use ($request, $user) {
                    $iq->where('status', 'approved');

                    if ($user->hasRole('Branch Coordinator')) {
                        $assignedBranchIds = $user->assignedBranches()->pluck('branches.id')->toArray();
                        $iq->whereIn('branch_id', $assignedBranchIds);
                    }

                    if ($request->filled('branch_id')) {
                        $iq->where('branch_id', $request->branch_id);
                    }
                });

            if ($status !== 'all') {
                $query->where('status', $status);
            }

            $payouts = $query->orderBy('scheduled_date', 'asc')->get();

            $sentCount = 0;
            $skippedNoPhone = 0;
            $failedCount = 0;
            $details = [];

            foreach ($payouts as $payout) {
                $investment = $payout->investment;
                $customer = $investment?->customer;

                if (!$customer) {
                    $skippedNoPhone++;
                    continue;
                }

                $recipientPhone = $customer->phone_primary ?: $customer->phone_secondary;
                $policyNumber = $investment->policy_number ?? 'N/A';
                $customerName = $customer->full_name ?? 'Valued Customer';
                $amountFormatted = number_format((float)$payout->amount, 2);

                if ($customTemplate) {
                    $smsMessage = str_replace(
                        ['{customer_name}', '{policy_number}', '{credit_date}', '{amount}'],
                        [$customerName, $policyNumber, $creditDate, $amountFormatted],
                        $customTemplate
                    );
                } else {
                    $smsMessage = "Dear {$customerName},\n\n" .
                        "Policy No: {$policyNumber}\n\n" .
                        "Due to the long weekend, your monthly payout will be credited on {$creditDate}. We apologize for any inconvenience caused.\n\n" .
                        "Note: If you have already received your monthly payout, please ignore this message.\n\n" .
                        "Thank you for choosing CDP Empire (Pvt) Ltd.\n" .
                        "Hotline: +94 114 007 007";
                }

                if (!$recipientPhone) {
                    $skippedNoPhone++;
                    $details[] = [
                        'payout_id' => $payout->id,
                        'scheduled_date' => $payout->scheduled_date?->format('Y-m-d'),
                        'customer_name' => $customerName,
                        'policy_number' => $policyNumber,
                        'phone' => null,
                        'sms_status' => 'skipped_no_phone',
                    ];
                    continue;
                }

                if ($dryRun) {
                    $details[] = [
                        'payout_id' => $payout->id,
                        'scheduled_date' => $payout->scheduled_date?->format('Y-m-d'),
                        'customer_name' => $customerName,
                        'policy_number' => $policyNumber,
                        'phone' => $recipientPhone,
                        'sms_status' => 'preview',
                        'message' => $smsMessage,
                    ];
                    continue;
                }

                $sent = $smsService->sendSms($recipientPhone, $smsMessage);
                if ($sent) {
                    $sentCount++;
                    $smsStatus = 'sent';
                } else {
                    $failedCount++;
                    $smsStatus = 'failed';
                }

                $details[] = [
                    'payout_id' => $payout->id,
                    'scheduled_date' => $payout->scheduled_date?->format('Y-m-d'),
                    'customer_name' => $customerName,
                    'policy_number' => $policyNumber,
                    'phone' => $recipientPhone,
                    'sms_status' => $smsStatus,
                ];
            }

            if (!$dryRun) {
                $this->logActivity('Info', 'InvestmentPayout', 'Bulk payout SMS sent', [
                    'user_id' => $user->id,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'status_filter' => $status,
                    'total_matched' => $payouts->count(),
                    'sent_count' => $sentCount,
                    'skipped_no_phone' => $skippedNoPhone,
                    'failed_count' => $failedCount,
                ]);
            }

            return response()->json([
                'status' => 'success',
                'message' => $dryRun
                    ? 'Bulk payout SMS preview generated successfully.'
                    : 'Bulk payout SMS process completed.',
                'data' => [
                    'date_range' => [
                        'start_date' => $startDate,
                        'end_date' => $endDate,
                    ],
                    'status_filter' => $status,
                    'dry_run' => $dryRun,
                    'total_matched' => $payouts->count(),
                    'sent_count' => $sentCount,
                    'skipped_no_phone' => $skippedNoPhone,
                    'failed_count' => $failedCount,
                    'details' => $details,
                ],
            ], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            $this->logActivity('Error', 'InvestmentPayout', 'Bulk payout SMS failed', [
                'error' => $th->getMessage(),
                'user_id' => Auth::id(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to send bulk payout SMS',
                'error' => $th->getMessage(),
            ], 500);
        }
    }
}
