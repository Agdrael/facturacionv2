<?php

namespace App\Http\Controllers\Libreria;

use App\Http\Controllers\Controller;
use App\Services\Libreria\TuitionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentController extends Controller
{
    public function index(Request $request, TuitionService $tuition): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'year' => ['nullable', 'integer', 'between:2000,2100'],
        ]);

        return response()->json($tuition->students(trim($validated['q'] ?? ''), (int) ($validated['page'] ?? 1), isset($validated['year']) ? (int) $validated['year'] : null))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function show(Request $request, string $student, TuitionService $tuition): JsonResponse
    {
        $validated = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']]);

        return response()->json($tuition->details($student, isset($validated['year']) ? (int) $validated['year'] : null))
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
