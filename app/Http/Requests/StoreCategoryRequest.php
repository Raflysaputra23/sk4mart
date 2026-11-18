<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');
        $description = $this->input('description');

        $this->merge([
            'name' => is_string($name) ? trim($name) : $name,
            'description' => is_string($description) && trim($description) !== ''
                ? trim($description)
                : null,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return $this->buildCategoryRules();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function buildCategoryRules(?int $ignoreCategoryId = null): array
    {
        $uniqueNameRule = Rule::unique('categories', 'name');
        if ($ignoreCategoryId !== null) {
            $uniqueNameRule->ignore($ignoreCategoryId);
        }

        return [
            'name' => ['required', 'string', 'max:100', $uniqueNameRule],
            'description' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama kategori wajib diisi.',
            'name.max' => 'Nama kategori maksimal 100 karakter.',
            'name.unique' => 'Nama kategori sudah digunakan.',
            'description.max' => 'Deskripsi kategori maksimal 500 karakter.',
        ];
    }
}
