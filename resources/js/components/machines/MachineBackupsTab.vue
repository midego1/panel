<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import BoxSection from '@/components/dash/BoxSection.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import type { DashStatus } from '@/components/dash/StatusBadge.vue';
import type { MachineOverviewData } from '@/components/machines/MachineOverview.vue';
import { verifyLabel, verifyTitle } from '@/components/backups/backups';
import { bytesLabel } from '@/components/machines/machineFormat';
import { errorMessage, failIfBad } from '@/lib/errors';
import { timeAgo } from '@/lib/timeAgo';
import { toast } from '@/lib/toast';
import { onWorkspace } from '@/lib/workspaceRoute';
import backupsRoutes from '@/routes/workspace/backups';
import machineBackups from '@/routes/workspace/machines/backups';

const props = defineProps<{
    machineId: number;
    workspaceSlug: string;
    backup: MachineOverviewData['backup'];
    backups: MachineOverviewData['backups'];
    canManage: boolean;
}>();

const emit = defineEmits<{ changed: [] }>();

const running = ref(false);

const scheduleLabel = computed(() => {
    const schedule =
        props.backup.schedule === 'daily'
            ? trans('Every day')
            : props.backup.schedule === 'weekly'
              ? trans('Every week')
              : trans('Off');

    return props.backup.destination && props.backup.schedule !== 'off'
        ? trans(':schedule, to :destination', {
              schedule,
              destination: props.backup.destination,
          })
        : schedule;
});

const backupsUrl = computed(
    () => onWorkspace(backupsRoutes.index(props.workspaceSlug)).url,
);

function status(state: string): { status: DashStatus; label: string } {
    if (state === 'succeeded') return { status: 'live', label: trans('Done') };
    if (['failed', 'timed_out', 'refused'].includes(state))
        return { status: 'down', label: trans('Failed') };
    if (state === 'cancelled')
        return { status: 'stopped', label: trans('Cancelled') };

    return { status: 'deploying', label: trans('Running') };
}

function csrf(): string {
    return (
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? ''
    );
}

async function runNow(): Promise<void> {
    if (running.value) return;
    running.value = true;
    try {
        await failIfBad(
            await fetch(
                onWorkspace(
                    machineBackups.run({
                        workspace: props.workspaceSlug,
                        machine: props.machineId,
                    }),
                ).url,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrf(),
                    },
                },
            ),
        );
        toast.success(trans('Backup started'));
        emit('changed');
    } catch (cause) {
        toast.error(errorMessage(cause));
    } finally {
        running.value = false;
    }
}
</script>

<template>
    <div class="flex flex-col gap-3 px-6 py-4">
        <BoxSection
            icon="database-fill"
            :title="$t('Backups')"
            guide="/guides/backups#whats-included"
            :guide-label="$t('What gets backed up?')"
            :meta="scheduleLabel"
        >
            <template #actions>
                <DashButton
                    icon="settings-fill"
                    :label="$t('Schedule and destination')"
                    :href="backupsUrl"
                />
                <DashButton
                    v-if="canManage"
                    icon="upload-fill"
                    :label="$t('Back up now')"
                    :loading="running"
                    @click="runNow"
                />
            </template>
            <DashTable
                v-if="backups.length"
                class="machine-backups-table border-t-[0.5px] border-edge-row"
            >
                <template #head>
                    <DashTh icon="layers-fill" first class="service-head">{{
                        $t('Service')
                    }}</DashTh>
                    <DashTh icon="activity-fill" class="fit-head when-col">{{
                        $t('When')
                    }}</DashTh>
                    <DashTh :drops="2" icon="database-fill" :width="120">{{
                        $t('Size')
                    }}</DashTh>
                    <DashTh :drops="1" icon="upload-fill" :width="180">{{
                        $t('Destination')
                    }}</DashTh>
                    <DashTh icon="check" fill class="border-r-0!">{{
                        $t('Status')
                    }}</DashTh>
                </template>
                <DashTr v-for="backup in backups" :key="backup.id">
                    <DashTd first>
                        <span
                            class="min-w-0 truncate font-medium tracking-[-0.01em] text-fg-primary"
                            :title="backup.serviceName"
                            >{{ backup.serviceName }}</span
                        >
                    </DashTd>
                    <DashTd class="when-col">
                        <span
                            :title="
                                backup.createdAt
                                    ? new Date(
                                          backup.createdAt,
                                      ).toLocaleString()
                                    : undefined
                            "
                            >{{ timeAgo(backup.createdAt) }}</span
                        >
                    </DashTd>
                    <DashTd class="size-col">
                        <span
                            class="font-ui-mono text-[12px] text-fg-tertiary"
                            >{{
                                backup.bytes ? bytesLabel(backup.bytes) : '–'
                            }}</span
                        >
                    </DashTd>
                    <DashTd class="destination-col">
                        <span
                            class="min-w-0 truncate"
                            :title="backup.destination ?? undefined"
                            >{{ backup.destination ?? '–' }}</span
                        >
                    </DashTd>
                    <DashTd class="status-col border-r-0!">
                        <StatusBadge
                            :status="status(backup.state).status"
                            :label="status(backup.state).label"
                        />
                        <span
                            v-if="backup.verify"
                            class="shrink-0 text-[11.5px]/4 whitespace-nowrap"
                            :class="
                                backup.verify.outcome === 'failed'
                                    ? 'text-status-down'
                                    : backup.verify.outcome === 'passed'
                                      ? 'text-fg-tertiary'
                                      : 'text-fg-muted'
                            "
                            :title="verifyTitle(backup.verify)"
                            >{{ verifyLabel(backup.verify) }}</span
                        >
                        <span
                            v-if="backup.error"
                            class="max-w-[320px] min-w-0 truncate text-[12px] text-fg-muted"
                            :title="backup.error"
                            >{{ backup.error }}</span
                        >
                    </DashTd>
                </DashTr>
            </DashTable>
            <p
                v-else
                class="border-t-[0.5px] border-edge-row px-[18px] py-3 text-[13px]/5 text-fg-muted"
            >
                {{
                    backup.schedule === 'off'
                        ? $t(
                              'No backups yet. Pick a schedule and a destination in Backups.',
                          )
                        : $t('No backups yet. The first runs on schedule.')
                }}
            </p>
        </BoxSection>
    </div>
</template>

<style>
@media (width >= 40rem) {
    .machine-backups-table {
        container-type: inline-size;
    }

    .machine-backups-table > table {
        min-width: 0;
    }

    .machine-backups-table th.destination-col {
        width: 16%;
        min-width: 0;
    }

    .machine-backups-table th.status-col {
        width: 40%;
        min-width: 0;
    }

    .machine-backups-table th.fit-head {
        width: 1px;
        min-width: 0;
    }

    /* Service takes what is left; service, destination and status truncate inside their columns. */
    .machine-backups-table td:first-child,
    .machine-backups-table td.destination-col,
    .machine-backups-table td.status-col {
        max-width: 0;
    }

    .machine-backups-table td:first-child > div,
    .machine-backups-table td.destination-col > div,
    .machine-backups-table td.status-col > div {
        overflow: hidden;
    }

    @container (width < 780px) {
        .machine-backups-table .size-col {
            display: none;
        }
    }

    @container (width < 680px) {
        .machine-backups-table .destination-col {
            display: none;
        }
    }

    @container (width < 560px) {
        .machine-backups-table .when-col {
            display: none;
        }
    }
}
</style>
