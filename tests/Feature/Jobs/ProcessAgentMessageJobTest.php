<?php

use App\Enums\AgentMessageType;
use App\Enums\AgentStatus;
use App\Enums\DeliveryStatus;
use App\Events\AgentDelivered;
use App\Events\AgentPickedUp;
use App\Jobs\ProcessAgentMessageJob;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Services\AgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function makeAgentForProcessAgentMessageJobTest(AgentStatus $status, array $attributes = []): Agent
{
    return Agent::factory()->create(array_merge([
        'status' => $status->name,
    ], $attributes));
}

function makeDeliveryForProcessAgentMessageJobTest(DeliveryStatus $status, ?Agent $agent = null): Delivery
{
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

it('logs a warning and ignores messages for an unknown agent', function () {
    $agentId = (string) Str::uuid();

    Log::spy();

    $job = new ProcessAgentMessageJob($agentId, AgentMessageType::LocationUpdate, [
        'lat' => 30.0444,
        'lon' => 31.2357,
    ]);

    $job->handle(app(AgentService::class));

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('Ignoring agent message for an unknown agent.', [
            'agent_id' => $agentId,
            'type' => AgentMessageType::LocationUpdate->value,
        ]);
});

it('clocks an agent in or out according to the message type', function (
    AgentStatus $initialStatus,
    AgentMessageType $type,
    AgentStatus $expectedStatus,
) {
    $agent = makeAgentForProcessAgentMessageJobTest($initialStatus);

    $job = new ProcessAgentMessageJob($agent->id, $type, []);

    $job->handle(app(AgentService::class));

    expect($agent->fresh()->status)->toBe($expectedStatus);
    $this->assertDatabaseHas('agents', [
        'id' => $agent->id,
        'status' => $expectedStatus->name,
    ]);
})->with([
    'clock in' => [AgentStatus::ClockedOut, AgentMessageType::ClockIn, AgentStatus::Available],
    'clock out' => [AgentStatus::Available, AgentMessageType::ClockOut, AgentStatus::ClockedOut],
]);

it('updates an agent location from a location update message', function () {
    $this->travelTo('2026-03-01 09:00:00');

    $agent = makeAgentForProcessAgentMessageJobTest(AgentStatus::Available, [
        'lat' => 1.0,
        'lon' => 2.0,
    ]);

    $job = new ProcessAgentMessageJob($agent->id, AgentMessageType::LocationUpdate, [
        'lat' => 30.0444,
        'lon' => 31.2357,
    ]);

    $job->handle(app(AgentService::class));

    $fresh = $agent->fresh();

    expect((float) $fresh->lat)->toBe(30.0444)
        ->and((float) $fresh->lon)->toBe(31.2357)
        ->and($fresh->location_last_updated_at)->toBe('2026-03-01 09:00:00');
    $this->assertDatabaseHas('agents', [
        'id' => $agent->id,
        'lat' => 30.0444,
        'lon' => 31.2357,
        'location_last_updated_at' => '2026-03-01 09:00:00',
    ]);
});

it('dispatches a picked up event for a picked up message', function () {
    $agent = makeAgentForProcessAgentMessageJobTest(AgentStatus::Busy);
    $delivery = makeDeliveryForProcessAgentMessageJobTest(DeliveryStatus::Assigned, $agent);

    Event::fake([AgentPickedUp::class, AgentDelivered::class]);

    $job = new ProcessAgentMessageJob($agent->id, AgentMessageType::PickedUp, [
        'delivery_id' => $delivery->id,
    ]);

    $job->handle(app(AgentService::class));

    Event::assertDispatchedTimes(AgentPickedUp::class, 1);
    Event::assertDispatched(
        AgentPickedUp::class,
        fn (AgentPickedUp $event): bool => $event->delivery->is($delivery),
    );
    Event::assertNotDispatched(AgentDelivered::class);
});

it('dispatches a delivered event for a delivered message and frees the agent', function () {
    $agent = makeAgentForProcessAgentMessageJobTest(AgentStatus::Busy);
    $delivery = makeDeliveryForProcessAgentMessageJobTest(DeliveryStatus::PickedUp, $agent);

    Event::fake([AgentPickedUp::class, AgentDelivered::class]);

    $job = new ProcessAgentMessageJob($agent->id, AgentMessageType::Delivered, [
        'delivery_id' => $delivery->id,
    ]);

    $job->handle(app(AgentService::class));

    Event::assertDispatchedTimes(AgentDelivered::class, 1);
    Event::assertDispatched(
        AgentDelivered::class,
        fn (AgentDelivered $event): bool => $event->delivery->is($delivery),
    );
    Event::assertNotDispatched(AgentPickedUp::class);
    expect($agent->fresh()->status)->toBe(AgentStatus::Available);
});

it('propagates service errors for an invalid payload without changing the agent', function () {
    $agent = makeAgentForProcessAgentMessageJobTest(AgentStatus::Available, [
        'lat' => 1.0,
        'lon' => 2.0,
    ]);

    $job = new ProcessAgentMessageJob($agent->id, AgentMessageType::LocationUpdate, []);

    expect(fn () => $job->handle(app(AgentService::class)))
        ->toThrow(Error::class, 'invalid agent message payload for location update event.');

    $fresh = $agent->fresh();

    expect((float) $fresh->lat)->toBe(1.0)
        ->and((float) $fresh->lon)->toBe(2.0);
});
