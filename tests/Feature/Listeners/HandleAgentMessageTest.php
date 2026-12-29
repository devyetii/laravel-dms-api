<?php

use App\Enums\AgentMessageType;
use App\Enums\AgentStatus;
use App\Enums\DeliveryStatus;
use App\Events\AgentAssigned;
use App\Jobs\AutoDispatchDeliveriesJob;
use App\Jobs\ProcessAgentMessageJob;
use App\Listeners\HandleAgentMessage;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Events\MessageReceived;
use Ratchet\RFC6455\Messaging\Frame;

uses(RefreshDatabase::class);

function makeAgentForHandleAgentMessageTest(AgentStatus $status, array $attributes = []): Agent
{
    return Agent::factory()->create(array_merge([
        'status' => $status->name,
    ], $attributes));
}

function makeAgentConnectionForHandleAgentMessageTest(string ...$channels): Connection
{
    $connection = new class extends Connection
    {
        public function __construct() {}

        public function identifier(): string
        {
            return '1';
        }

        public function id(): string
        {
            return '1.1';
        }

        public function send(string $message): void {}

        public function control(string $type = Frame::OP_PING): void {}

        public function terminate(): void {}
    };

    foreach ($channels as $channel) {
        $connection->addChannel($channel);
    }

    return $connection;
}

function makeAgentFrameForHandleAgentMessageTest(
    string $type,
    ?string $channel = null,
    ?array $payload = [],
    bool $encodeData = true,
    string $eventName = HandleAgentMessage::CLIENT_EVENT,
): array {
    $data = ['type' => $type];

    if ($payload !== null) {
        $data['payload'] = $payload;
    }

    return [
        'event' => $eventName,
        'channel' => $channel,
        'data' => $encodeData ? json_encode($data) : $data,
    ];
}

it('clocks an agent in when receiving a clock in message', function () {
    $agent = makeAgentForHandleAgentMessageTest(AgentStatus::ClockedOut);
    $channel = 'private-agents.'.$agent->id;
    $connection = makeAgentConnectionForHandleAgentMessageTest($channel);
    $event = new MessageReceived($connection, json_encode(
        makeAgentFrameForHandleAgentMessageTest('ClockIn', $channel)
    ));

    app(HandleAgentMessage::class)->handle($event);

    expect($agent->fresh()->status)->toBe(AgentStatus::Available);
    $this->assertDatabaseHas('agents', [
        'id' => $agent->id,
        'status' => AgentStatus::Available->name,
    ]);
});

it('clocks an agent out when receiving a clock out message', function () {
    $agent = makeAgentForHandleAgentMessageTest(AgentStatus::Available);
    $channel = 'private-agents.'.$agent->id;
    $connection = makeAgentConnectionForHandleAgentMessageTest($channel);
    $event = new MessageReceived($connection, json_encode(
        makeAgentFrameForHandleAgentMessageTest('ClockOut', $channel)
    ));

    app(HandleAgentMessage::class)->handle($event);

    expect($agent->fresh()->status)->toBe(AgentStatus::ClockedOut);
    $this->assertDatabaseHas('agents', [
        'id' => $agent->id,
        'status' => AgentStatus::ClockedOut->name,
    ]);
});

it('clocks an agent in when the clock in message omits the payload', function () {
    $agent = makeAgentForHandleAgentMessageTest(AgentStatus::ClockedOut);
    $channel = 'private-agents.'.$agent->id;
    $connection = makeAgentConnectionForHandleAgentMessageTest($channel);
    $event = new MessageReceived($connection, json_encode(
        makeAgentFrameForHandleAgentMessageTest('ClockIn', $channel, null)
    ));

    app(HandleAgentMessage::class)->handle($event);

    expect($agent->fresh()->status)->toBe(AgentStatus::Available);
});

it('updates an agent location and timestamp from a location update frame', function (bool $encodeData) {
    $this->travelTo('2026-02-01 12:00:00');
    $agent = makeAgentForHandleAgentMessageTest(AgentStatus::Available, [
        'lat' => 1.0,
        'lon' => 2.0,
    ]);
    $this->travelTo('2026-02-01 12:05:00');
    $channel = 'private-agents.'.$agent->id;
    $connection = makeAgentConnectionForHandleAgentMessageTest($channel);
    $event = new MessageReceived($connection, json_encode(
        makeAgentFrameForHandleAgentMessageTest(
            'LocationUpdate',
            $channel,
            ['lat' => 30.0444, 'lon' => 31.2357],
            $encodeData,
        )
    ));

    app(HandleAgentMessage::class)->handle($event);

    $fresh = $agent->fresh();

    expect((float) $fresh->lat)->toBe(30.0444)
        ->and((float) $fresh->lon)->toBe(31.2357)
        ->and($fresh->location_last_updated_at)->toBe('2026-02-01 12:05:00');
})->with([
    'JSON string data' => [true],
    'object data' => [false],
]);

