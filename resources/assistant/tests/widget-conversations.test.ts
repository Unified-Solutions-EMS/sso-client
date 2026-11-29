import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

/**
 * One problem per conversation (UNI-2086): the labeled Conversations and New
 * conversation controls, the grouped list, closed conversations, a turn SSO
 * stored in another conversation, "Started from", the line while our team
 * has the conversation, the offer, and the support block on a rating answer.
 */

type Reply = { status: number; body: unknown };

const replies: Record<string, Reply[]> = { bootstrap: [], messages: [], escalate: [], clear: [], updates: [], rating: [], uploads: [] };
const calls: Array<{ key: string; url: string; body: Record<string, unknown> | null }> = [];

type Summary = { id: number; title: string; status?: string; unseen_from_team?: boolean };

const summary = (id: number, title: string, status?: string, unseen?: boolean): Summary => {
    const row: Record<string, unknown> = { id, title, last_activity_at: null, message_count: 2 };

    if (status !== undefined) {
        row.status = status;
    }

    if (unseen !== undefined) {
        row.unseen_from_team = unseen;
    }

    return row as Summary;
};

interface ThreadOptions {
    status?: string;
    closed?: boolean;
    enabled?: boolean;
    conversations?: Summary[];
    continuedFrom?: { id: number; title: string } | null;
    title?: string | null;
    rated?: boolean;
}

const thread = (id: number, messages: unknown[], options: ThreadOptions = {}): unknown => {
    const support: Record<string, unknown> = { enabled: options.enabled ?? true, status: options.status ?? 'assistant', last_message_id: 0 };

    if (options.closed !== undefined) {
        support.closed = options.closed;
    }

    const conversation: Record<string, unknown> = { id, title: options.title ?? null, messages };

    if (options.continuedFrom !== undefined) {
        conversation.continued_from = options.continuedFrom;
    }

    return {
        enabled: true,
        viewer: 'v1',
        conversation,
        conversations: options.conversations ?? [],
        suggestions: [],
        support,
        rating: { enabled: true, score: options.rated ? 5 : null, note: null, rated_at: null, phone: null },
    };
};

const answered = [
    { id: 1, role: 'user', content: 'The shift template will not save' },
    { id: 2, role: 'staff', author: 'Val', content: 'Fixed it, try again.' },
    { id: 3, role: 'system', content: 'Our team marked this resolved.' },
];

function shadow(): ShadowRoot {
    return document.querySelector('unified-assistant')!.shadowRoot!;
}

function $(selector: string): HTMLElement | null {
    return shadow().querySelector<HTMLElement>(selector);
}

function composer(): HTMLTextAreaElement {
    return shadow().querySelector('textarea')!;
}

function called(key: string): Array<{ url: string; body: Record<string, unknown> | null }> {
    return calls.filter((call) => call.key === key);
}

async function flush(): Promise<void> {
    for (let i = 0; i < 16; i++) {
        await Promise.resolve();
    }
}

async function type(text: string): Promise<void> {
    composer().value = text;
    composer().dispatchEvent(new Event('input'));
    $('.send')!.click();
    await flush();
}

async function pick(name: string): Promise<void> {
    const input = shadow().querySelector<HTMLInputElement>('input[type=file]')!;
    Object.defineProperty(input, 'files', { configurable: true, value: [new File(['x'], name, { type: 'text/csv' })] });
    input.dispatchEvent(new Event('change'));
    await flush();
}

/** Loads a thread the way the person would: New conversation (pressed again past a rating card), answered with it. */
async function load(body: unknown): Promise<void> {
    replies.clear.push({ status: 200, body });
    const before = called('clear').length;
    $('.toolbar .new-conversation')!.click();
    await flush();

    if (called('clear').length === before) {
        $('.toolbar .new-conversation')!.click();
        await flush();
    }
}

function lastTurnText(): string {
    return Array.from(shadow().querySelectorAll('.list .turn .bubble')).pop()?.textContent ?? '';
}

