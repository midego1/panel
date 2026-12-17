<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Whether the panel can serve a page, for the restarting screen to ask while a
 * machine restarts. Laravel's own /up can't do it: on the panel's address a
 * workspace slug of "up" is valid, so the workspace route answers it. This one
 * is a reserved word, answers on any host with no session and no sign-in, and
 * touches the database once, so "OK" means the panel is back and not just its
 * web server.
 */
class PanelHealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        try {
            DB::select('select 1');
        } catch (Throwable) {
            return response()->json(['ok' => false], 503)->header('Cache-Control', 'no-store');
        }

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }
}
