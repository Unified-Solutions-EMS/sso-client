import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

/**
 * DEV-566: a reply that needs more time answers "still working" with
 * support.working; the drawer asks for updates until the answer comes, then
 * stops. Works with support off (no teammates).
 */

type Reply = { status: number; body: unknown };

const replies: Record<string, Reply[]> = { bootstrap: [], messages: [], conversation: [], updates: [] };
const polled: string[] = [];

const WORKING = "This one is taking a while. I'm still working on it and will put the answer here when it's done.";
const support = (working: boolean): unknown => ({ enabled: false, status: 'assistant', last_message_id: 0, working });

function respond(reply: Reply): Response {
    return new Response(JSON.stringify(reply.body), { status: reply.status, headers: { 'Content-Type': 'application/json' } });
}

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

function bubbles(): string[] {
    return Array.from(shadow().querySelectorAll('.turn.assistant .bubble')).map((bubble) => bubble.textContent ?? '');
}

beforeAll(async () => {
    vi.stubGlobal('fetch', async (url: string) => {
        const key = url.includes('bootstrap') ? 'bootstrap' : url.includes('/updates') ? 'updates' : url.endsWith('/conversation') ? 'conversation' : 'messages';

        if (key === 'updates') {
            polled.push(url);
        }

        const reply = replies[key].shift();

        if (!reply) {
            throw new TypeError('Failed to fetch');
        }

        return respond(reply);
    });

    const script = document.createElement('script');
    script.dataset.unifiedAssistant = JSON.stringify({
        bootstrap: '/assistant/bootstrap',
        messages: '/assistant/messages',
        uploads: '/assistant/uploads',
        undo: '/assistant/actions/{action}/undo',
        review: '/assistant/review/{plan}/{verb}',
        conversation: '/assistant/conversation',
        updates: '/assistant/updates',
        csrf: 'token',
    });
    document.body.append(script);
    replies.bootstrap.push({ status: 200, body: { enabled: true, viewer: 'v1', conversation: { id: 7, title: null, messages: [] }, conversations: [], suggestions: [], support: support(false) } });

    await import('../src/index');
    await flush();
    window.UnifiedAssistant!.open();
});

afterEach(() => {
    vi.useRealTimers();
    polled.length = 0;
});

describe('widget: a reply still being worked on', () => {
    it('asks for updates until the answer comes, then stops', async () => {
        vi.useFakeTimers();
        replies.messages.push({ status: 200, body: { reply: WORKING, message_id: 21, turn_state: 'working', conversation_id: 7, support: support(true) } });
        await type('Draft the February schedule for every shift');

        expect(bubbles().pop()).toBe(WORKING);

        replies.updates.push({ status: 200, body: { status: 'assistant', last_message_id: 21, messages: [], support: support(true) } });
        await vi.advanceTimersByTimeAsync(5000);
        await flush();
        expect(polled).toEqual(['/assistant/updates?conversation=7&after=21']);

        replies.updates.push({ status: 200, body: { status: 'assistant', last_message_id: 24, messages: [{ id: 24, role: 'assistant', content: 'All 18 schedules are drafted.' }], support: support(false) } });
        await vi.advanceTimersByTimeAsync(5000);
        await flush();
        expect(polled).toHaveLength(2);
        expect(bubbles().pop()).toBe('All 18 schedules are drafted.');

        await vi.advanceTimersByTimeAsync(30000);
        await flush();
        expect(polled).toHaveLength(2);
    });

    it('does not ask for updates after an ordinary reply', async () => {
        vi.useFakeTimers();
        replies.messages.push({ status: 200, body: { reply: 'Done.', message_id: 30, turn_state: 'complete', conversation_id: 7, support: support(false) } });
        await type('Add Jane Doe');

        await vi.advanceTimersByTimeAsync(30000);
        await flush();
        expect(polled).toHaveLength(0);
    });
});
