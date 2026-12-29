<?php

namespace App\Services;

use App\DTOs\DeliveryDTO;
use App\Enums\DeliveryStatus;
use App\Models\Agent;
use App\Models\Delivery;
use App\Support\LocksForUpdate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DeliveryService
{
    use LocksForUpdate;

    public function createDelivery(DeliveryDTO $dto): Delivery
    {
        $delivery = new Delivery;
        $delivery->id = (string) Str::orderedUuid();
        $delivery->branch_id = $dto->branch_id;
        $delivery->customer_id = $dto->customer_id;
        $delivery->customer_address_id = $dto->customer_address_id;
        $delivery->status = DeliveryStatus::New->value;
        $delivery->save();

        return $delivery->refresh();
    }

    public function updateDelivery(Delivery $delivery, DeliveryDTO $dto): Delivery
    {
        $this->lockAndApply($delivery, function (Delivery $delivery) use ($dto) {
            $delivery->refresh();

            if (! $this->canApplyChangeOnDelivery($delivery)) {
                throw ValidationException::withMessages([
                    'status' => ['Only deliveries with status New can be updated.'],
                ]);
            }

            $delivery->update($dto->toArray());
        });

        return $delivery->refresh();
    }

    public function handleAssigned(Delivery $delivery, Agent $agent): void
    {
        $this->lockAndApply($delivery, function (Delivery $delivery) use ($agent) {
            $delivery->refresh();
            $delivery->assigned_at = now();
            $delivery->status = DeliveryStatus::Assigned->value;
            $delivery->agent_id = $agent->id;
            $delivery->save();
        });
    }

    public function handleDelivered(Delivery $delivery): void
    {
        $this->lockAndApply($delivery, function (Delivery $delivery) {
            $delivery->refresh();

            if (! $this->hasStatus($delivery, DeliveryStatus::PickedUp)) {
                throw ValidationException::withMessages([
                    'status' => ['Only deliveries with status PickedUp can be delivered.'],
                ]);
            }

            $delivery->status = DeliveryStatus::Delivered->value;
            $delivery->delivered_at = now();
            $delivery->save();
        });
    }

    public function handlePickedUp(Delivery $delivery): void
    {
        $this->lockAndApply($delivery, function (Delivery $delivery) {
            $delivery->refresh();

            if (! $this->hasStatus($delivery, DeliveryStatus::Assigned)) {
                throw ValidationException::withMessages([
                    'status' => ['Only deliveries with status Assigned can be picked up.'],
                ]);
            }

            $delivery->status = DeliveryStatus::PickedUp->value;
            $delivery->picked_up_at = now();
            $delivery->save();
        });
    }

    private function canApplyChangeOnDelivery(Delivery $delivery): bool
    {
        return $this->hasStatus($delivery, DeliveryStatus::New);
    }

    private function hasStatus(Delivery $delivery, DeliveryStatus $expected): bool
    {
        $status = $delivery->status instanceof DeliveryStatus
            ? $delivery->status
            : DeliveryStatus::tryFrom((string) $delivery->status);

        return $status === $expected;
    }

    private function lockKey(Delivery $delivery): string
    {
        return 'deliveries:locks:'.$delivery->id;
    }
}
