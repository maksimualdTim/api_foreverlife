<?php

declare(strict_types=1);

namespace App\Http\Requests\Storefront;

use App\Enums\WalletType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isPartner() ?? false;
    }

    public function rules(): array
    {
        return ['idempotency_key' => ['required', 'uuid'], 'wallet' => ['required', Rule::enum(WalletType::class)],
            'delivery_method' => ['required', 'in:office_pickup,delivery'],
            'region_id' => ['required', 'integer', Rule::exists('regions', 'id')->where('country', $this->user()->shoppingMarket())],
            'district_id' => ['exclude_unless:delivery_method,delivery', 'required', 'integer', Rule::exists('districts', 'id')->where('country', $this->user()->shoppingMarket())->where('region_id', $this->integer('region_id'))],
            'address' => ['exclude_unless:delivery_method,delivery', 'required', 'string', 'max:500'],
            'postal_code' => ['exclude_unless:delivery_method,delivery', 'required', 'string', 'max:24']];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'wallet' => __('commerce.payment'),
            'delivery_method' => __('commerce.deliveryMethod'),
            'region_id' => __('commerce.region'),
            'district_id' => __('commerce.district'),
            'address' => __('commerce.address'),
            'postal_code' => __('commerce.postalCode'),
        ];
    }
}
