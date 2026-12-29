<?php

use App\Enums\DeliveryStatus;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('returns 401 when listing deliveries without authentication', function () {
    $this->getJson('/api/deliveries')->assertUnauthorized();
});

it('filters deliveries by branch', function () {
    Sanctum::actingAs(User::factory()->create());

    $branch = Branch::factory()->create();
    $first = deliveryForIndex(['branch_id' => $branch->id]);
    $second = deliveryForIndex(['branch_id' => $branch->id]);
    deliveryForIndex();

    $response = $this->getJson(deliveryIndexUrl(['branch' => $branch->id]));

    $response->assertOk();
    $ids = collect($response->json())->pluck('id')->all();

    expect($ids)->toHaveCount(2)->toContain($first->id, $second->id);
});

it('filters deliveries by agent', function () {
    Sanctum::actingAs(User::factory()->create());

    $agent = Agent::factory()->create();
    $matching = deliveryForIndex(['agent_id' => $agent->id]);
    deliveryForIndex(['agent_id' => Agent::factory()->create()->id]);
    deliveryForIndex();

    $response = $this->getJson(deliveryIndexUrl(['agent' => $agent->id]));

    $response->assertOk();
    $ids = collect($response->json())->pluck('id')->all();

    expect($ids)->toBe([$matching->id]);
});

it('filters deliveries by customer', function () {
    Sanctum::actingAs(User::factory()->create());

    $customer = Customer::factory()->create();
    $first = deliveryForIndex(['customer_id' => $customer->id]);
    $second = deliveryForIndex(['customer_id' => $customer->id]);
    deliveryForIndex();

    $response = $this->getJson(deliveryIndexUrl(['customer' => $customer->id]));

    $response->assertOk();
    $ids = collect($response->json())->pluck('id')->all();

    expect($ids)->toHaveCount(2)->toContain($first->id, $second->id);
});

it('filters deliveries by status', function (DeliveryStatus $status, int $expectedCount) {
    Sanctum::actingAs(User::factory()->create());

    deliveryForIndex(['status' => DeliveryStatus::New->value]);
    deliveryForIndex(['status' => DeliveryStatus::Assigned->value]);
    deliveryForIndex(['status' => DeliveryStatus::Assigned->value]);

    $response = $this->getJson(deliveryIndexUrl(['status' => $status->value]));

    $response->assertOk();
    $statuses = collect($response->json())->pluck('status')->all();

    expect($statuses)->toHaveCount($expectedCount)->each->toBe($status->value);
})->with([
    'New' => [DeliveryStatus::New, 1],
    'Assigned' => [DeliveryStatus::Assigned, 2],
    'Delivered' => [DeliveryStatus::Delivered, 0],
]);

it('combines multiple delivery filters together', function () {
    Sanctum::actingAs(User::factory()->create());

    $branch = Branch::factory()->create();
    $agent = Agent::factory()->create();

    $match = deliveryForIndex([
        'branch_id' => $branch->id,
        'agent_id' => $agent->id,
        'status' => DeliveryStatus::Assigned->value,
    ]);
    deliveryForIndex(['branch_id' => $branch->id, 'status' => DeliveryStatus::Assigned->value]);
    deliveryForIndex(['branch_id' => $branch->id, 'agent_id' => $agent->id, 'status' => DeliveryStatus::New->value]);

    $response = $this->getJson(deliveryIndexUrl([
        'branch' => $branch->id,
        'agent' => $agent->id,
        'status' => 'Assigned',
    ]));

    $response->assertOk();
    expect(collect($response->json())->pluck('id')->all())->toBe([$match->id]);
});

it('returns 422 for invalid delivery filter values', function (array $params, string $field) {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson(deliveryIndexUrl($params))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'non-uuid branch' => [['branch' => 'not-a-uuid'], 'branch'],
    'non-uuid agent' => [['agent' => 'not-a-uuid'], 'agent'],
    'non-uuid customer' => [['customer' => 'not-a-uuid'], 'customer'],
    'invalid status' => [['status' => 'unknown'], 'status'],
    'lowercase status mismatch' => [['status' => 'new'], 'status'],
    'nonexistent branch uuid' => [['branch' => (string) Str::uuid()], 'branch'],
]);

