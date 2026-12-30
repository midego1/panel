<script setup lang="ts">
import { onBeforeUnmount, onMounted, useTemplateRef, watch } from 'vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { fitTableColumns } from '@/components/dash/tableFit';
import { useTableLabels } from '@/lib/tableLabels';

defineSlots<{ head?: () => unknown; default?: () => unknown }>();

const table = useTemplateRef<HTMLTableElement>('table');
const root = useTemplateRef<HTMLElement>('root');
const { isLegacy } = useDashboardDesign();

useTableLabels(table);

let resizeObserver: ResizeObserver | undefined;
let mutationObserver: MutationObserver | undefined;
let frame: number | undefined;
let applying = false;

function fit(): void {
    const el = table.value;
    const container = root.value;

    if (!el || !container) {
        return;
    }

    const headers = [...el.querySelectorAll<HTMLTableCellElement>('thead th')];

    if (headers.length === 0) {
        return;
    }

    const columns = headers.map((th) => {
        const clone = th.cloneNode(true) as HTMLElement;
        clone.querySelectorAll('.sr-only').forEach((hidden) => hidden.remove());

        return {
            width: th.dataset.colWidth ? Number(th.dataset.colWidth) : null,
            minWidth: th.dataset.colMin ? Number(th.dataset.colMin) : null,
            labelled: clone.textContent?.trim() !== '',
            fill: th.dataset.colFill === 'true',
            collapse: th.dataset.colCollapse
                ? Number(th.dataset.colCollapse)
                : null,
        };
    });

    const rows = [...el.querySelectorAll<HTMLTableRowElement>('tr')];

    // On a phone (under 40rem, where legacy.css turns each row into a card) the table shows every
    // column with its label, so leave the fit off and clear any desktop fit styles.
    if (window.matchMedia('(width < 40rem)').matches) {
        applying = true;
        container.classList.remove('dash-table--tight');
        el.style.tableLayout = '';
        el.style.width = '';
        el.style.minWidth = '';

        headers.forEach((th) => {
            th.style.display = '';
            th.style.width = '';
            th.style.minWidth = '';
        });

        for (const row of rows) {
            if (row.closest('thead')) {
                continue;
            }

            for (const cell of row.cells) {
                cell.style.display = '';
                cell.style.minWidth = '';
            }
        }

        applying = false;
        return;
    }

    const fitted = fitTableColumns(columns, container.clientWidth);
    const visibleCount = fitted.hidden.filter((hidden) => !hidden).length;

    if (visibleCount === 0) {
        return;
    }

    applying = true;
    container.classList.toggle(
        'dash-table--tight',
        container.clientWidth < 820,
    );
    el.style.tableLayout = 'fixed';
    el.style.width = '100%';
    el.style.minWidth = '0';

    headers.forEach((th, index) => {
        if (fitted.hidden[index]) {
            th.style.display = 'none';
            return;
        }

        th.style.display = '';
        th.style.width = `${fitted.widths[index] * 100}%`;
        th.style.minWidth = '0';
    });

    for (const row of rows) {
        if (row.closest('thead')) {
            continue;
        }

        const cells = [...row.cells];

        // A group or notice row is one cell spanning the table: leave it be.
        if (cells.length !== headers.length) {
            continue;
        }

        cells.forEach((cell, index) => {
            cell.style.display = fitted.hidden[index] ? 'none' : '';
            cell.style.minWidth = '0';
        });
    }

    applying = false;
}

function schedule(): void {
    if (applying || frame !== undefined) {
        return;
    }

    frame = requestAnimationFrame(() => {
        frame = undefined;
        fit();
    });
}

function observe(): void {
    if (!isLegacy.value) {
        return;
    }

    schedule();

    const el = table.value;
    const container = root.value;

    if (!el || !container) {
        return;
    }

    resizeObserver = new ResizeObserver(schedule);
    resizeObserver.observe(container);

    mutationObserver = new MutationObserver(schedule);
    mutationObserver.observe(el, { childList: true, subtree: true });
}

function disconnect(): void {
    resizeObserver?.disconnect();
    mutationObserver?.disconnect();
    resizeObserver = undefined;
    mutationObserver = undefined;

    if (frame !== undefined) {
        cancelAnimationFrame(frame);
        frame = undefined;
    }

    if (table.value) {
        table.value.style.tableLayout = '';
        table.value.style.width = '';
        table.value.style.minWidth = '';
    }
}

onMounted(observe);
watch(isLegacy, (legacy) => {
    if (legacy) {
        observe();
    } else {
        disconnect();
    }
});
onBeforeUnmount(disconnect);
</script>

<template>
    <div
        ref="root"
        class="dash-table min-w-0 overflow-x-auto"
        :class="{ 'dash-table--fit': isLegacy }"
    >
        <table
            ref="table"
            class="w-full min-w-max border-separate border-spacing-0 text-left font-ui"
        >
            <thead v-if="$slots.head">
                <tr>
                    <slot name="head" />
                </tr>
            </thead>
            <tbody>
                <slot />
            </tbody>
        </table>
    </div>
</template>
