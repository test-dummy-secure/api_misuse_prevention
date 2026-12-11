<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\EnsuresOwnership;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\Analysis\CoverageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CoverageController extends Controller
{
    use EnsuresOwnership;

    public function __construct(private readonly CoverageService $coverage)
    {
    }

    /**
     * Read-only coverage and explainable risk ledger for a project.
     *
     * This endpoint never triggers a scan; it only summarizes records that
     * discovery and assessment already produced.
     */
    public function show(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProjectAccess($request, $project);

        return response()->json($this->coverage->forProject($project));
    }
}
