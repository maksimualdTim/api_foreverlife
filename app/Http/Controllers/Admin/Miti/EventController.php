<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Miti;

use App\Enums\MitiEventType;
use App\Http\Controllers\Controller;
use App\Models\MitiEvent;
use App\Services\Miti\MitiAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class EventController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['language' => ['sometimes', 'nullable', Rule::in(MitiAccess::languages())], 'page' => ['sometimes', 'integer', 'min:1']]);
        $events = MitiEvent::query()->when($data['language'] ?? null, fn (Builder $query, string $language) => $query->where('language', $language))
            ->orderByDesc('starts_at')->orderByDesc('id')->paginate(20)->withPath('/office/admin/miti/events')->withQueryString();

        return response()->json(['languages' => MitiAccess::languages(), 'events' => $events->through(fn (MitiEvent $event): array => $this->present($event))]);
    }

    public function show(MitiEvent $event): JsonResponse
    {
        return response()->json(['event' => $this->present($event)]);
    }

    public function store(Request $request): JsonResponse
    {
        $event = MitiEvent::query()->create([...$this->validated($request), 'author_id' => $request->user()->id]);

        return response()->json(['event' => $this->present($event)], 201);
    }

    public function update(Request $request, MitiEvent $event): JsonResponse
    {
        $event->update($this->validated($request, $event));

        return response()->json(['event' => $this->present($event)]);
    }

    public function destroy(MitiEvent $event): JsonResponse
    {
        $event->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?MitiEvent $event = null): array
    {
        $required = $event === null ? 'required' : 'sometimes';
        $data = $request->validate([
            'language' => [$required, Rule::in(MitiAccess::languages())],
            'title' => [$required, 'string', 'max:255'],
            'event_type' => [$required, Rule::enum(MitiEventType::class)],
            'starts_at' => [$required, 'date'],
            'join_url' => ['sometimes', 'nullable', 'url:https,http', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['starts_at'])) {
            // Eloquent would drop the offset of "…T19:00:00+05:00"; store the instant in UTC.
            $data['starts_at'] = CarbonImmutable::parse($data['starts_at'])->utc();
        }
        $type = $data['event_type'] ?? $event?->event_type->value;
        $url = array_key_exists('join_url', $data) ? $data['join_url'] : $event?->join_url;
        if ($type === MitiEventType::Online->value && ($url === null || $url === '')) {
            throw ValidationException::withMessages(['join_url' => __('miti.eventJoinUrlRequired')]);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function present(MitiEvent $event): array
    {
        return [
            'id' => $event->id,
            'language' => $event->language,
            'title' => $event->title,
            'event_type' => $event->event_type->value,
            'starts_at' => $event->starts_at->toISOString(),
            'join_url' => $event->join_url,
            'is_active' => $event->is_active,
            'created_at' => $event->created_at?->toISOString(),
        ];
    }
}
