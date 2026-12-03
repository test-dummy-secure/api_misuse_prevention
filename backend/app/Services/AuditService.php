<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class AuditService
{
    public function __construct(private readonly RedactionService $redaction)
    {
    }

    public function record(
        string $action,
        ?Model $auditable = null,
        array $before = [],
        array $after = [],
        ?int $userId = null,
        ?string $ip = null,
        ?string $userAgent = null,
    ): ?AuditLog {
        try {
            $request = app()->bound('request') ? request() : null;

            return AuditLog::create([
                'user_id' => $userId ?? Auth::id(),
                'auditable_type' => $auditable ? $auditable::class : null,
                'auditable_id' => $auditable?->getKey(),
                'action' => $action,
                'before' => $before === [] ? null : $this->redaction->redact($before),
                'after' => $after === [] ? null : $this->redaction->redact($after),
                'ip' => $ip ?? $request?->ip(),
                'user_agent' => $userAgent ?? ($request ? substr((string) $request->userAgent(), 0, 512) : null),
                'created_at' => now(),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Audit log write failed.', [
                'action' => $action,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}
