<?php

namespace App\Http\Controllers\API\Concerns;

use App\Models\DiscoveredApi;
use App\Models\Environment;
use App\Models\GatewayConnection;
use App\Models\Project;
use Illuminate\Http\Request;

trait EnsuresOwnership
{
    protected function authorizeProjectAccess(Request $request, Project $project): void
    {
        abort_unless(
            (int) $project->owner_id === (int) $request->user()->id,
            403,
            'You do not have access to this project.'
        );
    }

    protected function authorizeEnvironmentAccess(Request $request, Environment $environment): void
    {
        $environment->loadMissing('project');
        $this->authorizeProjectAccess($request, $environment->project);
    }

    protected function authorizeConnectionAccess(Request $request, GatewayConnection $connection): void
    {
        $connection->loadMissing('project');
        $this->authorizeProjectAccess($request, $connection->project);
    }

    protected function authorizeApiAccess(Request $request, DiscoveredApi $api): void
    {
        $api->loadMissing('project');
        $this->authorizeProjectAccess($request, $api->project);
    }
}
