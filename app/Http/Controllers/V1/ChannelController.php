<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ChangeChannelHeadRequest;
use App\Http\Requests\CreateChannelRequest;
use App\Http\Requests\UpdateChannelRequest;
use App\Models\Channel;
use App\Models\User;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;

class ChannelController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Channel Index', only: ['index', 'show']),
            new Middleware('permission:Channel Create', only: ['store']),
            new Middleware('permission:Channel Update', only: ['update']),
            new Middleware('permission:Channel Delete', only: ['destroy']),
            new Middleware('permission:Channel Toggle Status', only: ['toggleStatus']),
            new Middleware('permission:Channel Change Head', only: ['changeHead', 'getAvailableHeads']),
        ];
    }

    /**
     * Display a listing of channels.
     */
    public function index(Request $request)
    {
        try {
            $perPage = $request->get('per_page', 15);
            $query = Channel::with(['channelHead:id,name,username,email,employee_code']);

            if ($request->filled('search')) {
                $query->search($request->search);
            }

            if ($request->has('is_active')) {
                $request->boolean('is_active') ? $query->active() : $query->where('is_active', false);
            }

            if ($request->has('has_head')) {
                $request->boolean('has_head')
                    ? $query->whereNotNull('channel_head_id')
                    : $query->whereNull('channel_head_id');
            }

            $channels = $query->orderBy('id', 'desc')->paginate($perPage);

            $this->logActivity('Index', 'Channel', 'Channels index accessed', [
                'user_id' => Auth::id(),
                'filters' => $request->only(['search', 'is_active', 'per_page', 'has_head']),
                'count' => $channels->count(),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Channels retrieved successfully',
                'data' => $channels,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve channels',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Store a newly created channel.
     */
    public function store(CreateChannelRequest $request)
    {
        try {
            $data = $request->validated();
            $channel = Channel::create($data);
            $channel->load('channelHead:id,name,username,email,employee_code');

            $this->logActivity('Create', 'Channel', 'Channel created', [
                'user_id' => Auth::id(),
                'channel_id' => $channel->id,
                'channel_name' => $channel->name,
                'channel_head_id' => $channel->channel_head_id,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Channel created successfully',
                'data' => $channel,
            ], 201);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create channel',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Display the specified channel.
     */
    public function show(string $id)
    {
        try {
            $channel = Channel::with(['channelHead:id,name,username,email,employee_code'])->find($id);

            if (!$channel) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Channel not found',
                ], 404);
            }

            $this->logActivity('View', 'Channel', 'Channel viewed', [
                'user_id' => Auth::id(),
                'channel_id' => $channel->id,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Channel retrieved successfully',
                'data' => $channel,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve channel',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Update the specified channel.
     */
    public function update(UpdateChannelRequest $request, string $id)
    {
        try {
            $channel = Channel::find($id);

            if (!$channel) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Channel not found',
                ], 404);
            }

            $data = $request->validated();
            $channel->update($data);
            $channel->load('channelHead:id,name,username,email,employee_code');

            $this->logActivity('Update', 'Channel', 'Channel updated', [
                'user_id' => Auth::id(),
                'channel_id' => $channel->id,
                'updated_fields' => array_keys($data),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Channel updated successfully',
                'data' => $channel,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update channel',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Remove the specified channel.
     */
    public function destroy(string $id)
    {
        try {
            $channel = Channel::find($id);

            if (!$channel) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Channel not found',
                ], 404);
            }

            // Check if user is Super Admin
            if (!Auth::user()->hasRole('Super Admin')) {
                $this->logActivity('Warning', 'Channel', 'Unauthorized channel deletion attempt', [
                    'user_id' => Auth::id(),
                    'channel_id' => $id,
                ]);

                return response()->json([
                    'status' => 'error',
                    'message' => 'Only Super Admin can delete channels',
                ], 403);
            }

            $channelName = $channel->name;
            $channel->delete();

            $this->logActivity('Delete', 'Channel', 'Channel deleted', [
                'user_id' => Auth::id(),
                'channel_id' => $id,
                'channel_name' => $channelName,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Channel deleted successfully',
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete channel',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Toggle channel active status.
     */
    public function toggleStatus(string $id)
    {
        try {
            $channel = Channel::find($id);

            if (!$channel) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Channel not found',
                ], 404);
            }

            $channel->is_active = !$channel->is_active;
            $channel->save();

            $this->logActivity('Toggle Status', 'Channel', 'Channel status toggled', [
                'user_id' => Auth::id(),
                'channel_id' => $channel->id,
                'new_status' => $channel->is_active,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Channel status updated successfully',
                'data' => [
                    'id' => $channel->id,
                    'is_active' => $channel->is_active,
                ],
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to toggle channel status',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Dedicated API to change or assign Channel Head.
     * Enforces that one user can only head one channel.
     */
    public function changeHead(ChangeChannelHeadRequest $request, string $id)
    {
        try {
            $channel = Channel::find($id);

            if (!$channel) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Channel not found',
                ], 404);
            }

            $oldHeadId = $channel->channel_head_id;
            $newHeadId = $request->channel_head_id;

            // Defensive business validation: Verify user is not heading another channel
            if ($newHeadId) {
                $alreadyAssigned = Channel::where('channel_head_id', $newHeadId)
                    ->where('id', '!=', $channel->id)
                    ->first();

                if ($alreadyAssigned) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "User is already assigned as head of channel '{$alreadyAssigned->name}'. One user can only head one channel.",
                    ], 422);
                }
            }

            $channel->channel_head_id = $newHeadId;
            $channel->save();
            $channel->load('channelHead:id,name,username,email,employee_code');

            $this->logActivity('Change Head', 'Channel', 'Channel head updated', [
                'user_id' => Auth::id(),
                'channel_id' => $channel->id,
                'old_head_id' => $oldHeadId,
                'new_head_id' => $newHeadId,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Channel head updated successfully',
                'data' => $channel,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update channel head',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Get lightweight list of active channels for dropdowns.
     */
    public function getAvailableChannels(Request $request)
    {
        try {
            $channels = Channel::active()
                ->select('id', 'name', 'code', 'channel_head_id')
                ->with('channelHead:id,name,employee_code')
                ->orderBy('name', 'asc')
                ->get();

            return response()->json([
                'status' => 'success',
                'message' => 'Channels retrieved successfully',
                'data' => $channels,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve channels',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Get list of users available to be assigned as Channel Head.
     * Excludes users who are already heading another channel.
     */
    public function getAvailableHeads(Request $request)
    {
        try {
            $currentChannelId = $request->get('current_channel_id');

            // Find all user IDs currently heading other channels
            $occupiedHeadIdsQuery = Channel::whereNotNull('channel_head_id');
            if ($currentChannelId) {
                $occupiedHeadIdsQuery->where('id', '!=', $currentChannelId);
            }
            $occupiedHeadIds = $occupiedHeadIdsQuery->pluck('channel_head_id')->toArray();

            $query = User::where('is_active', true)
                ->where('user_type', '!=', 'customer')
                ->whereNotIn('id', $occupiedHeadIds);

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('employee_code', 'like', "%{$search}%");
                });
            }

            $users = $query->select('id', 'name', 'username', 'email', 'employee_code')
                ->orderBy('name', 'asc')
                ->get();

            return response()->json([
                'status' => 'success',
                'message' => 'Available channel heads retrieved successfully',
                'data' => $users,
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve available channel heads',
                'error' => $th->getMessage(),
            ], 500);
        }
    }
}
