import { describe, expect, it } from 'vitest';
import { type DataGridLike, dataGridRegistration } from '../src/tables-devextreme';

interface Column {
    dataField?: string;
    caption?: string;
    dataType?: string;
    visible?: boolean;
    sortOrder?: string;
    sortIndex?: number;
    groupIndex?: number;
    visibleIndex?: number;
    fixed?: boolean;
    fixedPosition?: string;
    type?: string;
}

/** A tiny stand-in for dxDataGrid's public API. */
function fakeGrid(): DataGridLike & { cols: Column[]; options: Record<string, unknown>; calls: string[] } {
    const cols: Column[] = [
        { dataField: 'date', caption: 'Date', dataType: 'date', visible: true },
        { dataField: 'status', caption: 'Status', dataType: 'string', visible: true },
        { dataField: 'miles', caption: 'Miles', dataType: 'number', visible: true },
        { type: 'buttons', caption: '' },
    ];
    const options: Record<string, unknown> = { filterValue: null, 'searchPanel.text': '', 'summary.totalItems': [] };
    const calls: string[] = [];
    const find = (id: number | string): Column => (typeof id === 'number' ? cols[id] : cols.find((c) => c.dataField === id)!);

    return {
        cols,
        options,
        calls,
        beginUpdate: () => calls.push('begin'),
        endUpdate: () => calls.push('end'),
        columnCount: () => cols.length,
        columnOption(id, name?, value?) {
            const column = find(id);

            if (name === undefined) {
                return { ...column };
            }

            if (typeof name === 'object') {
                Object.assign(column, name);
            } else {
                (column as Record<string, unknown>)[name as string] = value;
            }

            return undefined;
        },
        option(name, value?) {
            if (arguments.length === 1) {
                return options[name];
            }

            options[name] = value;

            return undefined;
        },
        state(state?) {
            if (state === undefined) {
                return { columns: cols.map((c) => ({ ...c })), filterValue: options.filterValue, searchText: options['searchPanel.text'] };
            }

            const s = state as { columns: Column[]; filterValue: unknown; searchText: string };
            cols.splice(0, cols.length, ...s.columns.map((c) => ({ ...c })));
            options.filterValue = s.filterValue;
            options['searchPanel.text'] = s.searchText;

            return undefined;
        },
        clearFilter: () => {
            options.filterValue = null;
            options['searchPanel.text'] = '';
        },
        searchByText: (text) => {
            options['searchPanel.text'] = text;
        },
        clearSorting: () => cols.forEach((c) => delete c.sortOrder),
        clearGrouping: () => cols.forEach((c) => delete c.groupIndex),
    };
}

describe('DevExtreme grid registration', () => {
    it('describes data columns only, with sort, group and filter flags', () => {
        const grid = fakeGrid();
        grid.cols[0].sortOrder = 'desc';
        grid.options.filterValue = [['status', '=', 'Open'], 'and', ['miles', '>', 10]];
        const registration = dataGridRegistration(grid, { title: 'Runs' });
        const columns = (registration.columns as () => Array<{ dataField: string; sortOrder: string | null }>)();

        expect(columns.map((c) => c.dataField)).toEqual(['date', 'status', 'miles']);
        expect(columns[0].sortOrder).toBe('desc');
        expect(registration.status!()).toEqual({ filtered: true, filteredFields: ['status', 'miles'], searching: false, totals: [] });
    });

    it('applies DevExtreme commands inside one update and undoes them from the saved state', () => {
        const grid = fakeGrid();
        const registration = dataGridRegistration(grid);
        const saved = registration.getState();

        registration.apply([
            { name: 'filterValue', args: { expression: ['status', '=', 'Open'] } },
            { name: 'sorting', args: { dataField: 'date', sortOrder: 'desc' } },
            { name: 'grouping', args: { dataField: 'status', groupIndex: 0 } },
            { name: 'columnsVisibility', args: { dataField: 'miles', visible: false } },
            { name: 'summary', args: { totalItems: [{ column: 'miles', summaryType: 'sum' }] } },
            { name: 'searching', args: { text: 'north' } },
        ]);

        expect(grid.calls).toEqual(['begin', 'end']);
        expect(grid.options.filterValue).toEqual(['status', '=', 'Open']);
        expect(grid.cols[0].sortOrder).toBe('desc');
        expect(grid.cols[1].groupIndex).toBe(0);
        expect(grid.cols[2].visible).toBe(false);
        expect(grid.options['summary.totalItems']).toEqual([{ column: 'miles', summaryType: 'sum' }]);
        expect(grid.options['searchPanel.text']).toBe('north');

        registration.apply([{ name: 'filterValue', args: { expression: ['miles', '>', 5], combine: 'and' } }]);
        expect(grid.options.filterValue).toEqual([['status', '=', 'Open'], 'and', ['miles', '>', 5]]);

        registration.setState(saved);
        expect(grid.options.filterValue).toBeNull();
        expect(grid.cols[0].sortOrder).toBeUndefined();
        expect(grid.cols[1].groupIndex).toBeUndefined();
        expect(grid.cols[2].visible).toBe(true);
        expect(grid.options['summary.totalItems']).toEqual([]);
        expect(grid.options['searchPanel.text']).toBe('');
    });

    it('refuses a column the grid does not have', () => {
        const registration = dataGridRegistration(fakeGrid());

        expect(() => registration.apply([{ name: 'sorting', args: { dataField: 'patient_name', sortOrder: 'asc' } }])).toThrow();
    });
});
