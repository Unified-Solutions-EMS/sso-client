/**
 * Tables the page lets the Assistant change (DEV-410). A page registers each
 * grid it shows with window.UnifiedAssistant.registerTable(id, registration);
 * every message then carries the tables' columns and current view (sorted,
 * grouped, filtered or not) as page context, never a row or a cell value.
 * When SSO answers with a table command the widget saves the table's view,
 * applies the command through the registration and offers Undo, which puts
 * the saved view back here without asking SSO.
 *
 * The registry lives on window.__unifiedAssistantTables so a page that
 * registers before this bundle has loaded (or after an Inertia page change)
 * is still found: both sides use the same Map.
 */

export const TABLE_LIMITS = {
    tables: 5,
    columns: 60,
    id: 64,
    title: 120,
    dataField: 128,
    caption: 128,
    totals: 20,
} as const;

export type TableDataType = 'string' | 'number' | 'date' | 'datetime' | 'boolean' | 'object';
export type SummaryType = 'sum' | 'min' | 'max' | 'avg' | 'count';

/** One column as the page describes it. Only what the grid shows about the column, never its values. */
export interface TableColumn {
    dataField: string;
    caption?: string | null;
    dataType?: TableDataType | string | null;
    visible?: boolean;
    allowSorting?: boolean;
    allowFiltering?: boolean;
    allowGrouping?: boolean;
    sortOrder?: 'asc' | 'desc' | null;
    sortIndex?: number | null;
    groupIndex?: number | null;
    visibleIndex?: number | null;
    fixed?: boolean;
    fixedPosition?: 'left' | 'right' | null;
}

/** Whether the table is filtered or searched right now, and which totals it shows. Flags only, never the filter's values. */
export interface TableStatus {
    filtered?: boolean;
    filteredFields?: string[];
    searching?: boolean;
    totals?: Array<{ dataField: string; summaryType: SummaryType | string }>;
}

export type FilterExpression = unknown[];

/** DevExtreme's predefined grid commands, as SSO sends them. */
export type TableCommandStep =
    | { name: 'columnsVisibility'; args: { dataField: string; visible: boolean } }
    | { name: 'columnsReorder'; args: { dataField: string; visibleIndex: number } }
    | { name: 'columnsPinning'; args: { dataField: string; fixed: boolean; fixedPosition?: 'left' | 'right' } }
    | { name: 'filterValue'; args: { expression: FilterExpression; combine?: 'and' | null } }
    | { name: 'clearFilter'; args: Record<string, never> }
    | { name: 'searching'; args: { text: string } }
    | { name: 'sorting'; args: { dataField: string; sortOrder: 'asc' | 'desc' | 'none'; sortIndex?: number } }
    | { name: 'clearSorting'; args: Record<string, never> }
    | { name: 'grouping'; args: { dataField: string; groupIndex: number } }
    | { name: 'clearGrouping'; args: Record<string, never> }
    | { name: 'summary'; args: { totalItems: Array<{ column: string; summaryType: SummaryType }> } }
    | { name: 'clearSummary'; args: Record<string, never> };

export interface TableCommand {
    id: string;
    table: string;
    summary: string;
    commands: TableCommandStep[];
}

export interface TableRegistration {
    /** The table's name as seen on screen ("Runs this week"). */
    title?: string;
    columns: TableColumn[] | (() => TableColumn[]);
    status?: () => TableStatus;
    /** A snapshot of the whole view, kept in the browser for Undo. Never sent. */
    getState: () => unknown;
    /** Puts a snapshot from getState back. */
    setState: (state: unknown) => void;
    /** Runs the commands in order; throws when the table cannot do one. */
    apply: (commands: TableCommandStep[]) => void;
    /** When given, the table counts only while this element is on the page. */
    element?: Element | null;
}

/** What goes to SSO for one table. */
export interface TableDescriptor {
    id: string;
    title: string | null;
    columns: Array<Required<Pick<TableColumn, 'dataField'>> & Omit<TableColumn, 'dataField'>>;
    filtered: boolean;
    filtered_fields: string[];
    searching: boolean;
    totals: Array<{ dataField: string; summaryType: string }>;
}

declare global {
    interface Window {
        __unifiedAssistantTables?: Map<string, TableRegistration>;
    }
}

export function tableRegistry(): Map<string, TableRegistration> {
    if (!(window.__unifiedAssistantTables instanceof Map)) {
        window.__unifiedAssistantTables = new Map();
    }

    return window.__unifiedAssistantTables;
}

/** Registers (or replaces) a table; the answer unregisters it, only if it is still this registration. */
export function registerTable(id: string, registration: TableRegistration): () => void {
    const key = String(id).slice(0, TABLE_LIMITS.id);
    const registry = tableRegistry();
    registry.set(key, registration);

    return () => {
        if (registry.get(key) === registration) {
            registry.delete(key);
        }
    };
}

export function unregisterTable(id: string): void {
    tableRegistry().delete(String(id).slice(0, TABLE_LIMITS.id));
}

