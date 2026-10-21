<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\PartnerRank;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class AdminUserIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => [
                'nullable',
                'string',
                'max:100',
            ],

            'rank' => [
                'nullable',
                'integer',
                Rule::in(
                    array_map(
                        static fn (PartnerRank $rank): int => $rank->value,
                        PartnerRank::cases(),
                    ),
                ),
            ],

            'ban' => [
                'nullable',
                Rule::in([
                    'banned',
                    'not_banned',
                ]),
            ],

            'market' => [
                'nullable',
                Rule::in([
                    'uz',
                    'kz',
                ]),
            ],

            'sort' => [
                'nullable',
                Rule::in([
                    'balance',
                    'expected_income',
                    'left_volume',
                    'right_volume',
                    'left_volume_without_upgrade',
                    'right_volume_without_upgrade',
                ]),
            ],

            'direction' => [
                'nullable',
                Rule::in([
                    'asc',
                    'desc',
                ]),
            ],

            'page' => [
                'nullable',
                'integer',
                'min:1',
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        $search = trim(
            (string) $this->input('search', ''),
        );

        $this->merge([
            'search' => $search !== ''
                ? $search
                : null,
        ]);
    }
}
