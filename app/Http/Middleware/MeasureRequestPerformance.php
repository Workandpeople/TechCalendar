<?php

namespace App\Http\Middleware;

use App\Services\PlanningCounterPerformance;
use App\Services\RequestPerformanceCapture;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MeasureRequestPerformance
{
    private const ATTRIBUTE = 'crm.performance.measurement';

    public function __construct(private readonly RequestPerformanceCapture $capture) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $id = $this->capture->activeId();
        } catch (Throwable) {
            $id = null;
        }
        if ($id === null) {
            return $next($request);
        }

        $started = hrtime(true);
        $sqlBefore = PlanningCounterPerformance::sqlTime();
        $request->attributes->set(PlanningCounterPerformance::ATTRIBUTE, new PlanningCounterPerformance);
        try {
            return $next($request);
        } finally {
            $request->attributes->set(self::ATTRIBUTE, [$id, $started, $this->elapsed($started), $sqlBefore]);
        }
    }

    public function terminate(Request $request, Response $response): void
    {
        $measurement = $request->attributes->get(self::ATTRIBUTE);
        $name = $request->route()?->getName();
        if ($measurement === null || ! is_string($name) || ! preg_match('/\A[a-zA-Z0-9._-]{1,190}\z/', $name)
            || str_starts_with($name, 'admin.performance.')) {
            return;
        }

        [$id, $started, $prepared, $sqlBefore] = $measurement;
        try {
            $this->capture->record($id, [
                'route' => $name,
                'method' => $request->method(),
                'type' => $this->type($response),
                'status' => $response->getStatusCode(),
                'prepare_ms' => $prepared,
                'total_ms' => $this->elapsed($started),
                'sql_ms' => (int) round(max(0, PlanningCounterPerformance::sqlTime() - $sqlBefore)),
                ...($request->attributes->get(PlanningCounterPerformance::ATTRIBUTE)?->fields() ?? []),
            ]);
        } catch (Throwable) {
            // A full or unavailable capture must never interfere with a business request.
        }
    }

    private function type(Response $response): string
    {
        $contentType = $response->headers->get('Content-Type', '');

        return match (true) {
            $response instanceof BinaryFileResponse, $response instanceof StreamedResponse => 'Flux',
            str_contains($contentType, 'json') => 'JSON',
            str_contains($contentType, 'text/html') => 'HTML',
            default => 'Autre',
        };
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1e6);
    }
}
