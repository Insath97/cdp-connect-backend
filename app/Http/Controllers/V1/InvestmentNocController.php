<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\InvestmentNoc;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;

class InvestmentNocController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:NOC Index', only: ['index']),
            new Middleware('permission:NOC Show', only: ['show']),
        ];
    }

    /**
     * Display a listing of No Objection Certificates (NOC) along with related data and summary stats.
     */
    public function index(Request $request)
    {
        try {
            $user = Auth::guard('api')->user();
            $perPage = (int) $request->get('per_page', 15);

            $query = InvestmentNoc::with([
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
                'investment.branch:id,name,code',
                'investment.investmentProduct:id,name,code,duration_months,roi_percentage',
                'investment.creator:id,name,email',
                'investment.bankDetail:id,customer_id,bank_name,branch_name,account_number',
                'customer:id,full_name,customer_code,id_number,phone_primary,phone_secondary,email',
                'customer.bankDetails:id,customer_id,bank_name,branch_name,account_number',
                'expiredInvestment:id,investment_id,status,verification_status,is_account_changed,old_account_number,new_account_number,bank_name,branch_name,payment_method,transaction_number,paid_at,paid_by,image',
                'expiredInvestment.paidBy:id,name,email',
                'verifiedBy:id,name,email',
            ]);

            // 1. Hierarchy Visibility Logic
            if ($user->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $user->assignedBranches()->pluck('branches.id')->toArray();
                $query->whereHas('investment', function ($q) use ($assignedBranchIds) {
                    $q->whereIn('branch_id', $assignedBranchIds);
                });
            } elseif (! $user->hasRole('Super Admin') && ($user->user_type !== 'admin')) {
                $descendantIds = $user->getAllDescendantIds();
                $accessibleUserIds = array_merge([$user->id], $descendantIds);
                $query->whereHas('investment', function ($q) use ($accessibleUserIds) {
                    $q->whereIn('created_by', $accessibleUserIds);
                });
            }

            // 2. Branch Filter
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
                $query->whereHas('investment', function ($q) use ($request) {
                    $q->where('branch_id', $request->branch_id);
                });
            }

            // 3. Verification Status Filter (pending, verified, rejected)
            if ($request->filled('verification_status')) {
                $query->where('verification_status', $request->verification_status);
            }

            // 4. Date Range Filters
            if ($request->filled('from_date') && $request->filled('to_date')) {
                $query->whereBetween('created_at', [$request->from_date . ' 00:00:00', $request->to_date . ' 23:59:59']);
            } elseif ($request->filled('from_date')) {
                $query->whereDate('created_at', '>=', $request->from_date);
            } elseif ($request->filled('to_date')) {
                $query->whereDate('created_at', '<=', $request->to_date);
            }

            // 5. Search Filter
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('noc_number', 'like', "%{$search}%")
                        ->orWhere('witness_one_name', 'like', "%{$search}%")
                        ->orWhere('witness_one_nic', 'like', "%{$search}%")
                        ->orWhere('witness_two_name', 'like', "%{$search}%")
                        ->orWhere('witness_two_nic', 'like', "%{$search}%")
                        ->orWhereHas('customer', function ($cq) use ($search) {
                            $cq->where('full_name', 'like', "%{$search}%")
                                ->orWhere('customer_code', 'like', "%{$search}%")
                                ->orWhere('id_number', 'like', "%{$search}%");
                        })
                        ->orWhereHas('investment', function ($iq) use ($search) {
                            $iq->where('policy_number', 'like', "%{$search}%")
                                ->orWhere('application_number', 'like', "%{$search}%")
                                ->orWhere('sales_code', 'like', "%{$search}%");
                        });
                });
            }

            // 6. Summary Statistics before pagination
            $statsQuery = clone $query;
            $stats = [
                'total_noc_count' => (clone $statsQuery)->count(),
                'total_verified_count' => (clone $statsQuery)->where('verification_status', 'verified')->count(),
                'total_pending_count' => (clone $statsQuery)->where('verification_status', 'pending')->count(),
                'total_rejected_count' => (clone $statsQuery)->where('verification_status', 'rejected')->count(),
                'total_investment_amount' => round((float) (clone $statsQuery)->sum('investment_amount'), 2),
                'total_maturity_amount' => round((float) (clone $statsQuery)->sum('maturity_amount'), 2),
                'total_amount' => round((float) (clone $statsQuery)->sum('total_amount'), 2),
            ];

            // 7. Execute Pagination
            $nocs = $query->orderBy('created_at', 'desc')->paginate($perPage);

            // 8. Transform Collection for fallback bank details and image URLs
            $nocs->getCollection()->transform(function ($noc) {
                $investment = $noc->investment;
                if ($investment) {
                    if (! $investment->bankDetail && $noc->customer && $noc->customer->bankDetails && $noc->customer->bankDetails->isNotEmpty()) {
                        $investment->setRelation('bankDetail', $noc->customer->bankDetails->first());
                    }
                    if ($noc->customer) {
                        $noc->customer->unsetRelation('bankDetails');
                    }
                }
                if ($noc->expiredInvestment) {
                    if ($noc->expiredInvestment->image) {
                        $noc->expiredInvestment->image_url = asset($noc->expiredInvestment->image);
                    } else {
                        $noc->expiredInvestment->image_url = null;
                    }
                }
                return $noc;
            });

            return response()->json([
                'status' => 'success',
                'message' => 'NOC records retrieved successfully',
                'stats' => $stats,
                'data' => $nocs,
            ], 200);

        } catch (\Throwable $th) {
            $this->logActivity('Error', 'InvestmentNoc', 'Failed to retrieve NOC records', [
                'error' => $th->getMessage(),
                'user_id' => Auth::id(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve NOC records',
                'error' => config('app.debug') ? $th->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Display the specified No Objection Certificate (NOC) record.
     */
    public function show($id)
    {
        try {
            $user = Auth::guard('api')->user();

            $query = InvestmentNoc::with([
                'investment.customer' => function ($q) {
                    $q->with('bankDetails');
                },
                'investment.branch',
                'investment.investmentProduct',
                'investment.beneficiary',
                'investment.bankDetail',
                'investment.creator',
                'investment.unitHead',
                'customer.bankDetails',
                'expiredInvestment.paidBy',
                'expiredInvestment.verifiedBy',
                'verifiedBy',
            ]);

            // Query by NOC id, noc_number, or investment_id
            $noc = $query->where(function ($q) use ($id) {
                $q->where('id', $id)
                    ->orWhere('noc_number', $id)
                    ->orWhere('investment_id', $id);
            })->first();

            if (! $noc) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'NOC record not found.',
                ], 404);
            }

            // Hierarchy verification
            if ($user->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $user->assignedBranches()->pluck('branches.id')->toArray();
                if (! in_array($noc->investment->branch_id ?? null, $assignedBranchIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized access to this branch data.',
                    ], 403);
                }
            } elseif (! $user->hasRole('Super Admin') && ($user->user_type !== 'admin')) {
                $descendantIds = $user->getAllDescendantIds();
                $accessibleUserIds = array_merge([$user->id], $descendantIds);
                if (! in_array($noc->investment->created_by ?? null, $accessibleUserIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized access to this investment data.',
                    ], 403);
                }
            }

            // Fallback bank details
            $investment = $noc->investment;
            if ($investment) {
                if (! $investment->bankDetail && $noc->customer && $noc->customer->bankDetails && $noc->customer->bankDetails->isNotEmpty()) {
                    $investment->setRelation('bankDetail', $noc->customer->bankDetails->first());
                }
            }

            if ($noc->expiredInvestment) {
                if ($noc->expiredInvestment->image) {
                    $noc->expiredInvestment->image_url = asset($noc->expiredInvestment->image);
                } else {
                    $noc->expiredInvestment->image_url = null;
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'NOC details retrieved successfully',
                'data' => $noc,
            ], 200);

        } catch (\Throwable $th) {
            $this->logActivity('Error', 'InvestmentNoc', 'Failed to retrieve NOC details', [
                'id' => $id,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve NOC details',
                'error' => config('app.debug') ? $th->getMessage() : null,
            ], 500);
        }
    }
}
