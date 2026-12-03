<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\EnsuresOwnership;
use App\Http\Controllers\Controller;
use App\Http\Requests\DiscoveredApiFilterRequest;
use App\Http\Requests\ReviewDiscoveredApiRequest;
use App\Http\Resources\DiscoveredApiResource;
use App\Models\ApiCategory;
use App\Models\ApiCategoryMapping;
use App\Models\DiscoveredApi;
use App\Models\Project;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DiscoveredApiController extends Controller
{
    use EnsuresOwnership;

    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(DiscoveredApiFilterRequest $request): JsonResponse
    {
        $data = $request->validated();
        $projectIds = Project::query()
            ->where('owner_id', $request->user()->id)
            ->pluck('id');

        $query = DiscoveredApi::query()
            ->whereIn('project_id', $projectIds)
            ->with([
                'categories',
                'project:id,name',
                'environment:id,name',
                'gatewayConnection:id,name,type',
            ]);

        foreach (['project_id', 'environment_id', 'gateway_connection_id', 'status'] as $filter) {
            if (! empty($data[$filter])) {
                $query->where($filter, $data[$filter]);
            }
        }

        if (! empty($data['search'])) {
            $search = $data['search'];
            $query->where(function ($builder) use ($search): void {
                $builder->where('path', 'like', '%'.$search.'%')
                    ->orWhere('name', 'like', '%'.$search.'%')
                    ->orWhere('service_name', 'like', '%'.$search.'%')
                    ->orWhere('external_route_id', 'like', '%'.$search.'%');
            });
        }

        $perPage = (int) ($data['per_page'] ?? 25);
        $apis = $query
            ->orderByDesc('last_discovered_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return DiscoveredApiResource::collection($apis)->response();
    }

    public function show(Request $request, DiscoveredApi $api): JsonResponse
    {
        $this->authorizeApiAccess($request, $api);
        $api->load([
            'categories',
            'project:id,name',
            'environment:id,name',
            'gatewayConnection:id,name,type',
        ]);

        return (new DiscoveredApiResource($api))->response();
    }

    public function review(ReviewDiscoveredApiRequest $request, DiscoveredApi $api): JsonResponse
    {
        $this->authorizeApiAccess($request, $api);

        $data = $request->validated();
        $before = [
            'exposure' => $api->exposure,
            'notes' => $api->notes,
            'categories' => $api->categories()->pluck('slug')->sort()->values()->all(),
        ];

        DB::transaction(function () use ($api, $data, $request): void {
            $updates = [];

            if (array_key_exists('exposure', $data)) {
                $updates['exposure'] = $data['exposure'];
            }

            if (array_key_exists('notes', $data)) {
                $updates['notes'] = $data['notes'];
            }

            if ($updates !== []) {
                $api->update($updates);
            }

            if (array_key_exists('category_slugs', $data)) {
                $api->categoryMappings()->delete();

                $categories = ApiCategory::query()
                    ->whereIn('slug', $data['category_slugs'])
                    ->get();

                foreach ($categories as $category) {
                    ApiCategoryMapping::create([
                        'discovered_api_id' => $api->id,
                        'api_category_id' => $category->id,
                        'confidence' => 100,
                        'reasoning' => 'Manually assigned through API review.',
                        'source' => 'manual',
                        'assigned_by' => $request->user()->id,
                    ]);
                }
            }
        });

        $api->refresh()->load([
            'categories',
            'project:id,name',
            'environment:id,name',
            'gatewayConnection:id,name,type',
        ]);

        $this->audit->record('discovered_api.reviewed', $api, $before, [
            'exposure' => $api->exposure,
            'notes' => $api->notes,
            'categories' => $api->categories->pluck('slug')->sort()->values()->all(),
        ]);

        return (new DiscoveredApiResource($api))->response();
    }
}
