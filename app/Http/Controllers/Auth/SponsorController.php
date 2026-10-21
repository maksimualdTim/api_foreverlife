<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SponsorController extends Controller
{
    public function index(
        Request $request,
    ): JsonResponse {
        $validated =
            $request->validate([
                'search' => [
                    'required',
                    'string',
                    'min:2',
                    'max:100',
                ],
            ]);

        $search =
            trim(
                $validated[
                    'search'
                ],
            );

        $digits =
            preg_replace(
                '/\D+/',
                '',
                $search,
            ) ?? '';

        $users =
            User::query()
                ->where(
                    'role',
                    'partner',
                )
                ->where(
                    'status',
                    UserStatus::Active,
                )
                ->whereNull(
                    'deleted_at',
                )
                ->where(
                    function (
                        $query
                    ) use (
                        $search,
                        $digits,
                    ): void {
                        $query
                            ->where(
                                'public_id',
                                'ILIKE',
                                $search.'%',
                            )
                            ->orWhereRaw(
                                <<<'SQL'
                                CONCAT_WS(
                                    ' ',
                                    first_name,
                                    last_name
                                ) ILIKE ?
                                SQL,
                                [
                                    '%'
                                    .$search
                                    .'%',
                                ],
                            )
                            ->orWhereRaw(
                                <<<'SQL'
                                CONCAT_WS(
                                    ' ',
                                    last_name,
                                    first_name
                                ) ILIKE ?
                                SQL,
                                [
                                    '%'
                                    .$search
                                    .'%',
                                ],
                            );

                        if (
                            strlen(
                                $digits,
                            ) >= 4
                        ) {
                            $query
                                ->orWhereRaw(
                                    <<<'SQL'
                                    REGEXP_REPLACE(
                                        COALESCE(
                                            phone,
                                            ''
                                        ),
                                        '\D',
                                        '',
                                        'g'
                                    ) LIKE ?
                                    SQL,
                                    [
                                        '%'
                                        .$digits
                                        .'%',
                                    ],
                                );
                        }
                    },
                )
                ->limit(10)
                ->get([
                    'id',
                    'public_id',
                    'first_name',
                    'last_name',
                    'phone',
                    'market',
                ]);

        return response()->json([
            'data' => $users
                ->map(
                    static fn (
                        User $user,
                    ): array => [
                        'id' => $user->id,

                        'publicId' => $user
                            ->public_id,

                        'firstName' => $user
                            ->first_name,

                        'lastName' => $user
                            ->last_name,

                        'phone' => $user->phone,

                        'market' => $user->market,
                    ],
                )
                ->values(),
        ]);
    }
}
