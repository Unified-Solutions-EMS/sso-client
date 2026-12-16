/**
 * Turns a DevExtreme DataGrid instance into a table registration (DEV-410).
 * It only uses the grid's public API (columnOption, option, state,
 * clearFilter, searchByText, clearSorting, clearGrouping, beginUpdate /
 * endUpdate), so the bundle does not depend on DevExtreme. Pages call it as
 * window.UnifiedAssistant.registerDataGrid(id, instance, { title }), or import
 * this file directly.
 */

import type { FilterExpression, SummaryType, TableColumn, TableCommandStep, TableRegistration, TableStatus } from './tables';

/** The part of dxDataGrid this adapter calls. */
export interface DataGridLike {
    beginUpdate(): void;
    endUpdate(): void;
    columnCount(): number;
    columnOption(id: number | string, optionName?: unknown, optionValue?: unknown): unknown;
    option(name: string, value?: unknown): unknown;
    state(state?: unknown): unknown;
    clearFilter(filterName?: string): void;
    searchByText(text: string): void;
    clearSorting(): void;
    clearGrouping(): void;
    element?(): Element | { get?(index: number): Element } | unknown;
}

export interface DataGridOptions {
    title?: string;
    /** Columns the Assistant should not offer (internal ids, action columns). */
    exclude?: string[];
}

interface ColumnInfo {
    dataField?: string;
    caption?: string;
    dataType?: string;
    visible?: boolean;
    allowSorting?: boolean;
    allowFiltering?: boolean;
    allowGrouping?: boolean;
    sortOrder?: string;
    sortIndex?: number;
    groupIndex?: number;
    visibleIndex?: number;
    fixed?: boolean;
    fixedPosition?: string;
    type?: string;
}

interface Snapshot {
    state: unknown;
    totalItems: unknown;
}

function clone<T>(value: T): T {
    return value === undefined ? value : (JSON.parse(JSON.stringify(value)) as T);
}

function rootElement(grid: DataGridLike): Element | null {
    try {
        const element = grid.element?.();

        if (element instanceof Element) {
            return element;
        }

        const first = (element as { get?(index: number): Element } | undefined)?.get?.(0);

        return first instanceof Element ? first : null;
    } catch {
        return null;
    }
}

function columns(grid: DataGridLike, exclude: string[]): ColumnInfo[] {
    const list: ColumnInfo[] = [];

    for (let i = 0; i < grid.columnCount(); i++) {
        const column = grid.columnOption(i) as ColumnInfo | undefined;

        if (column && typeof column.dataField === 'string' && column.dataField !== '' && !column.type && !exclude.includes(column.dataField)) {
            list.push(column);
        }
    }

    return list;
}

function fieldsIn(expression: unknown, out: Set<string>): void {
    if (!Array.isArray(expression)) {
        return;
    }

    if (typeof expression[0] === 'string' && expression.length >= 2 && !Array.isArray(expression[1]) && expression[0] !== '!') {
        out.add(expression[0]);

        return;
    }

    for (const part of expression) {
        fieldsIn(part, out);
    }
}

function filterValue(grid: DataGridLike): FilterExpression | null {
    const value = grid.option('filterValue');

    return Array.isArray(value) && value.length > 0 ? value : null;
}

