<?php

use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('returns 401 when listing agents without authentication', function () {
    $this->getJson('/api/agents')->assertUnauthorized();
});

it('filters agents by name case-insensitively', function () {
    Sanctum::actingAs(User::factory()->create());

    $first = agentForIndex(['name' => 'Ahmed Hassan']);
    $second = agentForIndex(['name' => 'Ahmed Ali']);
    agentForIndex(['name' => 'Mona Salem']);

    $response = $this->getJson(agentIndexUrl(['name' => 'ahmed']));

    $response->assertOk();
    $ids = collect($response->json())->pluck('id')->all();

    expect($ids)->toHaveCount(2)->toContain($first->id, $second->id);
});

it('filters agents by phone', function () {
    Sanctum::actingAs(User::factory()->create());

    $matching = agentForIndex(['phone' => '01001112233']);
    agentForIndex(['phone' => '01119998877']);

    $response = $this->getJson(agentIndexUrl(['phone' => '0100']));

    $response->assertOk();
    $ids = collect($response->json())->pluck('id')->all();

    expect($ids)->toHaveCount(1)->toBe([$matching->id]);
});

it('filters agents by status', function (AgentStatus $status, int $expectedCount) {
    Sanctum::actingAs(User::factory()->create());

    agentForIndex(['status' => AgentStatus::Available->name]);
    agentForIndex(['status' => AgentStatus::Busy->name]);
    agentForIndex(['status' => AgentStatus::Busy->name]);

    $response = $this->getJson(agentIndexUrl(['status' => $status->name]));

    $response->assertOk();
    $statuses = collect($response->json())->pluck('status')->all();

    expect($statuses)->toHaveCount($expectedCount)->each->toBe($status->name);
})->with([
    'Available' => [AgentStatus::Available, 1],
    'Busy' => [AgentStatus::Busy, 2],
    'ClockedOut' => [AgentStatus::ClockedOut, 0],
]);

it('filters agents within the bounding box', function () {
    Sanctum::actingAs(User::factory()->create());

    $insideOne = agentForIndex(['lat' => 30.05, 'lon' => 31.25]);
    $insideTwo = agentForIndex(['lat' => 30.02, 'lon' => 31.22]);
    agentForIndex(['lat' => 30.05, 'lon' => 31.15]);
    agentForIndex(['lat' => 30.2, 'lon' => 31.25]);

    $response = $this->getJson(agentIndexUrl([
        'west' => 31.2,
        'south' => 30.0,
        'east' => 31.3,
        'north' => 30.1,
    ]));

    $response->assertOk();
    $ids = collect($response->json())->pluck('id')->all();

    expect($ids)->toHaveCount(2)->toContain($insideOne->id, $insideTwo->id);
});

it('filters agents within radius of a point', function () {
    Sanctum::actingAs(User::factory()->create());

    $nearOne = agentForIndex(['lat' => 30.045, 'lon' => 31.236]);
    $nearTwo = agentForIndex(['lat' => 30.05, 'lon' => 31.235]);
    agentForIndex(['lat' => 30.1, 'lon' => 31.3]);

    $response = $this->getJson(agentIndexUrl([
        'lat' => 30.0444,
        'long' => 31.2357,
        'radius' => 1000,
    ]));

    $response->assertOk();
    $ids = collect($response->json())->pluck('id')->all();

    expect($ids)->toHaveCount(2)->toContain($nearOne->id, $nearTwo->id);
});

it('combines status and geographic filters', function () {
    Sanctum::actingAs(User::factory()->create());

    $match = agentForIndex(['lat' => 30.05, 'lon' => 31.25, 'status' => AgentStatus::Available->name]);
    agentForIndex(['lat' => 30.05, 'lon' => 31.25, 'status' => AgentStatus::Busy->name]);
    agentForIndex(['lat' => 30.5, 'lon' => 31.25, 'status' => AgentStatus::Available->name]);

    $response = $this->getJson(agentIndexUrl([
        'status' => 'Available',
        'west' => 31.2,
        'south' => 30.0,
        'east' => 31.3,
        'north' => 30.1,
    ]));

    $response->assertOk();
    $ids = collect($response->json())->pluck('id')->all();

    expect($ids)->toBe([$match->id]);
});

