<?php

namespace App\Services;

use App\Enums\AgentStatus;
use App\Enums\DeliveryStatus;
use App\Events\AgentAssigned;
use App\Events\AgentDelivered;
use App\Events\AgentPickedUp;
use App\Models\Agent;
use App\Models\Delivery;
use App\Support\LocksForUpdate;
use Error;

final class AgentService
{
    use LocksForUpdate;

    public function handleAgentClockIn(Agent $agent): void
    {
        $this->lockAndApply($agent, function (Agent $agent) {
            $agent->status = AgentStatus::Available;
            $agent->save();
        });
    }

    public function handleAgentClockOut(Agent $agent): void
    {
        $this->lockAndApply($agent, function (Agent $agent) {
            $agent->status = AgentStatus::ClockedOut;
            $agent->save();
        });
    }

    public function handleAgentLocationUpdate(Agent $agent, array $payload): void
    {
        $validCoordinates = isset($payload['lat'], $payload['lon'])
            && is_numeric($payload['lat'])
            && is_numeric($payload['lon']);

        if (! $validCoordinates) {
            throw new Error('invalid agent message payload for location update event.');
        }

        $lat = (float) $payload['lat'];
        $lon = (float) $payload['lon'];

        if (! is_finite($lat) || ! is_finite($lon) || $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
            throw new Error('invalid agent message payload for location update event.');
        }

        $this->lockAndApply($agent, function (Agent $agent) use ($lat, $lon) {
            $agent->lat = $lat;
            $agent->lon = $lon;
            $agent->location_last_updated_at = now();
            $agent->save();
        });
    }

    public function handleAgentPickedUp(Agent $agent, array $payload): void
    {
        $delivery = Delivery::find($payload['delivery_id'] ?? null);
        if (! $delivery) {
            throw new Error('invalid agent message payload for picked up event.');
        }

        if ($delivery->agent_id !== $agent->id) {
            throw new Error('delivery is not assigned to this agent.');
        }

        if ($delivery->status !== DeliveryStatus::Assigned->value) {
            throw new Error('delivery must be assigned before it can be picked up.');
        }

        AgentPickedUp::dispatch($delivery);
    }

    public function handleAgentDelivered(Agent $agent, array $payload): void
    {
        $delivery = Delivery::find($payload['delivery_id'] ?? null);
        if (! $delivery) {
            throw new Error('invalid agent message payload for delivered event.');
        }

        if ($delivery->agent_id !== $agent->id) {
            throw new Error('delivery is not assigned to this agent.');
        }

        if ($delivery->status !== DeliveryStatus::PickedUp->value) {
            throw new Error('delivery must be picked up before it can be delivered.');
        }

        AgentDelivered::dispatch($delivery);

        $this->lockAndApply($agent, function (Agent $agent) {
            if ($agent->fresh()->status === AgentStatus::Busy) {
                $agent->status = AgentStatus::Available;
                $agent->save();
            }
        });
    }

    public function assignAgentForDelivery(Agent $agent, Delivery $delivery): void
    {
        $this->lockAndApply($agent, function (Agent $agent) {
            $agent->status = AgentStatus::Busy;
            $agent->save();
        });

        AgentAssigned::dispatch($agent, $delivery);
    }

    private function lockKey(Agent $agent): string
    {
        return 'agents:lock:'.$agent->id;
    }
}
