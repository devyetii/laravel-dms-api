<?php

namespace App\Events;

use App\Models\Agent;
use App\Models\Delivery;
use BackedEnum;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class AgentAssigned implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        private Agent $agent,
        private Delivery $delivery
    ) {}

    public function broadcastOn(): Channel
    {
        return new PrivateChannel('agents.'.$this->agent->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $status = $this->delivery->status;

        if ($status instanceof BackedEnum) {
            $status = $status->value;
        }

        return [
            'delivery_id' => $this->delivery->id,
            'agent_id' => $this->agent->id,
            'status' => $status,
            'branch_id' => $this->delivery->branch_id,
            'customer_id' => $this->delivery->customer_id,
            'customer_address_id' => $this->delivery->customer_address_id,
            'assigned_at' => $this->delivery->assigned_at,
        ];
    }
}
