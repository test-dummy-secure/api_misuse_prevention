<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureInternalWorkerToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.worker.token', '');
        $provided = (string) $request->header('X-INTERNAL-TOKEN', '');

        if ($expected === '' || $provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json([
                'message' => 'Unauthorized worker request.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        return $next($request);
    }
}
