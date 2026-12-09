import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';

/**
 * UNI-2714: in the staff-only CRM Assistant an answer that was still being
 * worked on arrives by itself. While SSO says one is on its way
 * (`support.awaiting_answer`) the drawer looks for it every few seconds;
 * when it lands with the drawer closed the launcher is badged, the callout
 * names the Assistant with no tag and a soft chime plays.
 */

type Reply = { status: number; body: unknown };

const replies: Record<string, Reply[]> = { bootstrap: [], updates: [], seen: [] };
const polled: string[] = [];
const played: HTMLMediaElement[] = [];

const ANSWER = 'Here is the answer to your question: "Are payment records tracked?"\n\nYes. Payments show on the claim.';

const staffSupport = (awaiting: boolean, last = 2): unknown => ({ enabled: false, status: 'assistant', last_message_id: last, realtime: null, awaiting_answer: awaiting });

function shadow(): ShadowRoot {
    return document.querySelector('unified-assistant')!.shadowRoot!;
}

function badge(): HTMLElement {
    return shadow().querySelector<HTMLElement>('.badge')!;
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

function still(): void {
    replies.updates.push({ status: 200, body: { status: 'assistant', last_message_id: 2, messages: [], support: staffSupport(true), unseen: { count: 0, items: [] } } });
}

beforeAll(async () => {
    vi.useFakeTimers();
    localStorage.clear();
    HTMLMediaElement.prototype.play = function (this: HTMLMediaElement) {
        played.push(this);

        return Promise.resolve();
    } as () => Promise<void>;
    vi.stubGlobal('fetch', async (url: string) => {
        const key = url.includes('bootstrap') ? 'bootstrap' : url.includes('/updates') ? 'updates' : url.includes('/seen') ? 'seen' : 'other';

        if (key === 'updates') {
            polled.push(url);
        }

        const reply = replies[key]?.shift();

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
        seen: '/assistant/seen',
        csrf: 'token',
    });
    document.body.append(script);
    replies.bootstrap.push({
        status: 200,
        body: {
            enabled: true,
            viewer: 'v1',
            conversation: {
                id: 7,
                title: null,
                messages: [
                    { id: 1, role: 'user', content: 'Are payment records tracked?' },
                    { id: 2, role: 'assistant', content: 'I asked. The answer will show up here when it is ready.' },
                ],
            },
            conversations: [],
            suggestions: [],
            support: staffSupport(true),
            unseen: { count: 0, items: [] },
        },
    });

    await import('../src/index');
    await flush();
    document.dispatchEvent(new Event('pointerdown'));
    window.UnifiedAssistant!.open();
    await flush();
});

afterAll(() => {
    vi.useRealTimers();
});

describe('widget: an answer that arrives by itself', () => {
    it('looks for it every few seconds while the drawer is open', async () => {
        still();
        await wait(5000);
        expect(polled).toHaveLength(1);

        still();
        await wait(5000);
        expect(polled).toHaveLength(2);
        expect(badge().hidden).toBe(true);
        expect(played).toHaveLength(0);
    });

    it('with the drawer closed, shows the answer, badges the launcher, names the Assistant and chimes once', async () => {
        window.UnifiedAssistant!.close();
        await flush();

        replies.updates.push({
            status: 200,
            body: {
                status: 'assistant',
                last_message_id: 3,
                messages: [{ id: 3, role: 'assistant', kind: 'delivered', content: ANSWER }],
                support: staffSupport(false, 3),
                unseen: { count: 1, items: [{ conversation_id: 7, message_id: 3, kind: 'answer', from: 'Assistant', excerpt: 'Here is the answer to your question', at: null }] },
            },
        });
        await wait(20000);

        const turns = shadow().querySelectorAll('.turn.assistant');
        expect(turns[turns.length - 1].textContent).toContain('Payments show on the claim.');
        expect(badge().hidden).toBe(false);
        expect(badge().textContent).toBe('1');
        expect(played).toHaveLength(1);

        await wait(1500);
        const callout = shadow().querySelector<HTMLElement>('.team-callout')!;
        expect(callout).not.toBeNull();
        expect(callout.querySelector('.from-name')?.textContent).toBe('Assistant');
        expect(callout.querySelector('.tag')).toBeNull();
        expect(callout.querySelector('.view-unseen')?.textContent).toBe('View answer');
        expect(callout.textContent).not.toMatch(/\bAI\b|\bbot\b|\bchat\b/i);
    });

    it('stops looking quickly once nothing is on its way', async () => {
        const before = polled.length;
        await wait(20000);

        expect(polled).toHaveLength(before);
    });
});
