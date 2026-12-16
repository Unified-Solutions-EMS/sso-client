import { beforeAll, describe, expect, it, vi } from 'vitest';

type Reply = { status: number; body: unknown };

const replies: Record<string, Reply[]> = { bootstrap: [], messages: [] };
const sent: Array<Record<string, any>> = [];

function shadow(): ShadowRoot {
    return document.querySelector('unified-assistant')!.shadowRoot!;
}

async function flush(): Promise<void> {
    for (let i = 0; i < 10; i++) {
        await Promise.resolve();
    }
}

async function type(text: string): Promise<void> {
    const composer = shadow().querySelector('textarea')!;
    composer.value = text;
    composer.dispatchEvent(new Event('input'));
    shadow().querySelector<HTMLButtonElement>('.send')!.click();
    await flush();
}

function lastAssistant(): HTMLElement {
    const turns = shadow().querySelectorAll<HTMLElement>('.turn.assistant');

    return turns[turns.length - 1];
}

const view = { sort: null as string | null, applied: [] as unknown[] };
const setState = vi.fn((state: unknown) => {
    view.sort = (state as { sort: string | null }).sort;
});
let failNext = false;

function register(): void {
    window.UnifiedAssistant!.registerTable('runs', {
        title: 'Runs',
        columns: () => [
            { dataField: 'date', caption: 'Date', dataType: 'date', sortOrder: view.sort === 'date' ? 'desc' : null },
            { dataField: 'status', caption: 'Status', dataType: 'string' },
            { dataField: '', caption: 'Actions' },
        ],
        status: () => ({ filtered: true, filteredFields: ['status', 'not_a_column'], searching: false, totals: [] }),
        getState: () => ({ sort: view.sort }),
        setState,
        apply: (commands) => {
            if (failNext) {
                failNext = false;
                view.sort = 'broken';
                throw new Error('cannot');
            }

            view.applied.push(...commands);
            view.sort = 'date';
        },
    });
}

beforeAll(async () => {
    vi.stubGlobal('fetch', async (url: string, init?: RequestInit) => {
        const kind = url.includes('bootstrap') ? 'bootstrap' : 'messages';

        if (kind === 'messages' && init?.body) {
            sent.push(JSON.parse(String(init.body)));
        }

        const reply = replies[kind].shift();

        if (!reply) {
            throw new TypeError('Failed to fetch');
        }

        return new Response(JSON.stringify(reply.body), { status: reply.status, headers: { 'Content-Type': 'application/json' } });
    });

    const script = document.createElement('script');
    script.dataset.unifiedAssistant = JSON.stringify({
        bootstrap: '/assistant/bootstrap',
        messages: '/assistant/messages',
        uploads: '/assistant/uploads',
        undo: '/assistant/actions/{action}/undo',
        review: '/assistant/review/{plan}/{verb}',
        conversation: '/assistant/conversation',
        csrf: 'token',
    });
    document.body.append(script);
    replies.bootstrap.push({ status: 200, body: { enabled: true, viewer: 'v1', conversation: { id: 7, title: null, messages: [] }, conversations: [], suggestions: [] } });

    await import('../src/index');
    await flush();
    window.UnifiedAssistant!.open();
});

