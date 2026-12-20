<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class IndexProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normalize canonical boolean query-string values before validation.
     */
    protected function prepareForValidation(): void
    {
        foreach (['in_stock', 'has_stock'] as $field) {
            $value = $this->input($field);

            if (! is_string($value)) {
                continue;
            }

            $normalizedValue = strtolower(trim($value));

            if ($normalizedValue === 'true' || $normalizedValue === 'false') {
                $this->merge([
                    $field => $normalizedValue === 'true',
                ]);
            }
        }

        // Normalizar vehicle_id a array para que la validación siempre vea una lista.
        $vehicleId = $this->input('vehicle_id');
        if ($vehicleId !== null && ! is_array($vehicleId)) {
            $this->merge([
                'vehicle_id' => [$vehicleId],
            ]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'in_stock' => ['nullable', 'boolean'],
            'has_stock' => ['nullable', 'boolean'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0', 'gte:min_price'],
            'sort' => ['nullable', 'in:name_asc,price_asc,price_desc,sku_asc,newest'],
            'stock' => ['nullable', 'in:with,without'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'inventory_type' => ['nullable', 'in:'.implode(',', \App\Models\Product::INVENTORY_TYPES)],
            'vehicle' => ['nullable', 'in:with,without'],
            'vehicle_id' => ['nullable', 'array'],
            'vehicle_id.*' => ['integer', 'exists:product_vehicle_compatibility,id'],
            'sortDirection' => ['nullable', 'in:asc,desc'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'in_stock.boolean' => 'El filtro de existencias debe ser verdadero o falso.',
            'has_stock.boolean' => 'El filtro de existencias debe ser verdadero o falso.',
            'max_price.gte' => 'El precio maximo debe ser mayor o igual al precio minimo.',
            'sort.in' => 'El orden seleccionado no es valido.',
        ];
    }
}
