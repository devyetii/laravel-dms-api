<?php

namespace App\Jobs;

use App\Queries\AgentQueries;
use App\Queries\DeliveryQueries;
use App\Services\AgentService;
use App\Services\DeliveryService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class AutoDispatchDeliveriesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 60;

    /**
     * Create a new job instance.
     */
    public function __construct(
        private DeliveryQueries $deliveryQueries,
        private AgentQueries $agentQueries,
        private DeliveryService $deliveryService,
        private AgentService $agentService,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $newDeliveries = $this->deliveryQueries->listNewDeliveriesInOrder();
        $availableAgentsCount = $this->agentQueries->countAvailableAgents();

        if ($newDeliveries->count() === 0 || $availableAgentsCount === 0) {
            return;
        }

        foreach ($newDeliveries->all() as $delivery) {
            $nearestAgent = $this->agentQueries->findAgentForDelivery($delivery);
            if (! $nearestAgent) {
                continue;
            }

            DB::transaction(function () use ($nearestAgent, $delivery) {
                $this->agentService->assignAgentForDelivery($nearestAgent, $delivery);
                $this->deliveryService->handleAssigned($delivery, $nearestAgent);
            });
        }
    }
}
