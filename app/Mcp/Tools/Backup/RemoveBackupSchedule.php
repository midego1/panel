<?php

namespace App\Mcp\Tools\Backup;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Backups\BackupSchedules;

final class RemoveBackupSchedule extends Tool
{
    public function name(): string
    {
        return 'remove_backup_schedule';
    }

    public function title(): string
    {
        return 'Remove a database’s own backup schedule';
    }

    public function description(): string
    {
        return 'Removes one of a database’s own backup schedules, as the Backups page does. Its backups stop; the machine’s own schedule carries on, and backups already at the destination stay there.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine('The machine the database runs on: its id or name.'),
            'schedule' => Schema::integer('The schedule’s id, from list_backups’ machines[].databaseSchedules.', 1),
        ], ['machine', 'schedule']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'machine' => ['required', 'max:120', BackupView::reference()],
            'schedule' => ['required', 'integer', 'min:1'],
        ]);
        $machine = $context->machine($data['machine']);
        $schedule = $machine->backupSchedules()->with('destination')->find((int) $data['schedule'])
            ?? throw new ToolError("{$machine->name} has no backup schedule #{$data['schedule']}. list_backups shows its databases’ schedules.");

        $meta = BackupSchedules::meta($schedule);
        $schedule->delete();
        $context->record('backups.service_schedule_remove', $schedule->service_name, $machine, $meta);

        return [
            'removed' => ['id' => $schedule->id, 'service' => $schedule->service, 'serviceName' => $schedule->service_name, ...$meta],
            'note' => "{$schedule->service_name} is no longer backed up at {$meta['cron']} to {$meta['destination']}. Backups already there are untouched.",
        ];
    }
}