it('queues the agent message job with scalar data instead of the reverb connection', function () {
    Queue::fake([ProcessAgentMessageJob::class]);

    $agent = makeAgentForHandleAgentMessageTest(AgentStatus::Available);
    $channel = 'private-agents.'.$agent->id;
    $connection = makeAgentConnectionForHandleAgentMessageTest($channel);
    $event = new MessageReceived($connection, json_encode(
        makeAgentFrameForHandleAgentMessageTest(
            'LocationUpdate',
            $channel,
            ['lat' => 30.0444, 'lon' => 31.2357],
        )
    ));

    app(HandleAgentMessage::class)->handle($event);

    Queue::assertPushed(ProcessAgentMessageJob::class, function (ProcessAgentMessageJob $job) use ($agent): bool {
        return $job->agentId === $agent->id
            && $job->type === AgentMessageType::LocationUpdate
            && $job->payload === ['lat' => 30.0444, 'lon' => 31.2357];
    });
});

it('derives the agent from the subscribed channel rather than the message body', function () {
    $agent = makeAgentForHandleAgentMessageTest(AgentStatus::ClockedOut);
    $otherAgent = makeAgentForHandleAgentMessageTest(AgentStatus::ClockedOut);
    $channel = 'private-agents.'.$agent->id;
    $connection = makeAgentConnectionForHandleAgentMessageTest($channel);
    $event = new MessageReceived($connection, json_encode([
        'event' => HandleAgentMessage::CLIENT_EVENT,
        'channel' => $channel,
        'data' => [
            'type' => 'ClockIn',
            'agent_id' => $otherAgent->id,
        ],
    ]));

    app(HandleAgentMessage::class)->handle($event);

    expect($agent->fresh()->status)->toBe(AgentStatus::Available)
        ->and($otherAgent->fresh()->status)->toBe(AgentStatus::ClockedOut);
});

it('ignores frames that are not agent messages', function (string $eventName) {
    $agent = makeAgentForHandleAgentMessageTest(AgentStatus::ClockedOut);
    $channel = 'private-agents.'.$agent->id;
    $connection = makeAgentConnectionForHandleAgentMessageTest($channel);
    $event = new MessageReceived($connection, json_encode(
        makeAgentFrameForHandleAgentMessageTest('ClockIn', $channel, eventName: $eventName)
    ));

    app(HandleAgentMessage::class)->handle($event);

    expect($agent->fresh()->status)->toBe(AgentStatus::ClockedOut);
})->with([
    'pusher subscription frame' => ['pusher:subscribe'],
    'unrelated client event' => ['client-other-event'],
]);

it('ignores agent messages from channels the connection is not subscribed to', function () {
    $agent = makeAgentForHandleAgentMessageTest(AgentStatus::ClockedOut);
    $connection = makeAgentConnectionForHandleAgentMessageTest('private-agents.'.Str::uuid());
    $event = new MessageReceived($connection, json_encode(
        makeAgentFrameForHandleAgentMessageTest('ClockIn', 'private-agents.'.$agent->id)
    ));

    app(HandleAgentMessage::class)->handle($event);

    expect($agent->fresh()->status)->toBe(AgentStatus::ClockedOut);
});

it('ignores malformed agent messages without queueing work', function (mixed $data) {
    Queue::fake([ProcessAgentMessageJob::class]);

    $agent = makeAgentForHandleAgentMessageTest(AgentStatus::ClockedOut);
    $channel = 'private-agents.'.$agent->id;
    $connection = makeAgentConnectionForHandleAgentMessageTest($channel);
    $event = new MessageReceived($connection, json_encode([
        'event' => HandleAgentMessage::CLIENT_EVENT,
        'channel' => $channel,
        'data' => $data,
    ]));

    app(HandleAgentMessage::class)->handle($event);

    Queue::assertNothingPushed();
    expect($agent->fresh()->status)->toBe(AgentStatus::ClockedOut);
})->with([
    'unknown type' => [['type' => 'UnknownMessage']],
    'missing type' => [[]],
    'non-array payload' => [['type' => 'ClockIn', 'payload' => 'not-an-array']],
    'malformed JSON string' => ['{not-json'],
]);

