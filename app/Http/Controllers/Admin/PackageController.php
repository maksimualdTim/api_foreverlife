<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SavePackageRequest;
use App\Http\Requests\Admin\SaveUpgradeRuleRequest;
use App\Models\Package;
use App\Models\PackageUpgradeRule;
use App\Models\Product;
use App\Services\PackageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PackageController extends Controller
{
    /** Only the two shop programs (PRO, ELITE) are managed; they are never created or deleted here. */
    public function index(): JsonResponse
    {
        return response()->json(['packages' => Package::with('variants.products')->programs()->get(),
            'rules' => PackageUpgradeRule::with('sourceVariant.package', 'targetVariant.package', 'products')->orderBy('id')->get()]);
    }

    public function show(Package $package): JsonResponse
    {
        abort_if($package->code === null, 404);

        return response()->json(['package' => $package->load('variants.products')]);
    }

    public function update(SavePackageRequest $request, Package $package, PackageService $packages): JsonResponse
    {
        abort_if($package->code === null, 404);
        $packages->save($package, $request->validated());

        return response()->json(['package' => $package->refresh()->load('variants.products')]);
    }

    public function storeRule(SaveUpgradeRuleRequest $request, PackageService $packages): JsonResponse
    {
        $rule = new PackageUpgradeRule;
        $packages->saveRule($rule, $request->validated());

        return response()->json(['rule' => $rule->load('sourceVariant.package', 'targetVariant.package', 'products')], 201);
    }

    public function updateRule(SaveUpgradeRuleRequest $request, PackageUpgradeRule $rule, PackageService $packages): JsonResponse
    {
        $packages->saveRule($rule, $request->validated());

        return response()->json(['rule' => $rule->refresh()->load('sourceVariant.package', 'targetVariant.package', 'products')]);
    }

    public function products(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $products = Product::when($data['q'] ?? '', fn ($query, $term) => $query->where(function ($query) use ($term): void {
            $query->where('sku', 'ilike', '%'.$term.'%')->orWhereRaw("translations->'ru'->>'name' ILIKE ?", ['%'.$term.'%'])->orWhereRaw("translations->'uz'->>'name' ILIKE ?", ['%'.$term.'%'])->orWhereRaw("translations->'kk'->>'name' ILIKE ?", ['%'.$term.'%']);
        }))->select(['id', 'sku', 'translations', 'gallery'])->orderBy('id')->paginate(30);

        return response()->json($products);
    }
}
