<?php

use App\Enums\DeliveryStatus;
use App\Events\AgentPickedUp;
use App\Listeners\HandlePickedUpEventForDelivery;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function makeDeliveryForPickedUpListenerTest(
    DeliveryStatus $status = DeliveryStatus::Assigned,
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

it('marks an assigned delivery as picked up and records the pickup timestamp', function () {
    $this->travelTo('2026-03-01 10:00:00');

    $agent = Agent::factory()->create(['status' => 'Busy']);
    $delivery = makeDeliveryForPickedUpListenerTest(DeliveryStatus::Assigned, $agent);

    app(HandlePickedUpEventForDelivery::class)->handle(new AgentPickedUp($delivery));

    $fresh = $delivery->fresh();

    expect($fresh->status)->toBe(DeliveryStatus::PickedUp->value)
        ->and($fresh->picked_up_at)->toBe('2026-03-01 10:00:00')
        ->and($fresh->agent_id)->toBe($agent->id);
    $this->assertDatabaseHas('deliveries', [
        'id' => $delivery->id,
        'status' => DeliveryStatus::PickedUp->value,
        'picked_up_at' => '2026-03-01 10:00:00',
    ]);
});

it('updates the delivery when an AgentPickedUp event is dispatched', function () {
    $this->travelTo('2026-03-01 10:00:00');

    $delivery = makeDeliveryForPickedUpListenerTest(DeliveryStatus::Assigned);

    AgentPickedUp::dispatch($delivery);

    expect($delivery->fresh()->status)->toBe(DeliveryStatus::PickedUp->value)
        ->and($delivery->fresh()->picked_up_at)->toBe('2026-03-01 10:00:00');
});

it('rejects picking up a delivery that is not assigned', function (DeliveryStatus $status) {
    $delivery = makeDeliveryForPickedUpListenerTest($status);

    expect(fn () => app(HandlePickedUpEventForDelivery::class)->handle(new AgentPickedUp($delivery)))
        ->toThrow(ValidationException::class, 'Only deliveries with status Assigned can be picked up.');

    expect($delivery->fresh()->status)->toBe($status->value)
        ->and($delivery->fresh()->picked_up_at)->toBeNull();
})->with([
    'New' => [DeliveryStatus::New],
    'PickedUp' => [DeliveryStatus::PickedUp],
    'Delivered' => [DeliveryStatus::Delivered],
]);