it('updates a delivery through picked up and delivered agent messages', function () {
    $this->travelTo('2026-02-01 12:00:00');
    $agent = makeAgentForHandleAgentMessageTest(AgentStatus::Busy);
    $customer = Customer::factory()->create();
    $delivery = Delivery::create([
        'id' => (string) Str::uuid(),
        'customer_id' => $customer->id,
        'customer_address_id' => CustomerAddress::factory()->for($customer)->create()->id,
        'branch_id' => Branch::factory()->create()->id,
        'agent_id' => $agent->id,
        'status' => DeliveryStatus::Assigned->value,
    ]);
    $channel = 'private-agents.'.$agent->id;
    $connection = makeAgentConnectionForHandleAgentMessageTest($channel);
    $pickedUp = new MessageReceived($connection, json_encode(
        makeAgentFrameForHandleAgentMessageTest('PickedUp', $channel, ['delivery_id' => $delivery->id])
    ));

    app(HandleAgentMessage::class)->handle($pickedUp);

    $fresh = $delivery->fresh();

    expect($fresh->status)->toBe(DeliveryStatus::PickedUp->value)
        ->and($fresh->picked_up_at)->toBe('2026-02-01 12:00:00')
        ->and($agent->fresh()->status)->toBe(AgentStatus::Busy);

    $this->travelTo('2026-02-01 12:10:00');
    $delivered = new MessageReceived($connection, json_encode(
        makeAgentFrameForHandleAgentMessageTest('Delivered', $channel, ['delivery_id' => $delivery->id])
    ));

    app(HandleAgentMessage::class)->handle($delivered);

    $fresh = $delivery->fresh();

    expect($fresh->status)->toBe(DeliveryStatus::Delivered->value)
        ->and($fresh->delivered_at)->toBe('2026-02-01 12:10:00')
        ->and($fresh->picked_up_at)->toBe('2026-02-01 12:00:00')
        ->and($agent->fresh()->status)->toBe(AgentStatus::Available);
});

it('assigns a delivery to the nearest agent using its tracked location', function () {
    $branch = Branch::factory()->create(['lat' => 30.0444, 'lon' => 31.2357]);
    $trackedAgent = makeAgentForHandleAgentMessageTest(AgentStatus::Available, [
        'lat' => 30.20,
        'lon' => 31.40,
    ]);
    $otherAgent = makeAgentForHandleAgentMessageTest(AgentStatus::Available, [
        'lat' => 30.20,
        'lon' => 31.40,
    ]);
    $channel = 'private-agents.'.$trackedAgent->id;
    $connection = makeAgentConnectionForHandleAgentMessageTest($channel);
    $event = new MessageReceived($connection, json_encode(
        makeAgentFrameForHandleAgentMessageTest(
            'LocationUpdate',
            $channel,
            ['lat' => 30.045, 'lon' => 31.236],
        )
    ));

    app(HandleAgentMessage::class)->handle($event);

    $customer = Customer::factory()->create();
    $delivery = Delivery::create([
        'id' => (string) Str::uuid(),
        'customer_id' => $customer->id,
        'customer_address_id' => CustomerAddress::factory()->for($customer)->create()->id,
        'branch_id' => $branch->id,
        'status' => DeliveryStatus::New->value,
    ]);

    Event::fake([AgentAssigned::class]);

    app(AutoDispatchDeliveriesJob::class)->handle();

    expect($delivery->fresh()->agent_id)->toBe($trackedAgent->id)
        ->and($delivery->fresh()->status)->toBe(DeliveryStatus::Assigned->value)
        ->and($trackedAgent->fresh()->status)->toBe(AgentStatus::Busy)
        ->and($otherAgent->fresh()->status)->toBe(AgentStatus::Available);
    Event::assertDispatchedTimes(AgentAssigned::class, 1);
});

it('ignores malformed frames without queueing work', function (string $message) {
    Queue::fake([ProcessAgentMessageJob::class]);

    $event = new MessageReceived(makeAgentConnectionForHandleAgentMessageTest(), $message);

    app(HandleAgentMessage::class)->handle($event);

    Queue::assertNothingPushed();
})->with([
    'invalid json' => ['{not-json'],
    'json scalar' => ['"hello"'],
    'json null' => ['null'],
    'empty message' => [''],
]);

it('ignores frames with missing or invalid channel information', function (array $frame) {
    Queue::fake([ProcessAgentMessageJob::class]);

    $connection = makeAgentConnectionForHandleAgentMessageTest('private-agents.', 'private-other.123');
    $event = new MessageReceived($connection, json_encode(array_merge([
        'event' => HandleAgentMessage::CLIENT_EVENT,
        'data' => ['type' => 'ClockIn'],
    ], $frame)));

    app(HandleAgentMessage::class)->handle($event);

    Queue::assertNothingPushed();
})->with([
    'missing channel' => [[]],
    'non-string channel' => [['channel' => 123]],
    'unrelated channel prefix' => [['channel' => 'private-other.123']],
    'empty agent id channel' => [['channel' => 'private-agents.']],
]);

it('ignores frames with missing or non-array data', function (array $frame) {
    Queue::fake([ProcessAgentMessageJob::class]);

    $agent = makeAgentForHandleAgentMessageTest(AgentStatus::ClockedOut);
    $channel = 'private-agents.'.$agent->id;
    $connection = makeAgentConnectionForHandleAgentMessageTest($channel);
    $event = new MessageReceived($connection, json_encode(array_merge([
        'event' => HandleAgentMessage::CLIENT_EVENT,
        'channel' => $channel,
    ], $frame)));

    app(HandleAgentMessage::class)->handle($event);

    Queue::assertNothingPushed();
    expect($agent->fresh()->status)->toBe(AgentStatus::ClockedOut);
})->with([
    'missing data' => [[]],
    'null data' => [['data' => null]],
    'scalar data' => [['data' => 123]],
]);
