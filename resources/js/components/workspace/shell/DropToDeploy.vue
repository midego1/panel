<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { archiveName, fromDrop } from '@/components/deploy/zip';
import type { PickedFile } from '@/components/deploy/zip';
import DashButton from '@/components/dash/DashButton.vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import DeployServiceDialog from '@/components/workspace/DeployServiceDialog.vue';
import {
    carriesFiles,
    dragDepth,
    overAssistant,
    overlayInset,
} from '@/lib/fileDrag';
import { toast } from '@/lib/toast';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';
import type { ServiceTemplate } from '@/components/workspace/DeployServiceDialog.vue';

// Drop a folder or a .zip anywhere on the new dashboard to deploy it: pick the machine, then
// the usual deploy dialog takes over with the files already in it (packed, uploaded, looked at).

type RailState = 'online' | 'offline' | 'restart' | 'waiting';
type RailMachine = { id: number; name: string; state: RailState };

const page = usePage<{
    workspace?: { slug: string };
    rail?: { machines: RailMachine[]; more: number } | null;
    workspaceAccess: { permissions: string[] } | null;
}>();

const canManage = computed(
    () =>
        page.props.workspaceAccess?.permissions.includes('manage-machines') ??
        false,
);
const slug = computed(() => page.props.workspace?.slug ?? '');
const machines = computed(() => page.props.rail?.machines ?? []);
const usable = (machine: RailMachine): boolean =>
    machine.state === 'online' || machine.state === 'restart';

const dragging = ref(false);
const depth = dragDepth();

// With Ask AI open the overlay covers only the page to its left, so the panel stays readable and
// keeps its own drop state. `inset` is how far in from the right edge of the window the overlay stops;
// it is read from the open panel itself, so it follows the panel being resized or expanded.
const inset = ref(0);
let panel: HTMLElement | null = null;
const panelWatcher =
    typeof ResizeObserver === 'undefined'
        ? null
        : new ResizeObserver(() => measurePanel());

function measurePanel(): void {
    const box = panel?.getBoundingClientRect();
    inset.value = overlayInset(
        panel && box
            ? { left: box.left, width: box.width, inert: panel.inert }
            : null,
        document.documentElement.clientWidth,
    );
}

function watchPanel(): void {
    panel = document.getElementById('assistant-panel');
    if (panel) panelWatcher?.observe(panel);
    measurePanel();
    window.addEventListener('resize', measurePanel);
}

function unwatchPanel(): void {
    panelWatcher?.disconnect();
    window.removeEventListener('resize', measurePanel);
    panel = null;
}

watch(dragging, (isDragging) => (isDragging ? watchPanel() : unwatchPanel()));

const files = ref<PickedFile[] | null>(null);
const picking = ref(false);
const chosen = ref<number | null>(null);
const loading = ref(false);
const deploy = ref<{ machineId: number; templates: ServiceTemplate[] } | null>(
    null,
);
const deployOpen = ref(false);

const name = computed(() => {
    const picked = files.value ?? [];
    if (picked.length === 1) return picked[0].file.name;
    const archive = archiveName(picked);

    return archive === 'app.zip'
        ? trans(':count files', { count: String(picked.length) })
        : archive.replace(/\.zip$/, '');
});

const STATE_LABEL: Record<RailState, string> = {
    online: trans('Online'),
    restart: trans('Restart needed'),
    offline: trans('Offline'),
    waiting: trans('Not connected yet'),
};

// Another dialog (like Deploy service, which takes drops itself) keeps its own drops.
function dialogOpen(): boolean {
    return (
        document.querySelector('[role="dialog"][data-state="open"]') !== null
    );
}

// The Ask AI panel takes its own drops (as attachments), so nothing here sees a drag inside it.
// Its enters and leaves are skipped as a pair, and one that slips through (the drag started
// over the panel, say) ends the overlay instead of leaving it up.
function leaveForAssistant(event: DragEvent): boolean {
    if (!overAssistant(event.target)) return false;
    depth.reset();
    dragging.value = false;

    return true;
}

function onEnter(event: DragEvent): void {
    if (!canManage.value || !carriesFiles(event.dataTransfer?.types)) return;
    if (leaveForAssistant(event)) return;
    if (!dragging.value && dialogOpen()) return;
    depth.enter();
    dragging.value = true;
}

function onOver(event: DragEvent): void {
    if (!dragging.value) return;
    if (leaveForAssistant(event)) return;
    event.preventDefault();
    if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy';
}

function onLeave(event: DragEvent): void {
    if (!dragging.value || overAssistant(event.target)) return;
    if (!depth.leave()) dragging.value = false;
}

async function onDrop(event: DragEvent): Promise<void> {
    if (!dragging.value) return;
    depth.reset();
    dragging.value = false;
    if (event.defaultPrevented || overAssistant(event.target)) return;
    event.preventDefault();

    const picked = await fromDrop(event.dataTransfer);
    if (!picked.length) return;
    files.value = picked;
    chosen.value = machines.value.find(usable)?.id ?? null;
    picking.value = true;
}

async function proceed(): Promise<void> {
    const machineId = chosen.value;
    if (machineId === null || loading.value) return;
    loading.value = true;
    try {
        const response = await fetch(
            onWorkspace(
                machinesRoutes.deploy.templates({
                    workspace: slug.value,
                    machine: machineId,
                }),
            ).url,
            {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            },
        );
        if (!response.ok) throw new Error(String(response.status));
        deploy.value = {
            machineId,
            templates: (await response.json()).templates ?? [],
        };
        picking.value = false;
        deployOpen.value = true;
    } catch {
        toast.error(trans('Couldn’t load the templates. Try again.'));
    } finally {
        loading.value = false;
    }
}

