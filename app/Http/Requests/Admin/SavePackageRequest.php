<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use App\Models\Package;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SavePackageRequest extends FormRequest
{
    /** A program's letter follows its code (PRO = B, ELITE = C) and cannot be switched. */
    protected function prepareForValidation(): void
    {
        $package = $this->route('package');
        if ($package instanceof Package && isset(Package::PROGRAMS[$package->code])) {
            $this->merge(['program' => Package::PROGRAMS[$package->code]]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::Admin;
    }

    public function rules(): array
    {
        return ['slug' => ['required', 'string', 'max:150', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', Rule::unique('packages', 'slug')->ignore($this->route('package'))],
            'name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:5000'], 'program' => ['required', 'in:B,C'],
            'prices' => ['required', 'array:UZ,KZ'], 'prices.UZ' => ['required', 'decimal:0,2', 'min:0', 'max:999999999999'], 'prices.KZ' => ['required', 'decimal:0,2', 'min:0', 'max:999999999999'],
            'pv' => ['required', 'decimal:0,2', 'min:0', 'max:999999999999'], 'activity_periods' => ['required', 'integer', 'min:1', 'max:1200'], 'is_active' => ['required', 'boolean'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,avif', 'max:5120'], 'remove_image' => ['sometimes', 'boolean'],
            'variants' => ['required', 'array', 'min:1', 'max:30'], 'variants.*.id' => ['nullable', 'integer', 'distinct', 'exists:package_variants,id'],
            'variants.*.name' => ['required', 'string', 'max:150'], 'variants.*.description' => ['nullable', 'string', 'max:3000'], 'variants.*.is_active' => ['required', 'boolean'],
            'variants.*.image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,avif', 'max:5120'], 'variants.*.remove_image' => ['sometimes', 'boolean'],
            'variants.*.products' => ['required', 'array', 'min:1', 'max:100'], 'variants.*.products.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'variants.*.products.*.quantity' => ['required', 'integer', 'min:1', 'max:10000']];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'slug' => __('commerce.name'),
            'name' => __('commerce.name'),
            'description' => __('commerce.description'),
            'program' => __('commerce.program'),
            'prices.UZ' => __('commerce.price'),
            'prices.KZ' => __('commerce.price'),
            'pv' => __('commerce.pv'),
            'activity_periods' => __('commerce.duration'),
            'image' => __('commerce.image'),
            'variants' => __('commerce.variants'),
            'variants.*.id' => __('commerce.variant'),
            'variants.*.name' => __('commerce.variant'),
            'variants.*.description' => __('commerce.description'),
            'variants.*.image' => __('commerce.image'),
            'variants.*.products' => __('commerce.included'),
            'variants.*.products.*.product_id' => __('commerce.included'),
            'variants.*.products.*.quantity' => __('commerce.quantity'),
        ];
    }
}
