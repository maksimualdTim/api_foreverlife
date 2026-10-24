<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Miti;

use App\Http\Controllers\Controller;
use App\Models\MitiNews;
use App\Services\Miti\MitiAccess;
use App\Services\Miti\MitiPreviews;
use App\Services\RichTextSanitizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class NewsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['language' => ['sometimes', 'nullable', Rule::in(MitiAccess::languages())], 'page' => ['sometimes', 'integer', 'min:1']]);
        $news = MitiNews::query()->with('author')
            ->when($data['language'] ?? null, fn (Builder $query, string $language) => $query->where('language', $language))
            ->latest()->latest('id')->paginate(20)->withPath('/office/admin/miti/news')->withQueryString();

        return response()->json(['languages' => MitiAccess::languages(), 'news' => $news->through(fn (MitiNews $item): array => $this->present($item))]);
    }

    public function show(MitiNews $news): JsonResponse
    {
        return response()->json(['news' => $this->present($news->load('author'))]);
    }

    public function store(Request $request, RichTextSanitizer $sanitizer, MitiPreviews $previews): JsonResponse
    {
        $data = $this->validated($request, true);
        $news = new MitiNews(['author_id' => $request->user()->id]);
        $this->fill($news, $data, $request, $sanitizer, $previews);

        return response()->json(['news' => $this->present($news->load('author'))], 201);
    }

    public function update(Request $request, MitiNews $news, RichTextSanitizer $sanitizer, MitiPreviews $previews): JsonResponse
    {
        $this->fill($news, $this->validated($request, false), $request, $sanitizer, $previews);

        return response()->json(['news' => $this->present($news->load('author'))]);
    }

    public function destroy(MitiNews $news): JsonResponse
    {
        $news->delete();

        return response()->json(null, 204);
    }

    /** @param array<string, mixed> $data */
    private function fill(MitiNews $news, array $data, Request $request, RichTextSanitizer $sanitizer, MitiPreviews $previews): void
    {
        if (isset($data['content'])) {
            $data['content'] = $sanitizer->clean($data['content']);
        }
        $news->fill(collect($data)->only(['language', 'title', 'content', 'is_active'])->all());
        $news->preview_path = $previews->replace($news->preview_path, $request->file('preview'), $request->boolean('remove_preview'), 'news');
        $news->save();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'language' => [$required, Rule::in(MitiAccess::languages())],
            'title' => [$required, 'string', 'max:255'],
            'content' => [$required, 'string', 'max:200000'],
            'is_active' => ['sometimes', 'boolean'],
            'preview' => ['sometimes', 'nullable', 'image', 'mimes:jpeg,png,webp', 'max:10240'],
            'remove_preview' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array<string, mixed> */
    private function present(MitiNews $news): array
    {
        return [
            'id' => $news->id,
            'language' => $news->language,
            'title' => $news->title,
            'content' => $news->content,
            'preview_url' => $news->previewUrl(),
            'is_active' => $news->is_active,
            'author' => $news->author === null ? null : trim($news->author->first_name.' '.$news->author->last_name),
            'created_at' => $news->created_at?->toISOString(),
            'updated_at' => $news->updated_at?->toISOString(),
        ];
    }
}
