<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\PartnerRank;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class GiftUserIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],

            'is_gift' => ['nullable', Rule::in(['yes', 'no'])],

            'status' => [
                'nullable',
                'integer',
                Rule::in(
                    array_map(
                        static fn (PartnerRank $rank): int => $rank->value,
                        PartnerRank::cases(),
                    ),
                ),
            ],

            'status_date_from' => ['nullable', 'date_format:Y-m-d'],
            'status_date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:status_date_from'],

            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $search = trim(
            (string) $this->input('q', ''),
        );

        $this->merge([
            'q' => $search !== ''
                ? $search
                : null,
        ]);
    }
}
