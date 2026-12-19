import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

/**
 * DEV-570: while the Assistant is still working on a reply in the background
 * (support.working, DEV-566) the rating card never shows and its two quiet
 * minutes do not run. They start once the conversation stops working, with
 * the real answer or without one.
 */

type Reply = { status: number; body: unknown };

const replies: Record<string, Reply[]> = { bootstrap: [], messages: [], clear: [] };
const updates: { messages: unknown[]; working: boolean; lastId: number } = { messages: [], working: false, lastId: 0 };
const cleared: number[] = [];

const WORKING = "This one is taking a while. I'm still working on it and will put the answer here when it's done.";
const TWO_MINUTES = 2 * 60 * 1000;
const rating = { enabled: true, score: null, note: null, rated_at: null, phone: null };
const support = (working: boolean): unknown => ({ enabled: true, status: 'assistant', last_message_id: updates.lastId, working });

function shadow(): ShadowRoot {
    return document.querySelector('unified-assistant')!.shadowRoot!;
}

function card(): HTMLElement | null {
    return shadow().querySelector('.rating-card');
}

function bubbles(): string[] {
    return Array.from(shadow().querySelectorAll('.turn.assistant .bubble')).map((bubble) => bubble.textContent ?? '');
}

async function flush(): Promise<void> {
    for (let i = 0; i < 12; i++) {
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

async function wait(ms: number): Promise<void> {
    await vi.advanceTimersByTimeAsync(ms);
    await flush();
}

async function startWorking(id: number): Promise<void> {
    updates.working = true;
    updates.lastId = id;
    replies.messages.push({ status: 200, body: { reply: WORKING, message_id: id, turn_state: 'working', conversation_id: 7, support: support(true), rating } });
    await type('Draft the February schedule for every shift');
    expect(bubbles().pop()).toBe(WORKING);
}

function fresh(id: number): unknown {
    return { enabled: true, viewer: 'v1', conversation: { id, title: null, messages: [] }, conversations: [], suggestions: [], support: support(false), rating };
}

beforeAll(async () => {
    vi.stubGlobal('fetch', async (url: string) => {
        if (url.includes('/updates')) {
            const messages = updates.messages.splice(0);

            return new Response(JSON.stringify({ status: 'assistant', last_message_id: updates.lastId, messages, support: support(updates.working), rating }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            });
        }

        const key = url.includes('bootstrap') ? 'bootstrap' : url.endsWith('/conversation') ? 'clear' : 'messages';

        if (key === 'clear') {
            cleared.push(Date.now());
        }

        const reply = replies[key].shift();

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
        escalate: '/assistant/escalate',
        updates: '/assistant/updates',
        rating: '/assistant/rating',
        callback: '/assistant/callback',
        csrf: 'token',
    });
    document.body.append(script);
    replies.bootstrap.push({ status: 200, body: fresh(7) });

    await import('../src/index');
    await flush();
    window.UnifiedAssistant!.open();
});

afterEach(() => {
    vi.useRealTimers();
});

describe('widget: the rating card waits for the real answer', () => {
    it('never shows while the Assistant is still working, then comes two quiet minutes after the answer', async () => {
        vi.useFakeTimers();
        await startWorking(21);

        await wait(TWO_MINUTES + 30000);
        expect(card()).toBeNull();

        window.UnifiedAssistant!.close();
        await flush();
        expect(card()).toBeNull();
        window.UnifiedAssistant!.open();
        await flush();
        expect(card()).toBeNull();

        updates.working = false;
        updates.lastId = 24;
        updates.messages.push({ id: 24, role: 'assistant', content: 'All 18 schedules are drafted.' });
        await wait(5000);
        expect(bubbles().pop()).toBe('All 18 schedules are drafted.');
        expect(card()).toBeNull();

        await wait(TWO_MINUTES - 10000);
        expect(card()).toBeNull();

        await wait(10000);
        expect(card()).not.toBeNull();
    });

    it('starts the two minutes when the background reply ends without an answer', async () => {
        vi.useFakeTimers();
        await startWorking(31);
        expect(card()).toBeNull();

        await wait(60000);
        expect(card()).toBeNull();

        updates.working = false;
        await wait(5000);
        expect(card()).toBeNull();

        await wait(TWO_MINUTES - 10000);
        expect(card()).toBeNull();

        await wait(10000);
        expect(card()).not.toBeNull();
    });

    it('starts a new conversation straight away when New conversation is pressed while it is still working', async () => {
        vi.useFakeTimers();
        await startWorking(41);
        expect(card()).toBeNull();

        replies.clear.push({ status: 200, body: fresh(8) });
        updates.working = false;
        cleared.length = 0;
        shadow().querySelector<HTMLButtonElement>('.new-conversation')!.click();
        await flush();

        expect(card()).toBeNull();
        expect(cleared).toHaveLength(1);
    });
});
