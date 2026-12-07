<?php

namespace App\Services\Contaduria;

use App\Models\User;
use App\Services\Dte\DteCounterService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DteCounterForm
{
    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function normalize(array $data): array
    {
        $next = $data['next'] ?? null;
        if (is_string($next) && preg_match('/^[0-9]{1,15}$/D', trim($next)) === 1) {
            $data['next'] = ltrim(trim($next), '0') ?: '0';
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    public static function apply(DteCounterService $counters, User $user, string $type, array $data): void
    {
        try {
            $counters->update($type, (int) $data['next'], (int) $data['expected']);
        } catch (QueryException $error) {
            report($error);
            throw ValidationException::withMessages(['next' => 'No se pudo modificar el contador. Revisa la conexión y los permisos de la secuencia PostgreSQL.']);
        }
        Log::info('Contador DTE actualizado.', ['user_id' => $user->getAuthIdentifier(), 'environment' => $data['environment'], 'type' => $type, 'previous_next' => $data['expected'], 'next' => $data['next']]);
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'environment' => ['required', 'string', Rule::in([config('services.factec.environment')])],
            'expected' => ['required', 'integer', 'min:1', 'max:1000000000000000'],
            'next' => ['required', 'integer', 'min:1', 'max:999999999999999'],
            'confirmed' => ['accepted'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'environment.required' => 'No se recibió el ambiente del contador. Recarga la página.',
            'environment.string' => 'El ambiente del contador no es válido.',
            'environment.in' => 'El ambiente cambió. Recarga la página antes de modificar el contador.',
            'expected.required' => 'No se recibió el valor actual. Recarga la página.',
            'expected.integer' => 'El valor actual del contador no es válido.',
            'expected.min' => 'El valor actual del contador no es válido.',
            'expected.max' => 'El valor actual del contador está fuera de rango.',
            'next.required' => 'Indica el siguiente correlativo que se utilizará.',
            'next.integer' => 'El correlativo debe contener únicamente números enteros.',
            'next.min' => 'El correlativo debe ser mayor que cero.',
            'next.max' => 'El correlativo admite como máximo 15 dígitos.',
            'confirmed.accepted' => 'Confirma el cambio del contador antes de guardar.',
        ];
    }
}
