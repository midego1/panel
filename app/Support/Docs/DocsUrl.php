<?php

namespace App\Support\Docs;

use App\Support\Brand;
use Illuminate\Support\Facades\Route;

final class DocsUrl
{
    public const string PUBLIC = 'https://docs.serveros.com';

    public static function home(): string
    {
        return Route::has('docs.index') ? rtrim(route('docs.index'), '/') : Brand::docsUrl();
    }

    public static function page(string $section, string $page): string
    {
        return Route::has('docs.show')
            ? route('docs.show', [$section, $page])
            : Brand::docsUrl().'/'.rawurlencode($section).'/'.rawurlencode($page);
    }
}