it('returns 422 for invalid filter values', function (array $params, string $expectedErrorField) {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson(agentIndexUrl($params))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($expectedErrorField);
})->with([
    'invalid status' => [['status' => 'Offline'], 'status'],
    'partial bounding box missing east and south' => [['west' => 31.2, 'north' => 30.1], 'east'],
    'partial point missing radius' => [['lat' => 30.04, 'long' => 31.23], 'radius'],
    'partial point missing long' => [['lat' => 30.04, 'radius' => 500], 'long'],
    'lat above 90' => [['lat' => 90.5, 'long' => 31, 'radius' => 100], 'lat'],
    'lat below -90' => [['lat' => -90.5, 'long' => 31, 'radius' => 100], 'lat'],
    'long above 180' => [['lat' => 30, 'long' => 180.5, 'radius' => 100], 'long'],
    'long below -180' => [['lat' => 30, 'long' => -180.5, 'radius' => 100], 'long'],
    'zero radius' => [['lat' => 30, 'long' => 31, 'radius' => 0], 'radius'],
    'negative radius' => [['lat' => 30, 'long' => 31, 'radius' => -5], 'radius'],
    'non-integer radius' => [['lat' => 30, 'long' => 31, 'radius' => 10.5], 'radius'],
    'non-numeric radius' => [['lat' => 30, 'long' => 31, 'radius' => 'abc'], 'radius'],
    'non-numeric west' => [['west' => 'abc', 'north' => 30.1, 'east' => 31.3, 'south' => 30], 'west'],
    'north above 90' => [['west' => 31.2, 'north' => 95, 'east' => 31.3, 'south' => 30], 'north'],
    'south below -90' => [['west' => 31.2, 'north' => 30.1, 'east' => 31.3, 'south' => -95], 'south'],
    'west below -180' => [['west' => -190, 'north' => 30.1, 'east' => 31.3, 'south' => 30], 'west'],
    'east above 180' => [['west' => 31.2, 'north' => 30.1, 'east' => 190, 'south' => 30], 'east'],
    'west greater than east' => [['west' => 31.4, 'north' => 30.1, 'east' => 31.2, 'south' => 30], 'west'],
    'south greater than north' => [['west' => 31.2, 'north' => 30.1, 'east' => 31.3, 'south' => 30.2], 'south'],
]);

it('sorts agents by name ascending and descending', function () {
    Sanctum::actingAs(User::factory()->create());

    agentForIndex(['name' => 'Bravo']);
    agentForIndex(['name' => 'Alpha']);
    agentForIndex(['name' => 'Charlie']);

    $asc = $this->getJson(agentIndexUrl(['sort' => 'name']))->assertOk();
    expect(collect($asc->json())->pluck('name')->all())->toBe(['Alpha', 'Bravo', 'Charlie']);

    $desc = $this->getJson(agentIndexUrl(['sort' => 'name', 'direction' => 'desc']))->assertOk();
    expect(collect($desc->json())->pluck('name')->all())->toBe(['Charlie', 'Bravo', 'Alpha']);
});

it('sorts agents by last location updated descending by default and ascending when requested', function () {
    Sanctum::actingAs(User::factory()->create());

    $oldest = agentForIndex(['location_last_updated_at' => '2026-01-01 08:00:00']);
    $latest = agentForIndex(['location_last_updated_at' => '2026-01-01 10:00:00']);
    $middle = agentForIndex(['location_last_updated_at' => '2026-01-01 09:00:00']);

    $default = $this->getJson(agentIndexUrl(['sort' => 'last_location_updated']))->assertOk();
    expect(collect($default->json())->pluck('id')->all())->toBe([$latest->id, $middle->id, $oldest->id]);

    $asc = $this->getJson(agentIndexUrl(['sort' => 'last_location_updated', 'direction' => 'asc']))->assertOk();
    expect(collect($asc->json())->pluck('id')->all())->toBe([$oldest->id, $middle->id, $latest->id]);
});

it('returns 422 for disallowed sort or direction values', function (array $params, string $field) {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson(agentIndexUrl($params))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'sort by non-whitelisted column' => [['sort' => 'id'], 'sort'],
    'sort sql injection attempt' => [['sort' => 'name; DROP TABLE agents'], 'sort'],
    'invalid direction' => [['sort' => 'name', 'direction' => 'sideways'], 'direction'],
]);

it('paginates agents with offset and limit', function () {
    Sanctum::actingAs(User::factory()->create());

    foreach (['A1', 'A2', 'A3', 'A4', 'A5'] as $name) {
        agentForIndex(['name' => $name]);
    }

    $page1 = $this->getJson(agentIndexUrl(['sort' => 'name', 'limit' => 2, 'offset' => 0]))->assertOk();
    expect(collect($page1->json())->pluck('name')->all())->toBe(['A1', 'A2']);

    $page2 = $this->getJson(agentIndexUrl(['sort' => 'name', 'limit' => 2, 'offset' => 2]))->assertOk();
    expect(collect($page2->json())->pluck('name')->all())->toBe(['A3', 'A4']);

    $page3 = $this->getJson(agentIndexUrl(['sort' => 'name', 'limit' => 2, 'offset' => 4]))->assertOk();
    expect(collect($page3->json())->pluck('name')->all())->toBe(['A5']);
});

it('applies a default limit when limit is not given', function () {
    Sanctum::actingAs(User::factory()->create());

    Agent::factory()->count(20)->create();

    $response = $this->getJson('/api/agents')->assertOk();

    expect($response->json())->toHaveCount(15);
});

it('returns 422 for invalid pagination parameters', function (array $params, string $field) {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson(agentIndexUrl($params))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'zero limit' => [['limit' => 0], 'limit'],
    'negative limit' => [['limit' => -1], 'limit'],
    'limit above maximum' => [['limit' => 101], 'limit'],
    'non-integer limit' => [['limit' => 'abc'], 'limit'],
    'negative offset' => [['offset' => -1], 'offset'],
]);

function agentForIndex(array $attributes = []): Agent
{
    return Agent::factory()->create($attributes);
}

function agentIndexUrl(array $params = []): string
{
    return '/api/agents'.($params === [] ? '' : '?'.http_build_query($params));
}