it('orders deliveries by created_at descending by default', function () {
    Sanctum::actingAs(User::factory()->create());

    deliveryForIndex(['created_at' => '2026-01-01 08:00:00']);
    deliveryForIndex(['created_at' => '2026-01-01 10:00:00']);
    deliveryForIndex(['created_at' => '2026-01-01 09:00:00']);

    $response = $this->getJson('/api/deliveries')->assertOk();

    expect(collect($response->json())->pluck('created_at')->all())->toBe([
        '2026-01-01T10:00:00.000000Z',
        '2026-01-01T09:00:00.000000Z',
        '2026-01-01T08:00:00.000000Z',
    ]);
});

it('orders deliveries by created_at ascending when requested', function () {
    Sanctum::actingAs(User::factory()->create());

    deliveryForIndex(['created_at' => '2026-01-01 08:00:00']);
    deliveryForIndex(['created_at' => '2026-01-01 10:00:00']);
    deliveryForIndex(['created_at' => '2026-01-01 09:00:00']);

    $response = $this->getJson(deliveryIndexUrl(['sort' => 'created_at', 'direction' => 'asc']))->assertOk();

    expect(collect($response->json())->pluck('created_at')->all())->toBe([
        '2026-01-01T08:00:00.000000Z',
        '2026-01-01T09:00:00.000000Z',
        '2026-01-01T10:00:00.000000Z',
    ]);
});

it('returns 422 for disallowed sort or direction values', function (array $params, string $field) {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson(deliveryIndexUrl($params))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'disallowed sort column' => [['sort' => 'id'], 'sort'],
    'sort injection attempt' => [['sort' => 'created_at desc; DROP TABLE deliveries'], 'sort'],
    'invalid direction' => [['direction' => 'up'], 'direction'],
]);

it('paginates deliveries with offset and limit', function () {
    Sanctum::actingAs(User::factory()->create());

    for ($i = 0; $i < 5; $i++) {
        deliveryForIndex(['created_at' => sprintf('2026-01-01 08:00:0%d', $i)]);
    }

    $page1 = $this->getJson(deliveryIndexUrl(['limit' => 2, 'offset' => 0]))->assertOk();
    expect(collect($page1->json())->pluck('created_at')->all())->toBe([
        '2026-01-01T08:00:04.000000Z',
        '2026-01-01T08:00:03.000000Z',
    ]);

    $page2 = $this->getJson(deliveryIndexUrl(['limit' => 2, 'offset' => 2]))->assertOk();
    expect(collect($page2->json())->pluck('created_at')->all())->toBe([
        '2026-01-01T08:00:02.000000Z',
        '2026-01-01T08:00:01.000000Z',
    ]);

    $page3 = $this->getJson(deliveryIndexUrl(['limit' => 2, 'offset' => 4]))->assertOk();
    expect(collect($page3->json())->pluck('created_at')->all())->toBe([
        '2026-01-01T08:00:00.000000Z',
    ]);
});

it('returns 422 for invalid pagination parameters', function (array $params, string $field) {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson(deliveryIndexUrl($params))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'zero limit' => [['limit' => 0], 'limit'],
    'negative offset' => [['offset' => -1], 'offset'],
    'limit above max' => [['limit' => 101], 'limit'],
    'non-integer limit' => [['limit' => 'ten'], 'limit'],
]);

function deliveryForIndex(array $overrides = []): Delivery
{
    $customer = Customer::factory()->create();

    return Delivery::create(array_merge([
        'customer_id' => $customer->id,
        'customer_address_id' => CustomerAddress::factory()->for($customer)->create()->id,
        'branch_id' => Branch::factory()->create()->id,
        'status' => DeliveryStatus::New->value,
    ], $overrides));
}

function deliveryIndexUrl(array $params = []): string
{
    return '/api/deliveries'.($params === [] ? '' : '?'.http_build_query($params));
}
