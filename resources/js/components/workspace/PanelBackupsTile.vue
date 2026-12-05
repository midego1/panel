<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import DashButton from '@/components/dash/DashButton.vue';
import { SelectMenu } from '@/components/ui/select';
import type { SelectMenuOption } from '@/components/ui/select';
import SettingsSection from '@/components/workspace/settings/SettingsSection.vue';
import { postJson } from '@/lib/install';
import { toast } from '@/lib/toast';
import { onWorkspace } from '@/lib/workspaceRoute';
import panelBackupRoutes from '@/routes/workspace/panel-backups';

export type PanelBackupsState = {
    frequency: 'daily' | 'weekly';
    time: string;
    weekday: number;
    keep: number;
    updater: boolean;
    offsite: {
        destinationId: number | null;
        destinationName: string | null;
        missing: boolean;
        keep: number;
        key: string | null;
        pendingKey: string | null;
        sentAt: string | null;
        failedAt: string | null;
        error: string | null;
        staleSince: string | null;
        destinations: { id: number; name: string; where: string }[];
    };
};

const props = defineProps<{ state: PanelBackupsState }>();

const page = usePage<{ workspace: { slug: string } }>();

const form = useForm({
    frequency: props.state.frequency,
    time: props.state.time,
    weekday: props.state.weekday,
    keep: props.state.keep,
    destination_id: props.state.offsite.destinationId,
    offsite_keep: props.state.offsite.keep,
});

watch(
    () => props.state,
    (next) => {
        form.defaults({
            frequency: next.frequency,
            time: next.time,
            weekday: next.weekday,
            keep: next.keep,
            destination_id: next.offsite.destinationId,
            offsite_keep: next.offsite.keep,
        });
        form.reset();
    },
);

const destinations = computed<SelectMenuOption<number | null>[]>(() => {
    const options: SelectMenuOption<number | null>[] = [
        { value: null, label: trans('Only on this server') },
        ...props.state.offsite.destinations.map((d) => ({
            value: d.id,
            label: `${d.name} (${d.where})`,
        })),
    ];
    const chosen = props.state.offsite;
    if (
        chosen.destinationId !== null &&
        !chosen.destinations.some((d) => d.id === chosen.destinationId)
    ) {
        options.push({
            value: chosen.destinationId,
            label: chosen.destinationName ?? '',
        });
    }

    return options;
});

// The recovery key is only ever in this response and on this page, until it's left.
const newKey = ref<string | null>(null);
const making = ref(false);

async function makeKey(): Promise<void> {
    if (
        props.state.offsite.key !== null &&
        !window.confirm(
            trans(
                'Make a new recovery key? Backups switch to it once you paste it back. Keep the old key too: the backups already sent still need it.',
            ),
        )
    ) {
        return;
    }
    making.value = true;
    try {
        const made = await postJson<{ key?: string; message?: string }>(
            onWorkspace(panelBackupRoutes.key(page.props.workspace.slug)).url,
            {},
        );
        if (!made.key) {
            throw new Error(made.message ?? trans('Couldn’t make a key.'));
        }
        newKey.value = made.key;
        pasted.value = '';
        confirmError.value = null;
        router.reload({ only: ['panelBackups'] });
    } catch (error) {
        toast.error((error as Error).message);
    } finally {
        making.value = false;
    }
}

async function copyKey(): Promise<void> {
    try {
        await navigator.clipboard.writeText(newKey.value ?? '');
        toast.success(trans('Copied.'));
    } catch {
        toast.error(trans('Couldn’t copy. Select it and copy it yourself.'));
    }
}

function downloadKey(): void {
    const text = [
        trans('ServerOS backup recovery key'),
        '',
        newKey.value ?? '',
        '',
        trans(
            'It opens the backups this install sends to a destination. Keep it away from the server. To restore, see Backups in the self-hosting docs.',
        ),
        '',
    ].join('\n');
    const link = document.createElement('a');
    link.href = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
    link.download = 'serveros-backup-recovery-key.txt';
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
}

// The key only counts once it's pasted back: proof it was saved.
const pasted = ref('');
const confirming = ref(false);
const confirmError = ref<string | null>(null);

async function confirmKey(): Promise<void> {
    confirming.value = true;
    confirmError.value = null;
    try {
        const done = await postJson<{
            fingerprint?: string;
            errors?: { key?: string[] };
            message?: string;
        }>(
            onWorkspace(panelBackupRoutes.confirmKey(page.props.workspace.slug))
                .url,
            { key: pasted.value },
        );
        if (!done.fingerprint) {
            confirmError.value =
                done.errors?.key?.[0] ??
                done.message ??
                trans('Couldn’t confirm the key.');

            return;
        }
        newKey.value = null;
        pasted.value = '';
        toast.success(trans('Backups use the new key from now on.'));
        router.reload({ only: ['panelBackups'] });
    } catch (error) {
        confirmError.value = (error as Error).message;
    } finally {
        confirming.value = false;
    }
}

