<script setup lang="ts">
import { CircleCheck, CircleMinus } from '@lucide/vue';
import { computed } from 'vue';
import { backupVerifyBadge } from './backups';
import type { BackupVerify } from './backups';

const props = defineProps<{
    state: string | null | undefined;
    verify: BackupVerify | null | undefined;
}>();

const mark = computed(() => {
    const check = backupVerifyBadge(props.state, props.verify);

    return check && check.kind !== 'failed' ? check : null;
});
</script>

<template>
    <span
        v-if="mark"
        class="inline-flex shrink-0 items-center"
        :class="mark.kind === 'passed' ? 'text-fg-muted' : 'text-fg-tertiary'"
        role="img"
        :aria-label="mark.title"
        :title="mark.title"
    >
        <component
            :is="mark.kind === 'passed' ? CircleCheck : CircleMinus"
            class="size-3.5"
            :stroke-width="2"
            aria-hidden="true"
        />
    </span>
</template>
