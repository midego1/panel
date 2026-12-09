<?php

/*
 * The e2e kit's way into the panel for what has no API tool: first-run setup,
 * reading rows to check them, and opening a pull request preview (what the
 * GitHub webhook would do). Run as the panel's user:
 *
 *   E2E_PANEL=/opt/serveros-e2e/panel php panel.php <command> [arguments]
 *
 * Answers are JSON on stdout. Throwaway test installs only.
 */

use App\Actions\Workspaces\CreateWorkspace;
use App\Mcp\Present;
use App\Mcp\Scopes;
use App\Models\Activity;
use App\Models\Backup;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Deploys\DeployOnPush;
use App\Support\Install\Installer;
use App\Support\Integrations\OpenBao\OpenBaoProvider;
use App\Support\Projects\Previews;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

$base = getenv('E2E_PANEL') ?: '/opt/serveros-e2e/panel';
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$command = $argv[1] ?? '';
$args = array_slice($argv, 2);

$workspace = fn (string $slug): Workspace => Workspace::query()->where('slug', $slug)->firstOrFail();
$out = function (mixed $value): void {
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
};

switch ($command) {
    // owner EMAIL SLUG  (password on stdin)
    case 'owner':
        [$email, $slug] = $args;
        $password = trim((string) stream_get_contents(STDIN));
        $user = User::query()->where('email', $email)->first()
            ?? User::create(['name' => 'E2E Owner', 'email' => $email, 'password' => $password]);
        $user->forceFill(['password' => $password, 'password_set_at' => now(), 'email_verified_at' => now()])->save();
        $ws = Workspace::query()->where('slug', $slug)->first() ?? app(CreateWorkspace::class)->create($user, $slug, 'E2E');
        $ws->forceFill(['onboarded_at' => now()])->save();
        app(Installer::class)->markSetUp();
        $out(['workspace' => $ws->slug, 'user' => $user->id]);
        break;

    // api-key EMAIL SLUG  (prints a new key, revoking the kit's earlier ones)
    case 'api-key':
        [$email, $slug] = $args;
        McpToken::query()->where('name', 'e2e-kit')->get()->each->revoke();
        [, $secret] = McpToken::issueKey($workspace($slug), User::query()->where('email', $email)->firstOrFail(), 'e2e-kit', Scopes::ALL, McpToken::API);
        echo $secret, "\n";
        break;

    // machine SLUG NAME
    case 'machine':
        [$slug, $name] = $args;
        $machine = $workspace($slug)->machines()->where('name', $name)->latest('id')->first();
        $out($machine === null ? new stdClass : [
            'id' => $machine->id,
            'name' => $machine->name,
            'status' => Present::connection($machine),
            'daemonVersion' => $machine->daemon_version,
            'deploySecrets' => (bool) $machine->deploy_secrets,
            'deploySecretsPath' => (bool) $machine->deploy_secrets_path,
            'backupKeep' => $machine->backup_keep,
            'backupable' => array_map(fn (array $s) => ['key' => $s['key'], 'name' => $s['name'] ?? null], $machine->backupableServices()),
        ]);
        break;

    // forget-machine SLUG NAME
    case 'forget-machine':
        [$slug, $name] = $args;
        $workspace($slug)->machines()->where('name', $name)->get()->each->delete();
        $out(['ok' => true]);
        break;

    // job ID
    case 'job':
        $job = DaemonJob::query()->findOrFail($args[0]);
        $out([
            'id' => $job->id,
            'kind' => $job->kind,
            'state' => $job->state,
            'service' => $job->service,
            'trigger' => $job->trigger,
            'error' => $job->error,
            'result' => $job->result,
            'log' => $job->log,
            'command' => $job->command,
        ]);
        break;

    // jobs MACHINE_ID SERVICE  (that app's deploys, newest last)
    case 'jobs':
        [$machine, $service] = $args;
        $out(DaemonJob::query()->where('machine_id', (int) $machine)->where('service', $service)->where('kind', 'deploy')
            ->orderBy('created_at')->get()
            ->map(fn (DaemonJob $j) => ['id' => $j->id, 'state' => $j->state, 'trigger' => $j->trigger, 'held' => (bool) $j->held, 'error' => $j->error['message'] ?? null])
            ->all());
        break;

    // activity ACTION [SUBJECT]  (oldest first)
    case 'activity':
        $out(Activity::query()->where('action', $args[0])
            ->when(isset($args[1]), fn ($q) => $q->where('subject', $args[1]))
            ->orderBy('id')->get()
            ->map(fn (Activity $a) => [
                'id' => $a->id,
                'subject' => $a->subject,
                'machineId' => $a->machine_id,
                'userId' => $a->user_id,
                'meta' => $a->meta,
                // What the activity log shows: the line after the subject, and the whole sentence.
                'after' => ActivityLine::describe($a, true)['after'],
                'sentence' => ActivityLine::sentence($a),
            ])
            ->all());
        break;

    // openbao SLUG
    case 'openbao':
        $account = $workspace($args[0])->integrations()->where('provider', 'openbao')->first();
        $out($account === null ? new stdClass : [
            'id' => $account->id,
            'label' => $account->label,
            'status' => $account->status,
            'meta' => $account->meta,
            'settings' => $account->settings,
        ]);
        break;

    // openbao-usage SLUG  (the lines the account's page shows under Usage)
    case 'openbao-usage':
        $account = $workspace($args[0])->integrations()->where('provider', 'openbao')->firstOrFail();
        $out((new OpenBaoProvider)->usage($account));
        break;

    // push SLUG MACHINE_ID APP OWNER/REPO COMMIT
    // Turns deploying on push on for the app, and off for the machine's
    // others (that switch wants a connected GitHub App), then calls DeployOnPush::handle(), what the GitHub push
    // webhook calls, for a push of COMMIT to the app's branch.
    case 'push':
        [$slug, $machineId, $app, $repo, $commit] = $args;
        $ws = $workspace($slug);
        $machine = $ws->machines()->findOrFail((int) $machineId);
        $settings = $machine->app_settings ?? [];
        // Only this app: apps of earlier runs keep their switch in the panel after their containers went.
        foreach ($settings as $name => $setting) {
            if (is_array($setting) && ($setting['deploy_on_push'] ?? false)) {
                $settings[$name]['deploy_on_push'] = false;
            }
        }
        $settings[$app] = [...($settings[$app] ?? []), 'deploy_on_push' => true];
        $machine->forceFill(['app_settings' => $settings])->save();
        $branch = DeployOnPush::setting($machine->refresh(), $app)['branch'];
        $out([...app(DeployOnPush::class)->handle([$ws->id], $repo, $branch, $commit), 'branch' => $branch]);
        break;

    // links SLUG PROJECT  (its links, with their state and error)
    case 'links':
        [$slug, $name] = $args;
        $project = Project::query()->where('workspace_id', $workspace($slug)->id)->where('name', $name)->firstOrFail();
        $out($project->links()->with(['app', 'resource'])->orderBy('id')->get()->map(fn ($link) => [
            'id' => $link->id,
            'app' => $link->app?->name,
            'resource' => $link->resource?->name,
            'state' => $link->state,
            'error' => $link->error,
            'env' => $link->env,
        ])->all());
        break;

    // forget-openbao SLUG
    case 'forget-openbao':
        $workspace($args[0])->integrations()->where('provider', 'openbao')->get()->each->delete();
        $out(['ok' => true]);
        break;

    // destination SLUG NAME
    case 'destination':
        [$slug, $name] = $args;
        $destination = $workspace($slug)->backupDestinations()->where('name', $name)->first();
        $out($destination === null ? new stdClass : ['id' => $destination->id, 'status' => $destination->status, 'where' => $destination->describe(), 'endpoint' => $destination->settings['endpoint'] ?? null]);
        break;

    // backups MACHINE_ID  (oldest first)
    case 'backups':
        $out(Backup::query()->where('machine_id', (int) $args[0])->orderBy('id')->get()
            ->map(fn (Backup $b) => [
                'id' => $b->id,
                'serviceName' => $b->service_name,
                'trigger' => $b->trigger,
                'state' => $b->state,
                'snapshot' => $b->snapshot,
                'keep' => $b->keep,
                'error' => $b->error,
                'restoreState' => $b->restore_state,
            ])->all());
        break;

    // preview-open SLUG PROJECT NUMBER COMMIT MACHINE_ID OWNER/REPO
    // The settings are what PATCH projects/{project}/previews stores (that
    // route wants a connected GitHub App), and Previews::opened() is what the
    // pull_request webhook calls.
    case 'preview-open':
        [$slug, $name, $number, $head, $machine, $repo] = $args;
        $ws = $workspace($slug);
        $project = Project::query()->where('workspace_id', $ws->id)->where('name', $name)->firstOrFail();
        $project->forceFill(['previews' => [
            'enabled' => true,
            'repo' => strtolower($repo),
            'machine_id' => (int) $machine,
            'copy_data' => false,
            'domain' => null,
            'limit' => 3,
            'user_id' => $ws->owner_id,
        ]])->save();
        $environment = app(Previews::class)->opened($project, (int) $number, $head);
        $out($environment === null ? new stdClass : [
            'name' => $environment->name,
            'apps' => $environment->nodes()->where('kind', 'app')->get()
                ->map(fn ($node) => ['name' => $node->name, 'machineId' => $node->machine_id])->all(),
        ]);
        break;

    // preview-close SLUG PROJECT NUMBER
    case 'preview-close':
        [$slug, $name, $number] = $args;
        $project = Project::query()->where('workspace_id', $workspace($slug)->id)->where('name', $name)->firstOrFail();
        app(Previews::class)->closed($project, (int) $number);
        $out(['ok' => true]);
        break;

    // decrypted  (everything the database holds encrypted or encoded, in the
    // clear, so the leak search can read it: job commands among them)
    case 'decrypted':
        $tables = DB::select("select table_name from information_schema.tables where table_schema = 'public' and table_type = 'BASE TABLE'");
        foreach ($tables as $table) {
            foreach (DB::table($table->table_name)->cursor() as $row) {
                foreach ((array) $row as $column => $value) {
                    if (! is_string($value)) {
                        continue;
                    }
                    $where = "{$table->table_name}.{$column}";
                    if ($where === 'sessions.payload') {
                        echo $where, ': ', base64_decode($value), "\n";
                    }
                    preg_match_all('/eyJpdiI6[A-Za-z0-9+\/=]+/', str_replace('\\/', '/', $value), $found);
                    foreach ($found[0] as $payload) {
                        try {
                            echo $where, ': ', Crypt::decryptString($payload), "\n";
                        } catch (DecryptException) {
                            echo "UNREADABLE {$where}\n";
                        }
                    }
                }
            }
        }
        break;

    default:
        fwrite(STDERR, "unknown command: {$command}\n");
        exit(2);
}
