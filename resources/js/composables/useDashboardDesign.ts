import { router, usePage } from '@inertiajs/vue3';
import type { ComputedRef } from 'vue';
import { computed, ref } from 'vue';
import { trans } from 'laravel-vue-i18n';
import { toast } from '@/lib/toast';
import { update } from '@/routes/dashboard-design';

/** The classic dashboard, Look A (the dashboard from before the redesign, stored as "new" by older versions), or the redesign. */
export type DashboardDesign = 'classic' | 'legacy' | 'redesign';

/**
 * The design a stored value means in this fork. Older accounts stored "new" for Look A; the
 * redesign is stored as "redesign". An empty value is the classic dashboard, chosen explicitly.
 */
export function resolveDashboardDesign(stored: unknown): DashboardDesign {
    if (stored === 'redesign') {
        return 'redesign';
    }

    if (stored === 'new' || stored === 'legacy') {
        return 'legacy';
    }

    return 'classic';
}

export function dashboardDesignFromProps(
    props: Record<string, unknown> | undefined,
): DashboardDesign {
    const auth = props?.auth as
        | { user?: { dashboard_design?: unknown } }
        | undefined;

    return resolveDashboardDesign(auth?.user?.dashboard_design);
}

const pending = ref<DashboardDesign | null>(null);

export function useDashboardDesign(): {
    design: ComputedRef<DashboardDesign>;
    isNew: ComputedRef<boolean>;
    isLegacy: ComputedRef<boolean>;
    setDesign: (value: DashboardDesign | 'new') => void;
} {
    const page = usePage();

    const design = computed<DashboardDesign>(
        () =>
            pending.value ??
            resolveDashboardDesign(page.props.auth?.user?.dashboard_design),
    );
    const isNew = computed(() => design.value === 'redesign');
    const isLegacy = computed(() => design.value === 'legacy');

    function setDesign(value: DashboardDesign | 'new'): void {
        // Older links and the classic sidebar's prompt still ask for "new": in this fork that is Look A.
        const target: DashboardDesign = value === 'new' ? 'legacy' : value;

        if (target === design.value) {
            return;
        }

        const previous = design.value;

        pending.value = target;
        router.put(
            update.url(),
            { design: target },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    const message =
                        target === 'redesign'
                            ? trans('You’re on the redesign')
                            : target === 'legacy'
                              ? trans(
                                    'You’re on the dashboard from before the redesign',
                                )
                              : trans('You’re back on the classic dashboard');

                    toast.success(message, {
                        action: {
                            label: trans('Undo'),
                            onClick: () => setDesign(previous),
                        },
                    });
                },
                onError: () =>
                    toast.error(trans('Couldn’t change the dashboard')),
                onFinish: () => (pending.value = null),
            },
        );
    }

    return { design, isNew, isLegacy, setDesign };
}
