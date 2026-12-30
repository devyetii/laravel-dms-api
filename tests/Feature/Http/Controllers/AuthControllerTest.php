<?php

use App\Models\Agent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

it('returns 422 when login credentials are missing or malformed', function (array $payload, array $expectedFields) {
    $this->postJson('/api/auth/login', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($expectedFields);

    expect(PersonalAccessToken::query()->count())->toBe(0);
})->with([
    'empty payload' => [[], ['email', 'password']],
    'malformed email' => [['email' => 'not-an-email', 'password' => 'password'], ['email']],
    'missing password' => [['email' => 'test@example.com'], ['password']],
]);

it('issues a working bearer token for valid credentials and hides the password', function () {
    $user = User::factory()->create(['email' => 'test@example.com']);

    $response = $this->postJson('/api/auth/login', [
        'email' => 'test@example.com',
        'password' => 'password',
        'device_name' => 'phpunit',
    ]);

    $response->assertOk()
        ->assertJsonPath('token_type', 'bearer')
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('user.email', 'test@example.com')
        ->assertJsonMissingPath('user.password')
        ->assertJsonMissingPath('user.remember_token');

    $plainTextToken = $response->json('token');

    expect($plainTextToken)->toBeString()->not->toBeEmpty();
    expect($user->tokens()->count())->toBe(1);

    $tokenRecord = $user->tokens()->sole();
    expect($tokenRecord->name)->toBe('phpunit');
    expect($tokenRecord->token)->not->toBe($plainTextToken);

    Auth::forgetGuards();

    $this->withToken($plainTextToken)
        ->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('id', $user->id)
        ->assertJsonPath('email', 'test@example.com');
});

it('defaults the token name when device_name is not provided', function () {
    User::factory()->create(['email' => 'test@example.com']);

    $this->postJson('/api/auth/login', [
        'email' => 'test@example.com',
        'password' => 'password',
    ])->assertOk();

    expect(PersonalAccessToken::query()->sole()->name)->toBe('api');
});

it('rejects invalid credentials without issuing a token', function (string $email, string $password) {
    User::factory()->create(['email' => 'test@example.com']);

    $this->postJson('/api/auth/login', [
        'email' => $email,
        'password' => $password,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'email' => 'The provided credentials are incorrect.',
        ]);

    expect(PersonalAccessToken::query()->count())->toBe(0);
})->with([
    'wrong password' => ['test@example.com', 'wrong-password'],
    'unknown email' => ['unknown@example.com', 'password'],
]);

it('returns 401 on protected endpoints without a token', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized();
})->with([
    'me' => ['GET', '/api/auth/me'],
    'logout' => ['POST', '/api/auth/logout'],
    'deliveries store' => ['POST', '/api/deliveries'],
    'deliveries update' => ['PATCH', '/api/deliveries/00000000-0000-4000-8000-000000000000'],
]);

it('returns 401 on protected endpoints without a JSON accept header', function () {
    $this->get('/api/agents')->assertUnauthorized();
});

it('returns 401 on protected endpoints with an invalid or malformed bearer token', function (string $tokenHeader) {
    $this->withHeader('Authorization', $tokenHeader)
        ->getJson('/api/auth/me')
        ->assertUnauthorized();
})->with([
    'random bearer token' => ['Bearer definitely-not-a-valid-token'],
    'not bearer scheme' => ['Basic dXNlcjpwYXNz'],
]);

it('allows authenticated access to protected api resources with a valid bearer token', function () {
    $token = User::factory()->create()->createToken('api')->plainTextToken;

    $this->withToken($token)->postJson('/api/deliveries', [])->assertUnprocessable();
});

it('revokes only the current token on logout', function () {
    $user = User::factory()->create();
    $firstToken = $user->createToken('phone')->plainTextToken;
    $secondToken = $user->createToken('laptop')->plainTextToken;

    $this->withToken($firstToken)
        ->postJson('/api/auth/logout')
        ->assertOk()
        ->assertJson(['message' => 'Logged out.']);

    expect($user->tokens()->count())->toBe(1);

    // RequestGuard caches its user across simulated requests in one test process.
    Auth::forgetGuards();
    $this->withToken($firstToken)->getJson('/api/auth/me')->assertUnauthorized();

    Auth::forgetGuards();
    $this->withToken($secondToken)->getJson('/api/auth/me')->assertOk();
});

it('rate limits repeated login attempts with 429', function () {
    User::factory()->create(['email' => 'test@example.com']);

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson('/api/auth/login', [
            'email' => 'test@example.com',
            'password' => 'wrong-password',
        ])->assertUnprocessable();
    }

    $this->postJson('/api/auth/login', [
        'email' => 'test@example.com',
        'password' => 'password',
    ])->assertTooManyRequests();
});

it('returns a signed reverb auth token for a channel owned by the bearer token user', function () {
    $user = User::factory()->create();
    $agent = Agent::factory()->for($user)->create();

    $token = $user->createToken('api')->plainTextToken;
    $channelName = 'private-agents.'.$agent->id;
    $expectedSignature = 'test-reverb-key:'.hash_hmac('sha256', '1234.5678:'.$channelName, 'test-reverb-secret');

    $this->withToken($token)
        ->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => $channelName,
        ])
        ->assertOk()
        ->assertJson(['auth' => $expectedSignature]);
});

it('returns 401 on /api/broadcasting/auth without a bearer token', function () {
    $this->postJson('/api/broadcasting/auth', [
        'socket_id' => '1234.5678',
        'channel_name' => 'private-agents.some-id',
    ])->assertUnauthorized();
});

it('returns 403 when the bearer token user does not own the agent channel', function () {
    $user = User::factory()->create();
    $otherAgent = Agent::factory()->create();

    $token = $user->createToken('api')->plainTextToken;

    $this->withToken($token)
        ->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-agents.'.$otherAgent->id,
        ])
        ->assertForbidden();
});
