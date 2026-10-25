<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Miti;

use App\Http\Controllers\Controller;
use App\Models\MitiVideoProgress;
use App\Models\TelegramSubscriber;
use App\Models\User;
use App\Services\Miti\MitiAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * MITI access per account: the partner rank, the administrator's override
 * and the resulting effective rank, plus the bot's subscribers.
 */
final class UserAccessController extends Controller
{
    public function index(Request $request, MitiAccess $access): JsonResponse
    {
        $data = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'market' => ['sometimes', 'nullable', 'in:UZ,KZ'],
            'override' => ['sometimes', 'nullable', 'in:any,set,none'],
            'telegram' => ['sometimes', 'nullable', 'in:any,linked,none'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $users = User::query()
            ->when($data['search'] ?? null, function (Builder $query, string $search): void {
                $digits = preg_replace('/\D/', '', $search);
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $inner) => $inner->where('first_name', 'ilike', $like)->orWhere('last_name', 'ilike', $like)
                    ->orWhere('public_id', $search)->orWhere('telegram_username', 'ilike', ltrim($like, '@'))
                    ->when($digits !== '', fn (Builder $phone) => $phone->orWhere('phone', 'like', '%'.$digits.'%')));
            })
            ->when($data['market'] ?? null, fn (Builder $query, string $market) => $query->where('market', $market))
            ->when(($data['override'] ?? null) === 'set', fn (Builder $query) => $query->whereNotNull('miti_rank_override'))
            ->when(($data['override'] ?? null) === 'none', fn (Builder $query) => $query->whereNull('miti_rank_override'))
            ->when(($data['telegram'] ?? null) === 'linked', fn (Builder $query) => $query->whereNotNull('telegram_user_id'))
            ->when(($data['telegram'] ?? null) === 'none', fn (Builder $query) => $query->whereNull('telegram_user_id'))
            ->addSelect(['completed_videos' => MitiVideoProgress::query()->selectRaw('count(*)')->whereColumn('user_id', 'users.id')->where('completed', true)])
            ->orderByRaw('miti_rank_override IS NULL')->orderByDesc('id')
            ->paginate(30)->withPath('/office/admin/miti/users')->withQueryString();

        return response()->json(['users' => $users->through(fn (User $user): array => $this->present($user, $access))]);
    }

    public function updateRank(Request $request, User $user, MitiAccess $access): JsonResponse
    {
        $data = $request->validate(['rank' => ['present', 'nullable', 'integer', 'between:0,9']]);
        $user->forceFill(['miti_rank_override' => $data['rank']])->save();

        return response()->json(['user' => $this->present($user, $access)]);
    }

    public function subscribers(Request $request): JsonResponse
    {
        $data = $request->validate(['active' => ['sometimes', 'nullable', 'in:any,active,inactive'], 'search' => ['sometimes', 'nullable', 'string', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $subscribers = TelegramSubscriber::query()->with('user')
            ->when(($data['active'] ?? null) === 'active', fn (Builder $query) => $query->where('is_active', true))
            ->when(($data['active'] ?? null) === 'inactive', fn (Builder $query) => $query->where('is_active', false))
            ->when($data['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $inner) => $inner
                ->where('username', 'ilike', '%'.addcslashes(ltrim($search, '@'), '%_\\').'%')->orWhere('first_name', 'ilike', '%'.addcslashes($search, '%_\\').'%')
                ->orWhere('last_name', 'ilike', '%'.addcslashes($search, '%_\\').'%')))
            ->orderByDesc('id')->paginate(30)->withPath('/office/admin/miti/subscribers')->withQueryString();

        return response()->json([
            'totals' => ['active' => TelegramSubscriber::query()->where('is_active', true)->count(), 'all' => TelegramSubscriber::query()->count()],
            'subscribers' => $subscribers->through(fn (TelegramSubscriber $subscriber): array => [
                'id' => $subscriber->id,
                'telegram_user_id' => $subscriber->telegram_user_id,
                'username' => $subscriber->username,
                'name' => trim(($subscriber->first_name ?? '').' '.($subscriber->last_name ?? '')),
                'language_code' => $subscriber->language_code,
                'source' => $subscriber->source,
                'is_active' => $subscriber->is_active,
                'started_at' => $subscriber->started_at?->toISOString(),
                'last_started_at' => $subscriber->last_started_at?->toISOString(),
                'blocked_at' => $subscriber->blocked_at?->toISOString(),
                'user' => $subscriber->user === null ? null : ['public_id' => $subscriber->user->public_id, 'name' => trim($subscriber->user->first_name.' '.$subscriber->user->last_name)],
            ]),
        ]);
    }

    /** @return array<string, mixed> */
    private function present(User $user, MitiAccess $access): array
    {
        $effective = $access->effectiveRank($user);

        return [
            'id' => $user->id,
            'public_id' => $user->public_id,
            'name' => trim($user->first_name.' '.$user->last_name),
            'phone' => $user->phone,
            'market' => $user->market,
            'role' => $user->role->value,
            'current_rank' => $user->current_rank,
            'current_rank_code' => MitiAccess::rankCode((int) ($user->current_rank ?? -1)),
            'rank_override' => $user->miti_rank_override,
            'effective_rank' => $effective,
            'effective_rank_code' => MitiAccess::rankCode($effective),
            'telegram_username' => $user->telegram_username,
            'telegram_linked' => $user->telegram_user_id !== null,
            'completed_videos' => (int) ($user->completed_videos ?? 0),
        ];
    }
}
