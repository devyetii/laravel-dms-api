<?php

use App\DTOs\DeliveryDTO;
use App\Enums\DeliveryStatus;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Services\DeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('creates a delivery with a generated ordered uuid id and new status', function () {
    $customer = Customer::factory()->create();
    $address = CustomerAddress::factory()->for($customer)->create();
    $branch = Branch::factory()->create();

    $dto = DeliveryDTO::fromArray([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'customer_address_id' => $address->id,
    ]);

    $delivery = app(DeliveryService::class)->createDelivery($dto);

    expect($delivery->id)->toBeUuid()
        ->and($delivery->status)->toBe(DeliveryStatus::New->value)
        ->and($delivery->branch_id)->toBe($branch->id)
        ->and($delivery->customer_id)->toBe($customer->id)
        ->and($delivery->customer_address_id)->toBe($address->id);

    $this->assertDatabaseHas('deliveries', [
        'id' => $delivery->id,
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'customer_address_id' => $address->id,
        'status' => DeliveryStatus::New->value,
    ]);
});

it('generates the id on the service rather than trusting a dto id', function () {
    $customer = Customer::factory()->create();
    $address = CustomerAddress::factory()->for($customer)->create();
    $branch = Branch::factory()->create();

    $dto = DeliveryDTO::fromArray([
        'id' => (string) Str::uuid(),
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'customer_address_id' => $address->id,
    ]);

    $delivery = app(DeliveryService::class)->createDelivery($dto);

    expect($delivery->id)->toBeUuid()->not->toBe($dto->id);
});

function makeDeliveryForDeliveryServiceTest(
    DeliveryStatus $status = DeliveryStatus::New,
    ?Agent $agent = null,
): Delivery {
    $customer = Customer::factory()->create();

    return Delivery::create([
        'id' => (string) Str::uuid(),
        'customer_id' => $customer->id,
        'customer_address_id' => CustomerAddress::factory()->for($customer)->create()->id,
        'branch_id' => Branch::factory()->create()->id,
        'agent_id' => $agent?->id,
        'status' => $status->value,
    ]);
}

it('updates only the fields provided in the dto', function () {
    $delivery = makeDeliveryForDeliveryServiceTest();
    $newBranchId = Branch::factory()->create()->id;

    $updated = app(DeliveryService::class)->updateDelivery(
        $delivery,
        DeliveryDTO::fromArray(['branch_id' => $newBranchId]),
    );

    expect($updated->branch_id)->toBe($newBranchId)
        ->and($updated->customer_id)->toBe($delivery->customer_id)
        ->and($updated->customer_address_id)->toBe($delivery->customer_address_id)
        ->and($updated->status)->toBe(DeliveryStatus::New->value);

    $this->assertDatabaseHas('deliveries', [
        'id' => $delivery->id,
        'branch_id' => $newBranchId,
        'customer_id' => $delivery->customer_id,
        'customer_address_id' => $delivery->customer_address_id,
        'status' => DeliveryStatus::New->value,
    ]);
});

it('clears a nullable agent id when explicitly provided as null', function () {
    $delivery = makeDeliveryForDeliveryServiceTest();
    $agent = Agent::factory()->create();
    $service = app(DeliveryService::class);

    $service->updateDelivery($delivery, DeliveryDTO::fromArray(['agent_id' => $agent->id]));
    $service->updateDelivery($delivery, DeliveryDTO::fromArray(['agent_id' => null]));

    expect($delivery->fresh()->agent_id)->toBeNull();
    $this->assertDatabaseHas('deliveries', [
        'id' => $delivery->id,
        'agent_id' => null,
    ]);
});

it('assigns an agent and records the assignment timestamp', function () {
    $this->travelTo('2026-01-15 10:30:00');

    $delivery = makeDeliveryForDeliveryServiceTest();
    $agent = Agent::factory()->create();

    app(DeliveryService::class)->handleAssigned($delivery, $agent);

    $fresh = $delivery->fresh();

    expect($fresh->status)->toBe(DeliveryStatus::Assigned->value)
        ->and($fresh->agent_id)->toBe($agent->id)
        ->and($fresh->assigned_at)->toBe('2026-01-15 10:30:00');
    $this->assertDatabaseHas('deliveries', [
        'id' => $delivery->id,
        'status' => DeliveryStatus::Assigned->value,
        'agent_id' => $agent->id,
        'assigned_at' => '2026-01-15 10:30:00',
    ]);
});

it('marks an assigned delivery as picked up and records the pickup timestamp', function () {
    $this->travelTo('2026-01-15 11:45:00');

    $delivery = makeDeliveryForDeliveryServiceTest(DeliveryStatus::Assigned);

    app(DeliveryService::class)->handlePickedUp($delivery);

    $fresh = $delivery->fresh();

    expect($fresh->status)->toBe(DeliveryStatus::PickedUp->value)
        ->and($fresh->picked_up_at)->toBe('2026-01-15 11:45:00')
        ->and($fresh->delivered_at)->toBeNull();
    $this->assertDatabaseHas('deliveries', [
        'id' => $delivery->id,
        'status' => DeliveryStatus::PickedUp->value,
        'picked_up_at' => '2026-01-15 11:45:00',
    ]);
});

