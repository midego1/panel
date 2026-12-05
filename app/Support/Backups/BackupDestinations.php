<?php

namespace App\Support\Backups;

use App\Models\BackupDestination;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\DaemonJobQueue;
use App\Support\Integrations\Storage\BackupStorage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Adding, checking and removing backup destinations, the same way from the
 * Backups page, the API and MCP.
 */
class BackupDestinations
{
    public function __construct(
        private readonly S3Probe $probe,
        private readonly BackupReceivers $receivers,
        private readonly DaemonJobQueue $queue,
        private readonly BackupStorage $storage,
    ) {}

    /**
     * Checks an S3 bucket's fields and that it takes a test upload. A blank
     * secret keeps the current one when editing.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $current
     * @return array{name: string, settings: array{endpoint: string, region: string, bucket: string, access_key: string, secret_key: string, path_style: bool, prefix: string}}
     *
     * @throws ValidationException with a `probe` error when the bucket turns the upload down
     */
    public function s3(array $input, ?array $current = null): array
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:60'],
            'endpoint' => ['required', 'string', 'max:253'],
            'region' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/i'],
            'bucket' => ['required', 'string', 'min:3', 'max:63', 'regex:/^[a-z0-9][a-z0-9.-]+[a-z0-9]$/'],
            'access_key' => ['required', 'string', 'max:200'],
            'secret_key' => [$current === null ? 'required' : 'nullable', 'string', 'max:200'],
            'path_style' => ['boolean'],
            'prefix' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._\/-]*$/'],
        ])->validate();

        $endpoint = strtolower((string) preg_replace('#^https?://#i', '', rtrim(trim($data['endpoint']), '/')));
        if (! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}(?::\d+)?$/', $endpoint)) {
            throw ValidationException::withMessages(['endpoint' => 'Use the storage endpoint\'s host, like s3.eu-west-2.amazonaws.com.']);
        }
        // The Host header never carries the default port, so the signature mustn't either.
        $endpoint = (string) preg_replace('/:443$/', '', $endpoint);

        $settings = [
            'endpoint' => $endpoint,
            'region' => strtolower($data['region']),
            'bucket' => $data['bucket'],
            'access_key' => trim($data['access_key']),
            'secret_key' => filled($data['secret_key'] ?? null) ? trim($data['secret_key']) : (string) ($current['secret_key'] ?? ''),
            'path_style' => (bool) ($data['path_style'] ?? false),
            'prefix' => trim((string) ($data['prefix'] ?? ''), '/'),
        ];

        if (($problem = $this->probe->check($settings)) !== null) {
            throw ValidationException::withMessages(['probe' => $problem]);
        }

        return ['name' => trim($data['name']), 'settings' => $settings];
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function addS3(Workspace $workspace, array $input): BackupDestination
    {
        $data = $this->s3($input);
        $destination = new BackupDestination(['type' => 's3', 'name' => $data['name'], 'settings' => $data['settings']]);
        $destination->workspace_id = $workspace->id;
        $destination->save();

        return $destination;
    }

    /**
     * Sets another machine up to take backups over SFTP.
     *
     * @throws ValidationException with a `machine_id` error when the machine can't take the work
     */
    public function addMachine(Workspace $workspace, string $name, Machine $machine, User $by): BackupDestination
    {
        if (($reason = $this->queue->unavailable($machine)) !== null) {
            throw ValidationException::withMessages(['machine_id' => $reason]);
        }

        $destination = new BackupDestination(['type' => 'machine', 'name' => trim($name), 'machine_id' => $machine->id]);
        $destination->workspace_id = $workspace->id;
        $destination->save();
        $this->receivers->setUp($destination, $by);

        return $destination;
    }

    /**
     * Why backups can't go there right now, or null when they can. A bucket
     * gets a test upload; a machine is checked for being set up and online.
     */
    public function check(BackupDestination $destination): ?string
    {
        if ($destination->type === 's3') {
            $s = $destination->settings ?? [];

            return $this->probe->check([
                'endpoint' => (string) ($s['endpoint'] ?? ''),
                'region' => (string) ($s['region'] ?? ''),
                'bucket' => (string) ($s['bucket'] ?? ''),
                'access_key' => (string) ($s['access_key'] ?? ''),
                'secret_key' => (string) ($s['secret_key'] ?? ''),
                'path_style' => (bool) ($s['path_style'] ?? false),
                'prefix' => (string) ($s['prefix'] ?? ''),
            ]);
        }

        $machine = $destination->machine;

        return match (true) {
            $machine === null => 'The machine that took these backups was removed.',
            $destination->status === 'setting_up' => "{$machine->name} is still being set up to take backups.",
            $destination->status === 'failed' => $destination->status_message ?? "Setting {$machine->name} up to take backups failed.",
            default => $this->queue->unavailable($machine),
        };
    }

    /**
     * Removes a destination. Machines that used it stop backing up, and its
     * key stops working on the machine that took its backups. Backups
     * already there are left alone.
     */
    public function remove(BackupDestination $destination, User $by): void
    {
        $destination->machines()->update(['backup_schedule' => 'off']);
        $receiver = $destination->type === 'machine' ? $destination->machine : null;
        $this->storage->destinationRemoved($destination);
        $destination->delete();
        if ($receiver !== null) {
            $this->receivers->sync($receiver, $by);
        }
    }

    /** Shows the end of an access key so people can tell keys apart, never the whole of it. */
    public static function maskKey(string $key): string
    {
        return strlen($key) >= 12 ? '…'.substr($key, -4) : '…';
    }
}
