<?php

namespace App\Http\Requests\Reports;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DownloadInventoryReportRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('contaduria.productos.ver') ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'property' => ['required', Rule::in(['propio', 'consignado'])],
            'format' => ['required', Rule::in(['csv', 'pdf', 'xlsx'])],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['property' => 'propiedad del inventario', 'format' => 'formato de descarga'];
    }
}
