<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import InputError from '@/components/InputError.vue';
import TintBadge from '@/components/summary/TintBadge.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { SelectMenu } from '@/components/ui/select';
import { workspacePath } from '@/lib/workspaceRoute';
import { size, when } from './backups';
import type {
    BackupMachine,
    BackupService,
    Destination,
    ServiceSchedule,
} from './backups';

const {
    machine,
    service,
    destinations,
    canManage,
    mostPerService = 5,
} = defineProps<{
    machine: BackupMachine | null;
    service: BackupService | null;
    destinations: Destination[];
    canManage: boolean;
    mostPerService?: number;
}>();

const open = defineModel<boolean>('open', { required: true });

const schedules = computed<ServiceSchedule[]>(() => service?.schedules ?? []);

const editing = ref<number | null>(null);
const form = ref({
    cron: '',
    destinationId: null as number | null,
    keep: '',
    prefix: '',
});
const errors = ref<Record<string, string>>({});
const processing = ref(false);
const adding = ref(false);

const destinationOptions = computed(() =>
    destinations.map((d) => ({
        value: d.id as number | null,
        label: d.name,
        disabled: d.machineId === machine?.id,
        hint:
            d.machineId === machine?.id ? trans('On this machine') : undefined,
    })),
);

function start(schedule: ServiceSchedule | null): void {
    errors.value = {};
    editing.value = schedule?.id ?? null;
    adding.value = schedule === null;
    form.value = schedule
        ? {
              cron: schedule.cron,
              destinationId: schedule.destinationId,
              keep:
                  schedule.keepChosen === null
                      ? ''
                      : String(schedule.keepChosen),
              prefix: schedule.prefix ?? '',
          }
        : {
              cron: '0 3 * * *',
              destinationId:
                  machine?.destinationId ??
                  destinations.find((d) => d.machineId !== machine?.id)?.id ??
                  null,
              keep: '',
              prefix: '',
          };
}

function stop(): void {
    editing.value = null;
    adding.value = false;
    errors.value = {};
}

// With none yet, the form is open straight away.
watch(open, (isOpen) => {
    if (!isOpen) return;
    if (canManage && !schedules.value.length) start(null);
    else stop();
});

const formOpen = computed(() => adding.value || editing.value !== null);

function base(): string {
    return workspacePath(`/machines/${machine?.id}/backup-schedules`);
}

const options = {
    preserveScroll: true,
    preserveState: true,
    only: ['machines'],
    onStart: () => (processing.value = true),
    onFinish: () => (processing.value = false),
};

function save(): void {
    if (!machine || !service) return;
    const body = {
        service: service.key,
        destination_id: form.value.destinationId,
        cron: form.value.cron.trim(),
        keep: form.value.keep === '' ? null : Number(form.value.keep),
        prefix: form.value.prefix.trim() || null,
    };
    const done = {
        ...options,
        onSuccess: () => stop(),
        onError: (bag: Record<string, string>) => (errors.value = bag),
    };
    if (editing.value === null) {
        router.post(base(), body, done);
    } else {
        router.put(`${base()}/${editing.value}`, body, done);
    }
}

function remove(schedule: ServiceSchedule): void {
    router.delete(`${base()}/${schedule.id}`, {
        ...options,
        onSuccess: () => {
            if (editing.value === schedule.id) stop();
        },
    });
}

function keepLabel(schedule: ServiceSchedule): string {
    // Only an S3 bucket removes the oldest, on a daemon that can.
    return schedule.prunes
        ? trans('Keeps the last :count', { count: String(schedule.keep) })
        : trans('Keeps every backup');
}

