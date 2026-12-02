<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class LogTuitionLookup
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $context = [
            'reference' => (string) Str::uuid(),
            'route' => $request->route()?->getName(),
            'user_id' => $request->user()?->getAuthIdentifier(),
            'student_id' => $request->route('student'),
            'search' => $request->query('q'),
            'requested_year' => $request->query('year'),
            'responsible' => $request->query('responsable'),
            'issued_date' => $request->query('date'),
            'database' => config('database.connections.plataforma.database'),
        ];
        $this->write('info', 'TUITION_LOOKUP_REQUEST', $context);

        try {
            $response = $next($request);
            $payload = $response instanceof JsonResponse ? $response->getData(true) : [];
            $details = [
                'status' => $response->getStatusCode(),
                'returned_year' => $payload['schoolYear'] ?? $payload['student']['schoolYear'] ?? null,
                'academic_year' => $payload['student']['academicYear'] ?? null,
                'total' => $payload['total'] ?? null,
                'students' => array_map(fn (array $student): array => [
                    'id' => $student['id'] ?? null, 'year' => $student['schoolYear'] ?? null,
                    'academic_year' => $student['academicYear'] ?? null,
                ], $payload['data'] ?? []),
                'fees' => array_map(fn (array $fee): array => array_intersect_key($fee, array_flip([
                    'balanceId', 'schoolYear', 'month', 'fundingType', 'quota', 'paid', 'remaining', 'deferred', 'canSelect', 'configurationError',
                ])), $payload['fees'] ?? []),
                'invalid_fields' => array_keys($payload['errors'] ?? []),
            ];
            $this->write($response->isSuccessful() ? 'info' : 'warning', 'TUITION_LOOKUP_RESPONSE', [...$context, ...$details]);
            $response->headers->set('X-Tuition-Lookup-Reference', $context['reference']);

            return $response;
        } catch (Throwable $error) {
            $this->write('error', 'TUITION_LOOKUP_ERROR', [...$context, 'exception' => $error::class]);

            throw $error;
        }
    }

    /** @param array<string, mixed> $context */
    private function write(string $level, string $message, array $context): void
    {
        try {
            Log::channel('tuition')->log($level, $message, $context);
        } catch (Throwable $error) {
            error_log('TUITION_LOOKUP_LOG_FAILED: '.$error::class);
        }
    }
}
