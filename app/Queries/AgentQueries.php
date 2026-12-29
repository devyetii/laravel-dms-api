<?php

namespace App\Queries;

use App\Models\Agent;
use App\Models\Delivery;
use Illuminate\Database\Eloquent\Collection;

class AgentQueries
{
    public function findAgentForDelivery(Delivery $delivery): ?Agent
    {
        $branch = $delivery->branch;

        return Agent::available()->nearestTo($branch->lat, $branch->lon)->first();
    }

    public function countAvailableAgents(): int
    {
        return Agent::available()->count();
    }

    /**
     * Retrieve agents matching the given filter, sort, and pagination parameters.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, Agent>
     */
    public function filterAgents(array $filters): Collection
    {
        $query = Agent::query();

        if (isset($filters['name'])) {
            $query->where('name', 'ilike', '%'.$filters['name'].'%');
        }

        if (isset($filters['phone'])) {
            $query->where('phone', 'like', '%'.$filters['phone'].'%');
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if ($this->hasBoundingBox($filters)) {
            $query->inBounds(
                (float) $filters['south'],
                (float) $filters['west'],
                (float) $filters['north'],
                (float) $filters['east'],
            );
        }

        if ($this->hasPointAndRadius($filters)) {
            $query->withinMeters(
                (float) $filters['lat'],
                (float) $filters['long'],
                (int) $filters['radius'],
            );
        }

        $sortColumn = match ($filters['sort'] ?? null) {
            'last_location_updated' => 'location_last_updated_at',
            'name' => 'name',
            default => null,
        };

        if ($sortColumn !== null) {
            $direction = $filters['direction'] ?? ($sortColumn === 'location_last_updated_at' ? 'desc' : 'asc');
            $query->orderBy($sortColumn, $direction);
        }

        return $query
            ->orderBy('id')
            ->offset((int) ($filters['offset'] ?? 0))
            ->limit((int) ($filters['limit'] ?? 15))
            ->get();
    }

    /**
     * Determine whether all bounding box filters are present.
     *
     * @param  array<string, mixed>  $filters
     */
    private function hasBoundingBox(array $filters): bool
    {
        return isset($filters['west'], $filters['north'], $filters['east'], $filters['south']);
    }

    /**
     * Determine whether all point and radius filters are present.
     *
     * @param  array<string, mixed>  $filters
     */
    private function hasPointAndRadius(array $filters): bool
    {
        return isset($filters['lat'], $filters['long'], $filters['radius']);
    }
}
