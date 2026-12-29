<?php

namespace App\Http\Requests;

use App\Models\CustomerAddress;
use App\Models\Delivery;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateDeliveryRequest extends FormRequest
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
            'customer_id' => ['sometimes', 'bail', 'required', 'string', 'uuid', Rule::exists('customers', 'id')],
            'customer_address_id' => ['sometimes', 'bail', 'required', 'string', 'uuid', Rule::exists('customer_addresses', 'id')],
            'branch_id' => ['sometimes', 'bail', 'required', 'string', 'uuid', Rule::exists('branches', 'id')],
            'status' => ['exclude'],
            'agent_id' => ['exclude'],
            'assigned_at' => ['exclude'],
            'picked_up_at' => ['exclude'],
            'delivered_at' => ['exclude'],
            'created_at' => ['exclude'],
            'updated_at' => ['exclude'],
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
                if (! $this->hasAny(['customer_id', 'customer_address_id'])) {
                    return;
                }

                if ($validator->errors()->hasAny(['customer_id', 'customer_address_id'])) {
                    return;
                }

                $delivery = $this->targetDelivery();
                $customerId = $this->input('customer_id', $delivery?->customer_id);
                $customerAddressId = $this->input('customer_address_id', $delivery?->customer_address_id);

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

    /**
     * Resolve the delivery being updated from the route.
     */
    private function targetDelivery(): ?Delivery
    {
        $routeDelivery = $this->route('delivery');

        if ($routeDelivery instanceof Delivery) {
            return $routeDelivery;
        }

        return is_string($routeDelivery) || is_int($routeDelivery)
            ? Delivery::query()->find($routeDelivery)
            : null;
    }
}
