<?php

namespace App\Http\Requests\Reports;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DownloadReportRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $area = $this->route('area');
        $kind = $this->route('kind');

        return in_array($area, ['libreria', 'contaduria'], true) && in_array($kind, ['ventas', 'recibos'], true)
            && $this->user()?->can($area.'.reportes.'.$kind);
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
            'register' => ['nullable', Rule::in(['all', 'P001', 'P002', 'P003', 'P004'])],
            'origin' => ['nullable', Rule::in($this->route('area') === 'libreria' ? ['v2'] : ['all', 'v1', 'v2'])],
            'status' => ['required', Rule::in(['vigentes', 'anulados', 'todos'])],
            'format' => ['required', Rule::in($this->route('area') === 'libreria' ? ['pdf'] : ['csv', 'pdf', 'xlsx'])],
            'view' => ['nullable', Rule::in($this->route('area') === 'libreria' ? ['detalle'] : ['detalle', 'partidas'])],
        ];
    }
}
