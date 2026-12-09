<?php

namespace App\Http\Requests\Libreria;

use App\Models\Dte\Cat016;
use App\Models\Dte\Cat017;
use App\Models\Dte\Cat018;
use Illuminate\Validation\Rule;

class StoreRequisitionRequest extends StoreSaleRequest
{
    public function authorize(): bool
    {
        return ($this->user()?->can('libreria.requisiciones.crear') ?? false)
            && $this->user()->can('libreria.ventas.crear') && $this->user()->can('libreria.ventas.transmitir');
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['document' => ['type' => '01', 'date' => now('America/El_Salvador')->toDateString(), 'discount' => 20, 'account' => '11010101'], 'operation' => $this->input('operation', '1')]);
    }

    public function rules(): array
    {
        $rules = parent::rules();
        foreach (array_keys($rules) as $field) {
            if (str_starts_with($field, 'client.') || str_starts_with($field, 'items.*.tuition.')) {
                unset($rules[$field]);
            }
        }
        $quote = $this->routeIs('libreria.requisiciones.quote');

        return [...$rules, 'client' => ['exclude'], 'observation' => ['exclude'],
            'operation' => ['required', 'string', Rule::in(['1', '2']), Rule::exists(Cat016::class, 'codigo')],
            'term' => ['required_if:operation,2', 'nullable', 'string', 'max:2', Rule::exists(Cat018::class, 'codigo')],
            'cfpRequestId' => ['prohibited'], 'cfpRequestVersion' => ['prohibited'], 'registrationRequestId' => ['prohibited'], 'registrationRequestVersion' => ['prohibited'],
            'items.*' => ['array:productId,quantity,netPrice,discount,lineKey,departmentId,requesterId,authorizerId,internalObservation,tuition'],
            'items.*.tuition' => ['prohibited'], 'items.*.registrationRequestLineId' => ['prohibited'], 'items.*.cfpRequestLineId' => ['prohibited'],
            'items.*.discount' => ['nullable', 'numeric', 'in:0'], 'items.*.lineKey' => ['required', 'uuid', 'distinct'],
            'items.*.departmentId' => ['required', 'integer', 'min:1'], 'items.*.requesterId' => ['required', 'string', 'max:100'], 'items.*.authorizerId' => ['required', 'string', 'max:100'],
            'items.*.internalObservation' => ['nullable', 'string', 'max:1000'], 'internalObservation' => ['nullable', 'string', 'max:3000'],
            'total' => [$quote ? 'nullable' : 'required', 'numeric', 'gt:0', 'max:99999999.99', 'decimal:0,2'],
            'payments' => [$quote ? 'exclude' : 'required', 'array', 'min:1', 'max:20'],
            'payments.*.method' => ['required', 'string', Rule::exists(Cat017::class, 'codigo')]];
    }

    public function after(): array
    {
        return [];
    }
}
