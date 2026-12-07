<?php

namespace App\Services\Contaduria;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PackageForm
{
    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        $prefix = DB::getDefaultConnection().'.public.';

        return [
            'code' => ['required', 'string', 'max:100', Rule::unique($prefix.'paquetes_productos', 'codigo_paquete')],
            'name' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*' => ['required', 'array:productId,quantity'],
            'items.*.productId' => ['required', 'integer', 'min:1', 'distinct', Rule::exists($prefix.'productos', 'id_producto')],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999.99', 'decimal:0,2'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'string' => 'El campo :attribute debe ser texto.',
            'max' => 'El campo :attribute supera el máximo permitido (:max).',
            'array' => 'Revisa el listado de productos del paquete.',
            'integer' => 'Selecciona un producto válido.',
            'numeric' => 'La cantidad debe ser numérica.',
            'gt' => 'La cantidad debe ser mayor que cero.',
            'decimal' => 'La cantidad admite como máximo dos decimales.',
            'distinct' => 'No repitas un producto; ajusta su cantidad en una sola fila.',
            'exists' => 'El producto seleccionado ya no está disponible.',
            'code.unique' => 'Ya existe un paquete con ese código.',
        ];
    }

    /** @return array<string, string> */
    public static function attributes(): array
    {
        return ['code' => 'código', 'name' => 'nombre', 'items' => 'productos', 'items.*.productId' => 'producto', 'items.*.quantity' => 'cantidad'];
    }
}
