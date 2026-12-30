<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\Audit\NotAudited;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DashboardDesignController extends Controller
{
    /**
     * The classic dashboard, Look A (the dashboard from before the redesign), and the redesign.
     * "legacy" and the older "new" both store Look A as "new"; the redesign is stored as "redesign".
     * Classic is stored as null.
     */
    public const DESIGNS = ['classic', 'legacy', 'redesign', 'new'];

    #[NotAudited('Personal: which design your own dashboard uses')]
    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'design' => ['required', 'string', Rule::in(self::DESIGNS)],
        ]);

        $stored = match ($validated['design']) {
            'classic' => null,
            'redesign' => 'redesign',
            default => 'new',
        };

        $request->user()
            ->forceFill(['dashboard_design' => $stored])
            ->save();

        return back();
    }
}
