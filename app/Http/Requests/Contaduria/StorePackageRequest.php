<?php

namespace App\Http\Requests\Contaduria;

use App\Services\Contaduria\PackageForm;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StorePackageRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('contaduria.paquetes.crear') ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return PackageForm::rules();
    }

    protected function prepareForValidation(): void
    {
        foreach (['code', 'name'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
    }

    /** @return array{code: string, name: string, items: list<array{productId: int, quantity: string}>} */
    public function packageData(): array
    {
        $data = $this->validated();
        $items = [];
        foreach ($data['items'] as $item) {
            $items[] = ['productId' => (int) $item['productId'], 'quantity' => (string) $item['quantity']];
        }

        return ['code' => (string) $data['code'], 'name' => (string) $data['name'], 'items' => $items];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return PackageForm::attributes();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return PackageForm::messages();
    }
}
