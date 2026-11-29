import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';

/**
 * UNI-2086: the CRM's live `conversation.updated` carries only the status, so a
 * flip to resolved reads `updates` once and takes its `support` block before
 * the "This conversation is resolved." card is shown. Never guessed.
 */

type Handler = (data: unknown) => void;

const fake = vi.hoisted(() => {
    class FakeChannel {
        handlers = new Map<string, Handler[]>();
        triggered: Array<[string, unknown]> = [];

        constructor(public name: string) {}

        bind(event: string, handler: Handler): this {
            this.handlers.set(event, [...(this.handlers.get(event) ?? []), handler]);

            return this;
        }

        emit(event: string, data: unknown = {}): void {
            for (const handler of this.handlers.get(event) ?? []) {
                handler(data);
            }
        }

        trigger(event: string, data: unknown): boolean {
            this.triggered.push([event, data]);

            return true;
        }
    }

    class FakePusher {
        static instances: FakePusher[] = [];
        channels = new Map<string, FakeChannel>();
        disconnected = false;
        stateHandlers: Handler[] = [];
        connection = {
            bind: (event: string, handler: Handler) => {
                if (event === 'state_change') {
                    this.stateHandlers.push(handler);
                }
            },
        };

        constructor(
            public key: string,
            public options: Record<string, any>,
        ) {
            FakePusher.instances.push(this);
        }

        subscribe(name: string): FakeChannel {
            const channel = new FakeChannel(name);
            this.channels.set(name, channel);

            return channel;
        }

        channel(name: string): FakeChannel | undefined {
            return this.channels.get(name);
        }

        disconnect(): void {
            this.disconnected = true;
        }

        state(current: string): void {
            for (const handler of this.stateHandlers) {
                handler({ previous: 'connecting', current });
            }
        }

        only(): FakeChannel {
            return Array.from(this.channels.values())[0];
        }
    }

    return { FakePusher };
});

vi.mock('pusher-js', () => ({ default: fake.FakePusher }));

type Reply = { status: number; body: unknown };

const replies: Record<string, Reply[]> = { bootstrap: [], updates: [], conversation: [] };
const polled: string[] = [];

const realtime = (channel: string): unknown => ({
    host: 'ws-test-reverb.laravel.cloud',
    port: 443,
    scheme: 'https',
    key: 'reverb-key',
    channel,
    auth_url: 'https://crm.test/broadcasting/auth/customer',
    token: 'token',
    name: 'Jane Doe',
});

const support = (status: string, closed: boolean, channel: string): Record<string, unknown> => ({ enabled: true, status, closed, last_message_id: 3, realtime: realtime(channel) });

const thread = (id: number): unknown => ({
    enabled: true,
    viewer: 'v1',
    conversation: { id, title: null, messages: waiting },
    conversations: [],
    suggestions: [],
    support: support('needs_teammate', false, `support.conversation.${id}`),
});

const waiting = [
    { id: 1, role: 'user', content: 'export last month' },
    { id: 2, role: 'assistant', content: "I can't see the state export from here." },
    { id: 3, role: 'system', content: 'Handed to our team' },
];

function shadow(): ShadowRoot {
    return document.querySelector('unified-assistant')!.shadowRoot!;
}

async function flush(): Promise<void> {
    for (let i = 0; i < 12; i++) {
        await Promise.resolve();
    }
}

function pusher(): InstanceType<typeof fake.FakePusher> {
    return fake.FakePusher.instances[fake.FakePusher.instances.length - 1];
}

async function resolvedLive(updatesBody: unknown): Promise<void> {
    replies.updates.push({ status: 200, body: updatesBody });
    pusher().only().emit('conversation.updated', { status: 'closed', support_status: 'resolved' });
    await flush();
    await vi.advanceTimersByTimeAsync(0);
    await flush();
}

async function next(id: number): Promise<void> {
    replies.conversation.push({ status: 200, body: thread(id) });
    shadow().querySelector<HTMLButtonElement>('.toolbar .new-conversation')!.click();
    await flush();
}

beforeAll(async () => {
    vi.useFakeTimers();
    vi.stubGlobal('fetch', async (url: string) => {
        const key = url.includes('bootstrap') ? 'bootstrap' : url.includes('/updates') ? 'updates' : 'conversation';

        if (key === 'updates') {
            polled.push(url);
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
        csrf: 'token',
    });
    document.body.append(script);
    replies.bootstrap.push({ status: 200, body: thread(7) });

    await import('../src/index');
    await flush();
    window.UnifiedAssistant!.open();
    await flush();
});

afterAll(() => {
    vi.useRealTimers();
});

describe('widget: learning that a conversation is closed', () => {
    it('reads updates once when the socket says resolved, and shows the card when SSO says closed', async () => {
        const before = polled.length;
        await resolvedLive({ status: 'resolved', last_message_id: 3, messages: [], support: support('resolved', true, 'support.conversation.7') });

        expect(polled).toHaveLength(before + 1);
        expect(polled.at(-1)).toContain('conversation=7');
        expect(shadow().querySelector('.turn.closed .card-title')!.textContent).toBe('This conversation is resolved.');
        expect(shadow().querySelector<HTMLElement>('.composer-note')!.textContent).toBe('A new message starts a new conversation.');
    });

    it('shows no card when the updates answer says the conversation is not closed', async () => {
        await next(8);
        await resolvedLive({ status: 'resolved', last_message_id: 3, messages: [], support: support('resolved', false, 'support.conversation.8') });

        expect(shadow().querySelector('.turn.closed')).toBeNull();
        expect(shadow().querySelector<HTMLElement>('.composer-note')!.hidden).toBe(true);
    });

    it('does not guess when the updates answer has no support block (an older SSO)', async () => {
        await next(9);
        await resolvedLive({ status: 'resolved', last_message_id: 3, messages: [] });

        expect(shadow().querySelector('.turn.closed')).toBeNull();
        expect(shadow().querySelector<HTMLElement>('.composer-note')!.hidden).toBe(true);
    });

    it('takes closed from a poll that turns the status resolved, without a second read', async () => {
        await next(10);
        pusher().state('unavailable');
        replies.updates.push({ status: 200, body: { status: 'resolved', last_message_id: 3, messages: [], support: support('resolved', true, 'support.conversation.10') } });
        const before = polled.length;
        await vi.advanceTimersByTimeAsync(5000);
        await flush();
        await vi.advanceTimersByTimeAsync(60000);
        await flush();

        expect(polled).toHaveLength(before + 1);
        expect(shadow().querySelector('.turn.closed')).not.toBeNull();
    });
});
