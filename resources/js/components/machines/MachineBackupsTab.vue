<script setup lang="ts">
import { CircleCheck, CircleMinus } from '@lucide/vue';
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
import { backupVerifyBadge, verifyMessage } from '@/components/backups/backups';
import type { BackupVerifyBadge } from '@/components/backups/backups';
import type { MachineOverviewData } from '@/components/machines/MachineOverview.vue';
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

type Run = MachineOverviewData['backups'][number];

function badge(run: Run): { status: DashStatus; label: string } {
    const check = backupVerifyBadge(run.state, run.verify);

    return check?.kind === 'failed'
        ? { status: 'down', label: check.label }
        : status(run.state);
}

function verifyMark(run: Run): BackupVerifyBadge | null {
    const check = backupVerifyBadge(run.state, run.verify);

    return check && check.kind !== 'failed' ? check : null;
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
                class="border-t-[0.5px] border-edge-row"
            >
                <template #head>
                    <DashTh icon="layers-fill" :width="260" first>{{
                        $t('Service')
                    }}</DashTh>
                    <DashTh icon="activity-fill" :width="160">{{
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
                            class="max-w-[240px] truncate font-medium tracking-[-0.01em] text-fg-primary"
                            :title="backup.serviceName"
                            >{{ backup.serviceName }}</span
                        >
                    </DashTd>
                    <DashTd>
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
                    <DashTd>
                        <span
                            class="font-ui-mono text-[12px] text-fg-tertiary"
                            >{{
                                backup.bytes ? bytesLabel(backup.bytes) : '–'
                            }}</span
                        >
                    </DashTd>
                    <DashTd>{{ backup.destination ?? '–' }}</DashTd>
                    <DashTd class="border-r-0!">
                        <StatusBadge
                            :status="badge(backup).status"
                            :label="badge(backup).label"
                        />
                        <span
                            v-if="verifyMark(backup)"
                            class="inline-flex shrink-0 items-center"
                            :class="
                                verifyMark(backup)?.kind === 'passed'
                                    ? 'text-fg-muted'
                                    : 'text-fg-tertiary'
                            "
                            role="img"
                            :aria-label="verifyMark(backup)?.title"
                            :title="verifyMark(backup)?.title"
                        >
                            <component
                                :is="
                                    verifyMark(backup)?.kind === 'passed'
                                        ? CircleCheck
                                        : CircleMinus
                                "
                                class="size-3.5"
                                :stroke-width="2"
                                aria-hidden="true"
                            />
                        </span>
                        <span
                            v-if="backup.error"
                            class="max-w-[320px] truncate text-[12px] text-fg-muted"
                            :title="backup.error"
                            >{{ backup.error }}</span
                        >
                        <span
                            v-else-if="
                                verifyMessage(backup.state, backup.verify)
                            "
                            class="max-w-[320px] truncate text-[12px] text-fg-muted"
                            :title="
                                verifyMessage(backup.state, backup.verify) ??
                                undefined
                            "
                            >{{
                                verifyMessage(backup.state, backup.verify)
                            }}</span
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
