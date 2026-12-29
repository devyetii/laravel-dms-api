<?php

use App\Enums\DeliveryStatus;
use App\Events\AgentAssigned;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function makeAssignedDeliveryForAgentAssignedTest(Agent $agent): Delivery
{
    $customer = Customer::factory()->create();

    $delivery = Delivery::create([
        'id' => (string) Str::uuid(),
        'customer_id' => $customer->id,
        'customer_address_id' => CustomerAddress::factory()->for($customer)->create()->id,
        'branch_id' => Branch::factory()->create()->id,
        'agent_id' => $agent->id,
        'status' => DeliveryStatus::Assigned->value,
        'assigned_at' => '2026-02-01 12:00:00',
    ]);

    return $delivery->refresh();
}

it('broadcasts the delivery assignment to the agent private channel with delivery details', function () {
    $agent = Agent::factory()->create();
    $delivery = makeAssignedDeliveryForAgentAssignedTest($agent);

    $event = new AgentAssigned($agent, $delivery);

    expect($event)->toBeInstanceOf(ShouldDispatchAfterCommit::class);
    expect($event->broadcastOn()->name)->toBe('private-agents.'.$agent->id);
    expect($event->broadcastWith())->toBe([
        'delivery_id' => $delivery->id,
        'agent_id' => $agent->id,
        'status' => DeliveryStatus::Assigned->value,
        'branch_id' => $delivery->branch_id,
        'customer_id' => $delivery->customer_id,
        'customer_address_id' => $delivery->customer_address_id,
        'assigned_at' => '2026-02-01 12:00:00',
    ]);
});

it('queues the broadcast job when dispatched outside a transaction', function () {
    Queue::fake();

    $agent = Agent::factory()->create();
    $delivery = makeAssignedDeliveryForAgentAssignedTest($agent);

    AgentAssigned::dispatch($agent, $delivery);

    Queue::assertPushed(BroadcastEvent::class, function (BroadcastEvent $job) use ($delivery): bool {
        return $job->event instanceof AgentAssigned
            && $job->event->broadcastWith()['delivery_id'] === $delivery->id;
    });
});

it('does not broadcast when the surrounding database transaction rolls back', function () {
    Queue::fake();

    $agent = Agent::factory()->create();
    $delivery = makeAssignedDeliveryForAgentAssignedTest($agent);

    DB::beginTransaction();
    AgentAssigned::dispatch($agent, $delivery);
    Queue::assertNothingPushed();
    DB::rollBack();

    Queue::assertNothingPushed();
});
