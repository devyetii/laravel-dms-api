<?php

namespace App\Listeners;

use App\Events\AgentDelivered;
use App\Services\DeliveryService;

class HandleDeliveredEventForDelivery
{
    public function __construct(private DeliveryService $deliveryService) {}

    public function handle(AgentDelivered $event): void
    {
        $this->deliveryService->handleDelivered($event->delivery);
    }
}
