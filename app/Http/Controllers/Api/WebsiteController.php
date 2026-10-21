<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WebsiteContent;
use Illuminate\Http\Request;

/** Catalogue data used by the public website pages (their texts and media belong to the frontend). */
final class WebsiteController extends Controller
{
    public function __construct(private readonly WebsiteContent $content) {}

    /** @return array{data: list<array<string, mixed>>} Product cards in the requested order. */
    public function products(Request $request): array
    {
        $data = $request->validate([
            'slugs' => ['required', 'array', 'min:1', 'max:24'],
            'slugs.*' => ['required', 'string', 'max:150'],
        ]);

        return ['data' => $this->content->productCards(app()->getLocale(), array_values($data['slugs']))];
    }

    /** @return array{data: list<array<string, mixed>>} Active PRO and ELITE programs. */
    public function programs(): array
    {
        return ['data' => $this->content->programs()];
    }

    /** @return array{products: list<string>} Catalogue product slugs for the sitemap. */
    public function sitemap(): array
    {
        return ['products' => $this->content->productSlugs()];
    }
}
