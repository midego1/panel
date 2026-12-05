<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Edition;
use App\Support\Updates\PanelBackupCipher;
use App\Support\Updates\PanelBackups;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PanelBackupController extends Controller
{
    public static function visible(Request $request, Workspace $workspace): bool
    {
        return (bool) config('serveros.install.docker') && Edition::installAdmin($request->user(), $workspace);
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace): RedirectResponse
    {
        abort_unless(self::visible($request, $workspace), 404);

        $offsite = PanelBackups::offsite();
        $validated = $request->validate([
            'frequency' => ['required', Rule::in(['daily', 'weekly'])],
            'time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'weekday' => ['nullable', 'required_if:frequency,weekly', 'integer', 'between:0,6'],
            'keep' => ['required', 'integer', 'between:1,365'],
        ], [
            'time.regex' => __('Enter a time like 03:17.'),
        ]);
        $chosen = $request->validate([
            // One of this workspace's S3 destinations, or the one already chosen (it may be another workspace's).
            'destination_id' => ['sometimes', 'nullable', 'integer', Rule::exists('backup_destinations', 'id')->where(fn ($query) => $query
                ->where('type', 's3')
                ->where(fn ($query) => $query->where('workspace_id', $workspace->id)->orWhere('id', $offsite['destination']->id ?? 0)))],
            'offsite_keep' => ['sometimes', 'integer', 'between:1,365'],
        ], [
            'destination_id.exists' => __('Choose one of this workspace’s S3 destinations.'),
        ]);

        $destinationId = array_key_exists('destination_id', $chosen) ? ($chosen['destination_id'] === null ? null : (int) $chosen['destination_id']) : $offsite['destination']?->id;
        if ($destinationId !== null && $offsite['public_key'] === null) {
            throw ValidationException::withMessages(['destination_id' => __('Make a recovery key first. Backups are encrypted with it before they leave the server.')]);
        }

        $before = self::summary();
        PanelBackups::save($validated);
        PanelBackups::saveOffsite($destinationId, (int) ($chosen['offsite_keep'] ?? $offsite['keep']));
        $after = self::summary();

        if ($before !== $after) {
            Activity::record($workspace, 'panel.backups', 'ServerOS', meta: ['from' => $before, 'to' => $after]);
        } else {
            AuditContext::nothingChanged();
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Backup schedule saved.')]);

        return back();
    }

    /**
     * Makes a new recovery key. Only its public half is kept: the key itself
     * is in this response and nowhere else, not in the session or the
     * database, so it can't be shown again.
     */
    #[Audited]
    public function key(Request $request, Workspace $workspace): JsonResponse
    {
        abort_unless(self::visible($request, $workspace), 404);

        $replaced = PanelBackups::offsite()['public_key'] !== null;
        $made = PanelBackupCipher::makeKey();
        PanelBackups::savePublicKey($made['public']);
        $fingerprint = PanelBackupCipher::fingerprint($made['public']);
        Activity::record($workspace, 'panel.backup_key', 'ServerOS', meta: ['key' => $fingerprint, 'replaced' => $replaced]);

        return response()->json(['key' => $made['key'], 'fingerprint' => $fingerprint])
            ->header('Cache-Control', 'no-store');
    }

    /** @return array<string, mixed> */
    private static function summary(): array
    {
        $offsite = PanelBackups::offsite();

        return PanelBackups::settings() + [
            'offsite' => $offsite['destination']?->name,
            'offsite_keep' => $offsite['destination'] === null ? null : $offsite['keep'],
        ];
    }
}
