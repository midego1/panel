<script setup lang="ts">
import { computed } from 'vue';

/** Said in place of a list's rows when there are none: old Look A text, with a way to clear filters. */
const { title, clearable = false } = defineProps<{
    title: string;
    clearable?: boolean;
}>();

const emit = defineEmits<{ clear: [] }>();

defineSlots<{ default?: () => unknown }>();

const parts = computed(() => {
    const [, first, rest] =
        /^(.+?)(?:[.।]\s+|。|[.।]?$)(.*)$/.exec(title) ?? [];

    return { heading: first ?? title, detail: rest ?? '' };
});
</script>

<template>
    <div
        class="flex flex-col items-center gap-1.5 px-5 py-10 text-center text-[13px]/5 text-fg-muted"
    >
        <p>{{ parts.heading }}</p>
        <p v-if="parts.detail" class="text-fg-muted">{{ parts.detail }}</p>
        <button
            v-if="clearable"
            type="button"
            class="cursor-pointer font-medium text-fg-secondary underline underline-offset-2 hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
            @click="emit('clear')"
        >
            {{ $t('Clear filters') }}
        </button>
        <div v-if="$slots.default" class="mt-2">
            <slot />
        </div>
    </div>
</template>
