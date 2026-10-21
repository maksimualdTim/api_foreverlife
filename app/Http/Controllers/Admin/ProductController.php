<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveProductRequest;
use App\Models\Product;
use App\Models\ProductRegion;
use App\Services\ProductService;
use App\Support\FrontendPaths;
use Illuminate\Http\JsonResponse;

class ProductController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'products' => Product::query()->with(['regions', 'category'])->orderByDesc('id')->paginate(20)->withPath('/office/admin/products')
                ->through(fn (Product $product): array => [
                    'id' => $product->id,
                    'name' => $product->translations[app()->getLocale()]['name'],
                    'category' => $product->category->name(app()->getLocale()),
                    'image' => $product->gallery[0]['src'],
                    'regions' => $product->regions->keyBy('region')->map(fn (ProductRegion $offer): array => $offer->only(['price', 'pv', 'stock']))->all(),
                    'public_url' => FrontendPaths::product(app()->getLocale(), $product->slug),
                ]),
        ]);
    }

    public function store(SaveProductRequest $request, ProductService $service): JsonResponse
    {
        $product = $service->save(new Product, $request->validated(), $request->file('images', []));

        return response()->json(['product' => $this->detail($product)], 201);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json(['product' => $this->detail($product)]);
    }

    public function update(SaveProductRequest $request, Product $product, ProductService $service): JsonResponse
    {
        $product = $service->save($product, $request->validated(), $request->file('images', []));

        return response()->json(['product' => $this->detail($product)]);
    }

    public function destroy(Product $product, ProductService $service): JsonResponse
    {
        $service->delete($product);

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function detail(Product $product): array
    {
        $product->load('regions');

        return [...$product->only(['id', 'slug', 'category_id', 'sku', 'translations', 'gallery']),
            'regions' => $product->regions->keyBy('region')->map(fn (ProductRegion $offer): array => $offer->only(['price', 'pv', 'stock']))->all()];
    }
}
