<?php

use App\Enums\DeliveryStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Queries\DeliveryQueries;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function makeDeliveryForDeliveryQueriesTest(DeliveryStatus $status, string $createdAt): Delivery
{
    $customer = Customer::factory()->create();

    return Delivery::create([
        'id' => (string) Str::uuid(),
        'customer_id' => $customer->id,
        'customer_address_id' => CustomerAddress::factory()->for($customer)->create()->id,
        'branch_id' => Branch::factory()->create()->id,
        'status' => $status->value,
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);
}

it('returns only new deliveries ordered by creation time', function () {
    $oldNew = makeDeliveryForDeliveryQueriesTest(DeliveryStatus::New, '2026-01-01 08:00:00');
    makeDeliveryForDeliveryQueriesTest(DeliveryStatus::Assigned, '2026-01-01 07:00:00');
    $newNew = makeDeliveryForDeliveryQueriesTest(DeliveryStatus::New, '2026-01-01 10:00:00');
    makeDeliveryForDeliveryQueriesTest(DeliveryStatus::PickedUp, '2026-01-01 09:00:00');
    makeDeliveryForDeliveryQueriesTest(DeliveryStatus::Delivered, '2026-01-01 06:00:00');

    $deliveries = app(DeliveryQueries::class)->listNewDeliveriesInOrder();

    expect($deliveries)->toBeInstanceOf(Collection::class)
        ->and($deliveries->pluck('id')->all())->toBe([$oldNew->id, $newNew->id])
        ->and($deliveries->pluck('status')->unique()->all())->toBe([DeliveryStatus::New->value]);
});

it('returns an empty collection when no deliveries are new', function () {
    makeDeliveryForDeliveryQueriesTest(DeliveryStatus::Assigned, '2026-01-01 08:00:00');
    makeDeliveryForDeliveryQueriesTest(DeliveryStatus::PickedUp, '2026-01-01 09:00:00');
    makeDeliveryForDeliveryQueriesTest(DeliveryStatus::Delivered, '2026-01-01 10:00:00');

    $deliveries = app(DeliveryQueries::class)->listNewDeliveriesInOrder();

    expect($deliveries)->toBeInstanceOf(Collection::class)
        ->and($deliveries)->toBeEmpty();
});
