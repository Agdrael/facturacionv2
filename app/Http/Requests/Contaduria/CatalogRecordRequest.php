<?php

namespace App\Http\Requests\Contaduria;

use App\Services\Contaduria\CatalogDefinition;
use App\Services\Contaduria\CatalogForm;
use App\Services\Contaduria\CatalogRegistry;
use App\Services\Contaduria\CatalogService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CatalogRecordRequest extends FormRequest
{
    private ?CatalogDefinition $definition = null;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $action = $this->isMethod('POST') ? 'crear' : 'editar';

        return $this->user()?->can('contaduria.'.$this->route('catalog').'.'.$action) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(CatalogRegistry $catalogs, CatalogService $service): array
    {
        $this->definition = $catalogs->get((string) $this->route('catalog'));
        $id = $this->route('record');
        $record = $id !== null ? $service->find($this->definition, (string) $id) : null;

        return $this->definition->rules($record);
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->definition !== null) {
                app(CatalogForm::class)->checkGeography($this->definition, $this->all(), $validator);
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return array_map(fn (array $field): string => $field['label'], $this->definition->fields ?? []);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return CatalogForm::messages();
    }
}
