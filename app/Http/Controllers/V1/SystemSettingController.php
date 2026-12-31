<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\SystemSetting;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;

class SystemSettingController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:System Setting Index', only: ['index']),
            new Middleware('permission:System Setting Update', only: ['update']),
        ];
    }

    /**
     * Get system settings as key-value pairs and list.
     */
    public function index(Request $request)
    {
        try {
            $query = SystemSetting::query();

            if ($request->filled('keys')) {
                $keys = is_array($request->keys) ? $request->keys : explode(',', $request->keys);
                $query->whereIn('key', $keys);
            }

            $settings = $query->orderBy('key', 'asc')->get();

            return response()->json([
                'status' => 'success',
                'message' => 'System settings retrieved successfully',
                'data' => [
                    'settings' => $settings,
                    'key_value' => $settings->pluck('value', 'key'),
                ],
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve system settings',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Update one or more system settings in key-value format.
     * Supports either { "key": "...", "value": "..." } or { "settings": { "key": "value", ... } }.
     */
    public function update(Request $request)
    {
        try {
            $request->validate([
                'key' => 'required_without:settings|string|max:255',
                'value' => 'required_with:key|nullable|string|max:1000',
                'settings' => 'required_without:key|array',
            ]);

            $updated = [];

            if ($request->filled('settings') && is_array($request->settings)) {
                foreach ($request->settings as $key => $value) {
                    if (in_array($key, ['renewal_bonus_percentage', 'renewal_commission_percentage', 'renewal_override_commission_percentage', 'admin_cost'])) {
                        if (!is_numeric($value) || (float) $value < 0) {
                            return response()->json([
                                'status' => 'error',
                                'message' => "The setting '{$key}' must be a non-negative number.",
                            ], 422);
                        }
                    }
                    $updated[] = SystemSetting::setSetting((string) $key, $value !== null ? (string) $value : null);
                }
            } elseif ($request->filled('key')) {
                $key = (string) $request->key;
                $value = $request->value;

                if (in_array($key, ['renewal_bonus_percentage', 'renewal_commission_percentage', 'renewal_override_commission_percentage', 'admin_cost'])) {
                    if (!is_numeric($value) || (float) $value < 0) {
                        return response()->json([
                            'status' => 'error',
                            'message' => "The setting '{$key}' must be a non-negative number.",
                        ], 422);
                    }
                }

                $updated[] = SystemSetting::setSetting($key, $value !== null ? (string) $value : null);
            }

            $this->logActivity('Update', 'SystemSetting', 'System settings updated', [
                'user_id' => Auth::id(),
                'updated_keys' => collect($updated)->pluck('key')->toArray(),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'System settings updated successfully',
                'data' => [
                    'updated' => $updated,
                    'key_value' => SystemSetting::pluck('value', 'key'),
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
                'message' => 'Failed to update system settings',
                'error' => $th->getMessage(),
            ], 500);
        }
    }
}