const when = (iso: string): string => new Date(iso).toLocaleString();

const offsiteStatus = computed(() => {
    const offsite = props.state.offsite;
    const lines: { bad: boolean; text: string }[] = [];
    if (offsite.missing) {
        lines.push({
            bad: true,
            text: trans(
                'The destination chosen for these backups was removed, so nothing is sent. Choose another.',
            ),
        });
    }
    if (offsite.destinationId === null) {
        return lines;
    }
    if (offsite.error && offsite.failedAt) {
        lines.push({
            bad: true,
            text: trans('The last try, :when, failed: :error', {
                when: when(offsite.failedAt),
                error: offsite.error,
            }),
        });
    }
    if (offsite.staleSince) {
        lines.push({
            bad: true,
            text: trans(
                'Nothing has got there since :when. The server’s /var/log/serveros-panel-nightly.log says why.',
                { when: when(offsite.staleSince) },
            ),
        });
    }
    lines.push({
        bad: false,
        text: offsite.sentAt
            ? trans('Last sent :when.', { when: when(offsite.sentAt) })
            : trans('Nothing sent yet. The next backup goes there.'),
    });

    return lines;
});

const frequencies = computed<SelectMenuOption<'daily' | 'weekly'>[]>(() => [
    { value: 'daily', label: trans('Every day') },
    { value: 'weekly', label: trans('Every week') },
]);

// Cron counts Sunday as 0; the list starts on Monday.
const weekdays = computed<SelectMenuOption<number>[]>(() => [
    { value: 1, label: trans('Monday') },
    { value: 2, label: trans('Tuesday') },
    { value: 3, label: trans('Wednesday') },
    { value: 4, label: trans('Thursday') },
    { value: 5, label: trans('Friday') },
    { value: 6, label: trans('Saturday') },
    { value: 0, label: trans('Sunday') },
]);

const hint = computed(() =>
    [
        trans(
            'In the server’s time zone. Each backup has the database, storage and .env.',
        ),
        props.state.updater
            ? trans('The server picks up a change within a minute.')
            : trans(
                  'The server picks up a change after its next backup, or right away with serveros-panel schedule.',
              ),
    ].join(' '),
);

function save(): void {
    form.put(
        onWorkspace(panelBackupRoutes.update(page.props.workspace.slug)).url,
        { preserveScroll: true, only: ['panelBackups'] },
    );
}

const fieldLabel =
    'text-[13px]/5 font-medium tracking-[-0.01em] text-fg-primary';
const select =
    'h-[34px] w-full rounded-[7px] border-[0.5px] border-edge-row bg-surface-field px-2.5 text-[13px]/5 text-fg-primary shadow-[inset_0_1px_2px_rgb(0_0_0/0.4)] transition-colors hover:border-edge-strong';
</script>

