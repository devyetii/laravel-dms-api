<?php

namespace App\Http\Requests;

use App\Enums\DeliveryStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexDeliveryRequest extends FormRequest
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
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'branch' => ['sometimes', 'string', 'uuid', Rule::exists('branches', 'id')],
            'agent' => ['sometimes', 'string', 'uuid', Rule::exists('agents', 'id')],
            'customer' => ['sometimes', 'string', 'uuid', Rule::exists('customers', 'id')],
            'status' => ['sometimes', 'string', Rule::enum(DeliveryStatus::class)],
            'sort' => ['sometimes', 'string', Rule::in(['created_at'])],
            'direction' => ['sometimes', 'string', Rule::in(['asc', 'desc'])],
            'offset' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
