<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashSwitch from '@/components/dash/DashSwitch.vue';
import DashTray from '@/components/dash/DashTray.vue';
import type { ServiceApp } from '@/components/service/serviceTypes';
import { networkMessage, responseError } from '@/lib/errors';
import { toast } from '@/lib/toast';
import { onWorkspace } from '@/lib/workspaceRoute';
import appsRoutes from '@/routes/workspace/apps';

const props = defineProps<{
    secrets: NonNullable<ServiceApp['secrets']>;
    workspaceSlug: string;
    machineId: number;
    app: string;
    canManage: boolean;
    canRedeploy: boolean;
    redeploying: boolean;
}>();

defineEmits<{ redeploy: [] }>();

const automatic = ref(props.secrets.automatic);
watch(
    () => props.secrets.automatic,
    (on) => (automatic.value = on),
);
const saving = ref(false);

async function saveAutomatic(on: boolean): Promise<void> {
    saving.value = true;
    const response = await fetch(
        onWorkspace(
            appsRoutes.settings({
                workspace: props.workspaceSlug,
                machine: props.machineId,
                service: props.app,
            }),
        ).url,
        {
            method: 'PUT',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN':
                    document.querySelector<HTMLMetaElement>(
                        'meta[name="csrf-token"]',
                    )?.content ?? '',
            },
            body: JSON.stringify({ redeploy_on_secret_change: on }),
        },
    ).catch(() => null);
    saving.value = false;
    if (!response?.ok) {
        automatic.value = !on;
        toast.error(
            response ? await responseError(response) : networkMessage(),
        );

        return;
    }
    router.reload({ only: ['app'] });
}

const row =
    'flex min-w-0 items-center gap-3 border-t-[0.5px] border-edge-tray-panel px-3.5 py-2.5 first:border-t-0';
</script>

<template>
    <DashTray
        icon="key-fill"
        :title="$t('Secrets')"
        :meta="secrets.account"
        panel-class="py-0.5"
    >
        <ul>
            <li v-if="secrets.newer.length" :class="row">
                <span class="min-w-0 flex-1 text-[13px]/5 text-fg-secondary">{{
                    $t(
                        'A secret this app uses changed in OpenBao (:secrets). Deploy it again to pick it up.',
                        { secrets: secrets.newer.join(', ') },
                    )
                }}</span>
                <DashButton
                    v-if="canManage"
                    size="sm"
                    variant="primary"
                    :label="$t('Deploy again')"
                    :loading="redeploying"
                    :disabled="
                        !canRedeploy || redeploying || secrets.gone.length > 0
                    "
                    @click="$emit('redeploy')"
                />
            </li>
            <li v-if="secrets.gone.length" :class="row">
                <span class="min-w-0 flex-1 text-[13px]/5 text-fg-secondary">{{
                    $t(
                        'A secret this app uses can’t be read in OpenBao (:secrets): its newest version was deleted. Deploying it again fails until there is one to read.',
                        { secrets: secrets.gone.join(', ') },
                    )
                }}</span>
            </li>
            <li :class="row">
                <span class="flex min-w-0 flex-1 flex-col">
                    <span class="text-[13px]/5 text-fg-primary">{{
                        $t('Deploy again when a secret changes')
                    }}</span>
                    <span class="text-[12px]/4 text-fg-muted">{{
                        $t(
                            'ServerOS checks OpenBao every 15 minutes and deploys the live version again, once per change.',
                        )
                    }}</span>
                </span>
                <DashSwitch
                    v-model="automatic"
                    :label="$t('Deploy again when a secret changes')"
                    :disabled="!canManage || saving"
                    @update:model-value="saveAutomatic"
                />
            </li>
        </ul>
    </DashTray>
</template>
