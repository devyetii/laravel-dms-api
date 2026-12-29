<?php

use App\Enums\AgentStatus;
use App\Enums\DeliveryStatus;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Queries\AgentQueries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function makeBranchForAgentQueriesTest(float $lat, float $lon): Branch
{
    return Branch::factory()->create([
        'lat' => $lat,
        'lon' => $lon,
    ]);
}

function makeAgentForAgentQueriesTest(AgentStatus $status, float $lat, float $lon): Agent
{
    return Agent::factory()->create([
        'status' => $status->name,
        'lat' => $lat,
        'lon' => $lon,
    ]);
}

function makeDeliveryForAgentQueriesTest(Branch $branch): Delivery
{
    $customer = Customer::factory()->create();

    return Delivery::create([
        'id' => (string) Str::uuid(),
        'customer_id' => $customer->id,
        'customer_address_id' => CustomerAddress::factory()->for($customer)->create()->id,
        'branch_id' => $branch->id,
        'status' => DeliveryStatus::New->value,
    ]);
}

it('counts only available agents', function () {
    makeAgentForAgentQueriesTest(AgentStatus::Available, 30.0444, 31.2357);
    makeAgentForAgentQueriesTest(AgentStatus::Available, 30.05, 31.24);
    makeAgentForAgentQueriesTest(AgentStatus::Busy, 30.06, 31.25);
    makeAgentForAgentQueriesTest(AgentStatus::ClockedOut, 30.07, 31.26);

    $count = app(AgentQueries::class)->countAvailableAgents();

    expect($count)->toBe(2);
});

it('returns zero available agents when none are available', function () {
    makeAgentForAgentQueriesTest(AgentStatus::Busy, 30.0444, 31.2357);
    makeAgentForAgentQueriesTest(AgentStatus::ClockedOut, 30.05, 31.24);

    $count = app(AgentQueries::class)->countAvailableAgents();

    expect($count)->toBe(0);
});

it('returns the nearest available agent to the delivery branch', function () {
    $branch = makeBranchForAgentQueriesTest(30.0444, 31.2357);
    $farAgent = makeAgentForAgentQueriesTest(AgentStatus::Available, 30.20, 31.40);
    $nearestAgent = makeAgentForAgentQueriesTest(AgentStatus::Available, 30.05, 31.24);
    makeAgentForAgentQueriesTest(AgentStatus::Busy, 30.0445, 31.2358);
    makeAgentForAgentQueriesTest(AgentStatus::ClockedOut, 30.0444, 31.2358);

    $delivery = makeDeliveryForAgentQueriesTest($branch);

    $agent = app(AgentQueries::class)->findAgentForDelivery($delivery);

    expect($agent)->not->toBeNull()
        ->and($agent->id)->toBe($nearestAgent->id)
        ->and($agent->id)->not->toBe($farAgent->id)
        ->and($agent->status)->toBe(AgentStatus::Available);
});

it('returns null when no available agent exists for a delivery', function () {
    $branch = makeBranchForAgentQueriesTest(30.0444, 31.2357);
    makeAgentForAgentQueriesTest(AgentStatus::Busy, 30.0445, 31.2358);
    makeAgentForAgentQueriesTest(AgentStatus::ClockedOut, 30.0444, 31.2358);

    $delivery = makeDeliveryForAgentQueriesTest($branch);

    $agent = app(AgentQueries::class)->findAgentForDelivery($delivery);

    expect($agent)->toBeNull();
});
