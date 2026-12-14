<?php

namespace App\Http\Requests\Reports;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DownloadVatBookRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('contaduria.reportes.ventas') ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d', 'before_or_equal:to'],
            'to' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('America/El_Salvador')->toDateString()],
            'document_type' => ['required', Rule::in(['01', '03'])],
            'format' => ['required', Rule::in(['pdf', 'csv', 'xlsx'])],
            'include_daily_summary' => ['exclude_unless:document_type,01', 'sometimes', 'boolean'],
            'include_dte_range' => ['exclude_unless:document_type,01', 'sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['from' => 'fecha inicial', 'to' => 'fecha final', 'document_type' => 'tipo de documento', 'format' => 'formato de descarga'];
    }
}
