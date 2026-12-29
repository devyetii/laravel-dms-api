<?php

namespace App\Jobs;

use App\Enums\AgentMessageType;
use App\Models\Agent;
use App\Services\AgentService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class ProcessAgentMessageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $agentId,
        public readonly AgentMessageType $type,
        public readonly array $payload,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(AgentService $agentService): void
    {
        $agent = Agent::find($this->agentId);

        if (! $agent) {
            Log::warning('Ignoring agent message for an unknown agent.', [
                'agent_id' => $this->agentId,
                'type' => $this->type->value,
            ]);

            return;
        }

        switch ($this->type) {
            case AgentMessageType::LocationUpdate:
                $agentService->handleAgentLocationUpdate($agent, $this->payload);
                break;
            case AgentMessageType::PickedUp:
                $agentService->handleAgentPickedUp($agent, $this->payload);
                break;
            case AgentMessageType::Delivered:
                $agentService->handleAgentDelivered($agent, $this->payload);
                break;
            case AgentMessageType::ClockIn:
                $agentService->handleAgentClockIn($agent);
                break;
            case AgentMessageType::ClockOut:
                $agentService->handleAgentClockOut($agent);
                break;
        }
    }
}
