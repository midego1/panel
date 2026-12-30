export type TableFitColumn = {
    /** The column's original preferred width in pixels, when it has one. */
    width: number | null;
    /** The narrowest width the column can keep before optional columns hide. */
    minWidth: number | null;
    /** Whether the column has a visible heading (action columns do not). */
    labelled: boolean;
    /** A flexible column that takes spare width, such as an app or service name. */
    fill: boolean;
    /** Lower numbers hide first when the table is too narrow. */
    collapse: number | null;
};

export type TableFit = {
    /** Which columns to hide at this width. */
    hidden: boolean[];
    /** Each column's share of the table width (0 to 1); hidden columns have 0. */
    widths: number[];
};

/** A table only hides optional columns once its minimum widths would squeeze below this share. */
const MIN_SCALE = 0.95;

function preferredWidth(column: TableFitColumn): number {
    if (!column.labelled) {
        return column.width === null ? 48 : Math.min(column.width, 72);
    }

    return column.width !== null && column.width > 0 ? column.width : 240;
}

function minimumWidth(column: TableFitColumn): number {
    if (!column.labelled) {
        return preferredWidth(column);
    }

    if (column.minWidth !== null && column.minWidth > 0) {
        return Math.min(column.minWidth, preferredWidth(column));
    }

    return preferredWidth(column);
}

/**
 * Fits a table into its container: hides columns marked to collapse once the minimum widths
 * would squeeze too far, starts from those minimums, grows columns back toward their preferred
 * widths as room allows, and gives any leftover to the flexible content column. Action columns
 * stay compact so there is never an empty strip at the right.
 */
export function fitTableColumns(
    columns: TableFitColumn[],
    containerWidth: number,
): TableFit {
    const visible = columns.map(() => true);

    if (containerWidth <= 0 || columns.length === 0) {
        return {
            hidden: columns.map(() => false),
            widths: columns.map(() => 0),
        };
    }

    const visibleColumns = (): { column: TableFitColumn; index: number }[] =>
        columns
            .map((column, index) => ({ column, index }))
            .filter(({ index }) => visible[index]);

    const minTotal = (): number =>
        visibleColumns().reduce(
            (total, { column }) => total + minimumWidth(column),
            0,
        );

    while (true) {
        const total = minTotal();

        if (total <= 0 || containerWidth / total >= MIN_SCALE) {
            break;
        }

        const next = visibleColumns()
            .filter(
                ({ column }) =>
                    column.collapse !== null && column.collapse !== undefined,
            )
            .sort(
                (a, b) => (a.column.collapse ?? 0) - (b.column.collapse ?? 0),
            )[0];

        if (!next) {
            break;
        }

        visible[next.index] = false;
    }

    const shown = visibleColumns();
    const actions = shown.filter(({ column }) => !column.labelled);
    const real = shown.filter(({ column }) => column.labelled);
    const widths = columns.map(() => 0);

    if (real.length === 0) {
        const actionTotal = actions.reduce(
            (sum, { column }) => sum + preferredWidth(column),
            0,
        );
        const scale = actionTotal > 0 ? containerWidth / actionTotal : 0;

        for (const { column, index } of actions) {
            widths[index] =
                containerWidth > 0
                    ? (preferredWidth(column) * scale) / containerWidth
                    : 0;
        }

        return { hidden: visible.map((on) => !on), widths };
    }

    const actionDesired = actions.reduce(
        (sum, { column }) => sum + preferredWidth(column),
        0,
    );
    const actionBudget = Math.min(actionDesired, containerWidth * 0.25);
    const realBudget = Math.max(0, containerWidth - actionBudget);
    const min = real.reduce((sum, { column }) => sum + minimumWidth(column), 0);
    const preferred = real.reduce(
        (sum, { column }) => sum + preferredWidth(column),
        0,
    );

    if (min > realBudget) {
        const scale = min > 0 ? realBudget / min : 0;

        for (const { column, index } of real) {
            widths[index] =
                containerWidth > 0
                    ? (minimumWidth(column) * scale) / containerWidth
                    : 0;
        }
    } else {
        const extra = realBudget - min;
        const range = Math.max(0, preferred - min);
        const grow = range > 0 ? Math.min(1, extra / range) : 0;
        let used = 0;

        for (const { column, index } of real) {
            const base = minimumWidth(column);
            const width = base + (preferredWidth(column) - base) * grow;
            widths[index] = containerWidth > 0 ? width / containerWidth : 0;
            used += width;
        }

        const leftover = Math.max(0, realBudget - used);

        if (leftover > 0) {
            const flexible = real.filter(({ column }) => column.fill);
            const receivers = flexible.length > 0 ? flexible : real;
            const receiverTotal = receivers.reduce(
                (sum, { column }) => sum + preferredWidth(column),
                0,
            );

            for (const { column, index } of receivers) {
                const share =
                    receiverTotal > 0
                        ? (preferredWidth(column) / receiverTotal) * leftover
                        : 0;
                widths[index] +=
                    containerWidth > 0 ? share / containerWidth : 0;
            }
        }
    }

    for (const { column, index } of actions) {
        widths[index] =
            actionDesired > 0 && containerWidth > 0
                ? ((preferredWidth(column) / actionDesired) * actionBudget) /
                  containerWidth
                : 0;
    }

    return { hidden: visible.map((on) => !on), widths };
}
