import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';

type Reply = { status: number; body: unknown };

const replies: Record<string, Reply[]> = { bootstrap: [], updates: [], seen: [] };
const calls: Array<{ method: string; url: string; body: unknown }> = [];

const reply = { conversation_id: 9, message_id: 50, kind: 'reply', from: 'Sam Lee', excerpt: 'Fixed it. See the export guide and try again.', at: '2026-12-08T10:00:00Z' };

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
            conversation: { id: 9, title: 'Billing question', messages: [{ id: 45, role: 'user', content: 'Question' }, { id: 50, role: 'staff', author: 'Sam Lee', content: 'Fixed it. See the export guide and try again.' }] },
            conversations: [],
            suggestions: [],
            support: { ...support, status: 'needs_teammate', last_message_id: 50 },
            unseen: { count: 1, items: [{ ...reply, conversation_id: 9 }] },
        },
    });

    await import('../src/index');
    await flush();
});

afterAll(() => {
    vi.useRealTimers();
});

describe('widget: staff looking through the person\'s eyes', () => {
    it('shows the callout, and SSO keeping it after the receipt only hides it for this page view', async () => {
        await wait(1500);
        expect(teamCallout()).not.toBeNull();

        // Impersonating: SSO records no receipt and still lists the reply.
        replies.seen.push({ status: 200, body: { ok: true, seen: null, unseen: { count: 1, items: [{ ...reply, conversation_id: 9 }] } } });
        teamCallout()!.querySelector<HTMLButtonElement>('.view-unseen')!.click();
        await wait(1100);

        expect(calls.filter((call) => call.url.includes('/seen'))).toHaveLength(1);

        window.UnifiedAssistant!.close();
        await flush();

        expect(teamCallout()).toBeNull();
        expect(badge().hidden).toBe(true);

        // The minute poll still lists it (the person has not seen it): still nothing here, this page view.
        replies.updates.push({ status: 200, body: { status: 'needs_teammate', last_message_id: 50, messages: [], support: { ...support, status: 'needs_teammate', last_message_id: 50 }, unseen: { count: 1, items: [{ ...reply, conversation_id: 9 }] } } });
        await wait(60000);

        expect(teamCallout()).toBeNull();
        expect(badge().hidden).toBe(true);
    });
});
