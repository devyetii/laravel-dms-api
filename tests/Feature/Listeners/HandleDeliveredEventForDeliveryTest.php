<?php

use App\Enums\DeliveryStatus;
use App\Events\AgentDelivered;
use App\Listeners\HandleDeliveredEventForDelivery;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function makeDeliveryForDeliveredListenerTest(
    DeliveryStatus $status = DeliveryStatus::PickedUp,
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
        'picked_up_at' => '2026-03-01 09:00:00',
    ]);
}

it('marks a picked up delivery as delivered and records the delivery timestamp', function () {
    $this->travelTo('2026-03-01 11:00:00');

    $agent = Agent::factory()->create(['status' => 'Busy']);
    $delivery = makeDeliveryForDeliveredListenerTest(DeliveryStatus::PickedUp, $agent);

    app(HandleDeliveredEventForDelivery::class)->handle(new AgentDelivered($delivery));

    $fresh = $delivery->fresh();

    expect($fresh->status)->toBe(DeliveryStatus::Delivered->value)
        ->and($fresh->delivered_at)->toBe('2026-03-01 11:00:00')
        ->and($fresh->picked_up_at)->toBe('2026-03-01 09:00:00')
        ->and($fresh->agent_id)->toBe($agent->id);
    $this->assertDatabaseHas('deliveries', [
        'id' => $delivery->id,
        'status' => DeliveryStatus::Delivered->value,
        'delivered_at' => '2026-03-01 11:00:00',
        'picked_up_at' => '2026-03-01 09:00:00',
    ]);
});

it('updates the delivery when an AgentDelivered event is dispatched', function () {
    $this->travelTo('2026-03-01 11:00:00');

    $delivery = makeDeliveryForDeliveredListenerTest(DeliveryStatus::PickedUp);

    AgentDelivered::dispatch($delivery);

    expect($delivery->fresh()->status)->toBe(DeliveryStatus::Delivered->value)
        ->and($delivery->fresh()->delivered_at)->toBe('2026-03-01 11:00:00');
});

it('rejects delivering a delivery that is not picked up', function (DeliveryStatus $status) {
    $delivery = makeDeliveryForDeliveredListenerTest($status);

    expect(fn () => app(HandleDeliveredEventForDelivery::class)->handle(new AgentDelivered($delivery)))
        ->toThrow(ValidationException::class, 'Only deliveries with status PickedUp can be delivered.');

    expect($delivery->fresh()->status)->toBe($status->value)
        ->and($delivery->fresh()->delivered_at)->toBeNull();
})->with([
    'New' => [DeliveryStatus::New],
    'Assigned' => [DeliveryStatus::Assigned],
    'Delivered' => [DeliveryStatus::Delivered],
]);
