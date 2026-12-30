<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import {
    computed,
    defineAsyncComponent,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import { seconds, shortSha, triggerLabel } from '@/components/apps/appTypes';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import EmptyArt from '@/components/dash/EmptyArt.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import TablePagination from '@/components/dash/TablePagination.vue';
import DeploymentPanel from '@/components/deployments/DeploymentPanel.vue';
import {
    byDay,
    failingIds,
    foldTries,
    hasFailed,
    isGoing,
    newestIds,
    reason,
} from '@/components/deployments/deployments';
import type { Deployment } from '@/components/deployments/deployments';
import DeployServiceButton from '@/components/services/DeployServiceButton.vue';
import type { ServiceTemplate } from '@/components/workspace/DeployServiceDialog.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import { usePagination } from '@/composables/usePagination';
import { useWhenVisible } from '@/composables/useWhenVisible';
import { deployBadge, deployUrl } from '@/lib/deployment';
import { timeAgo } from '@/lib/timeAgo';
import { onWorkspace } from '@/lib/workspaceRoute';
import servicesRoutes from '@/routes/workspace/services';
import type { Workspace, WorkspaceAccess } from '@/types';

type Filter = 'all' | 'going' | 'failed';

const props = defineProps<{
    workspace: Workspace;
    deploys: Deployment[];
    limit: number;
    machines: { id: number; name: string; connection: string }[];
    templates: ServiceTemplate[];
    deployEnabled: boolean;
}>();

const DeployServiceDialog = defineAsyncComponent(
    () => import('@/components/workspace/DeployServiceDialog.vue'),
);

const deployOpen = ref(false);
const deployMachine = ref<number | null>(null);

function deployTo(id: number): void {
    deployMachine.value = id;
    deployOpen.value = true;
}

const page = usePage<{ workspaceAccess: WorkspaceAccess | null }>();
const canManage = computed(
    () =>
        page.props.workspaceAccess?.permissions.includes('manage-machines') ??
        false,
);

const GOING = ['queued', 'running'];
const FAILED = ['failed', 'timed_out', 'refused', 'stale'];

const filter = ref<Filter>('all');
const search = ref('');
const searchWell =
    useTemplateRef<InstanceType<typeof SearchWell>>('searchWell');

const going = (row: Deployment): boolean => GOING.includes(row.state);
const failed = (row: Deployment): boolean => FAILED.includes(row.state);

const failing = computed(() => failingIds(props.deploys));
const pills = computed(() => [
    {
        value: 'all' as const,
        label: trans('All'),
        count: props.deploys.length,
    },
    {
        value: 'going' as const,
        label: trans('In progress'),
        count: props.deploys.filter(going).length,
    },
    {
        value: 'failed' as const,
        label: trans('Needs fixing'),
        count: failing.value.size,
    },
]);

const needle = computed(() => search.value.trim().toLowerCase());

function clearFilters(): void {
    filter.value = 'all';
    search.value = '';
}

const shown = computed(() =>
    props.deploys
        .filter((row) =>
            filter.value === 'going'
                ? going(row)
                : filter.value === 'failed'
                  ? failing.value.has(row.id)
                  : true,
        )
        .filter(
            (row) =>
                !needle.value ||
                [
                    row.name,
                    row.service,
                    row.machine.name,
                    row.by,
                    row.repo,
                    row.branch,
                    row.image,
                    shortSha(row.commit),
                    triggerLabel(row.trigger, row.kind),
                    reason(row),
                ]
                    .join(' ')
                    .toLowerCase()
                    .includes(needle.value),
        ),
);

const entries = computed(() => foldTries(shown.value));
const {
    page: tablePage,
    pageSize,
    pages,
    paged,
    total,
} = usePagination(entries, 'deployments', [search, filter]);
const days = computed(() => byDay(paged.value));

const unfolded = ref<Set<string>>(new Set());
function toggle(id: string): void {
    const next = new Set(unfolded.value);
    if (!next.delete(id)) next.add(id);
    unfolded.value = next;
}

function version(row: Deployment): { text: string; mono: boolean } {
    if (row.logo || row.icon) {
        // Keep the old version cell; the app icon is shown in the App cell below.
    }
    const sha = shortSha(row.commit);
    if (sha) return { text: sha, mono: true };
    if (row.image) return { text: row.image, mono: true };

    return { text: '–', mono: false };
}

function duration(row: Deployment): string {
    if (row.durationSecs !== null) return seconds(row.durationSecs);

    return isGoing(row) ? trans('Going') : '–';
}

function appUrl(row: Deployment): string {
    return deployUrl(
        props.workspace.slug,
        row.machine.id,
        `app:${row.service}`,
    );
}

const panelOpen = ref(false);
const openId = ref<string | null>(null);
const openRow = computed(
    () => props.deploys.find((row) => row.id === openId.value) ?? null,
);
const newest = computed(() => newestIds(props.deploys));
const reachable = computed(
    () =>
        props.deployEnabled &&
        ['online', 'degraded'].includes(
            props.machines.find(
                (machine) => machine.id === openRow.value?.machine.id,
            )?.connection ?? '',
        ),
);

function open(row: Deployment, event?: MouseEvent | KeyboardEvent): void {
    if (event && (event.metaKey || event.ctrlKey)) {
        window.open(
            row.serviceKey
                ? deployUrl(
                      props.workspace.slug,
                      row.machine.id,
                      row.serviceKey,
                  )
                : appUrl(row),
            '_blank',
        );

        return;
    }
    openId.value = row.id;
    panelOpen.value = true;
}

function follow(jobId: string): void {
    clearFilters();
    router.reload({
        only: ['deploys'],
        onSuccess: () => (openId.value = jobId),
    });
}

function onKeydown(event: KeyboardEvent): void {
    const target = event.target as HTMLElement | null;
    const typing =
        target?.isContentEditable ||
        ['INPUT', 'TEXTAREA', 'SELECT'].includes(target?.tagName ?? '');

    if (event.key === '/' && !typing && !event.metaKey && !event.ctrlKey) {
        event.preventDefault();
        searchWell.value?.focus();
    }
}

// While a deploy is going, check back often so its state moves on here.
const anyGoing = computed(() => props.deploys.some(isGoing));
const whenVisible = useWhenVisible();
let timer: ReturnType<typeof setTimeout> | undefined;

function poll(): void {
    clearTimeout(timer);
    if (!anyGoing.value) return;
    timer = setTimeout(
        () =>
            whenVisible(() =>
                router.reload({ only: ['deploys'], onFinish: poll }),
            ),
        5000,
    );
}

watch(anyGoing, poll);

onMounted(() => {
    window.addEventListener('keydown', onKeydown);
    poll();
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    clearTimeout(timer);
});
</script>

<template>
    <Head :title="$t('Deployments')" />

    <DashHeader :crumbs="[{ label: $t('Deployments') }]">
        <template v-if="machines.length" #actions>
            <DeployServiceButton
                :machines="machines"
                :deploy-enabled="deployEnabled"
                @deploy="deployTo"
            />
        </template>
    </DashHeader>

    <div
        v-if="deploys.length === 0"
        class="flex min-h-full flex-col items-center justify-center px-6 py-16 text-center"
    >
        <EmptyArt kind="drop" />
        <h2
            class="mt-6 text-[15px]/6 font-medium tracking-[-0.01em] text-fg-primary"
        >
            {{ $t('No deploys yet') }}
        </h2>
        <p class="mt-1 max-w-sm text-[13px]/5 text-pretty text-fg-tertiary">
            {{
                $t(
                    'Deploy an app from a Git repository or the library, and every deploy and rollback of it shows up here.',
                )
            }}
        </p>
        <DashButton
            class="mt-5"
            variant="primary"
            :label="$t('Go to Services')"
            :href="onWorkspace(servicesRoutes.index(workspace.slug)).url"
        />
    </div>

    <template v-else>
        <div class="flex min-h-14 flex-wrap items-center gap-2 px-5 py-3">
            <SearchWell
                ref="searchWell"
                v-model="search"
                :placeholder="$t('Search deploys')"
                :width="260"
                shortcut="/"
                class="max-sm:w-full!"
            />
            <FilterPills
                v-model="filter"
                :options="pills"
                :label="$t('Show')"
            />
        </div>

        <DashTable class="border-t-[0.5px] border-edge-tabs">
            <template #head>
                <DashTh icon="history" :width="150" :fit-width="108" first>{{
                    $t('When')
                }}</DashTh>
                <DashTh icon="layers-fill" :fit-width="190" fill>{{
                    $t('App')
                }}</DashTh>
                <DashTh icon="code-fill" :width="200" :fit-width="110">{{
                    $t('Version')
                }}</DashTh>
                <DashTh icon="branch-fill" :width="140" :fit-width="105">{{
                    $t('Trigger')
                }}</DashTh>
                <DashTh icon="user-fill" :width="150" :fit-width="95">{{
                    $t('By')
                }}</DashTh>
                <DashTh icon="activity-fill" :width="160" :fit-width="105">{{
                    $t('State')
                }}</DashTh>
                <DashTh
                    icon="update-fill"
                    :width="110"
                    :fit-width="85"
                    :collapse="1"
                    class="border-r-0!"
                    >{{ $t('Took') }}</DashTh
                >
            </template>

            <template v-for="day in days" :key="day.key">
                <tr>
                    <th
                        colspan="7"
                        scope="rowgroup"
                        class="border-b-[0.5px] border-b-edge bg-surface-card-footer px-5 py-2 text-left text-[12px]/5 font-medium text-fg-muted"
                    >
                        {{ day.label }}
                    </th>
                </tr>
                <template v-for="{ row, tries } in day.entries" :key="row.id">
                    <DashTr
                        clickable
                        tabindex="0"
                        :selected="panelOpen && openId === row.id"
                        :aria-label="$t('Open :name', { name: row.name })"
                        @click="open(row, $event)"
                        @keydown.enter="open(row, $event)"
                    >
                        <DashTd first>
                            <span
                                class="text-fg-primary"
                                :title="
                                    row.createdAt
                                        ? new Date(
                                              row.createdAt,
                                          ).toLocaleString()
                                        : undefined
                                "
                                >{{ timeAgo(row.createdAt) }}</span
                            >
                        </DashTd>
                        <DashTd>
                            <span
                                class="max-w-[160px] shrink-0 truncate text-fg-primary"
                                :title="row.name"
                                >{{ row.name }}</span
                            >
                            <span
                                class="max-w-[200px] min-w-0 truncate text-fg-muted"
                                :title="row.machine.name"
                                >{{ row.machine.name }}</span
                            >
                        </DashTd>
                        <DashTd>
                            <span
                                class="max-w-[180px] min-w-0 truncate"
                                :class="
                                    version(row).mono
                                        ? 'font-ui-mono text-[12px] text-fg-muted'
                                        : 'text-fg-muted'
                                "
                                :title="row.commit ?? row.image ?? undefined"
                                >{{ version(row).text }}</span
                            >
                        </DashTd>
                        <DashTd>
                            {{ triggerLabel(row.trigger, row.kind) }}
                            <span v-if="row.noCache" class="text-fg-muted">{{
                                $t('· no cache')
                            }}</span>
                        </DashTd>
                        <DashTd>{{ row.by ?? '–' }}</DashTd>
                        <DashTd>
                            <StatusBadge
                                v-bind="deployBadge(row)"
                                :label="
                                    row.live
                                        ? $t('Live')
                                        : deployBadge(row).label
                                "
                                :muted="
                                    hasFailed(row)
                                        ? !failing.has(row.id)
                                        : row.state === 'succeeded' && !row.live
                                "
                            />
                            <span
                                v-if="reason(row)"
                                class="truncate text-fg-muted"
                                :title="reason(row) ?? undefined"
                                >{{ reason(row) }}</span
                            >
                        </DashTd>
                        <DashTd class="border-r-0!">
                            <span
                                class="font-ui-mono text-[12px] text-fg-tertiary"
                                >{{ duration(row) }}</span
                            >
                        </DashTd>
                    </DashTr>
                    <tr v-if="tries.length">
                        <td
                            colspan="7"
                            class="border-b-[0.5px] border-b-edge p-0"
                        >
                            <button
                                type="button"
                                class="flex h-9 w-full cursor-pointer items-center gap-1.5 pl-[54px] text-[12.5px]/4 text-fg-muted hover:text-fg-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
                                :aria-expanded="unfolded.has(row.id)"
                                @click="toggle(row.id)"
                            >
                                <FilledIcon
                                    :name="
                                        unfolded.has(row.id)
                                            ? 'chevron-down'
                                            : 'chevron-right'
                                    "
                                    :size="13"
                                />
                                {{
                                    tries.length === 1
                                        ? $t('1 earlier try failed too')
                                        : $t(
                                              ':count earlier tries failed too',
                                              { count: String(tries.length) },
                                          )
                                }}
                            </button>
                        </td>
                    </tr>
                    <template v-if="unfolded.has(row.id)">
                        <DashTr
                            v-for="attempt in tries"
                            :key="attempt.id"
                            clickable
                            tabindex="0"
                            :selected="panelOpen && openId === attempt.id"
                            @click="open(attempt, $event)"
                            @keydown.enter="open(attempt, $event)"
                        >
                            <DashTd first>
                                <span class="text-fg-muted">{{
                                    timeAgo(attempt.createdAt)
                                }}</span>
                            </DashTd>
                            <DashTd>
                                <span class="text-fg-muted">{{
                                    $t('Earlier try')
                                }}</span>
                            </DashTd>
                            <DashTd>
                                <span
                                    class="max-w-[180px] min-w-0 truncate font-ui-mono text-[12px] text-fg-muted"
                                    >{{ version(attempt).text }}</span
                                >
                            </DashTd>
                            <DashTd>{{
                                triggerLabel(attempt.trigger, attempt.kind)
                            }}</DashTd>
                            <DashTd>{{ attempt.by ?? '–' }}</DashTd>
                            <DashTd>
                                <StatusBadge
                                    v-bind="deployBadge(attempt)"
                                    muted
                                />
                            </DashTd>
                            <DashTd class="border-r-0!">
                                <span
                                    class="font-ui-mono text-[12px] text-fg-tertiary"
                                    >{{ duration(attempt) }}</span
                                >
                            </DashTd>
                        </DashTr>
                    </template>
                </template>
            </template>
        </DashTable>
        <TablePagination
            v-model:page="tablePage"
            v-model:page-size="pageSize"
            :total="total"
            :pages="pages"
        />

        <p
            v-if="shown.length === 0"
            class="px-5 py-10 text-center text-[13px]/5 text-fg-muted"
        >
            {{
                needle
                    ? $t('No deploys match these filters.')
                    : filter === 'failed'
                      ? $t(
                            'Nothing needs fixing. Every app’s last deploy worked.',
                        )
                      : $t('Nothing is deploying right now.')
            }}
            <button
                v-if="needle"
                type="button"
                class="ml-1 cursor-pointer font-medium text-fg-secondary underline underline-offset-2 hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                @click="clearFilters"
            >
                {{ $t('Clear filters') }}
            </button>
        </p>
        <p
            v-else-if="deploys.length >= limit"
            class="px-5 py-4 text-center text-[12px]/4 text-fg-muted"
        >
            {{
                $t(
                    'Showing the latest :count deploys. Each app’s page has its full history.',
                    { count: String(limit) },
                )
            }}
        </p>
    </template>

    <DeploymentPanel
        v-model:open="panelOpen"
        :workspace-slug="workspace.slug"
        :row="openRow"
        :newest="openRow !== null && newest.has(openRow.id)"
        :can-manage="canManage"
        :reachable="reachable"
        @started="follow"
        @changed="router.reload({ only: ['deploys'] })"
    />

    <DeployServiceDialog
        v-if="deployMachine !== null"
        v-model:open="deployOpen"
        :templates="templates"
        :machine-id="deployMachine"
        @deployed="router.reload({ only: ['deploys'] })"
    />
</template>
