<?php

namespace App\Http\Requests;

use App\Models\ResponsibilityArea;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResponsibilityAreaRequest extends FormRequest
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

        $area = ResponsibilityArea::query()->find($id);
        if ($area) {
            $this->merge(['name' => $area->name]);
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
                Rule::in(ResponsibilityArea::canonicalNames()),
                Rule::unique('responsibility_areas', 'name')->ignore($id),
            ],
            'description' => ['nullable', 'string'],
            'responsible_user_id' => ['required', 'exists:users,id'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function attributes()
    {
        return [
            'name' => 'nombre',
            'description' => 'descripción',
            'responsible_user_id' => 'usuario responsable',
            'is_active' => 'activa',
        ];
    }

    public function messages()
    {
        return [
            'name.in' => 'Solo se permiten las áreas Insumos Generales, Insumos de Salud y Mantenimiento.',
        ];
    }
}
