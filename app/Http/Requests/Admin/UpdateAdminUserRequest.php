<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use App\Models\User;
use BackedEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateAdminUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $phone = (string) $this->input(
            'phone',
            '',
        );

        // +998 (90) 123-45-67 -> +998901234567
        $phone = preg_replace(
            '/[^\d+]/',
            '',
            $phone,
        );

        $this->merge([
            'first_name' => trim(
                (string) $this->input('first_name'),
            ),

            'last_name' => trim(
                (string) $this->input('last_name'),
            ),

            'phone' => $phone,
        ]);
    }

    public function rules(): array
    {
        /** @var User $target */
        $target = $this->route('user');

        $market = $target->market instanceof BackedEnum
            ? $target->market->value
            : $target->market;

        return [
            'first_name' => [
                'required',
                'string',
                'max:100',
            ],

            'last_name' => [
                'required',
                'string',
                'max:100',
            ],

            'phone' => [
                'required',

                // E.164
                'regex:/^\+[1-9]\d{7,14}$/',

                Rule::unique(
                    'users',
                    'phone',
                )
                    ->where(
                        static fn ($query) => $query->where(
                            'market',
                            $market,
                        ),
                    )
                    ->ignore($target->id),
            ],
            // Managers edit accounts without touching the role.
            'role' => $this->user()?->can('change-user-role')
                ? ['required', Rule::enum(UserRole::class)]
                : ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Номер телефона должен быть в международном формате, например +998901234567.',

            'phone.unique' => 'Пользователь с таким номером уже существует.',
        ];
    }
}
