export type MachineTableColumn =
    | 'machine'
    | 'environment'
    | 'tags'
    | 'provider'
    | 'cpu'
    | 'memory'
    | 'disk'
    | 'services'
    | 'lastBackup'
    | 'actions';

export type MachineFooterKey =
    | 'count'
    | 'empty'
    | 'providers'
    | 'cpu'
    | 'memory'
    | 'disk'
    | 'services'
    | 'lastBackup';

export type MachineTableFooterCell = {
    column: MachineTableColumn;
    key: MachineFooterKey;
};

/** The columns the Machines table draws, in order, for any combination of optional columns. */
export function machineTableColumns(
    hasTags: boolean,
    showUsage: boolean,
): MachineTableColumn[] {
    return [
        'machine',
        'environment',
        ...(hasTags ? (['tags'] as const) : []),
        'provider',
        ...(showUsage ? (['cpu', 'memory', 'disk'] as const) : []),
        'services',
        'lastBackup',
        'actions',
    ];
}

const FOOTER_KEYS: Record<MachineTableColumn, MachineFooterKey> = {
    machine: 'count',
    environment: 'empty',
    tags: 'empty',
    provider: 'providers',
    cpu: 'cpu',
    memory: 'memory',
    disk: 'disk',
    services: 'services',
    lastBackup: 'lastBackup',
    actions: 'empty',
};

/** Footer cells in exactly the same order as the header, so totals stay under their columns. */
export function machineTableFooterCells(
    hasTags: boolean,
    showUsage: boolean,
): MachineTableFooterCell[] {
    return machineTableColumns(hasTags, showUsage).map((column) => ({
        column,
        key: FOOTER_KEYS[column],
    }));
}
