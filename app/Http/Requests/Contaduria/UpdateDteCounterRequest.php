<?php

namespace App\Http\Requests\Contaduria;

use App\Services\Contaduria\DteCounterForm;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDteCounterRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('contaduria.contadores.editar') ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return DteCounterForm::rules();
    }

    protected function prepareForValidation(): void
    {
        $this->merge(DteCounterForm::normalize($this->only('next')));
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return DteCounterForm::messages();
    }
}
