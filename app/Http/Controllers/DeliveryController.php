<?php

namespace App\Http\Controllers;

use App\DTOs\DeliveryDTO;
use App\Http\Requests\IndexDeliveryRequest;
use App\Http\Requests\StoreDeliveryRequest;
use App\Http\Requests\UpdateDeliveryRequest;
use App\Http\Resources\DeliveryResource;
use App\Models\Delivery;
use App\Queries\DeliveryQueries;
use App\Services\DeliveryService;
use Illuminate\Http\JsonResponse;

class DeliveryController extends Controller
{
    public function __construct(
        private readonly DeliveryService $deliveryService,
        private readonly DeliveryQueries $deliveryQueries,
    ) {}

    /**
     * Display a filtered and paginated listing of deliveries.
     */
    public function index(IndexDeliveryRequest $request): JsonResponse
    {
        return response()->json(
            $this->deliveryQueries->filterDeliveries($request->validated()),
        );
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreDeliveryRequest $request): DeliveryResource
    {
        $delivery = $this->deliveryService->createDelivery(
            DeliveryDTO::fromArray($request->validated()),
        );

        return new DeliveryResource($delivery);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateDeliveryRequest $request, Delivery $delivery): DeliveryResource
    {
        $delivery = $this->deliveryService->updateDelivery(
            $delivery,
            DeliveryDTO::fromArray($request->validated()),
        );

        return new DeliveryResource($delivery);
    }
}