it('rejects picking up a delivery that is not assigned', function (DeliveryStatus $status) {
    $this->travelTo('2026-01-15 11:45:00');

    $delivery = makeDeliveryForDeliveryServiceTest($status);

    expect(fn () => app(DeliveryService::class)->handlePickedUp($delivery))
        ->toThrow(ValidationException::class, 'Only deliveries with status Assigned can be picked up.');

    expect($delivery->fresh()->status)->toBe($status->value)
        ->and($delivery->fresh()->picked_up_at)->toBeNull();
})->with([
    'New' => [DeliveryStatus::New],
    'PickedUp' => [DeliveryStatus::PickedUp],
    'Delivered' => [DeliveryStatus::Delivered],
]);

it('marks a picked up delivery as delivered and records the delivery timestamp', function () {
    $this->travelTo('2026-01-15 13:20:00');

    $delivery = makeDeliveryForDeliveryServiceTest(DeliveryStatus::PickedUp);

    app(DeliveryService::class)->handleDelivered($delivery);

    $fresh = $delivery->fresh();

    expect($fresh->status)->toBe(DeliveryStatus::Delivered->value)
        ->and($fresh->delivered_at)->toBe('2026-01-15 13:20:00');
    $this->assertDatabaseHas('deliveries', [
        'id' => $delivery->id,
        'status' => DeliveryStatus::Delivered->value,
        'delivered_at' => '2026-01-15 13:20:00',
    ]);
});

it('rejects delivering a delivery that is not picked up', function (DeliveryStatus $status) {
    $this->travelTo('2026-01-15 13:20:00');

    $delivery = makeDeliveryForDeliveryServiceTest($status);

    expect(fn () => app(DeliveryService::class)->handleDelivered($delivery))
        ->toThrow(ValidationException::class, 'Only deliveries with status PickedUp can be delivered.');

    expect($delivery->fresh()->status)->toBe($status->value)
        ->and($delivery->fresh()->delivered_at)->toBeNull();
})->with([
    'New' => [DeliveryStatus::New],
    'Assigned' => [DeliveryStatus::Assigned],
    'Delivered' => [DeliveryStatus::Delivered],
]);

it('generates unique uuid ids across multiple created deliveries', function () {
    $customer = Customer::factory()->create();
    $address = CustomerAddress::factory()->for($customer)->create();
    $branch = Branch::factory()->create();

    $payload = [
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'customer_address_id' => $address->id,
    ];

    $service = app(DeliveryService::class);
    $first = $service->createDelivery(DeliveryDTO::fromArray($payload));
    $second = $service->createDelivery(DeliveryDTO::fromArray($payload));

    expect($first->id)->toBeUuid()
        ->and($second->id)->toBeUuid()
        ->and($first->id)->not->toBe($second->id);

    $this->assertDatabaseCount('deliveries', 2);
});

it('enforces the New status check inside the service itself when updating', function (DeliveryStatus $status) {
    $delivery = makeDeliveryForDeliveryServiceTest();
    $delivery->update(['status' => $status->value]);

    $originalBranchId = $delivery->fresh()->branch_id;
    $newBranchId = Branch::factory()->create()->id;

    expect(fn () => app(DeliveryService::class)->updateDelivery(
        $delivery,
        DeliveryDTO::fromArray(['branch_id' => $newBranchId]),
    ))->toThrow(ValidationException::class, 'Only deliveries with status New can be updated.');

    expect($delivery->fresh()->branch_id)->toBe($originalBranchId)
        ->and($delivery->fresh()->status)->toBe($status->value);
})->with([
    'Assigned' => [DeliveryStatus::Assigned],
    'PickedUp' => [DeliveryStatus::PickedUp],
    'Delivered' => [DeliveryStatus::Delivered],
]);

it('creates an unassigned new delivery even when the dto includes an agent id', function () {
    $agent = Agent::factory()->create();
    $dto = DeliveryDTO::fromArray([
        'branch_id' => Branch::factory()->create()->id,
        'customer_id' => ($customer = Customer::factory()->create())->id,
        'customer_address_id' => CustomerAddress::factory()->for($customer)->create()->id,
        'agent_id' => $agent->id,
    ]);

    $delivery = app(DeliveryService::class)->createDelivery($dto);

    expect($delivery->agent_id)->toBeNull()
        ->and($delivery->status)->toBe(DeliveryStatus::New->value);
    $this->assertDatabaseHas('deliveries', [
        'id' => $delivery->id,
        'agent_id' => null,
        'status' => DeliveryStatus::New->value,
    ]);
});

