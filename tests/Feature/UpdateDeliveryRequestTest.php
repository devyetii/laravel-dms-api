<?php

use App\Enums\DeliveryStatus;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('returns 401 when updating a delivery without authentication', function () {
    $delivery = createDeliveryRecord();

    $this->patchJson("/api/deliveries/{$delivery->id}", ['branch_id' => (string) Str::uuid()])
        ->assertUnauthorized();
});

it('allows partial updates of customer, address and branch on a New delivery', function () {
    Sanctum::actingAs(User::factory()->create());
    $delivery = createDeliveryRecord();
    $branch = Branch::factory()->create();

    $this->patchJson("/api/deliveries/{$delivery->id}", ['branch_id' => $branch->id])
        ->assertOk()
        ->assertJsonPath('data.branch_id', $branch->id);

    expect($delivery->fresh()->branch_id)->toBe($branch->id);
});

it('passes validation when customer and matching address are updated together', function () {
    Sanctum::actingAs(User::factory()->create());
    $delivery = createDeliveryRecord();

    $newCustomer = Customer::factory()->create();
    $newAddress = CustomerAddress::factory()->for($newCustomer)->create();

    $this->patchJson("/api/deliveries/{$delivery->id}", [
        'customer_id' => $newCustomer->id,
        'customer_address_id' => $newAddress->id,
    ])->assertOk();

    expect($delivery->fresh()->customer_id)->toBe($newCustomer->id)
        ->and($delivery->fresh()->customer_address_id)->toBe($newAddress->id);
});

it('passes validation when updating customer_address_id to another address of the same customer', function () {
    Sanctum::actingAs(User::factory()->create());
    $delivery = createDeliveryRecord();

    $customer = Customer::query()->findOrFail($delivery->customer_id);
    $secondAddress = CustomerAddress::factory()->for($customer)->create();

    $this->patchJson("/api/deliveries/{$delivery->id}", ['customer_address_id' => $secondAddress->id])
        ->assertOk();

    expect($delivery->fresh()->customer_address_id)->toBe($secondAddress->id);
});

it('returns 422 when updating a delivery whose status is not New', function (DeliveryStatus $status) {
    Sanctum::actingAs(User::factory()->create());
    $delivery = createDeliveryRecord(['status' => $status->value]);
    $originalBranchId = $delivery->branch_id;

    $this->patchJson("/api/deliveries/{$delivery->id}", ['branch_id' => Branch::factory()->create()->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'status' => 'Only deliveries with status New can be updated.',
        ]);

    $fresh = $delivery->fresh();
    expect($fresh->branch_id)->toBe($originalBranchId)
        ->and($fresh->status)->toBe($status->value);
})->with([
    'Assigned' => [DeliveryStatus::Assigned],
    'PickedUp' => [DeliveryStatus::PickedUp],
    'Delivered' => [DeliveryStatus::Delivered],
]);

it('silently ignores status in the update payload and applies other valid fields', function (string $value) {
    Sanctum::actingAs(User::factory()->create());
    $delivery = createDeliveryRecord();
    $branch = Branch::factory()->create();

    $this->patchJson("/api/deliveries/{$delivery->id}", [
        'branch_id' => $branch->id,
        'status' => $value,
    ])->assertOk()
        ->assertJsonMissingValidationErrors('status');

    expect($delivery->fresh()->branch_id)->toBe($branch->id)
        ->and($delivery->fresh()->status)->toBe(DeliveryStatus::New->value);
})->with([
    'attempting another status' => ['Delivered'],
    'explicitly sending current status' => ['New'],
]);

