<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Integration;
use App\Models\Workspace;
use App\Support\Audit\Audited;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\OpenBao\OpenBaoProvider;
use App\Support\Integrations\PinnedAddress;
use App\Support\Integrations\WorkspaceIntegrations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Moves an OpenBao account saved at an http:// address to https, in
 * place, so it keeps its allowed paths and the versions apps run with.
 * The secret ID or token is typed again rather than taken from the saved
 * one: the new address can be another host, and a saved secret is never
 * sent somewhere the person couldn't send it themselves. The new address
 * is checked like a connect (OpenBaoProvider::verify(), https only)
 * before anything is saved.
 */
class OpenBaoAddressController extends Controller
{
    #[Audited]
    public function update(Request $request, Workspace $workspace, Integration $integration): RedirectResponse
    {
        abort_unless($integration->workspace_id === $workspace->id && $integration->provider === 'openbao', 404);
        Gate::authorize(WorkspaceIntegrations::SETTINGS, $workspace);
        abort_unless(OpenBaoProvider::plainHttp($integration), 404);
        $fields = collect($integration->provider()->fields())->keyBy('key');
        $data = $request->validate(
            ['url' => $fields['url']->rules, 'secret' => $fields['secret']->rules],
            [],
            ['url' => mb_strtolower($fields['url']->label), 'secret' => mb_strtolower($fields['secret']->label)],
        );

        $credentials = [...($integration->credentials ?? []), 'url' => trim($data['url']), 'secret' => trim($data['secret'])];
        try {
            $account = $integration->provider()->verify($credentials);
        } catch (IntegrationFailed $e) {
            throw ValidationException::withMessages([$e->field === 'url' ? 'url' : 'secret' => $e->getMessage()]);
        }
        $credentials = [...$credentials, ...$account->credentials];
        $fingerprint = Integration::fingerprintOf('openbao', $credentials);
        if ($workspace->integrations()->where('provider', 'openbao')->where('fingerprint', $fingerprint)->whereKeyNot($integration->id)->exists()) {
            throw ValidationException::withMessages(['url' => __('That OpenBao is connected already as another account. Disconnect one of them.')]);
        }

        $from = PinnedAddress::host((string) ($integration->meta['address'] ?? $integration->credential('url')));
        // Named after its old host when it was given no other name: then it takes the new one.
        $renamed = $integration->label === $from && ! $workspace->integrations()->where('provider', 'openbao')->where('label', $account->label)->exists();
        $integration->forceFill([
            'label' => $renamed ? $account->label : $integration->label,
            'credentials' => $credentials,
            'fingerprint' => $fingerprint,
            'meta' => [...($integration->meta ?? []), ...$account->meta],
            'status' => Integration::CONNECTED,
            'last_checked_at' => now(),
            'last_error' => null,
        ])->save();
        Activity::record($workspace, 'integration.openbao_address', $integration->label, null, $request->user(), ['from' => $from, 'to' => $account->label]);

        return back();
    }
}
