<?php

namespace App\Http\Controllers;

use App\Http\Requests\IndexAgentRequest;
use App\Queries\AgentQueries;
use Illuminate\Http\JsonResponse;

class AgentController extends Controller
{
    public function __construct(private readonly AgentQueries $agentQueries) {}

    /**
     * Display a filtered and paginated listing of agents.
     */
    public function index(IndexAgentRequest $request): JsonResponse
    {
        return response()->json(
            $this->agentQueries->filterAgents($request->validated()),
        );
    }
}
