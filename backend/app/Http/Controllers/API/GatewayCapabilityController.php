<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Gateway\GatewayAdapterRegistry;
use Illuminate\Http\JsonResponse;

class GatewayCapabilityController extends Controller
{
    public function __construct(private readonly GatewayAdapterRegistry $registry)
    {
    }

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => $this->registry->catalog(),
        ]);
    }
}
