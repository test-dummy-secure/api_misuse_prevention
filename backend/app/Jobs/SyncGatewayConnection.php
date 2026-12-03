<?php

namespace App\Jobs;

use App\Models\DiscoverySyncRun;
use App\Services\Discovery\DiscoveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncGatewayConnection implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public readonly int $syncRunId)
    {
    }

    public function handle(DiscoveryService $service): void
    {
        $run = DiscoverySyncRun::find($this->syncRunId);

        if (! $run) {
            return;
        }

        $service->executeSync($run);
    }
}
