<?php

declare(strict_types=1);

namespace App\Services\Miti;

use App\Models\MitiMaterialCategory;
use App\Models\MitiVideo;
use App\Models\MitiVideoCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Links language versions of one piece of content (legacy link-translation /
 * unlink-translation). A version joins another's group only while it is
 * alone in its own group, and a group holds one version per language.
 */
final class TranslationLinker
{
    public function link(MitiVideoCategory|MitiMaterialCategory|MitiVideo $source, MitiVideoCategory|MitiMaterialCategory|MitiVideo $target): void
    {
        if ($source::class !== $target::class) {
            $this->fail('translationKind');
        }
        if ($source->is($target)) {
            $this->fail('translationSelf');
        }

        DB::transaction(function () use ($source, $target): void {
            $source = $source->newQuery()->lockForUpdate()->findOrFail($source->getKey());
            $target = $target->newQuery()->lockForUpdate()->findOrFail($target->getKey());

            if ($source instanceof MitiVideoCategory && $source->section !== $target->section) {
                $this->fail('translationSection');
            }
            if ($source instanceof MitiVideo) {
                $source->load('category');
                $target->load('category');
                if ($source->category->translation_group !== $target->category->translation_group) {
                    $this->fail('translationCategory');
                }
            }
            if ($this->language($source) === $this->language($target)) {
                $this->fail('translationSameLanguage');
            }
            if ($this->members($target)->whereKeyNot($target->getKey())->exists()) {
                $this->fail('translationAlreadyLinked');
            }
            $languages = $this->members($source)->get()->map(fn (Model $member): string => $this->language($member));
            if ($languages->contains($this->language($target))) {
                $this->fail('translationExists');
            }

            $target->forceFill(['translation_group' => $source->translation_group])->save();
        });
    }

    public function unlink(MitiVideoCategory|MitiMaterialCategory|MitiVideo $model): void
    {
        $model->forceFill(['translation_group' => (string) Str::uuid()])->save();
    }

    /** @return array<int, array{id: int, language: string, title: string}> */
    public function versions(MitiVideoCategory|MitiMaterialCategory|MitiVideo $model): array
    {
        return $this->members($model)->get()->map(fn (Model $member): array => [
            'id' => $member->getKey(),
            'language' => $this->language($member),
            'title' => $member->title,
        ])->sortBy('language')->values()->all();
    }

    private function members(Model $model): Builder
    {
        $query = $model->newQuery()->where('translation_group', $model->translation_group);

        return $model instanceof MitiVideo ? $query->with('category') : $query;
    }

    private function language(Model $model): string
    {
        return $model instanceof MitiVideo ? $model->category->language : $model->language;
    }

    private function fail(string $key): never
    {
        throw ValidationException::withMessages(['target_id' => __('miti.'.$key)]);
    }
}