it('silently ignores agent_id and any timestamp fields while applying allowed fields', function (string $field, mixed $value) {
    Sanctum::actingAs(User::factory()->create());
    $delivery = createDeliveryRecord([
        'agent_id' => Agent::factory()->create()->id,
        'assigned_at' => now()->subHour(),
    ]);
    $originalAgentId = $delivery->agent_id;
    $originalAssignedAt = $delivery->fresh()->assigned_at;
    $originalCreatedAt = $delivery->fresh()->created_at;
    $branch = Branch::factory()->create();

    $this->patchJson("/api/deliveries/{$delivery->id}", [
        'branch_id' => $branch->id,
        $field => $value,
    ])->assertOk()->assertJsonMissingValidationErrors($field);

    $fresh = $delivery->fresh();
    expect($fresh->branch_id)->toBe($branch->id)
        ->and($fresh->agent_id)->toBe($originalAgentId)
        ->and($fresh->assigned_at)->toEqual($originalAssignedAt)
        ->and($fresh->created_at)->toEqual($originalCreatedAt)
        ->and($fresh->picked_up_at)->toBeNull()
        ->and($fresh->delivered_at)->toBeNull()
        ->and($fresh->status)->toBe(DeliveryStatus::New->value);
})->with(fn () => [
    'change agent_id' => ['agent_id', '019b0000-0000-7000-8000-000000000099'],
    'unassign agent_id with null' => ['agent_id', null],
    'change assigned_at' => ['assigned_at', '2026-12-30T10:00:00+00:00'],
    'change picked_up_at' => ['picked_up_at', '2026-12-30T10:00:00+00:00'],
    'change delivered_at' => ['delivered_at', '2026-12-30T10:00:00+00:00'],
    'change created_at' => ['created_at', '2026-12-30T10:00:00+00:00'],
    'change updated_at' => ['updated_at', '2026-12-30T10:00:00+00:00'],
]);

it('returns 422 when updating customer_id without a matching customer_address_id', function () {
    Sanctum::actingAs(User::factory()->create());
    $delivery = createDeliveryRecord();

    $otherCustomerId = Customer::factory()->create()->id;

    $this->patchJson("/api/deliveries/{$delivery->id}", ['customer_id' => $otherCustomerId])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'customer_address_id' => 'The selected customer address does not belong to the selected customer.',
        ])
        ->assertJsonMissingValidationErrors('customer_id');

    expect($delivery->fresh()->customer_id)->toBe($delivery->customer_id);
});

it('returns 422 when updating customer_address_id to an address of another customer', function () {
    Sanctum::actingAs(User::factory()->create());
    $delivery = createDeliveryRecord();

    $otherCustomerAddressId = CustomerAddress::factory()->create()->id;
    $originalAddressId = $delivery->customer_address_id;

    $this->patchJson("/api/deliveries/{$delivery->id}", ['customer_address_id' => $otherCustomerAddressId])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'customer_address_id' => 'The selected customer address does not belong to the selected customer.',
        ])
        ->assertJsonMissingValidationErrors('customer_id');

    expect($delivery->fresh()->customer_address_id)->toBe($originalAddressId);
});

it('returns 422 for null or malformed values on updatable fields', function (string $field, mixed $value, string $expectedMessage) {
    Sanctum::actingAs(User::factory()->create());
    $delivery = createDeliveryRecord();

    $this->patchJson("/api/deliveries/{$delivery->id}", [$field => $value])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field => $expectedMessage]);
})->with([
    'null customer_id' => ['customer_id', null, 'The customer id field is required.'],
    'invalid customer_id' => ['customer_id', 'bad-uuid', 'The customer id field must be a valid UUID.'],
    'invalid branch_id' => ['branch_id', 'bad-uuid', 'The branch id field must be a valid UUID.'],
]);

it('returns 422 when a referenced record does not exist on update', function (string $field, string $label) {
    Sanctum::actingAs(User::factory()->create());
    $delivery = createDeliveryRecord();

    $this->patchJson("/api/deliveries/{$delivery->id}", [$field => (string) Str::uuid()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            $field => "The selected {$label} is invalid.",
        ]);
})->with([
    'customer_id' => ['customer_id', 'customer id'],
    'customer_address_id' => ['customer_address_id', 'customer address id'],
    'branch_id' => ['branch_id', 'branch id'],
]);

function createDeliveryRecord(array $attributes = []): Delivery
{
    $customer = Customer::factory()->create();

    return Delivery::create(array_merge([
        'id' => (string) Str::uuid(),
        'customer_id' => $customer->id,
        'customer_address_id' => CustomerAddress::factory()->for($customer)->create()->id,
        'branch_id' => Branch::factory()->create()->id,
        'status' => DeliveryStatus::New->value,
    ], $attributes));
}
