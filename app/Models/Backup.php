<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $machine_id
 * @property int|null $backup_destination_id
 * @property string|null $daemon_job_id
 * @property string|null $snapshot
 * @property string $service
 * @property string $service_name
 * @property string $trigger
 * @property string $state
 * @property int|null $bytes
 * @property string|null $location
 * @property string|null $verify_outcome passed, failed or not_checked
 * @property string|null $verify_method
 * @property string|null $verify_message
 * @property int|null $duration_ms how long the machine took, upload and all
 * @property string|null $kept_last_good the snapshot kept on the machine beyond the number
 * @property string|null $kept_last_good_at_destination
 * @property bool|null $on_machine whether the machine last listed it; null when it never said
 * @property string|null $error
 * @property string|null $restore_job_id
 * @property string|null $restore_state
 * @property string|null $restore_error
 * @property CarbonImmutable|null $restored_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Machine $machine
 * @property-read BackupDestination|null $destination
 */
#[Fillable(['backup_destination_id', 'daemon_job_id', 'service', 'service_name', 'trigger', 'state'])]
class Backup extends Model
{
    public const array CHECK_OUTCOMES = ['passed', 'failed', 'not_checked'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['finished_at' => 'datetime', 'restored_at' => 'datetime', 'duration_ms' => 'integer', 'on_machine' => 'boolean'];
    }

    /**
     * How the machine checked it, from a daemon that checks backups.
     *
     * @return array{outcome: string, method: string|null, message: string|null}|null
     */
    public function check(): ?array
    {
        return $this->verify_outcome === null ? null : [
            'outcome' => $this->verify_outcome,
            'method' => $this->verify_method,
            'message' => $this->verify_message,
        ];
    }

    /**
     * Where the newest backup that passed was kept beyond the number when
     * this one was taken, because none after it had passed.
     *
     * @return array{onMachine: bool, atDestination: bool}|null
     */
    public function keptLastGood(): ?array
    {
        return $this->kept_last_good === null && $this->kept_last_good_at_destination === null ? null : [
            'onMachine' => $this->kept_last_good !== null,
            'atDestination' => $this->kept_last_good_at_destination !== null,
        ];
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /** @return BelongsTo<BackupDestination, $this> */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(BackupDestination::class, 'backup_destination_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toPageProps(): array
    {
        return [
            'id' => $this->id,
            'machine' => ['id' => $this->machine_id, 'name' => $this->machine->name],
            'destination' => $this->destination?->name,
            'service' => $this->service,
            'serviceName' => $this->service_name,
            'trigger' => $this->trigger,
            'state' => $this->state,
            'bytes' => $this->bytes,
            'location' => $this->location,
            'error' => $this->error,
            'check' => $this->check(),
            'durationMs' => $this->duration_ms,
            'keptLastGood' => $this->keptLastGood(),
            'restore' => $this->restore_state === null ? null : [
                'state' => $this->restore_state,
                'error' => $this->restore_error,
                'at' => $this->restored_at?->toIso8601String(),
            ],
            'createdAt' => $this->created_at?->toIso8601String(),
            'finishedAt' => $this->finished_at?->toIso8601String(),
        ];
    }
}
