<?php

use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\CoverageController;
use App\Http\Controllers\API\DashboardController;
use App\Http\Controllers\API\DiscoveredApiController;
use App\Http\Controllers\API\EnvironmentController;
use App\Http\Controllers\API\GatewayCapabilityController;
use App\Http\Controllers\API\GatewayConnectionController;
use App\Http\Controllers\API\HealthController;
use App\Http\Controllers\API\InternalWorkerResultController;
use App\Http\Controllers\API\ProjectController;
use App\Http\Controllers\API\AssessmentRunController;
use App\Http\Controllers\API\AssessmentCredentialController;
use App\Http\Controllers\API\SecurityFindingController;
use App\Http\Controllers\API\ProjectReportController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [HealthController::class, 'show']);

Route::middleware('internal.worker')
    ->post('/internal/worker/results', [InternalWorkerResultController::class, 'store']);

Route::prefix('auth')->group(function (): void {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
    });
});

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/gateway-capabilities', [GatewayCapabilityController::class, 'index']);

    Route::apiResource('projects', ProjectController::class);

    Route::get('/projects/{project}/environments', [EnvironmentController::class, 'index']);
    Route::post('/projects/{project}/environments', [EnvironmentController::class, 'store']);

    Route::apiResource('environments', EnvironmentController::class)
        ->only(['show', 'update', 'destroy']);

    Route::apiResource('gateway-connections', GatewayConnectionController::class)
        ->parameters(['gateway-connections' => 'connection']);

    Route::post('/gateway-connections/{connection}/test', [GatewayConnectionController::class, 'test']);
    Route::post('/gateway-connections/{connection}/sync', [GatewayConnectionController::class, 'sync']);
    Route::get('/gateway-connections/{connection}/sync-runs', [GatewayConnectionController::class, 'syncRuns']);

    Route::apiResource('discovered-apis', DiscoveredApiController::class)
        ->only(['index', 'show'])
        ->parameters(['discovered-apis' => 'api']);

    Route::post('/discovered-apis/{api}/review', [DiscoveredApiController::class, 'review']);

    Route::get('/dashboard/summary', [DashboardController::class, 'summary']);

    Route::apiResource('assessment-runs', AssessmentRunController::class)
        ->only(['index', 'store', 'show'])
        ->parameters(['assessment-runs' => 'assessmentRun']);
    Route::post('/assessment-runs/{assessmentRun}/start', [AssessmentRunController::class, 'start']);
    Route::post('/assessment-runs/{assessmentRun}/cancel', [AssessmentRunController::class, 'cancel']);
    Route::post('/assessment-runs/{assessmentRun}/retry', [AssessmentRunController::class, 'retry']);

    Route::get('/assessment-credentials', [AssessmentCredentialController::class, 'index']);
    Route::post('/assessment-credentials', [AssessmentCredentialController::class, 'store']);
    Route::delete('/assessment-credentials/{credential}', [AssessmentCredentialController::class, 'destroy']);

    Route::get('/findings', [SecurityFindingController::class, 'index']);
    Route::patch('/findings/{finding}/status', [SecurityFindingController::class, 'updateStatus']);

    Route::post('/projects/{project}/reports', [ProjectReportController::class, 'generate']);
    Route::get('/projects/{project}/coverage', [CoverageController::class, 'show']);
    Route::get('/reports/{report}/download', [ProjectReportController::class, 'download']);
});
