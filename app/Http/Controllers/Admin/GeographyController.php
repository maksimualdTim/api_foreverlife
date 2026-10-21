<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\District;
use App\Models\Order;
use App\Models\Region;
use App\Services\GeographyNames;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class GeographyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['country' => ['nullable', 'in:UZ,KZ'], 'region_id' => ['nullable', 'integer', 'exists:regions,id']]);
        $country = $data['country'] ?? 'UZ';

        return response()->json(['country' => $country, 'regions' => Region::where('country', $country)->orderBy('name')->get(),
            'districts' => District::with('region')->where('country', $country)->when($data['region_id'] ?? null, fn ($query, $id) => $query->where('region_id', $id))->orderBy('name')->paginate(30)->withPath('/office/admin/geography')->withQueryString(), 'regionId' => $data['region_id'] ?? null]);
    }

    public function storeRegion(Request $request): JsonResponse
    {
        $country = $request->input('country');
        $data = $request->validate(['country' => ['required', 'in:UZ,KZ'], 'name' => ['required', 'string', 'max:255',
            $this->uniqueName(Region::query()->where('country', is_string($country) ? $country : ''), 'commerce.regionDuplicate')]]);
        $region = Region::create([...$data, 'name' => GeographyNames::clean($data['name'])]);

        return response()->json(['region' => $region], 201);
    }

    public function updateRegion(Request $request, Region $region): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255',
            $this->uniqueName(Region::query()->where('country', $region->country)->whereKeyNot($region->id), 'commerce.regionDuplicate')]]);
        $region->update(['name' => GeographyNames::clean($data['name'])]);

        return response()->json(['region' => $region]);
    }

    public function storeDistrict(Request $request): JsonResponse
    {
        $data = $request->validate(['region_id' => ['required', 'integer', 'exists:regions,id'], 'name' => ['required', 'string', 'max:255',
            $this->uniqueName(District::query()->where('region_id', $request->integer('region_id')), 'commerce.districtDuplicate')]]);
        $district = District::create([...$data, 'name' => GeographyNames::clean($data['name']), 'country' => Region::findOrFail($data['region_id'])->country]);

        return response()->json(['district' => $district], 201);
    }

    public function updateDistrict(Request $request, District $district): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255',
            $this->uniqueName(District::query()->where('region_id', $district->region_id)->whereKeyNot($district->id), 'commerce.districtDuplicate')]]);
        $district->update(['name' => GeographyNames::clean($data['name'])]);

        return response()->json(['district' => $district]);
    }

    public function deleteRegion(Region $region): JsonResponse
    {
        if ($region->districts()->exists() || Order::query()->where('region_id', $region->id)->exists()) {
            throw ValidationException::withMessages(['geography' => __('commerce.geographyInUse')]);
        }

        return $this->delete($region);
    }

    public function deleteDistrict(District $district): JsonResponse
    {
        if (Order::query()->where('district_id', $district->id)->exists()) {
            throw ValidationException::withMessages(['geography' => __('commerce.geographyInUse')]);
        }

        return $this->delete($district);
    }

    private function delete(Region|District $record): JsonResponse
    {
        try {
            DB::transaction(fn () => $record->delete());
        } catch (QueryException $exception) {
            if (! in_array($exception->getCode(), ['23001', '23503'], true)) {
                throw $exception;
            }
            throw ValidationException::withMessages(['geography' => __('commerce.geographyInUse')]);
        }

        return response()->json(null, 204);
    }

    /**
     * Rejects a name that matches another row of the scope once case, spacing
     * and apostrophe variants are ignored.
     *
     * @param  Builder<Region>|Builder<District>  $scope
     */
    private function uniqueName(Builder $scope, string $message): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($scope, $message): void {
            if (! is_string($value)) {
                return;
            }
            $key = GeographyNames::key(GeographyNames::clean($value));
            if ($scope->pluck('name')->contains(fn (string $name): bool => GeographyNames::key($name) === $key)) {
                $fail(__($message));
            }
        };
    }
}