/** The registration for an id when the table is still on the page; a table whose element left is dropped. */
export function liveTable(id: string): TableRegistration | null {
    const registry = tableRegistry();
    const registration = registry.get(id) ?? null;

    if (registration && registration.element && !registration.element.isConnected) {
        registry.delete(id);

        return null;
    }

    return registration;
}

const DATA_TYPES = ['string', 'number', 'date', 'datetime', 'boolean', 'object'];
const SUMMARY_TYPES = ['sum', 'min', 'max', 'avg', 'count'];

function text(value: unknown, max: number): string | null {
    if (typeof value !== 'string') {
        return null;
    }

    const trimmed = value.trim();

    return trimmed === '' ? null : trimmed.slice(0, max);
}

function int(value: unknown): number | null {
    return typeof value === 'number' && Number.isInteger(value) && value >= 0 && value < 1000 ? value : null;
}

function describeColumn(column: TableColumn): TableDescriptor['columns'][number] | null {
    const dataField = text(column?.dataField, TABLE_LIMITS.dataField);

    if (dataField === null) {
        return null;
    }

    const dataType = typeof column.dataType === 'string' && DATA_TYPES.includes(column.dataType) ? column.dataType : 'string';

    return {
        dataField,
        caption: text(column.caption, TABLE_LIMITS.caption),
        dataType,
        visible: column.visible !== false,
        allowSorting: column.allowSorting !== false,
        allowFiltering: column.allowFiltering !== false,
        allowGrouping: column.allowGrouping !== false,
        sortOrder: column.sortOrder === 'asc' || column.sortOrder === 'desc' ? column.sortOrder : null,
        sortIndex: int(column.sortIndex),
        groupIndex: int(column.groupIndex),
        visibleIndex: int(column.visibleIndex),
        fixed: column.fixed === true,
        fixedPosition: column.fixedPosition === 'right' ? 'right' : column.fixed === true ? 'left' : null,
    };
}

function describe(id: string, registration: TableRegistration): TableDescriptor | null {
    const raw = typeof registration.columns === 'function' ? registration.columns() : registration.columns;
    const columns = (Array.isArray(raw) ? raw : [])
        .map(describeColumn)
        .filter((column): column is TableDescriptor['columns'][number] => column !== null)
        .slice(0, TABLE_LIMITS.columns);

    if (columns.length === 0) {
        return null;
    }

    const fields = columns.map((column) => column.dataField);
    const status = registration.status?.() ?? {};

    return {
        id,
        title: text(registration.title, TABLE_LIMITS.title),
        columns,
        filtered: status.filtered === true,
        filtered_fields: (status.filteredFields ?? []).filter((field) => fields.includes(field)).slice(0, TABLE_LIMITS.columns),
        searching: status.searching === true,
        totals: (status.totals ?? [])
            .filter((total) => fields.includes(total?.dataField) && SUMMARY_TYPES.includes(total?.summaryType))
            .map((total) => ({ dataField: total.dataField, summaryType: total.summaryType }))
            .slice(0, TABLE_LIMITS.totals),
    };
}

/**
 * Every table on the page, described for SSO. A registration that throws or
 * describes no columns is left out; the message still goes.
 */
export function describeTables(): TableDescriptor[] {
    const tables: TableDescriptor[] = [];

    for (const id of Array.from(tableRegistry().keys())) {
        if (tables.length >= TABLE_LIMITS.tables) {
            break;
        }

        const registration = liveTable(id);

        if (!registration) {
            continue;
        }

        try {
            const descriptor = describe(id, registration);

            if (descriptor) {
                tables.push(descriptor);
            }
        } catch {
            // A table that cannot describe itself is simply not offered.
        }
    }

    return tables;
}

export function validTableCommands(value: unknown): TableCommand[] {
    if (!Array.isArray(value)) {
        return [];
    }

    return value.filter(
        (command): command is TableCommand =>
            command !== null &&
            typeof command === 'object' &&
            typeof command.id === 'string' &&
            typeof command.table === 'string' &&
            typeof command.summary === 'string' &&
            command.summary.trim() !== '' &&
            Array.isArray(command.commands),
    );
}

export type TableApplyResult = { ok: true; undo: () => void } | { ok: false; reason: 'missing' | 'failed' };

/**
 * Saves the table's view, runs the command and answers how to put the view
 * back. When a step throws, the saved view is put back at once.
 */
export function applyTableCommand(command: TableCommand): TableApplyResult {
    const registration = liveTable(command.table);

    if (!registration) {
        return { ok: false, reason: 'missing' };
    }

    let saved: unknown;

    try {
        saved = registration.getState();
    } catch {
        return { ok: false, reason: 'failed' };
    }

    try {
        registration.apply(command.commands);
    } catch {
        try {
            registration.setState(saved);
        } catch {
            // Nothing more to do: the message says it did not change.
        }

        return { ok: false, reason: 'failed' };
    }

    return {
        ok: true,
        undo: () => {
            const current = liveTable(command.table);

            if (!current) {
                throw new Error('missing');
            }

            current.setState(saved);
        },
    };
}