watch(deployOpen, (isOpen) => {
    if (!isOpen) {
        files.value = null;
        setTimeout(() => (deploy.value = null), 300);
    }
});
watch(picking, (isOpen) => {
    if (!isOpen && !deployOpen.value && !loading.value) files.value = null;
});

onMounted(() => {
    window.addEventListener('dragenter', onEnter);
    window.addEventListener('dragover', onOver);
    window.addEventListener('dragleave', onLeave);
    window.addEventListener('drop', onDrop);
});
onBeforeUnmount(() => {
    unwatchPanel();
    window.removeEventListener('dragenter', onEnter);
    window.removeEventListener('dragover', onOver);
    window.removeEventListener('dragleave', onLeave);
    window.removeEventListener('drop', onDrop);
});
</script>

<template>
    <Transition
        enter-active-class="transition-opacity duration-150 ease-out"
        enter-from-class="opacity-0"
        leave-active-class="transition-opacity duration-150 ease-in"
        leave-to-class="opacity-0"
    >
        <div
            v-if="dragging"
            class="pointer-events-none fixed inset-y-0 left-0 z-[70] flex items-center justify-center bg-black/35 p-6 backdrop-blur-[2px]"
            :style="{ right: `${inset}px` }"
            aria-hidden="true"
        >
            <div
                class="flex h-full max-h-[420px] w-full max-w-[640px] flex-col items-center justify-center gap-3 rounded-[18px] border-2 border-dashed border-dash-blue/70 bg-surface-main/95 text-center shadow-[0_24px_64px_-12px_rgb(0_0_0/0.45)]"
            >
                <span
                    class="flex size-12 items-center justify-center rounded-[12px] bg-dash-blue text-white shadow-[inset_0_1px_0_rgb(255_255_255/0.25)]"
                >
                    <ReIcon name="upload" :size="22" />
                </span>
                <p
                    class="text-[17px]/6 font-medium tracking-[-0.01em] text-fg-primary"
                >
                    {{ $t('Drop to deploy') }}
                </p>
                <p class="text-[13px]/5 text-fg-tertiary">
                    {{ $t('A folder or a .zip. You pick the machine next.') }}
                </p>
            </div>
        </div>
    </Transition>

    <Dialog v-model:open="picking">
        <DialogContent
            class="ds-modal workspace-panel gap-0 p-0 font-ui text-fg-primary sm:max-w-[440px]"
        >
            <div class="flex flex-col gap-1 px-5 pt-5 pb-3">
                <DialogTitle
                    class="text-[16px]/6 font-medium tracking-[-0.01em]"
                    >{{ $t('Deploy :name', { name }) }}</DialogTitle
                >
                <DialogDescription class="text-[13px]/5 text-fg-tertiary">{{
                    $t('Pick the machine it runs on.')
                }}</DialogDescription>
            </div>

            <div
                v-if="machines.length"
                class="flex max-h-[320px] flex-col gap-0.5 overflow-y-auto px-3 pb-3"
                role="radiogroup"
                :aria-label="$t('Machine')"
            >
                <button
                    v-for="machine in machines"
                    :key="machine.id"
                    type="button"
                    role="radio"
                    :aria-checked="chosen === machine.id"
                    :disabled="!usable(machine)"
                    class="flex h-10 w-full items-center gap-3 rounded-[9px] px-2.5 text-left transition-colors focus-visible:outline-2 focus-visible:outline-(--ds-ring) enabled:cursor-pointer enabled:hover:bg-surface-hover disabled:opacity-50"
                    :class="{
                        'bg-surface-hover ring-[0.5px] ring-edge-strong':
                            chosen === machine.id,
                    }"
                    @click="chosen = machine.id"
                >
                    <span
                        class="flex size-4 shrink-0 items-center justify-center rounded-full border-[1.5px]"
                        :class="
                            chosen === machine.id
                                ? 'border-dash-blue'
                                : 'border-edge-strong'
                        "
                        aria-hidden="true"
                    >
                        <span
                            v-if="chosen === machine.id"
                            class="size-2 rounded-full bg-dash-blue"
                        />
                    </span>
                    <span
                        class="min-w-0 flex-1 truncate text-[13.5px]/5 text-fg-primary"
                        >{{ machine.name }}</span
                    >
                    <span class="shrink-0 text-[12px]/4 text-fg-muted">{{
                        STATE_LABEL[machine.state]
                    }}</span>
                </button>
            </div>
            <p v-else class="px-5 pb-4 text-[13px]/5 text-fg-tertiary">
                {{ $t('No machines yet') }}
            </p>

            <div
                class="flex items-center gap-3 border-t-[0.5px] border-edge-row px-5 py-3"
            >
                <p
                    class="min-w-0 flex-1 text-[12px]/4 text-fg-muted"
                    :class="{
                        'text-status-pending':
                            machines.length && !machines.some(usable),
                    }"
                >
                    {{
                        machines.length && !machines.some(usable)
                            ? $t('Deploying needs a machine that is online')
                            : $t('Dependencies and build folders are left out.')
                    }}
                </p>
                <DashButton :label="$t('Cancel')" @click="picking = false" />
                <DashButton
                    variant="primary"
                    :label="$t('Continue')"
                    :loading="loading"
                    :disabled="chosen === null"
                    @click="proceed"
                />
            </div>
        </DialogContent>
    </Dialog>

    <DeployServiceDialog
        v-if="deploy"
        v-model:open="deployOpen"
        :templates="deploy.templates"
        :machine-id="deploy.machineId"
        :files="files"
        @deployed="router.reload()"
    />
</template>
