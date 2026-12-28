<?php

namespace App\Http\Requests;

use App\Models\EmployeeHistory;
use App\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class ToggleUserStatusRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $targetUser = User::find($this->route('id'));

        // Keep backward-compatible optional fields for non-hierarchy users or missing user (handled in controller)
        if (!$targetUser || $targetUser->user_type !== 'hierarchy') {
            return [
                'deactivation_type' => 'nullable|in:temporary,permanent',
                'end_date' => 'nullable|date',
                'reason' => 'nullable|string|max:1000',
                'employee_code' => 'nullable|string|max:255',
                'join_date' => 'nullable|date',
            ];
        }

        // Case A: Deactivating an active hierarchy employee
        if ($targetUser->is_active) {
            $endDateRules = ['required_if:deactivation_type,permanent', 'nullable', 'date'];
            if ($targetUser->join_date) {
                $endDateRules[] = 'after_or_equal:' . $targetUser->join_date->toDateString();
            }

            return [
                'deactivation_type' => 'required|in:temporary,permanent',
                'reason' => 'required|string|max:1000',
                'end_date' => $endDateRules,
            ];
        }

        // Case B: Rejoining a permanently deactivated hierarchy employee
        if ($targetUser->deactivation_type === 'permanent') {
            $joinDateRules = ['required', 'date'];
            if ($targetUser->end_date) {
                $joinDateRules[] = 'after_or_equal:' . $targetUser->end_date->toDateString();
            }

            return [
                'employee_code' => [
                    'required',
                    'string',
                    'max:255',
                    'unique:users,employee_code',
                    function ($attribute, $value, $fail) {
                        if (EmployeeHistory::where('employee_code', $value)->exists()) {
                            $fail('This employee code has already been used in employee history. Please assign a new employee code.');
                        }
                    },
                ],
                'join_date' => $joinDateRules,
                'reason' => 'required|string|max:1000',
            ];
        }

        // Case C: Reactivating a temporarily deactivated hierarchy employee
        return [
            'reason' => 'required|string|max:1000',
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        $errorMessages = $validator->errors();

        $fieldErrors = collect($errorMessages->getMessages())->map(function ($messages, $field) {
            return [
                'field' => $field,
                'messages' => $messages,
            ];
        })->values();

        $message = $fieldErrors->count() > 1
            ? 'There are multiple validation errors. Please review the form and correct the issues.'
            : 'There is an issue with the input for ' . $fieldErrors->first()['field'] . '.';

        throw new HttpResponseException(response()->json([
            'status' => 'error',
            'message' => $message,
            'errors' => $fieldErrors,
        ], 422));
    }
}
