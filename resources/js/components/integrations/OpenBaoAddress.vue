<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { onWorkspace } from '@/lib/workspaceRoute';
import openBaoAddressRoutes from '@/routes/workspace/integrations/openbao-address';
import type { Workspace } from '@/types';

// Moves an account saved at an http address to https in place, keeping its allowed paths.
const { integrationId } = defineProps<{ integrationId: number }>();
const page = usePage<{ workspace: Workspace }>();
const url = computed(
    () =>
        onWorkspace(
            openBaoAddressRoutes.update({
                workspace: page.props.workspace.slug,
                integration: integrationId,
            }),
        ).url,
);

const open = ref(false);
const form = useForm({ url: '', secret: '' });
watch(open, (now) => {
    if (now) {
        form.reset();
        form.clearErrors();
    }
});

function save(): void {
    form.put(url.value, {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}

const field =
    'w-full rounded-[7px] border-[0.5px] border-edge-field bg-surface-field px-2.5 py-1.5 text-[13px]/5 text-fg-primary shadow-field outline-none placeholder:text-fg-faint focus:border-[rgba(51,97,255,0.7)]';
</script>

<template>
    <DashButton
        size="sm"
        class="mt-1.5 self-start"
        :label="$t('Use an https address')"
        @click="open = true"
    />

    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal gap-0 !rounded-[12px] p-0 font-ui text-fg-primary sm:max-w-[420px]"
        >
            <form class="flex flex-col" @submit.prevent="save">
                <div class="flex flex-col gap-0.5 px-5 pt-[18px] pb-4">
                    <DialogTitle
                        class="text-[16px]/6 font-medium tracking-[-0.01em]"
                        >{{ $t('Use an https address') }}</DialogTitle
                    >
                    <DialogDescription class="text-[13px]/5 text-fg-tertiary">
                        {{
                            $t(
                                'The account keeps its allowed paths, mount and sign-in. Paste the secret ID or token again: it’s only sent to the new address, and only once it answers over https.',
                            )
                        }}
                    </DialogDescription>
                </div>
                <div class="flex flex-col gap-1.5 px-5 pb-[18px]">
                    <input
                        v-model="form.url"
                        type="text"
                        autofocus
                        spellcheck="false"
                        :aria-label="$t('OpenBao address')"
                        :aria-invalid="!!form.errors.url"
                        placeholder="https://bao.example.com:8200"
                        :class="field"
                    />
                    <span
                        v-if="form.errors.url"
                        class="text-[12px]/4 text-status-down"
                        role="alert"
                        >{{ form.errors.url }}</span
                    >
                    <input
                        v-model="form.secret"
                        type="password"
                        autocomplete="off"
                        :aria-label="$t('AppRole secret ID or token')"
                        :aria-invalid="!!form.errors.secret"
                        :placeholder="$t('Paste the secret ID or token')"
                        :class="field"
                    />
                    <span
                        v-if="form.errors.secret"
                        class="text-[12px]/4 text-status-down"
                        role="alert"
                        >{{ form.errors.secret }}</span
                    >
                </div>
                <div
                    class="flex justify-end gap-2 border-t-[0.5px] border-edge bg-surface-card-footer py-3 pr-4 pl-5"
                >
                    <DashButton :label="$t('Cancel')" @click="open = false" />
                    <DashButton
                        type="submit"
                        variant="primary"
                        :label="$t('Check and save')"
                        :loading="form.processing"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
