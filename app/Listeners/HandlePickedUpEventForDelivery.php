<?php

namespace App\Listeners;

use App\Events\AgentPickedUp;
use App\Services\DeliveryService;

class HandlePickedUpEventForDelivery
{
    public function __construct(private DeliveryService $deliveryService) {}

    public function handle(AgentPickedUp $event): void
    {
        $this->deliveryService->handlePickedUp($event->delivery);
    }
}
