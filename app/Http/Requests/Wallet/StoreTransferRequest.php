<?php

declare(strict_types=1);

namespace App\Http\Requests\Wallet;

use Brick\Math\BigDecimal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Throwable;

final class StoreTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'wallet' => ['sometimes', 'in:regular_balance'],
            'recipient_id' => [
                'required',
                'integer',
                'min:1',
            ],

            'amount' => [
                'required',
                'string',

                /*
                 * 4
                 * 4.5
                 * 4.55
                 *
                 * Нельзя:
                 * -4
                 * +4
                 * 4,55
                 * 1e5
                 */
                'regex:/^(?:0|[1-9]\d{0,17})(?:\.\d{1,2})?$/',
            ],

            'request_id' => [
                'required',
                'uuid',
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (
                Validator $validator,
            ): void {
                try {
                    $amount =
                        BigDecimal::of(
                            (string)
                            $this->input(
                                'amount',
                            ),
                        );

                    if (
                        $amount
                            ->isLessThanOrEqualTo(
                                '0',
                            )
                    ) {
                        $validator
                            ->errors()
                            ->add(
                                'amount',
                                __('messages.positiveAmount'),
                            );
                    }
                } catch (Throwable) {
                    $validator
                        ->errors()
                        ->add(
                            'amount',
                            __('messages.invalidAmount'),
                        );
                }
            },
        ];
    }
}
