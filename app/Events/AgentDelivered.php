<?php

namespace App\Events;

use App\Models\Delivery;
use Illuminate\Foundation\Events\Dispatchable;

class AgentDelivered
{
    use Dispatchable;

    public function __construct(public readonly Delivery $delivery) {}
}
