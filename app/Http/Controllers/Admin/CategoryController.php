<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveProductCategoryRequest;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\ProductCategoryService;
use App\Support\FrontendPaths;
use Illuminate\Http\JsonResponse;

final class CategoryController extends Controller
{
    public function index(): JsonResponse
    {
        $covers = Product::query()->orderBy('id')->get(['id', 'category_id', 'gallery'])->unique('category_id')->keyBy('category_id');

        return response()->json([
            'categories' => ProductCategory::query()->withCount('products')->ordered()->get()
                ->map(fn (ProductCategory $category): array => [
                    ...$this->present($category),
                    'products_count' => $category->products_count,
                    'cover_url' => $covers->get($category->id)?->gallery[0]['src'] ?? null,
                    'public_url' => FrontendPaths::category(app()->getLocale(), $category->slug),
                ])->all(),
        ]);
    }

    public function store(SaveProductCategoryRequest $request, ProductCategoryService $categories): JsonResponse
    {
        $category = new ProductCategory;
        $categories->save($category, $request->validated());

        return response()->json(['category' => $this->detail($category)], 201);
    }

    public function show(ProductCategory $category): JsonResponse
    {
        return response()->json(['category' => $this->detail($category)]);
    }

    public function update(SaveProductCategoryRequest $request, ProductCategory $category, ProductCategoryService $categories): JsonResponse
    {
        $categories->save($category, $request->validated());

        return response()->json(['category' => $this->detail($category->refresh())]);
    }

    public function destroy(ProductCategory $category, ProductCategoryService $categories): JsonResponse
    {
        $categories->delete($category);

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function detail(ProductCategory $category): array
    {
        return [...$this->present($category), 'products_count' => $category->products()->count()];
    }

    /** @return array{id: int, slug: string, name: string, translations: array<string, array{name: string}>, image_url: string|null, sort_order: int, is_active: bool} */
    private function present(ProductCategory $category): array
    {
        return [
            'id' => $category->id,
            'slug' => $category->slug,
            'name' => $category->name(app()->getLocale()),
            'translations' => $category->translations,
            'image_url' => $category->imageUrl(),
            'sort_order' => $category->sort_order,
            'is_active' => $category->is_active,
        ];
    }
}
