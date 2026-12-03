<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\WorkerResultsRequest;
use App\Services\Assessment\WorkerResultIngestor;
use Illuminate\Http\JsonResponse;

class InternalWorkerResultController extends Controller
{
    public function __construct(private readonly WorkerResultIngestor $ingestor)
    {
    }

    public function store(WorkerResultsRequest $request): JsonResponse
    {
        $result = $this->ingestor->ingest($request->validated());

        return response()->json([
            'ok' => true,
            'assessment_result_id' => $result['assessment_result_id'],
            'finding_id' => $result['finding_id'],
        ]);
    }
}
