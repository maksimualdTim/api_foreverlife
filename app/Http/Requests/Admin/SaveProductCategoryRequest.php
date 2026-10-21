<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use App\Models\ProductCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveProductCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::Admin;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $category = $this->route('category');
        $rules = [
            'slug' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', Rule::unique('product_categories', 'slug')->ignore($category instanceof ProductCategory ? $category->id : null)],
            'translations' => ['required', 'array:ru,uz,kk'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['required', 'boolean'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,avif', 'max:5120', 'dimensions:max_width=8000,max_height=8000'],
            'remove_image' => ['sometimes', 'boolean'],
        ];
        foreach (['ru', 'uz', 'kk'] as $locale) {
            $rules['translations.'.$locale] = ['required', 'array:name'];
            $rules['translations.'.$locale.'.name'] = ['required', 'string', 'max:120'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        $attributes = ['slug' => __('commerce.categorySlug'), 'sort_order' => __('commerce.sortOrder'), 'image' => __('commerce.image')];
        foreach (['ru', 'uz', 'kk'] as $locale) {
            $attributes['translations.'.$locale.'.name'] = __('commerce.categoryName').' ('.strtoupper($locale).')';
        }

        return $attributes;
    }
}
