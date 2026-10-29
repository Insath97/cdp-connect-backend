<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class UpdateChannelRequest extends FormRequest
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
        $channel = $this->route('channel') ?? $this->route('id');
        $channelId = is_object($channel) ? $channel->id : $channel;

        return [
            'name' => 'sometimes|string|max:255',
            'code' => [
                'sometimes',
                'string',
                'max:50',
                Rule::unique('channels', 'code')->ignore($channelId),
            ],
            'description' => 'nullable|string',
            'is_active' => 'sometimes|boolean',
            'channel_head_id' => [
                'nullable',
                'integer',
                'exists:users,id',
                Rule::unique('channels', 'channel_head_id')->ignore($channelId),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'channel_head_id.unique' => 'The selected user is already assigned as head of another channel. Each channel can only have one head and a user can only head one channel.',
            'channel_head_id.exists' => 'The selected channel head user does not exist.',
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
            'message' => $message,
            'errors' => $fieldErrors,
        ], 422));
    }
}