beforeAll(async () => {
    vi.stubGlobal('fetch', async (url: string, init: RequestInit) => {
        const key = url.includes('bootstrap')
            ? 'bootstrap'
            : url.endsWith('/escalate')
              ? 'escalate'
              : url.includes('/updates')
                ? 'updates'
                : url.endsWith('/rating')
                  ? 'rating'
                  : url.includes('/uploads')
                    ? 'uploads'
                    : url.endsWith('/conversation')
                      ? 'clear'
                      : 'messages';

        calls.push({ key, url, body: typeof init.body === 'string' ? JSON.parse(init.body) : null });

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
        escalate_message: true,
        csrf: 'token',
    });
    document.body.append(script);

    // Boots closed, with a reply from our team waiting in another conversation.
    replies.bootstrap.push({
        status: 200,
        body: thread(90, [], {
            conversations: [
                summary(90, 'Current'),
                summary(81, 'Truck check list missing', 'needs_teammate', true),
                summary(82, 'How do I add a facility', 'assistant'),
                summary(80, 'Shift template will not save', 'resolved'),
            ],
        }),
    });

    await import('../src/index');
    await flush();
});

afterEach(() => {
    vi.useRealTimers();
    calls.length = 0;
});

describe('widget: one problem per conversation', () => {
    it('badges the launcher for a reply from our team waiting in another conversation', () => {
        expect($('.launcher .badge')!.hidden).toBe(false);
    });

    it('shows Conversations and New conversation as labeled controls under the header', () => {
        window.UnifiedAssistant!.open();

        const toggle = $('.toolbar .history') as HTMLButtonElement;
        const start = $('.toolbar .new-conversation') as HTMLButtonElement;

        expect(toggle.tagName).toBe('BUTTON');
        expect(toggle.textContent).toBe('Conversations');
        expect(start.textContent).toBe('New conversation');
        expect($('.header .history')).toBeNull();
        expect(toggle.getAttribute('aria-expanded')).toBe('false');
        expect($('.toolbar .history .dot')!.hidden).toBe(false);
        expect(toggle.getAttribute('aria-label')).toBe('Conversations, New reply from our team');

        toggle.click();
        expect(toggle.getAttribute('aria-expanded')).toBe('true');
        expect($('.panel')!.hidden).toBe(false);
        expect($('.panel .sound-switch')).not.toBeNull();
    });

    it('groups the list into Open, Earlier and Resolved with tags, leaving the open conversation out', () => {
        const groups = Array.from(shadow().querySelectorAll<HTMLElement>('.panel .thread-group'));

        expect(groups.map((group) => group.querySelector('h3')!.textContent)).toEqual(['Open', 'Earlier', 'Resolved']);
        expect(groups.map((group) => group.getAttribute('aria-labelledby'))).toEqual(['ua-group-open', 'ua-group-earlier', 'ua-group-resolved']);
        expect(groups.map((group) => Array.from(group.querySelectorAll('.thread')).map((row) => row.getAttribute('data-conversation')))).toEqual([['81'], ['82'], ['80']]);

        const tags = (id: string): string[] => Array.from(shadow().querySelectorAll(`.thread[data-conversation="${id}"] .tag`)).map((tag) => tag.textContent ?? '');
        expect(tags('81')).toEqual(['New reply', 'With our team']);
        expect(tags('82')).toEqual([]);
        expect(tags('80')).toEqual(['Resolved']);
        expect($('.panel')!.textContent).not.toMatch(/—|\bchat\b|\bbot\b|\bAI\b|support|ticket|thread/i);

        $('.toolbar .history')!.click();
    });

    it('lists an older SSO\'s summaries as one plain list, with no heading and no tags', async () => {
        await load(thread(91, [], { conversations: [summary(70, 'First'), summary(71, 'Second')] }));
        $('.toolbar .history')!.click();

        const groups = shadow().querySelectorAll('.panel .thread-group');
        expect(groups).toHaveLength(1);
        expect(groups[0].querySelector('h3')).toBeNull();
        expect(groups[0].hasAttribute('aria-labelledby')).toBe(false);
        expect(shadow().querySelectorAll('.panel .thread')).toHaveLength(2);
        expect(shadow().querySelectorAll('.panel .tag')).toHaveLength(0);
        expect($('.toolbar .history .dot')!.hidden).toBe(true);

        $('.toolbar .history')!.click();
    });

    it('shows a closed conversation with the rating card first, then the resolved card and the line by the composer', async () => {
        await load(thread(92, [], { conversations: [summary(80, 'Shift template will not save', 'resolved')] }));
        $('.toolbar .history')!.click();
        replies.bootstrap.push({ status: 200, body: thread(80, answered, { status: 'resolved', closed: true, title: 'Shift template will not save' }) });
        $('.thread[data-conversation="80"]')!.click();
        await flush();

        expect(called('bootstrap')[0].url).toContain('conversation=80');
        expect($('.reopened')!.hidden).toBe(false);
        expect($('.reopened')!.textContent).toBe('Earlier conversation: Shift template will not save');
        expect($('.reopened')!.textContent).not.toContain('Reopened');

        const list = $('.list')!;
        const rating = list.querySelector('.rating-card')!.closest('.list > *')!;
        const closed = list.querySelector('.turn.closed')!;
        expect(list.lastElementChild).toBe(closed);
        expect(rating.compareDocumentPosition(closed) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(list.querySelector('.system-line')!.textContent).toBe('Our team marked this resolved.');
        expect(closed.querySelector('.card-title')!.textContent).toBe('This conversation is resolved.');
        expect(Array.from(closed.querySelectorAll('button')).map((button) => button.textContent)).toEqual(['Start a new conversation', "This isn't fixed yet"]);
        expect($('.composer-note')!.hidden).toBe(false);
        expect($('.composer-note')!.textContent).toBe('A new message starts a new conversation.');
    });

    it('reopens it with "This isn\'t fixed yet" and shows that our team has it again', async () => {
        replies.escalate.push({
            status: 200,
            body: thread(80, [...answered, { id: 4, role: 'system', content: 'Reopened. You told us this is not fixed yet.' }], { status: 'needs_teammate', closed: false, title: 'Shift template will not save' }),
        });
        $('.turn.closed .not-fixed')!.click();
        await flush();

        expect(called('escalate')).toHaveLength(1);
        expect(called('escalate')[0].body).toEqual({ conversation_id: 80, question: null });
        expect($('.turn.closed')).toBeNull();
        expect($('.composer-note')!.textContent).toBe('Our team has this conversation. For anything else, start a new conversation.');
        expect($('.composer-note .start-new')!.tagName).toBe('BUTTON');
    });

    it('starts a new conversation from the line while our team has it, without the rating card', async () => {
        replies.clear.push({ status: 200, body: thread(93, []) });
        $('.composer-note .start-new')!.click();
        await flush();

        expect(called('clear')).toHaveLength(1);
        expect($('.rating-card')).toBeNull();
        expect($('.composer-note')!.hidden).toBe(true);
        expect($('.reopened')!.hidden).toBe(true);
    });

    it('changes nothing for a resolved conversation that is not closed, or from an SSO that does not say', async () => {
        await load(thread(94, answered, { status: 'resolved', closed: false, rated: true }));
        expect($('.turn.closed')).toBeNull();
        expect($('.composer-note')!.hidden).toBe(true);

        await load(thread(95, answered, { status: 'resolved', rated: true }));
        expect($('.turn.closed')).toBeNull();
        expect($('.composer-note')!.hidden).toBe(true);
    });

    it('shows the new conversation when SSO stored the turn there, with "Started from" opening the earlier one', async () => {
        await load(thread(80, answered, { status: 'resolved', closed: true, rated: true, title: 'Shift template will not save' }));
        replies.messages.push({ status: 200, body: { reply: 'I can help with that.', message_id: 11, conversation_id: 96, turn_state: 'complete' } });
        replies.bootstrap.push({
            status: 200,
            body: thread(
                96,
                [
                    { id: 10, role: 'user', content: 'Another question' },
                    { id: 11, role: 'assistant', content: 'I can help with that.' },
                ],
                { continuedFrom: { id: 80, title: 'Shift template will not save' }, title: 'Another question' },
            ),
        });
        await type('Another question');

        expect(called('messages')[0].body).toEqual(expect.objectContaining({ message: 'Another question', conversation_id: 80 }));
        expect(called('bootstrap')[0].url).toContain('conversation=96');
        expect($('.turn.closed')).toBeNull();
        expect(Array.from(shadow().querySelectorAll('.list .turn[data-id]')).map((turn) => turn.getAttribute('data-id'))).toEqual(['10', '11']);

        const from = $('.reopened .started-from') as HTMLButtonElement;
        expect(from.tagName).toBe('BUTTON');
        expect(from.textContent).toBe('Started from: Shift template will not save');

        replies.messages.push({ status: 200, body: { reply: 'Sure.', message_id: 13, conversation_id: 96 } });
        await type('One more thing');
        expect(called('messages')[1].body).toEqual(expect.objectContaining({ conversation_id: 96 }));
        expect(called('bootstrap')).toHaveLength(1);

        replies.bootstrap.push({ status: 200, body: thread(80, answered, { status: 'resolved', closed: true, rated: true, title: 'Shift template will not save' }) });
        from.click();
        await flush();
        expect(called('bootstrap')[1].url).toContain('conversation=80');
        expect($('.reopened')!.textContent).toBe('Earlier conversation: Shift template will not save');
    });

    it('shows the reply in place when the other conversation cannot be read', async () => {
        await load(thread(80, answered, { status: 'resolved', closed: true, rated: true }));
        replies.messages.push({ status: 200, body: { reply: 'Noted.', message_id: 21, conversation_id: 97 } });
        await type('Still there?');

        expect(called('bootstrap')).toHaveLength(1);
        expect(lastTurnText()).toBe('Noted.');
    });

    it('follows "Talk to our team" on a closed conversation into the new conversation SSO answers with', async () => {
        await load(thread(80, answered, { status: 'resolved', closed: true, rated: true, title: 'Shift template will not save' }));
        $('.toolbar .history')!.click();
        $('.talk-to-team')!.click();
        replies.escalate.push({
            status: 200,
            body: thread(98, [{ id: 30, role: 'user', content: 'Different problem' }], { status: 'needs_teammate', closed: false, continuedFrom: { id: 80, title: 'Shift template will not save' } }),
        });
        await type('Different problem');

        expect(called('escalate')[0].body).toEqual(expect.objectContaining({ conversation_id: 80, question: 'Different problem', message: 'Different problem' }));
        expect($('.reopened')!.textContent).toBe('Started from: Shift template will not save');
        expect($('.turn.closed')).toBeNull();

        replies.messages.push({ status: 200, body: { reply: null, message_id: 31, conversation_id: 98, support: { enabled: true, status: 'needs_teammate', last_message_id: 31 } } });
        await type('More detail');
        expect(called('messages')[0].body).toEqual(expect.objectContaining({ conversation_id: 98 }));
    });
});

describe('widget: a different question while our team has the conversation', () => {
    const offerTurn = (text: string, kind = 'new_conversation'): unknown => ({
        reply: 'This looks like a different question from the one our team is working on. Start a new conversation for it?',
        message_id: null,
        turn_state: 'awaiting_user',
        offer: { kind, message: text },
        support: { enabled: true, status: 'needs_teammate', last_message_id: 2 },
    });

    it('offers a new conversation and sends the held message there with its file', async () => {
        await load(thread(100, answered.slice(0, 2), { status: 'needs_teammate' }));
        replies.uploads.push({ status: 200, body: { ok: true, upload: { id: 55 } } });
        await pick('roster.csv');
        replies.messages.push({ status: 200, body: offerTurn('Can you add a facility?') });
        await type('Can you add a facility?');

        expect(called('messages')[0].body).toEqual(expect.objectContaining({ attachments: [55] }));

        const turn = Array.from(shadow().querySelectorAll('.list .turn.assistant')).pop()!;
        expect(turn.querySelector('.bubble')!.textContent).toContain('This looks like a different question');
        expect(Array.from(turn.querySelectorAll('.offer-actions button')).map((button) => button.textContent)).toEqual(['Start a new conversation', 'Keep it here']);
        expect($('.feedback-card')).toBeNull();
        expect($('.rating-card')).toBeNull();

        replies.clear.push({ status: 200, body: thread(101, []) });
        replies.messages.push({ status: 200, body: { reply: 'Which facility?', message_id: 41, conversation_id: 101, turn_state: 'awaiting_user' } });
        const clearsBefore = called('clear').length;
        const start = turn.querySelector<HTMLButtonElement>('.offer-new')!;
        start.click();
        turn.querySelector<HTMLButtonElement>('.offer-keep')!.click();
        await flush();

        expect(called('clear')).toHaveLength(clearsBefore + 1);
        expect(called('escalate')).toHaveLength(0);
        expect(called('messages').at(-1)!.body).toEqual(expect.objectContaining({ message: 'Can you add a facility?', conversation_id: 101, attachments: [55] }));
        expect(lastTurnText()).toBe('Which facility?');
        expect($('.offer-actions')).toBeNull();
    });

    it('keeps it here with escalate and shows the answer', async () => {
        await load(thread(102, answered.slice(0, 2), { status: 'needs_teammate' }));
        replies.messages.push({ status: 200, body: offerTurn('Also the printer') });
        await type('Also the printer');

        replies.escalate.push({ status: 200, body: thread(102, [...answered.slice(0, 2), { id: 50, role: 'user', content: 'Also the printer' }], { status: 'needs_teammate' }) });
        $('.offer-keep')!.click();
        await flush();

        expect(called('escalate')[0].body).toEqual({ conversation_id: 102, question: null });
        expect($('.offer-actions')).toBeNull();
        expect(shadow().querySelector('.list .turn[data-id="50"]')).not.toBeNull();
    });

    it('drops the buttons when the person writes something else instead, and ignores an unknown offer', async () => {
        await load(thread(103, answered.slice(0, 2), { status: 'needs_teammate' }));
        replies.messages.push({ status: 200, body: offerTurn('Another thing') });
        await type('Another thing');
        expect($('.offer-actions')).not.toBeNull();

        replies.messages.push({ status: 200, body: { reply: null, message_id: 61, support: { enabled: true, status: 'needs_teammate', last_message_id: 61 } } });
        await type('Never mind, keep it');
        expect($('.offer-actions')).toBeNull();
        expect(called('messages').at(-1)!.body).toEqual(expect.objectContaining({ message: 'Never mind, keep it', conversation_id: 103 }));

        replies.messages.push({ status: 200, body: offerTurn('Something', 'split_somewhere') });
        await type('Something');
        expect($('.offer-actions')).toBeNull();
        expect(lastTurnText()).toContain('This looks like a different question');
    });
});

describe('widget: the support block on a rating answer', () => {
    it('takes the support SSO sends with a rating', async () => {
        await load(thread(110, [{ id: 1, role: 'user', content: 'Hi' }, { id: 2, role: 'assistant', content: 'Hello.' }]));
        window.UnifiedAssistant!.close();
        expect($('.rating-card')).not.toBeNull();
        window.UnifiedAssistant!.open();

        expect($('.team-entry')!.hidden).toBe(false);
        shadow().querySelectorAll<HTMLButtonElement>('.rating-card .face')[4].click();
        replies.rating.push({ status: 200, body: { ok: true, rating: { enabled: true, score: 5, note: null, rated_at: null, phone: null }, support: { enabled: false, status: 'resolved', closed: false, last_message_id: 2 } } });
        $('.rating-send')!.click();
        await flush();

        expect(called('rating')[0].body).toEqual({ conversation_id: 110, score: 5 });
        expect($('.team-entry')!.hidden).toBe(true);
        expect($('.turn.closed')).toBeNull();
    });
});
