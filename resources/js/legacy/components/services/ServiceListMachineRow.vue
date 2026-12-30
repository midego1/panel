<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { ListMachine } from '@/components/services/serviceList';

/** The machine the services under it run on, in Look A's table row style. */
const { machine, count, failing, open, canDeploy } = defineProps<{
    machine: ListMachine;
    href: string;
    columns: number;
    count: number;
    failing: number;
    open: boolean;
    canDeploy: boolean;
}>();

defineEmits<{ toggle: []; deploy: [] }>();

const offline = computed(() => machine.connection === 'offline');
</script>

<template>
    <tr class="cursor-pointer bg-surface-card-footer" @click="$emit('toggle')">
        <td :colspan="columns" class="border-b-[0.5px] border-b-edge p-0">
            <div
                class="sticky left-0 flex h-[44px] min-w-0 items-center gap-2.5 pr-3.5 pl-5 text-[13px]/5"
            >
                <span
                    class="size-1.5 shrink-0 rounded-full"
                    :class="offline ? 'bg-status-down' : 'bg-status-live'"
                    aria-hidden="true"
                />
                <Link
                    :href="href"
                    class="truncate font-medium tracking-[-0.01em] text-fg-primary hover:underline focus-visible:underline focus-visible:outline-none"
                    :title="machine.name"
                    @click.stop
                    >{{ machine.name }}</Link
                >
                <span class="truncate text-[12px]/4 text-fg-muted">
                    <template v-if="offline">
                        {{
                            machine.lastSeen
                                ? $t('Offline, seen :when', {
                                      when: machine.lastSeen,
                                  })
                                : $t('Offline')
                        }}
                    </template>
                    <template v-else>
                        {{
                            count === 1
                                ? $t('1 service')
                                : $t(':count services', {
                                      count: String(count),
                                  })
                        }}<span v-if="failing" class="text-status-down">{{
                            ', ' +
                            $t(':count failing', { count: String(failing) })
                        }}</span>
                    </template>
                </span>
                <span class="ml-auto flex shrink-0 items-center gap-1">
                    <DashButton
                        v-if="canDeploy"
                        size="sm"
                        :label="$t('Deploy here')"
                        @click.stop="$emit('deploy')"
                    />
                    <button
                        type="button"
                        class="flex size-7 cursor-pointer items-center justify-center rounded-md text-fg-muted hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                        :aria-expanded="open"
                        :aria-label="
                            open
                                ? $t('Hide the services on :name', {
                                      name: machine.name,
                                  })
                                : $t('Show the services on :name', {
                                      name: machine.name,
                                  })
                        "
                        @click.stop="$emit('toggle')"
                    >
                        <FilledIcon
                            :name="open ? 'chevron-down' : 'chevron-right'"
                            :size="14"
                        />
                    </button>
                </span>
            </div>
        </td>
    </tr>
</template>
