<?php

use App\Enums\AgentStatus;
use App\Enums\DeliveryStatus;
use App\Events\AgentAssigned;
use App\Events\AgentDelivered;
use App\Events\AgentPickedUp;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Services\AgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function makeAgentForAgentServiceTest(
    AgentStatus $status,
    ?float $lat = null,
    ?float $lon = null,
): Agent {
    return Agent::factory()->create([
        'status' => $status->name,
        'lat' => $lat ?? fake()->latitude(),
        'lon' => $lon ?? fake()->longitude(),
    ]);
}

function makeDeliveryForAgentServiceTest(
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

it('clocks an agent in as available', function () {
    $agent = makeAgentForAgentServiceTest(AgentStatus::ClockedOut);

    app(AgentService::class)->handleAgentClockIn($agent);

    expect($agent->fresh()->status)->toBe(AgentStatus::Available);
    $this->assertDatabaseHas('agents', [
        'id' => $agent->id,
        'status' => AgentStatus::Available->name,
    ]);
});

it('clocks an agent out', function () {
    $agent = makeAgentForAgentServiceTest(AgentStatus::Available);

    app(AgentService::class)->handleAgentClockOut($agent);

    expect($agent->fresh()->status)->toBe(AgentStatus::ClockedOut);
    $this->assertDatabaseHas('agents', [
        'id' => $agent->id,
        'status' => AgentStatus::ClockedOut->name,
    ]);
});

it('updates an agent location from a valid payload and records the update time', function () {
    $this->travelTo('2026-02-01 12:00:00');
    $agent = makeAgentForAgentServiceTest(AgentStatus::Available, 1.0, 2.0);
    $this->travelTo('2026-02-01 12:05:00');

    app(AgentService::class)->handleAgentLocationUpdate($agent, [
        'lat' => 30.0444,
        'lon' => 31.2357,
    ]);

    $fresh = $agent->fresh();

    expect((float) $fresh->lat)->toBe(30.0444)
        ->and((float) $fresh->lon)->toBe(31.2357)
        ->and($fresh->location_last_updated_at)->toBe('2026-02-01 12:05:00');
    $this->assertDatabaseHas('agents', [
        'id' => $agent->id,
        'lat' => 30.0444,
        'lon' => 31.2357,
        'location_last_updated_at' => '2026-02-01 12:05:00',
    ]);
});

it('accepts zero coordinates for a location update', function () {
    $agent = makeAgentForAgentServiceTest(AgentStatus::Available, 1.0, 2.0);

    app(AgentService::class)->handleAgentLocationUpdate($agent, [
        'lat' => 0,
        'lon' => 0,
    ]);

    $fresh = $agent->fresh();

    expect((float) $fresh->lat)->toBe(0.0)
        ->and((float) $fresh->lon)->toBe(0.0);
});

it('accepts exact latitude and longitude boundary values', function (float $lat, float $lon) {
    $agent = makeAgentForAgentServiceTest(AgentStatus::Available, 1.0, 2.0);

    app(AgentService::class)->handleAgentLocationUpdate($agent, [
        'lat' => $lat,
        'lon' => $lon,
    ]);

    $fresh = $agent->fresh();

    expect((float) $fresh->lat)->toBe($lat)
        ->and((float) $fresh->lon)->toBe($lon);
})->with([
    'north east boundary' => [90.0, 180.0],
    'south west boundary' => [-90.0, -180.0],
]);

it('casts numeric string coordinates to floats', function () {
    $agent = makeAgentForAgentServiceTest(AgentStatus::Available, 1.0, 2.0);

    app(AgentService::class)->handleAgentLocationUpdate($agent, [
        'lat' => '30.0444',
        'lon' => '31.2357',
    ]);

    $fresh = $agent->fresh();

    expect((float) $fresh->lat)->toBe(30.0444)
        ->and((float) $fresh->lon)->toBe(31.2357);
    $this->assertDatabaseHas('agents', [
        'id' => $agent->id,
        'lat' => 30.0444,
        'lon' => 31.2357,
    ]);
});

it('rejects an invalid location payload without changing the agent', function (array $payload) {
    $this->travelTo('2026-02-01 12:00:00');
    $agent = makeAgentForAgentServiceTest(AgentStatus::Available, 1.0, 2.0);
    $this->travelTo('2026-02-01 12:05:00');

    expect(fn () => app(AgentService::class)->handleAgentLocationUpdate($agent, $payload))
        ->toThrow(Error::class, 'invalid agent message payload for location update event.');

    $fresh = $agent->fresh();

    expect((float) $fresh->lat)->toBe(1.0)
        ->and((float) $fresh->lon)->toBe(2.0)
        ->and($fresh->location_last_updated_at)->toBe('2026-02-01 12:00:00');
})->with([
    'missing both coordinates' => [[]],
    'missing longitude' => [['lat' => 30.0444]],
    'missing latitude' => [['lon' => 31.2357]],
    'null latitude' => [['lat' => null, 'lon' => 31.2357]],
    'empty longitude' => [['lat' => 30.0444, 'lon' => '']],
    'non-numeric latitude' => [['lat' => 'north', 'lon' => 31.2357]],
    'non-numeric longitude' => [['lat' => 30.0444, 'lon' => 'east']],
    'latitude above range' => [['lat' => 90.0001, 'lon' => 31.2357]],
    'latitude below range' => [['lat' => -90.0001, 'lon' => 31.2357]],
    'longitude above range' => [['lat' => 30.0444, 'lon' => 180.0001]],
    'longitude below range' => [['lat' => 30.0444, 'lon' => -180.0001]],
    'infinite latitude' => [['lat' => INF, 'lon' => 31.2357]],
    'not-a-number latitude' => [['lat' => NAN, 'lon' => 31.2357]],
    'negative infinite longitude' => [['lat' => 30.0444, 'lon' => -INF]],
    'array latitude' => [['lat' => [], 'lon' => 31.2357]],
]);

it('dispatches a picked up event for an assigned delivery owned by the agent', function () {
    $agent = makeAgentForAgentServiceTest(AgentStatus::Busy);
    $delivery = makeDeliveryForAgentServiceTest(DeliveryStatus::Assigned, $agent);

    Event::fake([AgentPickedUp::class, AgentDelivered::class]);

    app(AgentService::class)->handleAgentPickedUp($agent, [
        'delivery_id' => $delivery->id,
    ]);

    Event::assertDispatchedTimes(AgentPickedUp::class, 1);
    Event::assertNotDispatched(AgentDelivered::class);
});

it('rejects picking up a delivery assigned to another agent', function () {
    $agent = makeAgentForAgentServiceTest(AgentStatus::Busy);
    $otherAgent = makeAgentForAgentServiceTest(AgentStatus::Busy);
    $delivery = makeDeliveryForAgentServiceTest(DeliveryStatus::Assigned, $otherAgent);

    Event::fake([AgentPickedUp::class, AgentDelivered::class]);

    expect(fn () => app(AgentService::class)->handleAgentPickedUp($agent, [
        'delivery_id' => $delivery->id,
    ]))->toThrow(Error::class, 'delivery is not assigned to this agent.');

    Event::assertNotDispatched(AgentPickedUp::class);
    Event::assertNotDispatched(AgentDelivered::class);
});

it('rejects picking up a delivery that is not assigned', function (string $status) {
    $agent = makeAgentForAgentServiceTest(AgentStatus::Busy);
    $delivery = makeDeliveryForAgentServiceTest(DeliveryStatus::from($status), $agent);

    Event::fake([AgentPickedUp::class, AgentDelivered::class]);

    expect(fn () => app(AgentService::class)->handleAgentPickedUp($agent, [
        'delivery_id' => $delivery->id,
    ]))->toThrow(Error::class, 'delivery must be assigned before it can be picked up.');

    Event::assertNotDispatched(AgentPickedUp::class);
})->with([
    'New' => ['New'],
    'PickedUp' => ['PickedUp'],
    'Delivered' => ['Delivered'],
]);

it('rejects a picked up message without an existing delivery', function (array $payload) {
    $agent = makeAgentForAgentServiceTest(AgentStatus::Busy);

    Event::fake([AgentPickedUp::class, AgentDelivered::class]);

    expect(fn () => app(AgentService::class)->handleAgentPickedUp($agent, $payload))
        ->toThrow(Error::class, 'invalid agent message payload for picked up event.');

    Event::assertNotDispatched(AgentPickedUp::class);
    Event::assertNotDispatched(AgentDelivered::class);
})->with([
    'missing delivery id' => [[]],
    'null delivery id' => [['delivery_id' => null]],
    'unknown delivery id' => [['delivery_id' => '00000000-0000-4000-8000-000000000000']],
]);

it('dispatches a delivered event and makes the agent available again', function () {
    $agent = makeAgentForAgentServiceTest(AgentStatus::Busy);
    $delivery = makeDeliveryForAgentServiceTest(DeliveryStatus::PickedUp, $agent);

    Event::fake([AgentPickedUp::class, AgentDelivered::class]);

    app(AgentService::class)->handleAgentDelivered($agent, [
        'delivery_id' => $delivery->id,
    ]);

    Event::assertDispatchedTimes(AgentDelivered::class, 1);
    Event::assertNotDispatched(AgentPickedUp::class);
    expect($agent->fresh()->status)->toBe(AgentStatus::Available);
    $this->assertDatabaseHas('agents', [
        'id' => $agent->id,
        'status' => AgentStatus::Available->name,
    ]);
});

it('dispatches a delivered event without changing an agent that is not busy', function (AgentStatus $status) {
    $agent = makeAgentForAgentServiceTest($status);
    $delivery = makeDeliveryForAgentServiceTest(DeliveryStatus::PickedUp, $agent);

    Event::fake([AgentPickedUp::class, AgentDelivered::class]);

    app(AgentService::class)->handleAgentDelivered($agent, [
        'delivery_id' => $delivery->id,
    ]);

    Event::assertDispatchedTimes(AgentDelivered::class, 1);
    Event::assertNotDispatched(AgentPickedUp::class);
    expect($agent->fresh()->status)->toBe($status);
    $this->assertDatabaseHas('agents', [
        'id' => $agent->id,
        'status' => $status->name,
    ]);
})->with([
    'available' => [AgentStatus::Available],
    'clocked out' => [AgentStatus::ClockedOut],
]);

it('rejects delivering a delivery assigned to another agent', function () {
    $agent = makeAgentForAgentServiceTest(AgentStatus::Busy);
    $otherAgent = makeAgentForAgentServiceTest(AgentStatus::Busy);
    $delivery = makeDeliveryForAgentServiceTest(DeliveryStatus::PickedUp, $otherAgent);

    Event::fake([AgentPickedUp::class, AgentDelivered::class]);

    expect(fn () => app(AgentService::class)->handleAgentDelivered($agent, [
        'delivery_id' => $delivery->id,
    ]))->toThrow(Error::class, 'delivery is not assigned to this agent.');

    Event::assertNotDispatched(AgentDelivered::class);
    expect($agent->fresh()->status)->toBe(AgentStatus::Busy);
});

it('rejects delivering a delivery that is not picked up', function (string $status) {
    $agent = makeAgentForAgentServiceTest(AgentStatus::Busy);
    $delivery = makeDeliveryForAgentServiceTest(DeliveryStatus::from($status), $agent);

    Event::fake([AgentPickedUp::class, AgentDelivered::class]);

    expect(fn () => app(AgentService::class)->handleAgentDelivered($agent, [
        'delivery_id' => $delivery->id,
    ]))->toThrow(Error::class, 'delivery must be picked up before it can be delivered.');

    Event::assertNotDispatched(AgentDelivered::class);
    expect($agent->fresh()->status)->toBe(AgentStatus::Busy);
})->with([
    'New' => ['New'],
    'Assigned' => ['Assigned'],
    'Delivered' => ['Delivered'],
]);

it('rejects a delivered message without an existing delivery', function (array $payload) {
    $agent = makeAgentForAgentServiceTest(AgentStatus::Busy);

    Event::fake([AgentPickedUp::class, AgentDelivered::class]);

    expect(fn () => app(AgentService::class)->handleAgentDelivered($agent, $payload))
        ->toThrow(Error::class, 'invalid agent message payload for delivered event.');

    Event::assertNotDispatched(AgentDelivered::class);
    Event::assertNotDispatched(AgentPickedUp::class);
})->with([
    'missing delivery id' => [[]],
    'null delivery id' => [['delivery_id' => null]],
    'unknown delivery id' => [['delivery_id' => '00000000-0000-4000-8000-000000000000']],
]);

it('marks the agent as busy and dispatches an assigned event when assigning a delivery', function () {
    $agent = makeAgentForAgentServiceTest(AgentStatus::Available);
    $delivery = makeDeliveryForAgentServiceTest();

    Event::fake([AgentAssigned::class]);

    app(AgentService::class)->assignAgentForDelivery($agent, $delivery);

    expect($agent->fresh()->status)->toBe(AgentStatus::Busy);
    $this->assertDatabaseHas('agents', [
        'id' => $agent->id,
        'status' => AgentStatus::Busy->name,
    ]);
    Event::assertDispatchedTimes(AgentAssigned::class, 1);
    Event::assertDispatched(
        AgentAssigned::class,
        fn (AgentAssigned $event): bool => $event->broadcastOn()->name === 'private-agents.'.$agent->id,
    );
    expect($delivery->fresh()->status)->toBe(DeliveryStatus::New->value);
});
