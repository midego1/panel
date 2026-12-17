<?php

namespace App\Http\Middleware;

use App\Support\Theme\Appearance;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class HandleAppearance
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // The mode saved on the account wins; before one is saved, the mode this browser last picked.
        $saved = $request->user() !== null ? Appearance::saved($request->user()) : null;
        View::share('appearance', $saved ?? Appearance::valid($request->cookie('appearance')) ?? 'system');
        View::share('appearanceSaved', $saved !== null);

        return $next($request);
    }
}
