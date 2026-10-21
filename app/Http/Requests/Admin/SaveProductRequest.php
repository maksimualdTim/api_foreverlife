<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Product;
use App\Services\RichTextSanitizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveProductRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['gallery' => $this->input('gallery', [])]);
    }

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $product = $this->route('product');
        $rules = [
            'slug' => ['required', 'string', 'max:180', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', Rule::unique('products')->ignore($product instanceof Product ? $product->id : null)],
            'category_id' => ['required', 'integer', Rule::exists('product_categories', 'id')],
            'sku' => ['nullable', 'string', 'max:100'],
            'translations' => ['required', 'array:ru,kk,uz'],
            'regions' => ['required', 'array:kk,uz'],
            'gallery' => ['present', 'array', 'list', 'max:20'],
            'gallery.*' => ['string', 'distinct', Rule::in(array_column($product instanceof Product ? $product->gallery : [], 'src'))],
            'images' => ['sometimes', 'array', 'list', 'max:20'],
            'images.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=8000,max_height=8000'],
        ];
        foreach (['ru', 'kk', 'uz'] as $locale) {
            $prefix = 'translations.'.$locale;
            $rules[$prefix] = ['required', 'array:name,category,product_type,short_description,details'];
            foreach (['name', 'product_type'] as $field) {
                $rules[$prefix.'.'.$field] = ['required', 'string', 'max:255'];
            }
            $rules[$prefix.'.category'] = ['sometimes', 'nullable', 'string', 'max:255'];
            $rules[$prefix.'.short_description'] = ['required', 'string', 'max:20000'];
            $rules[$prefix.'.details'] = ['required', 'array', 'list', 'min:1', 'max:20'];
            $rules[$prefix.'.details.*'] = ['required', 'array:title,content'];
            $rules[$prefix.'.details.*.title'] = ['required', 'string', 'max:255'];
            $rules[$prefix.'.details.*.content'] = ['required', 'string', 'max:100000'];
        }
        foreach (['kk', 'uz'] as $region) {
            $rules['regions.'.$region] = ['required', 'array:price,pv,stock'];
            $rules['regions.'.$region.'.price'] = ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'];
            foreach (['pv', 'stock'] as $field) {
                $rules['regions.'.$region.'.'.$field] = ['required', 'integer', 'min:0', 'max:2147483647'];
            }
        }

        return $rules;
    }

    /** @return array<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $count = count((array) $this->input('gallery', [])) + count((array) $this->file('images', []));
            if ($count < 1 || $count > 20) {
                $validator->errors()->add('gallery', __('messages.productGalleryRequired'));
            }
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $sanitizer = new RichTextSanitizer;
            foreach ($this->input('translations') as $locale => $translation) {
                $fields = ['translations.'.$locale.'.short_description' => $translation['short_description']];
                foreach ($translation['details'] as $index => $section) {
                    $fields['translations.'.$locale.'.details.'.$index.'.content'] = $section['content'];
                }
                foreach ($fields as $field => $html) {
                    $text = html_entity_decode(strip_tags($sanitizer->clean($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if (preg_replace('/[\s\x{00a0}]+/u', '', $text) === '') {
                        $validator->errors()->add($field, __('validation.required', ['attribute' => $this->attributes()[$field] ?? __('messages.productFields.sectionContent')]));
                    }
                }
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        $attributes = ['category_id' => __('messages.productFields.category')];
        foreach (['ru', 'kk', 'uz'] as $locale) {
            foreach (['name', 'category', 'product_type', 'short_description', 'details'] as $field) {
                $attributes['translations.'.$locale.'.'.$field] = __('messages.productFields.'.$field).' ('.strtoupper($locale).')';
            }
            $attributes['translations.'.$locale.'.details.*.title'] = __('messages.productFields.sectionTitle').' ('.strtoupper($locale).')';
            $attributes['translations.'.$locale.'.details.*.content'] = __('messages.productFields.sectionContent').' ('.strtoupper($locale).')';
        }
        foreach (['uz' => 'Uzbekiston', 'kk' => 'Qazaqstan'] as $region => $label) {
            foreach (['price', 'pv', 'stock'] as $field) {
                $attributes['regions.'.$region.'.'.$field] = __('messages.productFields.'.$field).' ('.$label.')';
            }
        }

        return $attributes;
    }
}
