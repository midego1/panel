<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A database's own backup schedule, on top of its machine's.
 *
 * @property int $id
 * @property int $machine_id
 * @property string $service
 * @property string $service_name
 * @property int $backup_destination_id
 * @property string $cron
 * @property int|null $keep at the destination; null keeps as many as the machine
 * @property string|null $prefix the path under the destination's own prefix
 * @property CarbonImmutable|null $last_run_at
 * @property CarbonImmutable|null $missed_until the latest run already said to be missed
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Machine $machine
 * @property-read BackupDestination $destination
 */
#[Fillable(['service', 'service_name', 'backup_destination_id', 'cron', 'keep', 'prefix'])]
class BackupSchedule extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['keep' => 'integer', 'last_run_at' => 'datetime', 'missed_until' => 'datetime'];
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
}
