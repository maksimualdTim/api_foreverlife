<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\LoginResult;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Responses\AuthenticatedResponse;
use App\Models\User;
use App\Services\Auth\LoginService;
use App\Services\Auth\TelegramLoginService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Password sign-in. A phone number may own one partner account per market:
 * after the password is verified for several of them, the client picks the
 * branch from a short-lived list kept in the workflow session.
 */
final class LoginController extends Controller
{
    /** Also written by TelegramLoginController when a phone has accounts in several markets. */
    public const PENDING_BRANCH_KEY = 'auth.pending_branch';

    private const PENDING_TTL_MINUTES = 5;

    public function store(LoginRequest $request, LoginService $loginService, AuthenticatedResponse $authenticated): JsonResponse
    {
        // На всякий случай убираем старый незавершённый branch login.
        $request->session()->forget(self::PENDING_BRANCH_KEY);

        $remember = $request->boolean('remember');
        $attempt = $loginService->login(
            phone: $request->string('phone')->toString(),
            password: $request->string('password')->toString(),
        );

        if ($attempt->result === LoginResult::BranchSelectionRequired) {
            // Credentials уже проверены: меняем flow id до создания pending state.
            $request->session()->regenerate();

            $accounts = [];
            foreach ($attempt->branchUsers as $user) {
                // Один partner account на market благодаря unique (phone, market).
                $accounts[$user->market] = $user->id;
            }

            $request->session()->put(self::PENDING_BRANCH_KEY, [
                'accounts' => $accounts,
                'remember' => $remember,
                'expires_at' => now()->addMinutes(self::PENDING_TTL_MINUTES)->timestamp,
            ]);

            return response()->json([
                'status' => 'branch_selection_required',
                // Kept for the Flutter client, which follows this path.
                'next' => '/login/branch',
            ]);
        }

        if ($attempt->result !== LoginResult::Success || $attempt->user === null) {
            throw ValidationException::withMessages(['auth' => $attempt->result->value]);
        }

        // Protection against session fixation in the workflow session.
        $request->session()->regenerate();

        return $authenticated->make($request, $attempt->user, $remember);
    }

    public function branch(Request $request): JsonResponse
    {
        $pending = $this->pendingBranch($request);

        if ($pending === null) {
            throw ValidationException::withMessages(['auth' => 'login_expired']);
        }

        $users = User::query()
            ->whereIn('id', array_values($pending['accounts']))
            ->get(['id', 'market', 'public_id', 'first_name', 'last_name'])
            ->keyBy('id');

        $accounts = [];
        foreach ($pending['accounts'] as $market => $userId) {
            $user = $users->get($userId);
            if ($user === null) {
                continue;
            }

            $accounts[] = [
                'market' => $market,
                'publicId' => $user->public_id,
                'firstName' => $user->first_name,
                'lastName' => $user->last_name,
            ];
        }

        if (count($accounts) < 2) {
            // Pending state повреждён или один аккаунт исчез между запросами.
            $request->session()->forget(self::PENDING_BRANCH_KEY);

            throw ValidationException::withMessages(['auth' => 'login_expired']);
        }

        return response()->json(['accounts' => $accounts]);
    }

    public function selectBranch(Request $request, LoginService $loginService, TelegramLoginService $telegramLogin, AuthenticatedResponse $authenticated): JsonResponse
    {
        $validated = $request->validate([
            'market' => ['required', 'string', 'max:8'],
        ]);

        $pending = $this->pendingBranch($request);

        if ($pending === null) {
            throw ValidationException::withMessages(['auth' => 'login_expired']);
        }

        $market = strtoupper(trim($validated['market']));

        // Client не может подставить произвольный user_id: только аккаунт из pending state.
        $userId = $pending['accounts'][$market] ?? null;

        if ($userId === null) {
            throw ValidationException::withMessages(['market' => 'invalid_branch']);
        }

        $attempt = $loginService->loginSelectedPartner(userId: (int) $userId);

        $request->session()->forget(self::PENDING_BRANCH_KEY);

        if ($attempt->result !== LoginResult::Success || $attempt->user === null) {
            throw ValidationException::withMessages(['auth' => $attempt->result->value]);
        }

        $user = $attempt->user;
        $telegram = $pending['telegram'] ?? null;
        if (is_array($telegram) && is_int($telegram['id'] ?? null)) {
            // Signed in with Telegram Login: save the Telegram account on the chosen branch.
            $user = $telegramLogin->attach($user, ['id' => $telegram['id'], 'username' => $telegram['username'] ?? null]);
        }

        // Окончательная авторизация — меняем flow id ещё раз.
        $request->session()->regenerate();

        return $authenticated->make($request, $user, (bool) $pending['remember']);
    }

    /** @return array{accounts: array<string, int>, remember: bool, expires_at: int, telegram?: array{id: int, username: ?string}}|null */
    private function pendingBranch(Request $request): ?array
    {
        $pending = $request->session()->get(self::PENDING_BRANCH_KEY);

        if (
            ! is_array($pending)
            || ! isset($pending['accounts'], $pending['remember'], $pending['expires_at'])
            || ! is_array($pending['accounts'])
            || (int) $pending['expires_at'] < now()->timestamp
        ) {
            $request->session()->forget(self::PENDING_BRANCH_KEY);

            return null;
        }

        return $pending;
    }
}
