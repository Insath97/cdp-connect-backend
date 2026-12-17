<?php

namespace App\Http\Controllers\V1;

use App\Traits\ActivityLogTrait;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateUserRequest;
use App\Http\Requests\ToggleUserStatusRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Mail\UserCreateMail;
use App\Models\EmployeeHistory;
use App\Models\User;
use App\Traits\FileUploadTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Spatie\Permission\Models\Role;

class UserController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    use FileUploadTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:User Index', only: ['index', 'show']),
            new Middleware('permission:User Create', only: ['store']),
            new Middleware('permission:User Update', only: ['update']),
            new Middleware('permission:User Delete', only: ['destroy']),
            new Middleware('permission:User Toggle Status', only: ['toggleStatus']),
            new Middleware('permission:Employee History Index', only: ['employeeHistory', 'allEmployeeHistories']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $currentUser = Auth::guard('api')->user();
            $perPage = $request->get('per_page', 15);
            $query = User::with(['level', 'branch', 'parent', 'roles', 'assignedBranches:id,name,code']);

            if ($currentUser->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $currentUser->assignedBranches()->pluck('branches.id')->toArray();
                $query->whereIn('branch_id', $assignedBranchIds);
            }

            if ($request->has('search') && $request->search !== null && $request->search !== '') {
                $search = $request->search;
                $cleanSearch = str_replace(' ', '', $search);
                $words = array_filter(explode(' ', $search));
                $query->where(function (Builder $builder) use ($search, $cleanSearch, $words) {
                    $builder->where(function ($sub) use ($search, $cleanSearch) {
                        $sub->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('username', 'like', "%{$search}%")
                            ->orWhere('employee_code', 'like', "%{$search}%")
                            ->orWhere('id_number', 'like', "%{$search}%")
                            ->orWhereRaw("REPLACE(id_number, ' ', '') like ?", ["%{$cleanSearch}%"]);
                    });

                    if (count($words) > 1) {
                        $builder->orWhere(function ($sub) use ($words) {
                            foreach ($words as $word) {
                                $sub->where(function ($wordSub) use ($word) {
                                    $wordSub->where('name', 'like', "%{$word}%")
                                        ->orWhere('username', 'like', "%{$word}%");
                                });
                            }
                        });
                    }
                });
            }

            if ($request->has('user_type')) {
                $query->where('user_type', $request->user_type);
            }

            if ($request->has('role')) {
                $roleName = $request->role;
                $query->whereHas('roles', function ($q) use ($roleName) {
                    $q->where('name', $roleName);
                });
            }

            if ($request->has('level_id')) {
                $query->where('level_id', $request->level_id);
            }

            if ($request->has('branch_id')) {
                $query->where('branch_id', $request->branch_id);
            }

            if ($request->has('is_active')) {
                $request->boolean('is_active') ? $query->where('is_active', true) : $query->where('is_active', false);
            }

            $users = $query->paginate($perPage);

            // Transform data to hide pivot
            $users->getCollection()->transform(function ($user) {
                $userData = $user->toArray();
                if (isset($userData['roles'])) {
                    foreach ($userData['roles'] as &$role) {
                        unset($role['pivot']);
                    }
                }
                if (isset($userData['assigned_branches'])) {
                    foreach ($userData['assigned_branches'] as &$branch) {
                        unset($branch['pivot']);
                    }
                }
                return $userData;
            });

            $this->logActivity('Index', 'User', 'Users index accessed', [
                'user_id' => Auth::id(),
                'filters' => $request->only(['search', 'user_type', 'level_id', 'branch_id', 'is_active', 'role']),
                'count' => $users->count()
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Users retrieved successfully',
                'data' => $users
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve users',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    public function store(CreateUserRequest $request)
    {
        try {
            $currentUser = auth("api")->user();
            $data = $request->validated();

            if ($currentUser->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $currentUser->assignedBranches()->pluck('branches.id')->toArray();
                if (!isset($data['branch_id']) || !in_array($data['branch_id'], $assignedBranchIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized. You can only create users in your assigned branches.'
                    ], 403);
                }
            }

            // Hash password
            $rawPassword = $data['password'];
            $data['password'] = Hash::make($rawPassword);

            // For admin users, ensure hierarchy fields are null/ignored if sent
            if ($data['user_type'] === 'admin') {
                $data['level_id'] = null;

                // Keep parent_user_id, branch_id, and other location fields if provided.
                // Otherwise, explicitly default them to null.
                if (!isset($data['parent_user_id'])) {
                    $data['parent_user_id'] = null;
                }
                if (!isset($data['branch_id'])) {
                    $data['branch_id'] = null;
                }
                if (!isset($data['zone_id'])) {
                    $data['zone_id'] = null;
                }
                if (!isset($data['region_id'])) {
                    $data['region_id'] = null;
                }
                if (!isset($data['province_id'])) {
                    $data['province_id'] = null;
                }
            }

            // Handle Profile Image
            $imagePath = $this->handleFileUpload($request, 'profile_image', null, 'users/profile', $data['email']);
            if ($imagePath) {
                $data['profile_image'] = $imagePath;
            }

            $user = User::create($data);

            // Record initial employment history for hierarchy employees
            if ($user->user_type === 'hierarchy' && $user->employee_code) {
                EmployeeHistory::create([
                    'user_id' => $user->id,
                    'employee_code' => $user->employee_code,
                    'action_type' => 'joined',
                    'deactivation_type' => null,
                    'join_date' => $user->join_date ?? now()->toDateString(),
                    'end_date' => null,
                    'reason' => 'Initial joining',
                    'action_by' => Auth::id(),
                ]);
            }

            // Assign Role
            if (isset($data['role'])) {
                $user->assignRole($data['role']);
            }

            // Sync Assigned Branches (for Branch Coordinator)
            if (isset($data['assigned_branch_ids'])) {
                $user->assignedBranches()->sync($data['assigned_branch_ids']);
            }

            // Send Email
            try {
                // Load relationships for enriched email data
                $user->load(['parent', 'level', 'branch', 'zone', 'region', 'province']);

                // Prepare email data - ONLY include existing data, no N/A
                $emailData = [
                    'user' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'username' => $user->username,
                        'email' => $user->email,
                        'employee_code' => $user->employee_code,
                        'user_type' => $user->user_type,
                        'email_verified_at' => $user->email_verified_at,
                    ],
                    'password' => $rawPassword,
                    'role' => $data['role'] ?? null,
                    'created_by' => $currentUser ? $currentUser->name : 'System',
                    'login_url' => config('app.frontend_url') ?? config('app.url'),
                ];

                // Only add relationships if they exist
                if ($user->parent) {
                    $emailData['parent_name'] = $user->parent->name;
                }

                if ($user->level) {
                    $emailData['level_name'] = $user->level->name;
                }

                if ($user->branch) {
                    $emailData['branch_name'] = $user->branch->name;
                }

                if ($user->zone) {
                    $emailData['zone_name'] = $user->zone->name;
                }

                if ($user->region) {
                    $emailData['region_name'] = $user->region->name;
                }

                if ($user->province) {
                    $emailData['province_name'] = $user->province->name;
                }

                Mail::to($user->email)->send(new UserCreateMail($emailData));

                $this->logActivity('Info', 'User', 'User creation email sent', [
                    'user_id' => $user->id,
                    'user_type' => $user->user_type
                ]);
            } catch (\Throwable $th) {
                $this->logActivity('Error', 'User', 'Failed to send user creation email: ' . $th->getMessage());
            }

            $user->load([
                'roles' => function ($q) {
                    $q->select('id', 'name');
                },
                'assignedBranches:id,name,code'
            ]);

            $this->logActivity('Create', 'User', 'User created', [
                'admin_id' => Auth::id(),
                'created_user_id' => $user->id,
                'user_type' => $user->user_type
            ]);

            $userData = $user->toArray();
            if (isset($userData['roles'])) {
                foreach ($userData['roles'] as &$role) {
                    unset($role['pivot']);
                }
            }
            if (isset($userData['assigned_branches'])) {
                foreach ($userData['assigned_branches'] as &$branch) {
                    unset($branch['pivot']);
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'User created successfully',
                'data' => $userData
            ], 201);
        } catch (\Throwable $th) {
            if (isset($imagePath)) {
                $this->deleteFile($imagePath);
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create user',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    public function show(string $id)
    {
        try {
            $user = User::with(['level', 'branch', 'zone', 'region', 'province', 'parent', 'children', 'roles', 'assignedBranches:id,name,code'])->find($id);

            if (!$user) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'User not found'
                ], 404);
            }

            $currentUser = Auth::guard('api')->user();
            if ($currentUser->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $currentUser->assignedBranches()->pluck('branches.id')->toArray();
                if (!$user->branch_id || !in_array($user->branch_id, $assignedBranchIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized. This user is not in your assigned branches.'
                    ], 403);
                }
            }

            $this->logActivity('View', 'User', 'User viewed', [
                'viewer_id' => Auth::id(),
                'viewed_user_id' => $user->id
            ]);

            $userData = $user->toArray();
            if (isset($userData['roles'])) {
                foreach ($userData['roles'] as &$role) {
                    unset($role['pivot']);
                }
            }
            if (isset($userData['assigned_branches'])) {
                foreach ($userData['assigned_branches'] as &$branch) {
                    unset($branch['pivot']);
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'User retrieved successfully',
                'data' => $userData
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve user',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    public function update(UpdateUserRequest $request, string $id)
    {
        try {
            $user = User::find($id);

            if (!$user) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'User not found'
                ], 404);
            }

            $currentUser = Auth::guard('api')->user();
            $data = $request->validated();

            if ($currentUser->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $currentUser->assignedBranches()->pluck('branches.id')->toArray();

                if ($user->branch_id && !in_array($user->branch_id, $assignedBranchIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized. This user is not in your assigned branches.'
                    ], 403);
                }

                if (isset($data['branch_id']) && !in_array($data['branch_id'], $assignedBranchIds)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized. You cannot move a user to a branch you are not assigned to.'
                    ], 403);
                }
            }

            if (isset($data['password'])) {
                $data['password'] = Hash::make($data['password']);
            } else {
                unset($data['password']);
            }

            // Logic to clear hierarchy fields if switching to admin
            if (isset($data['user_type']) && $data['user_type'] === 'admin') {
                $data['level_id'] = null;

                // If updating the user to admin type from a non-admin type, clear hierarchy fields
                // EXCEPT when they are explicitly provided in the request data.
                if ($user->user_type !== 'admin') {
                    if (!array_key_exists('parent_user_id', $data)) {
                        $data['parent_user_id'] = null;
                    }
                    if (!array_key_exists('branch_id', $data)) {
                        $data['branch_id'] = null;
                    }
                    if (!array_key_exists('zone_id', $data)) {
                        $data['zone_id'] = null;
                    }
                    if (!array_key_exists('region_id', $data)) {
                        $data['region_id'] = null;
                    }
                    if (!array_key_exists('province_id', $data)) {
                        $data['province_id'] = null;
                    }
                }
            }

            // Handle Image Upload
            $imagePath = $this->handleFileUpload($request, 'profile_image', $user->profile_image, 'users/profile', $user->email);
            if ($imagePath) {
                $data['profile_image'] = $imagePath;
            }

            $user->update($data);

            if (isset($data['role'])) {
                $user->syncRoles([$data['role']]);
            }

            // Sync Assigned Branches (for Branch Coordinator)
            if (isset($data['assigned_branch_ids'])) {
                $user->assignedBranches()->sync($data['assigned_branch_ids']);
            }

            $user->refresh();
            $user->load([
                'roles' => function ($q) {
                    $q->select('id', 'name');
                },
                'assignedBranches:id,name,code'
            ]);

            $this->logActivity('Update', 'User', 'User updated', [
                'admin_id' => Auth::id(),
                'updated_user_id' => $user->id,
                'updated_fields' => array_keys($data)
            ]);

            $userData = $user->toArray();
            if (isset($userData['roles'])) {
                foreach ($userData['roles'] as &$role) {
                    unset($role['pivot']);
                }
            }
            if (isset($userData['assigned_branches'])) {
                foreach ($userData['assigned_branches'] as &$branch) {
                    unset($branch['pivot']);
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'User updated successfully',
                'data' => $userData
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update user',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    public function destroy(string $id)
    {
        try {
            $user = User::find($id);

            if (!$user) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'User not found'
                ], 404);
            }

            // Check if user is Super Admin
            if (!Auth::user()->hasRole('Super Admin')) {
                $this->logActivity('Warning', 'User', 'Unauthorized user deletion attempt', [
                    'user_id' => Auth::id(),
                    'target_user_id' => $id
                ]);
                return response()->json([
                    'status' => 'error',
                    'message' => 'Only Super Admin can delete users'
                ], 403);
            }

            // Prevent self-deletion
            if ($user->id === Auth::id()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'You cannot delete your own account'
                ], 422);
            }

            $this->deleteFile($user->profile_image);
            $user->delete();

            $this->logActivity('Delete', 'User', 'User deleted', [
                'admin_id' => Auth::id(),
                'deleted_user_id' => $id
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'User deleted successfully'
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete user',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    public function toggleStatus(ToggleUserStatusRequest $request, string $id)
    {
        DB::beginTransaction();
        try {
            $user = User::find($id);

            if (!$user) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'User not found'
                ], 404);
            }

            // Prevent self-deactivation
            if ($user->id === Auth::id()) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'You cannot deactivate your own account'
                ], 422);
            }

            $newStatus = !$user->is_active;
            $historyRecord = null;

            if ($user->user_type === 'hierarchy') {
                if (!$newStatus) {
                    // Deactivating an active hierarchy employee (temporary or permanent)
                    $deactivationType = $request->input('deactivation_type');
                    $endDate = $deactivationType === 'permanent' ? $request->input('end_date') : null;
                    $reason = $request->input('reason');

                    $user->is_active = false;
                    $user->can_login = false;
                    $user->deactivation_type = $deactivationType;
                    $user->end_date = $endDate;
                    $user->save();

                    $historyRecord = EmployeeHistory::create([
                        'user_id' => $user->id,
                        'employee_code' => $user->employee_code,
                        'action_type' => $deactivationType === 'permanent' ? 'permanent_inactive' : 'temporary_inactive',
                        'deactivation_type' => $deactivationType,
                        'join_date' => $user->join_date,
                        'end_date' => $endDate,
                        'reason' => $reason,
                        'action_by' => Auth::id(),
                    ]);
                } elseif ($user->deactivation_type === 'permanent') {
                    // Rejoining a permanently deactivated hierarchy employee with new employee_code & join_date
                    $newEmployeeCode = $request->input('employee_code');
                    $newJoinDate = $request->input('join_date');
                    $reason = $request->input('reason');

                    $user->employee_code = $newEmployeeCode;
                    $user->join_date = $newJoinDate;
                    $user->end_date = null;
                    $user->deactivation_type = null;
                    $user->is_active = true;
                    $user->can_login = true;
                    $user->save();

                    $historyRecord = EmployeeHistory::create([
                        'user_id' => $user->id,
                        'employee_code' => $newEmployeeCode,
                        'action_type' => 'rejoined',
                        'deactivation_type' => null,
                        'join_date' => $newJoinDate,
                        'end_date' => null,
                        'reason' => $reason,
                        'action_by' => Auth::id(),
                    ]);
                } else {
                    // Reactivating a temporarily deactivated hierarchy employee
                    $reason = $request->input('reason');

                    $user->deactivation_type = null;
                    $user->end_date = null;
                    $user->is_active = true;
                    $user->can_login = true;
                    $user->save();

                    $historyRecord = EmployeeHistory::create([
                        'user_id' => $user->id,
                        'employee_code' => $user->employee_code,
                        'action_type' => 'reactivated',
                        'deactivation_type' => null,
                        'join_date' => $user->join_date,
                        'end_date' => null,
                        'reason' => $reason,
                        'action_by' => Auth::id(),
                    ]);
                }
            } else {
                // Non-hierarchy users (admin / customer)
                $user->is_active = $newStatus;
                $user->can_login = $newStatus;
                $user->save();
            }

            DB::commit();

            $this->logActivity('Toggle Status', 'User', 'User status and login toggled', [
                'admin_id' => Auth::id(),
                'target_user_id' => $user->id,
                'is_active' => $user->is_active,
                'can_login' => $user->can_login,
                'deactivation_type' => $user->deactivation_type,
                'action_type' => $historyRecord?->action_type,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'User status updated successfully',
                'data' => [
                    'id' => $user->id,
                    'employee_code' => $user->employee_code,
                    'join_date' => $user->join_date?->format('Y-m-d'),
                    'end_date' => $user->end_date?->format('Y-m-d'),
                    'deactivation_type' => $user->deactivation_type,
                    'is_active' => $user->is_active,
                    'can_login' => $user->can_login,
                    'latest_history' => $historyRecord,
                ]
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to toggle user status',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Get the employment history timeline for a specific user.
     */
    public function employeeHistory(string $id)
    {
        try {
            $user = User::with(['level:id,level_name,code', 'branch:id,name,code'])->find($id);

            if (!$user) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'User not found'
                ], 404);
            }

            $histories = EmployeeHistory::with(['actionByUser:id,name,username,employee_code'])
                ->where('user_id', $user->id)
                ->orderBy('id', 'desc')
                ->get();

            return response()->json([
                'status' => 'success',
                'message' => 'Employee history retrieved successfully',
                'data' => [
                    'user' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'username' => $user->username,
                        'email' => $user->email,
                        'employee_code' => $user->employee_code,
                        'user_type' => $user->user_type,
                        'is_active' => $user->is_active,
                        'join_date' => $user->join_date?->format('Y-m-d'),
                        'end_date' => $user->end_date?->format('Y-m-d'),
                        'deactivation_type' => $user->deactivation_type,
                        'level' => $user->level,
                        'branch' => $user->branch,
                    ],
                    'histories' => $histories,
                ]
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve employee history',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * List all employee history records with optional filters.
     */
    public function allEmployeeHistories(Request $request)
    {
        try {
            $perPage = $request->get('per_page', 15);
            $query = EmployeeHistory::with([
                'user:id,name,username,email,employee_code,user_type,is_active,deactivation_type',
                'actionByUser:id,name,username,employee_code',
            ]);

            if ($request->filled('user_id')) {
                $query->where('user_id', $request->user_id);
            }

            if ($request->filled('employee_code')) {
                $query->where('employee_code', 'like', "%{$request->employee_code}%");
            }

            if ($request->filled('action_type')) {
                $query->where('action_type', $request->action_type);
            }

            if ($request->filled('deactivation_type')) {
                $query->where('deactivation_type', $request->deactivation_type);
            }

            if ($request->filled('from_date')) {
                $query->whereDate('created_at', '>=', $request->from_date);
            }

            if ($request->filled('to_date')) {
                $query->whereDate('created_at', '<=', $request->to_date);
            }

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('employee_code', 'like', "%{$search}%")
                        ->orWhere('reason', 'like', "%{$search}%")
                        ->orWhereHas('user', function ($uq) use ($search) {
                            $uq->where('name', 'like', "%{$search}%")
                                ->orWhere('username', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%");
                        });
                });
            }

            $histories = $query->orderBy('id', 'desc')->paginate($perPage);

            return response()->json([
                'status' => 'success',
                'message' => 'Employee histories retrieved successfully',
                'data' => $histories,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve employee histories',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Get a list of users for select box
     */
    public function getAvailableUsers(Request $request)
    {
        try {
            $currentUser = Auth::guard('api')->user();
            $query = User::where('is_active', true);

            if ($currentUser->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $currentUser->assignedBranches()->pluck('branches.id')->toArray();
                $query->whereIn('branch_id', $assignedBranchIds);
            }

            // Filter by user_type if provided
            if ($request->has('user_type')) {
                $query->where('user_type', $request->user_type);
            }

            // Filter by branch if provided
            if ($request->has('branch_id')) {
                $query->where('branch_id', $request->branch_id);
            }

            // Search
            if ($request->has('search') && $request->search !== null && $request->search !== '') {
                $search = $request->search;
                $cleanSearch = str_replace(' ', '', $search);
                $words = array_filter(explode(' ', $search));
                $query->where(function ($q) use ($search, $cleanSearch, $words) {
                    $q->where(function ($sub) use ($search, $cleanSearch) {
                        $sub->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('username', 'like', "%{$search}%")
                            ->orWhere('employee_code', 'like', "%{$search}%")
                            ->orWhere('id_number', 'like', "%{$search}%")
                            ->orWhereRaw("REPLACE(id_number, ' ', '') like ?", ["%{$cleanSearch}%"]);
                    });

                    if (count($words) > 1) {
                        $q->orWhere(function ($sub) use ($words) {
                            foreach ($words as $word) {
                                $sub->where(function ($wordSub) use ($word) {
                                    $wordSub->where('name', 'like', "%{$word}%")
                                        ->orWhere('username', 'like', "%{$word}%");
                                });
                            }
                        });
                    }
                });
            }

            $users = $query->select('id', 'name', 'username', 'user_type', 'branch_id', 'is_active')
                ->orderBy('name', 'asc')
                ->get();

            return response()->json([
                'status' => 'success',
                'message' => 'Users retrieved successfully',
                'data' => $users
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve users',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Get a list of users for select box filtered by specific levels (Consultant, Senior Consultant, Group Leader, Senior Group Leader)
     */
    public function getHierarchyUsersByBranch(Request $request)
    {
        try {
            $perPage = $request->input('per_page', 15);
            $currentUser = Auth::guard('api')->user();
            // Level IDs from LevelSeeder: 8=SGL, 9=GL, 10=SC, 11=C
            $hierarchyLevels = [24, 25, 26];

            $query = User::where('is_active', true)
                ->whereIn('level_id', $hierarchyLevels);

            if ($currentUser->hasRole('Branch Coordinator')) {
                $assignedBranchIds = $currentUser->assignedBranches()->pluck('branches.id')->toArray();
                $query->whereIn('branch_id', $assignedBranchIds);
            }

            // Filter by branch if provided
            if ($request->has('branch_id')) {
                $query->where('branch_id', $request->branch_id);
            }

            // Search
            if ($request->has('search') && $request->search !== null && $request->search !== '') {
                $search = $request->search;
                $cleanSearch = str_replace(' ', '', $search);
                $words = array_filter(explode(' ', $search));
                $query->where(function ($q) use ($search, $cleanSearch, $words) {
                    $q->where(function ($sub) use ($search, $cleanSearch) {
                        $sub->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('username', 'like', "%{$search}%")
                            ->orWhere('employee_code', 'like', "%{$search}%")
                            ->orWhere('id_number', 'like', "%{$search}%")
                            ->orWhereRaw("REPLACE(id_number, ' ', '') like ?", ["%{$cleanSearch}%"]);
                    });

                    if (count($words) > 1) {
                        $q->orWhere(function ($sub) use ($words) {
                            foreach ($words as $word) {
                                $sub->where(function ($wordSub) use ($word) {
                                    $wordSub->where('name', 'like', "%{$word}%")
                                        ->orWhere('username', 'like', "%{$word}%");
                                });
                            }
                        });
                    }
                });
            }

            $users = $query->select('id', 'name', 'username', 'employee_code', 'level_id', 'branch_id', 'is_active')
                ->with(['level:id,level_name'])
                ->get();

            // Sort in PHP to be database agnostic (SQLite compatibility)
            $orderMap = [9 => 1, 10 => 2, 11 => 3, 15 => 1, 16 => 2, 17 => 3];
            $users = $users->sortBy(function ($user) use ($orderMap) {
                return $orderMap[$user->level_id] ?? 99;
            })->values();

            return response()->json([
                'status' => 'success',
                'message' => 'Hierarchy users retrieved successfully',
                'data' => $users
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve hierarchy users',
                'error' => $th->getMessage()
            ], 500);
        }
    }
}