describe('widget: tables on the page', () => {
    it('sends no tables when the page registered none', async () => {
        replies.messages.push({ status: 200, body: { reply: 'Hello.', message_id: 1 } });
        await type('hi');

        expect(sent[0].page.tables).toBeUndefined();
    });

    it('sends the columns and flags of a registered table, never anything else', async () => {
        register();
        replies.messages.push({ status: 200, body: { reply: 'Sure.', message_id: 2 } });
        await type('what can you do');

        const tables = sent[1].page.tables;
        expect(tables).toHaveLength(1);
        expect(tables[0].id).toBe('runs');
        expect(tables[0].title).toBe('Runs');
        expect(tables[0].columns.map((c: { dataField: string }) => c.dataField)).toEqual(['date', 'status']);
        expect(tables[0].filtered).toBe(true);
        expect(tables[0].filtered_fields).toEqual(['status']);
        expect(Object.keys(tables[0]).sort()).toEqual(['columns', 'filtered', 'filtered_fields', 'id', 'searching', 'title', 'totals']);
    });

    it('applies a table command, shows the chip, announces it and undoes it locally', async () => {
        const events: CustomEvent[] = [];
        window.addEventListener('unified-assistant:action', (e) => events.push(e as CustomEvent));
        replies.messages.push({
            status: 200,
            body: {
                reply: 'Done. The newest runs are first.',
                message_id: 3,
                table_commands: [{ id: 'tc_1', table: 'runs', summary: 'Sorted Runs by Date, newest first', commands: [{ name: 'sorting', args: { dataField: 'date', sortOrder: 'desc' } }] }],
            },
        });
        await type('sort by date newest first');

        expect(view.applied).toEqual([{ name: 'sorting', args: { dataField: 'date', sortOrder: 'desc' } }]);
        const chip = lastAssistant().querySelector<HTMLElement>('.chip.table-change')!;
        expect(chip.textContent).toContain('Sorted Runs by Date, newest first');
        expect(events.at(-1)!.detail).toEqual({ actions: [], table: { id: 'runs', change: 'tc_1', summary: 'Sorted Runs by Date, newest first', undone: false } });

        const fetches = sent.length;
        chip.querySelector<HTMLButtonElement>('button')!.click();
        await flush();

        expect(setState).toHaveBeenCalledWith({ sort: null });
        expect(view.sort).toBeNull();
        expect(sent.length).toBe(fetches);
        expect(chip.classList.contains('undone')).toBe(true);
        expect(chip.querySelector('.status')!.textContent).toBe('Undone');
        expect(events.at(-1)!.detail.table.undone).toBe(true);
    });

    it('puts the table back and says so plainly when the change fails', async () => {
        failNext = true;
        setState.mockClear();
        replies.messages.push({
            status: 200,
            body: { reply: 'Done.', message_id: 4, table_commands: [{ id: 'tc_2', table: 'runs', summary: 'Grouped Runs by Status', commands: [{ name: 'grouping', args: { dataField: 'status', groupIndex: 0 } }] }] },
        });
        await type('group by status');

        expect(setState).toHaveBeenCalledWith({ sort: null });
        expect(view.sort).toBeNull();
        expect(lastAssistant().querySelector('.chip.table-change')).toBeNull();
        expect(shadow().querySelector('.notice:last-of-type')!.textContent).toBe('I could not change that table. It is back the way it was.');
    });

    it('says the table is gone when it was unregistered', async () => {
        window.UnifiedAssistant!.unregisterTable('runs');
        replies.messages.push({
            status: 200,
            body: { reply: 'Done.', message_id: 5, table_commands: [{ id: 'tc_3', table: 'runs', summary: 'Hid Status', commands: [{ name: 'columnsVisibility', args: { dataField: 'status', visible: false } }] }] },
        });
        await type('hide status');

        const notices = shadow().querySelectorAll('.notice');
        expect(notices[notices.length - 1].textContent).toBe('That table is not on this page any more, so nothing changed.');
        expect(sent.at(-1)!.page.tables).toBeUndefined();
    });

    it('drops a table whose element left the page', async () => {
        const holder = document.createElement('div');
        document.body.append(holder);
        window.UnifiedAssistant!.registerTable('gone', { columns: [{ dataField: 'a' }], getState: () => null, setState: () => {}, apply: () => {}, element: holder });
        holder.remove();
        replies.messages.push({ status: 200, body: { reply: 'Ok.', message_id: 6 } });
        await type('hello');

        expect(sent.at(-1)!.page.tables).toBeUndefined();
    });
});
