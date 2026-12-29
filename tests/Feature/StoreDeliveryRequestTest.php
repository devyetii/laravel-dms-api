<?php

use App\Enums\DeliveryStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('returns 401 when creating a delivery without authentication', function () {
    $this->postJson('/api/deliveries', [])->assertUnauthorized();
});

it('returns 422 when required fields are missing', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/deliveries', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'customer_id' => 'The customer id field is required.',
            'customer_address_id' => 'The customer address id field is required.',
            'branch_id' => 'The branch id field is required.',
        ]);

    $this->assertDatabaseCount('deliveries', 0);
});

it('returns 422 for invalid uuid values', function (string $field, string $label) {
    Sanctum::actingAs(User::factory()->create());

    $payload = validStoreDeliveryPayload();
    $payload[$field] = 'not-a-uuid';

    $this->postJson('/api/deliveries', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            $field => "The {$label} field must be a valid UUID.",
        ]);

    $this->assertDatabaseCount('deliveries', 0);
})->with([
    'customer_id' => ['customer_id', 'customer id'],
    'customer_address_id' => ['customer_address_id', 'customer address id'],
    'branch_id' => ['branch_id', 'branch id'],
]);

it('returns 422 when referenced records do not exist', function (string $field, string $label) {
    Sanctum::actingAs(User::factory()->create());

    $payload = validStoreDeliveryPayload();
    $payload[$field] = (string) Str::uuid();

    $this->postJson('/api/deliveries', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            $field => "The selected {$label} is invalid.",
        ]);

    $this->assertDatabaseCount('deliveries', 0);
})->with([
    'customer_id' => ['customer_id', 'customer id'],
    'customer_address_id' => ['customer_address_id', 'customer address id'],
    'branch_id' => ['branch_id', 'branch id'],
]);

it('returns 422 when the address does not belong to the customer', function () {
    Sanctum::actingAs(User::factory()->create());

    $customer = Customer::factory()->create();
    $otherAddress = CustomerAddress::factory()->create();

    $this->postJson('/api/deliveries', [
        'customer_id' => $customer->id,
        'customer_address_id' => $otherAddress->id,
        'branch_id' => Branch::factory()->create()->id,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'customer_address_id' => 'The selected customer address does not belong to the selected customer.',
        ])
        ->assertJsonMissingValidationErrors(['customer_id', 'branch_id']);

    $this->assertDatabaseCount('deliveries', 0);
});

it('creates a delivery with valid data and excludes unvalidated fields', function () {
    Sanctum::actingAs(User::factory()->create());

    $payload = validStoreDeliveryPayload() + [
        'status' => 'Delivered',
        'unexpected' => 'value',
    ];

    $response = $this->postJson('/api/deliveries', $payload);

    $response->assertCreated()
        ->assertJsonPath('data.branch_id', $payload['branch_id'])
        ->assertJsonPath('data.customer_id', $payload['customer_id'])
        ->assertJsonPath('data.customer_address_id', $payload['customer_address_id'])
        ->assertJsonPath('data.status', DeliveryStatus::New->value);

    expect($response->json('data.id'))->toBeUuid();

    $this->assertDatabaseHas('deliveries', [
        'id' => $response->json('data.id'),
        'branch_id' => $payload['branch_id'],
        'customer_id' => $payload['customer_id'],
        'customer_address_id' => $payload['customer_address_id'],
        'status' => DeliveryStatus::New->value,
    ]);
});

function validStoreDeliveryPayload(): array
{
    $customer = Customer::factory()->create();

    return [
        'customer_id' => $customer->id,
        'customer_address_id' => CustomerAddress::factory()->for($customer)->create()->id,
        'branch_id' => Branch::factory()->create()->id,
    ];
}
