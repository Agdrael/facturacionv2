<?php

namespace App\Services\Contaduria;

use App\Services\GeographyService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator as Validation;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class CatalogForm
{
    public function __construct(private GeographyService $geography) {}

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function validate(CatalogDefinition $definition, array $data, ?Model $record = null): array
    {
        $data = array_intersect_key($data, $definition->fields);
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = trim($value) === '' ? null : trim($value);
            }
        }
        $validator = Validation::make($data, $definition->rules($record), self::messages(),
            array_map(fn (array $field): string => $field['label'], $definition->fields));
        $validator->after(fn (Validator $validator) => $this->checkGeography($definition, $data, $validator));

        return $validator->validate();
    }

    /** @param array<string, mixed> $data */
    public function checkGeography(CatalogDefinition $definition, array $data, Validator $validator): void
    {
        $fields = [];
        foreach ($definition->fields as $column => $field) {
            if (in_array($field['lookup'] ?? '', ['departments', 'districts', 'municipalities'], true)) {
                $fields[$field['lookup']] = $column;
            }
        }
        if (! isset($fields['departments'], $fields['districts'], $fields['municipalities']) || $validator->errors()->hasAny(array_values($fields))) {
            return;
        }
        $department = (string) ($data[$fields['departments']] ?? '');
        $district = (string) ($data[$fields['districts']] ?? '');
        $municipality = (string) ($data[$fields['municipalities']] ?? '');
        if ($department === '' && $district === '' && $municipality === '') {
            return;
        }
        if ($department === '' || $district === '' || $municipality === '' || ! $this->geography->isValidSelection($department, $district, $municipality)) {
            $validator->errors()->add($fields['districts'], 'Selecciona un departamento y un distrito válidos; el municipio debe corresponder al distrito.');
        }
    }

    /** @return array<string, string> */
    public function values(CatalogDefinition $definition, ?Model $record = null): array
    {
        $values = [];
        foreach ($definition->fields as $column => $field) {
            $value = $record?->getAttribute($column);
            if ($value instanceof \BackedEnum) {
                $value = $value->value;
            }
            $values[$column] = $value === null ? '' : (is_bool($value) ? ($value ? '1' : '0') : (string) $value);
        }
        if ($record === null && $definition->slug === 'productos') {
            $values['iva2'] = 'A';
        }

        return $values;
    }

    public static function databaseError(QueryException $exception): never
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['catalog' => 'Ya existe un registro con uno de los valores introducidos.']);
        }
        if ($exception->getCode() === '23503' || str_contains($exception->getMessage(), 'FOREIGN KEY constraint failed')) {
            throw ValidationException::withMessages(['catalog' => 'El registro tiene movimientos o referencias relacionadas y no se puede eliminar o modificar.']);
        }
        throw $exception;
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'string' => 'El campo :attribute debe ser texto.',
            'boolean' => 'Selecciona Sí o No para :attribute.',
            'email' => 'Introduce un correo electrónico válido.',
            'max' => 'El campo :attribute supera el máximo permitido (:max).',
            'min' => 'El campo :attribute no puede ser menor que :min.',
            'integer' => 'El campo :attribute debe ser un número entero.',
            'numeric' => 'El campo :attribute debe ser numérico.',
            'regex' => 'El campo :attribute tiene un formato o una precisión no permitidos.',
            'in' => 'Selecciona una opción válida para :attribute.',
            'exists' => 'La referencia seleccionada para :attribute no existe.',
            'unique' => 'Ya existe un registro con ese valor de :attribute.',
        ];
    }
}
