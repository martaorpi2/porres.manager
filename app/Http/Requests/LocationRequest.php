<?php

namespace App\Http\Requests;

use App\Models\Location;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LocationRequest extends FormRequest
{
    public function authorize()
    {
        return backpack_auth()->check();
    }

    protected function prepareForValidation(): void
    {
        $id = $this->route('id');
        if (! $id) {
            return;
        }

        $location = Location::query()->find($id);
        if ($location) {
            $this->merge(['name' => $location->name]);
        }
    }

    public function rules()
    {
        $id = $this->route('id');

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::in(Location::warehouseNames()),
                Rule::unique('locations', 'name')->ignore($id),
            ],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes()
    {
        return [
            'name' => 'nombre',
            'description' => 'descripción',
        ];
    }

    public function messages()
    {
        return [
            'name.in' => 'Solo se permiten los depósitos Insumos Generales, Insumos de Salud y Mantenimiento.',
        ];
    }
}
