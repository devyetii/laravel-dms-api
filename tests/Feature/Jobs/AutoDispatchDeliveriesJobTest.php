<?php

use App\Enums\AgentStatus;
use App\Enums\DeliveryStatus;
use App\Events\AgentAssigned;
use App\Jobs\AutoDispatchDeliveriesJob;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function makeDispatchBranch(float $lat, float $lon): Branch
{
    return Branch::factory()->create([
        'lat' => $lat,
        'lon' => $lon,
    ]);
}

function makeDispatchAgent(AgentStatus $status, float $lat, float $lon): Agent
{
    return Agent::factory()->create([
        'status' => $status->name,
        'lat' => $lat,
        'lon' => $lon,
    ]);
}

function makeDispatchDelivery(
    Branch $branch,
    DeliveryStatus $status = DeliveryStatus::New,
    ?string $createdAt = null,
): Delivery {
    $customer = Customer::factory()->create();
    $createdAt ??= now()->toDateTimeString();

    return Delivery::create([
        'id' => (string) Str::uuid(),
        'customer_id' => $customer->id,
        'customer_address_id' => CustomerAddress::factory()->for($customer)->create()->id,
        'branch_id' => $branch->id,
        'status' => $status->value,
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);
}

it('does not assign anything when there are no new deliveries', function () {
    $branch = makeDispatchBranch(30.0444, 31.2357);
    $agent = makeDispatchAgent(AgentStatus::Available, 30.05, 31.24);
    $assignedDelivery = makeDispatchDelivery($branch, DeliveryStatus::Assigned);

    Event::fake([AgentAssigned::class]);

    app(AutoDispatchDeliveriesJob::class)->handle();

    $assignedDelivery->refresh();

    expect($assignedDelivery->status)->toBe(DeliveryStatus::Assigned->value)
        ->and($assignedDelivery->agent_id)->toBeNull()
        ->and($agent->fresh()->status)->toBe(AgentStatus::Available);
    Event::assertNotDispatched(AgentAssigned::class);
});

it('does not assign anything when no agents are available', function () {
    $branch = makeDispatchBranch(30.0444, 31.2357);
    $delivery = makeDispatchDelivery($branch);
    $busyAgent = makeDispatchAgent(AgentStatus::Busy, 30.05, 31.24);
    $clockedOutAgent = makeDispatchAgent(AgentStatus::ClockedOut, 30.0445, 31.2358);

    Event::fake([AgentAssigned::class]);

    app(AutoDispatchDeliveriesJob::class)->handle();

    $delivery->refresh();

    expect($delivery->status)->toBe(DeliveryStatus::New->value)
        ->and($delivery->agent_id)->toBeNull()
        ->and($delivery->assigned_at)->toBeNull()
        ->and($busyAgent->fresh()->status)->toBe(AgentStatus::Busy)
        ->and($clockedOutAgent->fresh()->status)->toBe(AgentStatus::ClockedOut);
    Event::assertNotDispatched(AgentAssigned::class);
});

it('assigns the nearest available agent to a new delivery', function () {
    $this->travelTo('2026-02-01 12:00:00');

    $branch = makeDispatchBranch(30.0444, 31.2357);
    $nearestAgent = makeDispatchAgent(AgentStatus::Available, 30.05, 31.24);
    $farAgent = makeDispatchAgent(AgentStatus::Available, 30.20, 31.40);
    $busyAgent = makeDispatchAgent(AgentStatus::Busy, 30.0445, 31.2358);
    $delivery = makeDispatchDelivery($branch);

    Event::fake([AgentAssigned::class]);

    app(AutoDispatchDeliveriesJob::class)->handle();

    $delivery->refresh();

    expect($delivery->status)->toBe(DeliveryStatus::Assigned->value)
        ->and($delivery->agent_id)->toBe($nearestAgent->id)
        ->and($delivery->assigned_at)->toBe('2026-02-01 12:00:00')
        ->and($nearestAgent->fresh()->status)->toBe(AgentStatus::Busy)
        ->and($farAgent->fresh()->status)->toBe(AgentStatus::Available)
        ->and($busyAgent->fresh()->status)->toBe(AgentStatus::Busy);

    Event::assertDispatchedTimes(AgentAssigned::class, 1);
    Event::assertDispatched(
        AgentAssigned::class,
        fn (AgentAssigned $event): bool => $event->broadcastOn()->name === 'private-agents.'.$nearestAgent->id,
    );
});

it('assigns multiple deliveries to different available agents', function () {
    $cairoBranch = makeDispatchBranch(30.0444, 31.2357);
    $alexandriaBranch = makeDispatchBranch(31.2001, 29.9187);
    $firstAgent = makeDispatchAgent(AgentStatus::Available, 30.05, 31.24);
    $secondAgent = makeDispatchAgent(AgentStatus::Available, 31.21, 29.93);
    $firstDelivery = makeDispatchDelivery($cairoBranch, createdAt: '2026-02-01 09:00:00');
    $secondDelivery = makeDispatchDelivery($alexandriaBranch, createdAt: '2026-02-01 10:00:00');

    Event::fake([AgentAssigned::class]);

    app(AutoDispatchDeliveriesJob::class)->handle();

    expect($firstDelivery->fresh()->status)->toBe(DeliveryStatus::Assigned->value)
        ->and($firstDelivery->fresh()->agent_id)->toBe($firstAgent->id)
        ->and($secondDelivery->fresh()->status)->toBe(DeliveryStatus::Assigned->value)
        ->and($secondDelivery->fresh()->agent_id)->toBe($secondAgent->id)
        ->and($firstAgent->fresh()->status)->toBe(AgentStatus::Busy)
        ->and($secondAgent->fresh()->status)->toBe(AgentStatus::Busy);

    Event::assertDispatchedTimes(AgentAssigned::class, 2);
    Event::assertDispatched(
        AgentAssigned::class,
        fn (AgentAssigned $event): bool => $event->broadcastOn()->name === 'private-agents.'.$firstAgent->id,
    );
    Event::assertDispatched(
        AgentAssigned::class,
        fn (AgentAssigned $event): bool => $event->broadcastOn()->name === 'private-agents.'.$secondAgent->id,
    );
});

it('leaves later deliveries unassigned when there are fewer agents than new deliveries', function () {
    $branch = makeDispatchBranch(30.0444, 31.2357);
    $agent = makeDispatchAgent(AgentStatus::Available, 30.05, 31.24);
    $firstDelivery = makeDispatchDelivery($branch, createdAt: '2026-02-01 09:00:00');
    $secondDelivery = makeDispatchDelivery($branch, createdAt: '2026-02-01 10:00:00');

    Event::fake([AgentAssigned::class]);

    app(AutoDispatchDeliveriesJob::class)->handle();

    $firstDelivery->refresh();
    $secondDelivery->refresh();

    expect($firstDelivery->status)->toBe(DeliveryStatus::Assigned->value)
        ->and($firstDelivery->agent_id)->toBe($agent->id)
        ->and($secondDelivery->status)->toBe(DeliveryStatus::New->value)
        ->and($secondDelivery->agent_id)->toBeNull()
        ->and($secondDelivery->assigned_at)->toBeNull()
        ->and($agent->fresh()->status)->toBe(AgentStatus::Busy);

    Event::assertDispatchedTimes(AgentAssigned::class, 1);
});
