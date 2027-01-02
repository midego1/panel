<script setup lang="ts">
import BoxSection from '@/components/dash/BoxSection.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { Capability } from '@/components/integrations/integrations';

defineProps<{
    usage: string[];
    capabilities: Capability[];
}>();

const box = {
    panelClass: 'gap-2.5 px-[13px] py-3',
    classicClass:
        'flex flex-col gap-2.5 border-t-[0.5px] border-edge-tabs pt-[18px]',
    classicHead: 'flex items-center gap-2',
    classicTitle:
        'text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary',
};
</script>

<template>
    <BoxSection
        v-if="usage.length"
        v-bind="box"
        icon="layers-fill"
        :title="$t('Used for')"
    >
        <p
            v-for="line in usage"
            :key="line"
            class="text-[13px]/5 text-fg-tertiary"
        >
            {{ line }}
        </p>
    </BoxSection>

    <BoxSection v-bind="box" icon="setup-fill" :title="$t('What it can do')">
        <div
            v-for="capability in capabilities"
            :key="capability.key"
            class="flex items-start gap-2"
        >
            <FilledIcon
                name="check"
                :size="14"
                class="mt-[3px] text-status-live"
            />
            <span class="flex min-w-0 flex-col">
                <span class="text-[13px]/5 text-fg-secondary">{{
                    capability.label
                }}</span>
                <span class="text-[12px]/4 text-fg-muted">{{
                    capability.description
                }}</span>
            </span>
        </div>
    </BoxSection>
</template>