const labelClass = 'text-[12.5px]/4 text-(--ds-text-muted)';
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal font-ui text-foreground sm:max-w-lg"
        >
            <DialogHeader>
                <DialogTitle>{{
                    $t('Backup schedules for :name', {
                        name: String(service?.name ?? ''),
                    })
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Back up this database on its own schedule, on top of the machine’s. Add one for each destination that should keep a copy.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <p class="text-[12.5px]/5 text-fg-tertiary">
                {{
                    $t(
                        'Each run also leaves a copy on the machine. It counts toward the :count the machine keeps, so frequent runs can push its own backups off the machine.',
                        { count: String(machine?.keep ?? 7) },
                    )
                }}
            </p>

            <ul
                v-if="schedules.length"
                class="flex flex-col divide-y-[0.5px] divide-edge rounded-[8px] border-[0.5px] border-edge"
            >
                <li
                    v-for="schedule in schedules"
                    :key="schedule.id"
                    class="flex items-start gap-3 px-3 py-2.5"
                >
                    <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span class="flex min-w-0 items-center gap-2">
                            <span
                                class="font-ui-mono text-[12.5px]/4 text-fg-primary"
                                >{{ schedule.cron }}</span
                            >
                            <span
                                class="truncate text-[12.5px]/4 text-fg-secondary"
                                >{{
                                    $t('to :destination', {
                                        destination: schedule.destination,
                                    })
                                }}</span
                            >
                        </span>
                        <span
                            class="truncate font-ui-mono text-[11.5px]/4 text-fg-faint"
                            :title="schedule.path"
                            >{{ schedule.path }}</span
                        >
                        <span class="text-[12px]/4 text-fg-tertiary">
                            {{ keepLabel(schedule) }} ·
                            {{
                                $t('Next :when', {
                                    when: when(schedule.nextRunAt, true),
                                })
                            }}
                        </span>
                    </div>
                    <TintBadge
                        v-if="schedule.lastRun"
                        :tone="
                            schedule.lastRun.state === 'failed'
                                ? 'red'
                                : schedule.lastRun.state === 'succeeded'
                                  ? 'green'
                                  : 'grey'
                        "
                        :label="
                            schedule.lastRun.state === 'failed'
                                ? $t('Failed')
                                : schedule.lastRun.bytes
                                  ? size(schedule.lastRun.bytes)
                                  : when(schedule.lastRun.at)
                        "
                        :title="schedule.lastRun.error ?? undefined"
                    />
                    <span v-if="canManage" class="flex shrink-0 gap-1.5">
                        <DashButton
                            size="sm"
                            :label="$t('Edit')"
                            @click="start(schedule)"
                        />
                        <DashButton
                            size="sm"
                            variant="danger"
                            :label="$t('Remove')"
                            :disabled="processing"
                            @click="remove(schedule)"
                        />
                    </span>
                </li>
            </ul>
            <p v-else-if="!formOpen" class="text-[13px]/5 text-fg-muted">
                {{ $t('No schedules of its own yet.') }}
            </p>

            <form
                v-if="canManage && formOpen"
                class="flex flex-col gap-4"
                @submit.prevent="save"
            >
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="flex flex-col gap-1.5">
                        <label for="schedule-cron" :class="labelClass">{{
                            $t('When')
                        }}</label>
                        <Input
                            id="schedule-cron"
                            v-model="form.cron"
                            autocomplete="off"
                            spellcheck="false"
                            class="font-ui-mono text-[13px]"
                            required
                        />
                        <p class="text-[12px]/4 text-fg-tertiary">
                            {{
                                $t(
                                    'Cron, in UTC. 0 3 * * * is 03:00 every day. At least an hour apart.',
                                )
                            }}
                        </p>
                        <InputError :message="errors.cron" />
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label for="schedule-destination" :class="labelClass">{{
                            $t('Destination')
                        }}</label>
                        <SelectMenu
                            id="schedule-destination"
                            v-model="form.destinationId"
                            :options="destinationOptions"
                            :placeholder="$t('Choose one')"
                            class="ds-raised-button h-9 w-full text-[13px]"
                        />
                        <InputError :message="errors.destination_id" />
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label for="schedule-keep" :class="labelClass">
                            {{ $t('Kept at the destination') }}
                        </label>
                        <Input
                            id="schedule-keep"
                            v-model="form.keep"
                            type="number"
                            min="2"
                            max="90"
                            :placeholder="String(machine?.keep ?? 7)"
                            :disabled="!machine?.canChooseScheduleKeep"
                            class="text-[13px]"
                        />
                        <p class="text-[12px]/4 text-fg-tertiary">
                            {{
                                machine?.canChooseScheduleKeep
                                    ? $t('Empty keeps as many as the machine.')
                                    : $t(
                                          'As many as the machine. Update the daemon to change.',
                                      )
                            }}
                        </p>
                        <InputError :message="errors.keep" />
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label for="schedule-prefix" :class="labelClass">
                            {{ $t('Folder') }}
                            <span class="text-(--ds-text-faint)">{{
                                $t('optional')
                            }}</span>
                        </label>
                        <Input
                            id="schedule-prefix"
                            v-model="form.prefix"
                            placeholder="nightly/postgres"
                            autocomplete="off"
                            spellcheck="false"
                            class="font-ui-mono text-[13px]"
                        />
                        <InputError :message="errors.prefix" />
                    </div>
                </div>
                <InputError :message="errors.service" />
                <div class="flex justify-end gap-2">
                    <DashButton :label="$t('Cancel')" @click="stop" />
                    <DashButton
                        type="submit"
                        variant="primary"
                        :label="
                            editing === null ? $t('Add schedule') : $t('Save')
                        "
                        :loading="processing"
                        :disabled="!form.destinationId || !form.cron.trim()"
                    />
                </div>
            </form>
            <div
                v-else-if="canManage && schedules.length < mostPerService"
                class="flex justify-end"
            >
                <DashButton
                    :label="$t('Add schedule')"
                    :disabled="!destinations.length"
                    :title="
                        destinations.length
                            ? undefined
                            : $t('Add a destination first.')
                    "
                    @click="start(null)"
                />
            </div>
        </DialogContent>
    </Dialog>
</template>
