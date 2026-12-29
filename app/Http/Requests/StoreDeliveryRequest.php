<?php

namespace App\Http\Requests;

use App\Models\CustomerAddress;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreDeliveryRequest extends FormRequest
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
            'customer_id' => ['bail', 'required', 'string', 'uuid', Rule::exists('customers', 'id')],
            'customer_address_id' => ['bail', 'required', 'string', 'uuid', Rule::exists('customer_addresses', 'id')],
            'branch_id' => ['bail', 'required', 'string', 'uuid', Rule::exists('branches', 'id')],
        ];
    }

    /**
     * Get the after validation callbacks.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['customer_id', 'customer_address_id'])) {
                    return;
                }

                $customerId = $this->input('customer_id');
                $customerAddressId = $this->input('customer_address_id');
                $addressBelongsToCustomer = CustomerAddress::query()
                    ->where('id', $customerAddressId)
                    ->where('customer_id', $customerId)
                    ->exists();

                if (! $addressBelongsToCustomer) {
                    $validator->errors()->add('customer_address_id', 'The selected customer address does not belong to the selected customer.');
                }
            },
        ];
    }
}