it('returns the delivery unchanged when updating with an empty dto', function () {
    $delivery = makeDeliveryForDeliveryServiceTest();

    $updated = app(DeliveryService::class)->updateDelivery(
        $delivery,
        DeliveryDTO::fromArray([]),
    );

    expect($updated->id)->toBe($delivery->id)
        ->and($updated->branch_id)->toBe($delivery->branch_id)
        ->and($updated->customer_id)->toBe($delivery->customer_id)
        ->and($updated->customer_address_id)->toBe($delivery->customer_address_id)
        ->and($updated->agent_id)->toBeNull()
        ->and($updated->status)->toBe(DeliveryStatus::New->value);
    $this->assertDatabaseHas('deliveries', [
        'id' => $delivery->id,
        'branch_id' => $delivery->branch_id,
        'customer_id' => $delivery->customer_id,
        'customer_address_id' => $delivery->customer_address_id,
        'agent_id' => null,
        'status' => DeliveryStatus::New->value,
    ]);
});

it('rejects updating a stale delivery model once its database status is no longer New', function () {
    $delivery = makeDeliveryForDeliveryServiceTest();
    $originalBranchId = $delivery->branch_id;
    $staleDelivery = Delivery::query()->findOrFail($delivery->id);
    $delivery->update(['status' => DeliveryStatus::Assigned->value]);
    $newBranchId = Branch::factory()->create()->id;

    expect(fn () => app(DeliveryService::class)->updateDelivery(
        $staleDelivery,
        DeliveryDTO::fromArray(['branch_id' => $newBranchId]),
    ))->toThrow(ValidationException::class, 'Only deliveries with status New can be updated.');

    $fresh = $delivery->fresh();

    expect($fresh->branch_id)->toBe($originalBranchId)
        ->and($fresh->status)->toBe(DeliveryStatus::Assigned->value);
});

it('picks up a stale delivery model based on its current database status', function () {
    $this->travelTo('2026-03-01 10:00:00');

    $agent = Agent::factory()->create();
    $delivery = makeDeliveryForDeliveryServiceTest(DeliveryStatus::New, $agent);
    $staleDelivery = Delivery::query()->findOrFail($delivery->id);
    $delivery->update([
        'status' => DeliveryStatus::Assigned->value,
        'assigned_at' => '2026-03-01 09:00:00',
    ]);

    app(DeliveryService::class)->handlePickedUp($staleDelivery);

    $fresh = $delivery->fresh();

    expect($fresh->status)->toBe(DeliveryStatus::PickedUp->value)
        ->and($fresh->picked_up_at)->toBe('2026-03-01 10:00:00')
        ->and($fresh->assigned_at)->toBe('2026-03-01 09:00:00')
        ->and($fresh->agent_id)->toBe($agent->id);
});

it('delivers a stale delivery model based on its current database status', function () {
    $this->travelTo('2026-03-01 11:00:00');

    $agent = Agent::factory()->create();
    $delivery = makeDeliveryForDeliveryServiceTest(DeliveryStatus::Assigned, $agent);
    $staleDelivery = Delivery::query()->findOrFail($delivery->id);
    $delivery->update([
        'status' => DeliveryStatus::PickedUp->value,
        'picked_up_at' => '2026-03-01 10:00:00',
    ]);

    app(DeliveryService::class)->handleDelivered($staleDelivery);

    $fresh = $delivery->fresh();

    expect($fresh->status)->toBe(DeliveryStatus::Delivered->value)
        ->and($fresh->delivered_at)->toBe('2026-03-01 11:00:00')
        ->and($fresh->picked_up_at)->toBe('2026-03-01 10:00:00')
        ->and($fresh->agent_id)->toBe($agent->id);
});

it('preserves assignment data and earlier timestamps across pickup and delivery', function () {
    $agent = Agent::factory()->create();
    $delivery = makeDeliveryForDeliveryServiceTest(DeliveryStatus::Assigned, $agent);
    $delivery->update(['assigned_at' => '2026-03-01 08:00:00']);
    $service = app(DeliveryService::class);

    $this->travelTo('2026-03-01 10:00:00');
    $service->handlePickedUp($delivery);

    $pickedUp = $delivery->fresh();

    expect($pickedUp->status)->toBe(DeliveryStatus::PickedUp->value)
        ->and($pickedUp->picked_up_at)->toBe('2026-03-01 10:00:00')
        ->and($pickedUp->assigned_at)->toBe('2026-03-01 08:00:00')
        ->and($pickedUp->agent_id)->toBe($agent->id);

    $this->travelTo('2026-03-01 11:00:00');
    $service->handleDelivered($delivery);

    $delivered = $delivery->fresh();

    expect($delivered->status)->toBe(DeliveryStatus::Delivered->value)
        ->and($delivered->delivered_at)->toBe('2026-03-01 11:00:00')
        ->and($delivered->picked_up_at)->toBe('2026-03-01 10:00:00')
        ->and($delivered->assigned_at)->toBe('2026-03-01 08:00:00')
        ->and($delivered->agent_id)->toBe($agent->id);
});
