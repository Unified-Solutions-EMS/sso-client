import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';

type Reply = { status: number; body: unknown };

const replies: Record<string, Reply[]> = { bootstrap: [], updates: [], seen: [] };
const calls: Array<{ method: string; url: string; body: unknown }> = [];

const reply = { conversation_id: 9, message_id: 50, kind: 'reply', from: 'Sam Lee', excerpt: 'Fixed it. See the export guide and try again.', at: '2026-12-08T10:00:00Z' };
const update = { conversation_id: 7, message_id: 40, kind: 'update', from: 'Halligan', excerpt: 'The fix for the export shipped. Is it working for you now?', at: '2026-12-08T09:00:00Z' };
const solved = { conversation_id: 7, message_id: 60, kind: 'solved', from: 'Our team', excerpt: "Marked this resolved. If it isn't fixed, choose This isn't fixed yet.", at: '2026-12-08T11:00:00Z' };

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
            conversation: {
                id: 7,
                title: 'Export',
                messages: [
                    { id: 30, role: 'user', content: 'The export failed' },
                    { id: 40, role: 'staff', author: 'Halligan', content: 'The fix for the export shipped. Is it working for you now?', kind: 'automated', confirm: { state: 'pending', answered_at: null } },
                ],
            },
            conversations: [{ id: 9, title: 'Billing question', last_activity_at: null, message_count: 3, status: 'needs_teammate', unseen_from_team: true }],
            suggestions: [],
            intro: { show: true, title: 'Meet your Assistant', body: 'Ask it anything.', cta: 'Click here', badge: 1 },
            support,
            unseen: { count: 2, items: [reply, update] },
        },
    });

    await import('../src/index');
    await flush();
});

afterAll(() => {
    vi.useRealTimers();
});

describe('widget: what our team wrote shows over the launcher until it is read', () => {
    it('badges the launcher with the count at once, and shows nothing else yet', () => {
        expect(badge().hidden).toBe(false);
        expect(badge().textContent).toBe('2');
        expect(shadow().querySelector('.callout')).toBeNull();
    });

    it('shows the newest one after a beat, ahead of the first-run callout', async () => {
        await wait(1500);

        const callout = teamCallout()!;
        expect(callout).not.toBeNull();
        expect(callout.getAttribute('aria-live')).toBe('polite');
        expect(callout.querySelector('.from-name')!.textContent).toBe('Sam Lee');
        expect(callout.querySelector('.tag')!.textContent).toBe('Unified');
        expect(callout.querySelector('.callout-body')!.textContent).toBe('Fixed it. See the export guide and try again.');
        expect(callout.querySelector('.callout-more')!.textContent).toBe('and 1 more');
        expect(callout.querySelector('.view-unseen')!.textContent).toBe('View reply');
        expect(shadow().querySelectorAll('.callout')).toHaveLength(1);
        expect(shadow().textContent).not.toContain('Meet your Assistant');
    });

    it('the X hides it for this page only: the badge stays and nothing is stored', async () => {
        teamCallout()!.querySelector<HTMLButtonElement>('.dismiss')!.click();
        await flush();

        expect(teamCallout()).toBeNull();
        expect(shadow().textContent).not.toContain('Meet your Assistant');
        expect(badge().textContent).toBe('2');
        expect(Object.keys(sessionStorage).some((key) => key.includes('unseen'))).toBe(false);
        expect(Object.keys(localStorage).some((key) => key.includes('unseen'))).toBe(false);
    });

    it('asks once a minute while closed and brings the callout back for something newer', async () => {
        replies.updates.push({
            status: 200,
            body: {
                status: 'resolved',
                last_message_id: 60,
                messages: [{ id: 60, role: 'system', content: 'Our team marked this resolved.', kind: 'resolved' }],
                support: { ...support, status: 'resolved', closed: true, last_message_id: 60 },
                unseen: { count: 3, items: [solved, reply, update] },
            },
        });

        await wait(60000);

        const poll = calls.filter((call) => call.url.includes('/updates'));
        expect(poll).toHaveLength(1);
        expect(poll[0].url).toContain('conversation=7');

        const callout = teamCallout()!;
        expect(callout.querySelector('.from-name')!.textContent).toBe('Our team');
        expect(callout.querySelector('.callout-body')!.textContent).toBe("Marked this resolved. If it isn't fixed, choose This isn't fixed yet.");
        expect(callout.querySelector('.callout-more')!.textContent).toBe('and 2 more');
        expect(callout.querySelector('.view-unseen')!.textContent).toBe('View');
        expect(badge().textContent).toBe('3');
    });

    it('View opens the drawer on that conversation, and once it is on screen the read receipt clears it', async () => {
        replies.seen.push({ status: 200, body: { ok: true, seen: { message_id: 60, at: null }, unseen: { count: 1, items: [reply] } } });

        teamCallout()!.querySelector<HTMLButtonElement>('.view-unseen')!.click();
        await wait(1100);

        expect(shadow().querySelector('.drawer')!.classList.contains('open')).toBe(true);
        expect(teamCallout()).toBeNull();
        expect(calls.filter((call) => call.url.includes('bootstrap'))).toHaveLength(1);

        const receipt = calls.find((call) => call.url.includes('/seen'))!;
        expect(receipt.body).toEqual({ conversation_id: 7, last_message_id: 60 });
    });

    it('while open on another conversation, the drawer offers the reply waiting elsewhere', () => {
        const line = shadow().querySelector<HTMLButtonElement>('.context-line.unseen-elsewhere')!;

        expect(line).not.toBeNull();
        expect(line.textContent).toBe('New reply from Sam Lee');
    });

    it('closing shows the badge for what is left; the callout stays hidden for what the X already hid', async () => {
        window.UnifiedAssistant!.close();
        await flush();

        expect(badge().hidden).toBe(false);
        expect(badge().textContent).toBe('1');
        expect(teamCallout()).toBeNull();
    });

    it('the line in the drawer opens the other conversation', async () => {
        replies.bootstrap.push({
            status: 200,
            body: {
                enabled: true,
                viewer: 'v1',
                conversation: { id: 9, title: 'Billing question', messages: [{ id: 45, role: 'user', content: 'Question' }, { id: 50, role: 'staff', author: 'Sam Lee', content: 'Fixed it. See the export guide and try again.' }] },
                conversations: [],
                suggestions: [],
                support: { ...support, status: 'needs_teammate', last_message_id: 50 },
                unseen: { count: 1, items: [reply] },
            },
        });
        replies.seen.push({ status: 200, body: { ok: true, seen: { message_id: 50, at: null }, unseen: { count: 0, items: [] } } });

        window.UnifiedAssistant!.open();
        await flush();
        shadow().querySelector<HTMLButtonElement>('.context-line.unseen-elsewhere')!.click();
        await wait(1100);

        expect(calls.some((call) => call.url.includes('bootstrap') && call.url.includes('conversation=9'))).toBe(true);
        expect(calls.filter((call) => call.url.includes('/seen')).pop()!.body).toEqual({ conversation_id: 9, last_message_id: 50 });
        expect(shadow().querySelector('.context-line.unseen-elsewhere')).toBeNull();

        window.UnifiedAssistant!.close();
        await flush();

        // Nothing from our team is left, so the first-run callout (still due) has the corner again.
        expect(teamCallout()).toBeNull();
        expect(shadow().querySelector('.callout')!.textContent).toContain('Meet your Assistant');
        expect(badge().textContent).toBe('1');
    });
});
