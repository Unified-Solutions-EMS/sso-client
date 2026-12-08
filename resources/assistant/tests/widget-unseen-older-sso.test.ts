import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';

type Reply = { status: number; body: unknown };

const replies: Record<string, Reply[]> = { bootstrap: [], updates: [], seen: [] };

const calls: Array<{ method: string; url: string; body: unknown }> = [];


const support = { enabled: true, status: 'assistant', last_message_id: 40, realtime: null, seen: null, closed: false };

function shadow(): ShadowRoot {
    return document.querySelector('unified-assistant')!.shadowRoot!;
}

function badge(): HTMLElement {
    return shadow().querySelector<HTMLElement>('.badge')!;
}

function teamCallout(): HTMLElement | null {
    return shadow().querySelector<HTMLElement>('.callout.team-callout');
}

async function flush(): Promise<void> {
    for (let i = 0; i < 40; i++) {
        await Promise.resolve();
    }
}

async function wait(ms: number): Promise<void> {
    await vi.advanceTimersByTimeAsync(ms);
    await flush();
}

beforeAll(async () => {
    vi.useFakeTimers();
    // No IntersectionObserver: a rendered reply counts as on screen once the drawer is open.
    vi.stubGlobal('IntersectionObserver', undefined);
    vi.stubGlobal('fetch', async (url: string, init?: RequestInit) => {
        calls.push({ method: init?.method ?? 'GET', url, body: init?.body ? JSON.parse(String(init.body)) : null });
        const key = url.includes('bootstrap') ? 'bootstrap' : url.includes('/updates') ? 'updates' : url.includes('/seen') ? 'seen' : 'other';
        const next = replies[key]?.shift();

        if (!next) {
            throw new TypeError('Failed to fetch');
        }

        return new Response(JSON.stringify(next.body), { status: next.status, headers: { 'Content-Type': 'application/json' } });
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
        seen: '/assistant/seen',
        csrf: 'token',
    });
    document.body.append(script);
    replies.bootstrap.push({
        status: 200,
        body: {
            enabled: true,
            viewer: 'v1',
            conversation: { id: 7, title: null, messages: [] },
            conversations: [],
            suggestions: [],
            intro: { show: true, title: 'Meet your Assistant', body: 'Ask it anything.', cta: 'Click here', badge: 1 },
            support,
        },
    });

    await import('../src/index');
    await flush();
});

afterAll(() => {
    vi.useRealTimers();
});

describe('widget: an SSO that sends no unseen list', () => {
    it('keeps the first-run callout as before and never polls while closed', async () => {
        await wait(1500);

        expect(teamCallout()).toBeNull();
        expect(shadow().querySelector('.callout')!.textContent).toContain('Meet your Assistant');
        expect(badge().textContent).toBe('1');

        await wait(5 * 60000);

        expect(calls.filter((call) => call.url.includes('/updates'))).toHaveLength(0);
    });
});