<template>
    <SettingsSection
        id="backups"
        icon="zip-fill"
        :title="$t('Backups')"
        :description="
            $t('When the server backs up ServerOS, and how many it keeps.')
        "
        :padded="false"
    >
        <form
            id="panel-backups-form"
            class="dash-card-row"
            @submit.prevent="save"
        >
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="flex flex-col gap-2">
                    <label for="panel-backups-frequency" :class="fieldLabel">{{
                        $t('How often')
                    }}</label>
                    <SelectMenu
                        id="panel-backups-frequency"
                        v-model="form.frequency"
                        :options="frequencies"
                        :class="select"
                    />
                    <InputError :message="form.errors.frequency" />
                </div>
                <div
                    v-if="form.frequency === 'weekly'"
                    class="flex flex-col gap-2"
                >
                    <label for="panel-backups-weekday" :class="fieldLabel">{{
                        $t('Day')
                    }}</label>
                    <SelectMenu
                        id="panel-backups-weekday"
                        v-model="form.weekday"
                        :options="weekdays"
                        :class="select"
                    />
                    <InputError :message="form.errors.weekday" />
                </div>
                <div class="flex flex-col gap-2">
                    <label for="panel-backups-time" :class="fieldLabel">{{
                        $t('At')
                    }}</label>
                    <div class="dash-field">
                        <input
                            id="panel-backups-time"
                            v-model="form.time"
                            type="time"
                            name="time"
                            required
                        />
                    </div>
                    <InputError :message="form.errors.time" />
                </div>
                <div class="flex flex-col gap-2">
                    <label for="panel-backups-keep" :class="fieldLabel">{{
                        $t('Backups to keep')
                    }}</label>
                    <div class="dash-field">
                        <input
                            id="panel-backups-keep"
                            v-model.number="form.keep"
                            type="number"
                            name="keep"
                            min="1"
                            max="365"
                            required
                        />
                    </div>
                    <InputError :message="form.errors.keep" />
                </div>
                <div class="flex flex-col gap-2">
                    <label
                        for="panel-backups-destination"
                        :class="fieldLabel"
                        >{{ $t('Also send to') }}</label
                    >
                    <SelectMenu
                        id="panel-backups-destination"
                        v-model="form.destination_id"
                        :options="destinations"
                        :class="select"
                    />
                    <InputError :message="form.errors.destination_id" />
                </div>
                <div
                    v-if="form.destination_id !== null"
                    class="flex flex-col gap-2"
                >
                    <label
                        for="panel-backups-offsite-keep"
                        :class="fieldLabel"
                        >{{ $t('Backups to keep there') }}</label
                    >
                    <div class="dash-field">
                        <input
                            id="panel-backups-offsite-keep"
                            v-model.number="form.offsite_keep"
                            type="number"
                            name="offsite_keep"
                            min="1"
                            max="365"
                            required
                        />
                    </div>
                    <InputError :message="form.errors.offsite_keep" />
                </div>
            </div>
            <p
                class="text-[12.5px]/[18px] tracking-[-0.005em] text-fg-tertiary"
            >
                {{ hint }}
            </p>
            <p
                v-for="line in offsiteStatus"
                :key="line.text"
                class="text-[12.5px]/[18px] tracking-[-0.005em]"
                :class="line.bad ? 'text-status-down' : 'text-fg-tertiary'"
            >
                {{ line.text }}
            </p>
            <p
                v-if="
                    state.offsite.destinations.length === 0 &&
                    state.offsite.destinationId === null
                "
                class="text-[12.5px]/[18px] tracking-[-0.005em] text-fg-tertiary"
            >
                {{
                    $t(
                        'To keep a copy off the server, add an S3 destination in Backups › Destinations.',
                    )
                }}
            </p>
        </form>

        <div class="dash-card-row flex flex-col gap-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex min-w-0 flex-col gap-1">
                    <span :class="fieldLabel">{{ $t('Recovery key') }}</span>
                    <p
                        class="text-[12.5px]/[18px] tracking-[-0.005em] text-fg-tertiary"
                    >
                        {{
                            state.offsite.key
                                ? $t(
                                      'Backups sent to a destination are encrypted with key :key. ServerOS keeps only the half that locks them, so only the key can open them.',
                                      { key: state.offsite.key },
                                  )
                                : $t(
                                      'Backups are encrypted before they leave the server, .env included. Make a key to send them to a destination.',
                                  )
                        }}
                    </p>
                </div>
                <DashButton
                    size="sm"
                    :label="
                        state.offsite.key
                            ? $t('Make a new key')
                            : $t('Make a recovery key')
                    "
                    :loading="making"
                    @click="makeKey"
                />
            </div>
            <div
                v-if="newKey"
                class="flex flex-col gap-2 rounded-[7px] border-[0.5px] border-edge-row bg-surface-field p-3"
            >
                <p
                    class="text-[12.5px]/[18px] font-medium tracking-[-0.005em] text-fg-primary"
                >
                    {{
                        $t(
                            'Save this key now, somewhere off this server. It won’t be shown again, and without it nobody can open these backups, you included.',
                        )
                    }}
                </p>
                <code
                    class="text-[12.5px]/[18px] break-all text-fg-primary select-all"
                    >{{ newKey }}</code
                >
                <div class="flex gap-2">
                    <DashButton
                        size="sm"
                        icon="copy"
                        :label="$t('Copy')"
                        @click="copyKey"
                    />
                    <DashButton
                        size="sm"
                        :label="$t('Download')"
                        @click="downloadKey"
                    />
                </div>
            </div>
            <form
                v-if="newKey || state.offsite.pendingKey"
                class="flex flex-col gap-2"
                @submit.prevent="confirmKey"
            >
                <label for="panel-backups-confirm-key" :class="fieldLabel">{{
                    newKey
                        ? $t(
                              'Paste the key here to show it’s saved. Backups switch to it only then.',
                          )
                        : $t(
                              'Key :key was made but isn’t confirmed, so backups don’t use it yet. Paste it here, or make another.',
                              { key: state.offsite.pendingKey ?? '' },
                          )
                }}</label>
                <div class="flex gap-2">
                    <div class="dash-field min-w-0 flex-1">
                        <input
                            id="panel-backups-confirm-key"
                            v-model="pasted"
                            type="password"
                            autocomplete="off"
                            spellcheck="false"
                            required
                        />
                    </div>
                    <DashButton
                        size="sm"
                        type="submit"
                        :label="$t('Confirm')"
                        :loading="confirming"
                    />
                </div>
                <InputError :message="confirmError ?? undefined" />
            </form>
        </div>

        <template #footer>
            <DashButton
                variant="primary"
                type="submit"
                form="panel-backups-form"
                :label="$t('Save')"
                :loading="form.processing"
            />
        </template>
    </SettingsSection>
</template>