export function dataGridRegistration(grid: DataGridLike, options: DataGridOptions = {}): TableRegistration {
    const exclude = options.exclude ?? [];

    const describe = (): TableColumn[] =>
        columns(grid, exclude).map((column) => ({
            dataField: column.dataField!,
            caption: column.caption ?? null,
            dataType: column.dataType ?? 'string',
            visible: column.visible !== false,
            allowSorting: column.allowSorting !== false,
            allowFiltering: column.allowFiltering !== false,
            allowGrouping: column.allowGrouping !== false,
            sortOrder: column.sortOrder === 'asc' || column.sortOrder === 'desc' ? column.sortOrder : null,
            sortIndex: typeof column.sortIndex === 'number' ? column.sortIndex : null,
            groupIndex: typeof column.groupIndex === 'number' ? column.groupIndex : null,
            visibleIndex: typeof column.visibleIndex === 'number' ? column.visibleIndex : null,
            fixed: column.fixed === true,
            fixedPosition: column.fixedPosition === 'right' ? 'right' : column.fixed ? 'left' : null,
        }));

    const status = (): TableStatus => {
        const filter = filterValue(grid);
        const fields = new Set<string>();
        fieldsIn(filter, fields);
        const totals = grid.option('summary.totalItems');

        return {
            filtered: filter !== null,
            filteredFields: Array.from(fields),
            searching: typeof grid.option('searchPanel.text') === 'string' && (grid.option('searchPanel.text') as string) !== '',
            totals: Array.isArray(totals)
                ? totals
                      .filter((item) => item && typeof item.column === 'string' && typeof item.summaryType === 'string')
                      .map((item) => ({ dataField: item.column as string, summaryType: item.summaryType as SummaryType }))
                : [],
        };
    };

    const run = (step: TableCommandStep): void => {
        switch (step.name) {
            case 'columnsVisibility':
                grid.columnOption(step.args.dataField, 'visible', step.args.visible);
                break;
            case 'columnsReorder':
                grid.columnOption(step.args.dataField, 'visibleIndex', step.args.visibleIndex);
                break;
            case 'columnsPinning':
                grid.columnOption(step.args.dataField, { fixed: step.args.fixed, fixedPosition: step.args.fixed ? (step.args.fixedPosition ?? 'left') : undefined });
                break;
            case 'filterValue': {
                const current = filterValue(grid);
                const next = step.args.combine === 'and' && current !== null ? [current, 'and', step.args.expression] : step.args.expression;
                grid.option('filterValue', next);
                break;
            }
            case 'clearFilter':
                grid.clearFilter();
                break;
            case 'searching':
                grid.searchByText(step.args.text);
                break;
            case 'sorting':
                if (step.args.sortOrder === 'none') {
                    grid.columnOption(step.args.dataField, { sortOrder: undefined, sortIndex: undefined });
                } else {
                    grid.columnOption(step.args.dataField, { sortOrder: step.args.sortOrder, sortIndex: step.args.sortIndex ?? 0 });
                }
                break;
            case 'clearSorting':
                grid.clearSorting();
                break;
            case 'grouping':
                grid.columnOption(step.args.dataField, 'groupIndex', step.args.groupIndex < 0 ? undefined : step.args.groupIndex);
                break;
            case 'clearGrouping':
                grid.clearGrouping();
                break;
            case 'summary':
                grid.option(
                    'summary.totalItems',
                    step.args.totalItems.map((item) => ({ column: item.column, summaryType: item.summaryType })),
                );
                break;
            case 'clearSummary':
                grid.option('summary.totalItems', []);
                break;
            default:
                throw new Error('unknown command');
        }
    };

    return {
        title: options.title,
        element: rootElement(grid),
        columns: describe,
        status,
        getState: (): Snapshot => ({ state: clone(grid.state()), totalItems: clone(grid.option('summary.totalItems') ?? []) }),
        setState: (saved: unknown): void => {
            const snapshot = saved as Snapshot;
            grid.beginUpdate();

            try {
                grid.state(clone(snapshot.state));
                grid.option('summary.totalItems', clone(snapshot.totalItems));
            } finally {
                grid.endUpdate();
            }
        },
        apply: (steps: TableCommandStep[]): void => {
            const known = new Set(columns(grid, exclude).map((column) => column.dataField));
            grid.beginUpdate();

            try {
                for (const step of steps) {
                    const field = (step.args as { dataField?: string }).dataField;

                    if (field !== undefined && !known.has(field)) {
                        throw new Error('unknown column');
                    }

                    run(step);
                }
            } finally {
                grid.endUpdate();
            }
        },
    };
}
