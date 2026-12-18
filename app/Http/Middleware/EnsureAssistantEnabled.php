<?php

namespace App\Http\Middleware;

use App\Agent\Health;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// The kill switch of the AI assistant: off by configuration = 404 (the feature does not exist), unsound database perimeter = 503 (fail closed).
class EnsureAssistantEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('agent.enabled')) {
            abort(404);
        }
        if (! Health::ok()) {
            return response()->json(['error' => 'assistant_unavailable'], 503);
        }

        return $next($request);
    }
}
