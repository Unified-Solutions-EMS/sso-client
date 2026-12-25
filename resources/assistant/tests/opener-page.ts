import { vi } from 'vitest';

/** Shared by the widget-opener tests: a page with (or without) the app's own Assistant button, and a mocked proxy. */

export const settings = {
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
};

export const intro = { show: true, title: 'Meet your Assistant', body: 'Ask it anything.', cta: 'Click here', badge: 1 };

export const teamReply = { conversation_id: 9, message_id: 50, kind: 'reply', from: 'Sam Lee', excerpt: 'Fixed it. Try again.', at: '2026-12-08T10:00:00Z' };

export function bootstrap(extra: Record<string, unknown> = {}): Record<string, unknown> {
    return { enabled: true, viewer: 'v1', conversation: { id: 7, title: null, messages: [] }, conversations: [], suggestions: [], ...extra };
}

export function mockProxy(body: unknown, answersAfterMs = 0): void {
    vi.stubGlobal('IntersectionObserver', undefined);
    vi.stubGlobal('fetch', async (url: string) => {
        if (url.includes('bootstrap')) {
            if (answersAfterMs > 0) {
                await new Promise((resolve) => setTimeout(resolve, answersAfterMs));
            }

            return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
        }

        throw new TypeError('Failed to fetch');
    });
}

export function addScript(): void {
    const script = document.createElement('script');
    script.dataset.unifiedAssistant = JSON.stringify(settings);
    document.body.append(script);
}

/** The app's button as an app draws it: hidden, with or without its own place for the count. */
export function addOpener(options: { badge?: boolean; rect?: Partial<DOMRect> } = {}): HTMLButtonElement {
    const button = document.createElement('button');
    button.hidden = true;
    button.setAttribute('data-unified-assistant-opener', '');
    button.append('Assistant');

    if (options.badge) {
        const badge = document.createElement('span');
        badge.setAttribute('data-unified-assistant-badge', '');
        badge.hidden = true;
        button.append(badge);
    }

    const rect = { left: 800, top: 8, width: 100, height: 32, ...options.rect };
    button.getBoundingClientRect = () => ({ ...rect, right: rect.left + rect.width, bottom: rect.top + rect.height, x: rect.left, y: rect.top, toJSON: () => rect }) as DOMRect;

    const bar = document.createElement('nav');
    bar.append(button);
    document.body.prepend(bar);

    return button;
}

export function screenSize(width: number, height: number): void {
    vi.spyOn(document.documentElement, 'clientWidth', 'get').mockReturnValue(width);
    vi.stubGlobal('innerHeight', height);
    // happy-dom has no layout: nothing is pinned under the launcher.
    document.elementsFromPoint = () => [];
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('639px') && width < 640, media: query, addEventListener: () => {}, removeEventListener: () => {} }));
}

export function shadow(): ShadowRoot {
    return document.querySelector('unified-assistant')!.shadowRoot!;
}

export function launcher(): HTMLButtonElement {
    return shadow().querySelector<HTMLButtonElement>('.launcher')!;
}

export function callout(): HTMLElement | null {
    return shadow().querySelector<HTMLElement>('.callout');
}

export function drawerOpen(): boolean {
    return shadow().querySelector('.drawer')!.classList.contains('open');
}

export async function wait(ms: number): Promise<void> {
    await vi.advanceTimersByTimeAsync(ms);

    for (let i = 0; i < 40; i++) {
        await Promise.resolve();
    }
}
