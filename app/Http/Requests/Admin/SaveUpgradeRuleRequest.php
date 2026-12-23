<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveUpgradeRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::Admin;
    }

    public function rules(): array
    {
        return ['source_variant_id' => ['required', 'integer', 'exists:package_variants,id', 'different:target_variant_id', Rule::unique('package_upgrade_rules', 'source_variant_id')->where('target_variant_id', $this->integer('target_variant_id'))->where('market', $this->input('market'))->ignore($this->route('rule'))],
            'target_variant_id' => ['required', 'integer', 'exists:package_variants,id'], 'market' => ['required', 'in:UZ,KZ'], 'is_active' => ['required', 'boolean'], 'allows_legacy' => ['sometimes', 'boolean'],
            'products' => ['present', 'array', 'max:100'], 'products.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'], 'products.*.quantity' => ['required', 'integer', 'min:1', 'max:10000']];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'source_variant_id' => __('commerce.source'),
            'target_variant_id' => __('commerce.target'),
            'market' => __('commerce.market'),
            'products' => __('commerce.additionalProducts'),
            'products.*.product_id' => __('commerce.included'),
            'products.*.quantity' => __('commerce.quantity'),
        ];
    }
}
