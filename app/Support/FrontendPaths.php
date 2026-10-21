<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Paths of the Next.js pages that API responses link to. Laravel renders no
 * pages; the paths are relative to the frontend origin and keep the URLs the
 * website has always used.
 */
final class FrontendPaths
{
    public static function catalog(string $locale): string
    {
        return '/'.$locale.'/catalog';
    }

    public static function category(string $locale, string $slug): string
    {
        return '/'.$locale.'/catalog/'.rawurlencode($slug);
    }

    public static function product(string $locale, string $slug): string
    {
        return '/'.$locale.'/products/'.rawurlencode($slug);
    }

    public static function program(string $locale, string $code): string
    {
        return '/'.$locale.'/programs/'.rawurlencode($code);
    }

    public static function variant(string $locale, string $code, int $variant): string
    {
        return self::program($locale, $code).'/'.$variant;
    }

    public static function upgrades(string $locale, string $packageSlug): string
    {
        return '/'.$locale.'/packages/'.rawurlencode($packageSlug).'/upgrade';
    }

    public static function cart(string $locale): string
    {
        return '/'.$locale.'/cart';
    }

    public static function favorites(string $locale): string
    {
        return '/'.$locale.'/favorites';
    }

    public static function confirmation(string $locale, string $orderPublicId): string
    {
        return '/'.$locale.'/orders/'.rawurlencode($orderPublicId).'/confirmation';
    }

    public static function officeOrder(string $orderPublicId): string
    {
        return '/office/orders/'.rawurlencode($orderPublicId);
    }

    public static function officeBalance(): string
    {
        return '/office/balance';
    }

    /** Absolute URL on the frontend origin, for links leaving the site (payment returns). */
    public static function absolute(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }
}
