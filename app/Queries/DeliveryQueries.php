<?php

namespace App\Queries;

use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use Illuminate\Database\Eloquent\Collection;

class DeliveryQueries
{
    /**
     * Retrieves all new deliveries ordered by their creation time.
     *
     * @return Collection<int, Delivery>
     */
    public function listNewDeliveriesInOrder(): Collection
    {
        return Delivery::query()->where('status', DeliveryStatus::New)->orderBy('created_at')->get();
    }

    /**
     * Retrieve deliveries matching the given filter, sort, and pagination parameters.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, Delivery>
     */
    public function filterDeliveries(array $filters): Collection
    {
        $query = Delivery::query();

        if (isset($filters['branch'])) {
            $query->where('branch_id', $filters['branch']);
        }

        if (isset($filters['agent'])) {
            $query->where('agent_id', $filters['agent']);
        }

        if (isset($filters['customer'])) {
            $query->where('customer_id', $filters['customer']);
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query
            ->orderBy('created_at', $filters['direction'] ?? 'desc')
            ->orderBy('id')
            ->offset((int) ($filters['offset'] ?? 0))
            ->limit((int) ($filters['limit'] ?? 15))
            ->get();
    }
}
