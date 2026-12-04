import { beforeAll, describe, expect, it, vi } from 'vitest';
import { liveToMessage } from '../src/realtime';

/**
 * "Like a group chat" (James, 2026-12-04): someone else at the agency whose
 * conversation our team merged with this one. SSO sends their messages as
 * `participant` with their name; the CRM's socket sends them as a `system`
 * line of kind `participant`.
 */

type Reply = { status: number; body: unknown };

const replies: Record<string, Reply[]> = { bootstrap: [] };

function shadow(): ShadowRoot {
    return document.querySelector('unified-assistant')!.shadowRoot!;
}

async function flush(): Promise<void> {
    for (let i = 0; i < 10; i++) {
        await Promise.resolve();
    }
}

beforeAll(async () => {
    vi.stubGlobal('fetch', async (url: string) => {
        const reply = url.includes('bootstrap') ? replies.bootstrap.shift() : undefined;

        if (!reply) {
            throw new TypeError('Failed to fetch');
        }

        return new Response(JSON.stringify(reply.body), { status: reply.status, headers: { 'Content-Type': 'application/json' } });
    });

    const script = document.createElement('script');
    script.dataset.unifiedAssistant = JSON.stringify({
        bootstrap: '/assistant/bootstrap',
        messages: '/assistant/messages',
        conversation: '/assistant/conversation',
        escalate: '/assistant/escalate',
        updates: '/assistant/updates',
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
                    { id: 1, role: 'user', content: 'Our export keeps failing', at: '2026-12-04T15:00:00+00:00' },
                    { id: 2, role: 'system', content: 'Sam Lee from your agency is also in this conversation.', at: '2026-12-04T15:01:00+00:00' },
                    { id: 3, role: 'participant', author: 'Sam Lee', content: 'It failed for me too.', at: '2026-12-04T15:02:00+00:00' },
                    { id: 4, role: 'staff', author: 'Ana Ruiz', content: 'Looking at it now.', at: '2026-12-04T15:03:00+00:00', attachments: [] },
                ],
            },
            conversations: [],
            suggestions: [],
            support: { enabled: true, status: 'needs_teammate', last_message_id: 4, participants: [{ name: 'Sam Lee' }] },
        },
    });

    await import('../src/index');
    await flush();
    window.UnifiedAssistant!.open();
    await flush();
});

describe('widget: other people in a merged conversation', () => {
    it('shows their message with their name and initials, on the far side, with no tag', () => {
        const turn = shadow().querySelector<HTMLElement>('.turn.participant')!;

        expect(turn).not.toBeNull();
        expect(turn.dataset.id).toBe('3');
        expect(turn.querySelector('.staff-name')!.textContent).toBe('Sam Lee');
        expect(turn.querySelector('.avatar')!.textContent).toBe('SL');
        expect(turn.querySelector('.bubble')!.textContent).toBe('It failed for me too.');
        expect(turn.querySelector('.tag')).toBeNull();
        expect(turn.classList.contains('staff')).toBe(false);
        expect(turn.classList.contains('user')).toBe(false);
    });

    it('shows the "also in this conversation" line once, as a line about the conversation', () => {
        const lines = Array.from(shadow().querySelectorAll('.system-line')).map((line) => line.textContent);

        expect(lines.filter((line) => line === 'Sam Lee from your agency is also in this conversation.')).toHaveLength(1);
    });

    it('keeps our team\'s reply tagged Unified and the person\'s own message theirs', () => {
        expect(shadow().querySelector('.turn.staff .tag')!.textContent).toBe('Unified');
        expect(shadow().querySelector('.turn.user .bubble')!.textContent).toBe('Our export keeps failing');
    });

    it('never uses the words the drawer must not say', () => {
        const text = shadow().querySelector('.turn.participant')!.textContent ?? '';

        expect(text).not.toMatch(/\b(chat|bot|AI|support)\b/i);
        expect(text).not.toContain('—');
    });
});

describe('liveToMessage: a participant line heard on the socket', () => {
    it('becomes a participant message with the writer\'s name and SSO\'s id', () => {
        expect(liveToMessage({ id: 55, author_type: 'system', kind: 'participant', author_name: 'Sam Lee', text: ' It failed for me too. ', sso_message_id: 912, created_at: '2026-12-04T15:02:00+00:00' })).toEqual({
            id: 912,
            role: 'participant',
            content: 'It failed for me too.',
            author: 'Sam Lee',
            attachments: null,
            at: '2026-12-04T15:02:00+00:00',
            crm_message_id: 55,
            live: true,
        });
    });

    it('leaves other system lines and staff replies as they were', () => {
        expect(liveToMessage({ id: 56, author_type: 'system', text: 'Handed to our team' })).toMatchObject({ role: 'system', author: null });
        expect(liveToMessage({ id: 57, author_type: 'staff', author_name: 'Ana Ruiz', text: 'Hi' })).toMatchObject({ role: 'staff', author: 'Ana Ruiz' });
        expect(liveToMessage({ id: 58, author_type: 'customer', text: 'Mine' })).toBeNull();
    });
});
