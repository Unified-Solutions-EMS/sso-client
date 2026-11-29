import { beforeAll, describe, expect, it, vi } from 'vitest';
import { liveToMessage } from '../src/realtime';

const ARTICLE = { label: 'Add a facility', url: 'https://wiki.unified-apps.com/cloudpcr/add-a-facility', kind: 'article' };
const PAGE = { label: 'Facilities page', url: 'https://cloudpcr.unified-apps.com/facilities' };

function shadow(): ShadowRoot {
    return document.querySelector('unified-assistant')!.shadowRoot!;
}

async function flush(): Promise<void> {
    for (let i = 0; i < 10; i++) {
        await Promise.resolve();
    }
}

function child(row: HTMLElement, name: string): HTMLElement | undefined {
    return Array.from(row.children).find((el): el is HTMLElement => el.classList.contains(name));
}

function staffTurn(id: number): HTMLElement {
    return shadow().querySelector<HTMLElement>(`.turn.staff[data-id="${id}"]`)!;
}

beforeAll(async () => {
    const bootstrap = {
        enabled: true,
        viewer: 'v1',
        conversation: {
            id: 7,
            title: 'Facilities',
            messages: [
                { id: 1, role: 'user', content: 'Is https://example.com/mine right?' },
                {
                    id: 2,
                    role: 'staff',
                    author: 'Val Ramos',
                    content: 'Here is the page: https://cloudpcr.unified-apps.com/facilities and the [guide](https://wiki.unified-apps.com/cloudpcr).',
                },
                {
                    id: 3,
                    role: 'staff',
                    author: 'Val Ramos',
                    content: 'This walks you through it.',
                    links: [ARTICLE, PAGE, { label: 'Bad', url: 'javascript:alert(1)', kind: 'article' }],
                },
                { id: 4, role: 'staff', author: 'Val Ramos', content: 'Anything else?' },
            ],
        },
        conversations: [],
        suggestions: [],
    };

    vi.stubGlobal('fetch', async () => new Response(JSON.stringify(bootstrap), { status: 200, headers: { 'Content-Type': 'application/json' } }));

    const script = document.createElement('script');
    script.dataset.unifiedAssistant = JSON.stringify({
        bootstrap: '/assistant/bootstrap',
        messages: '/assistant/messages',
        uploads: '/assistant/uploads',
        undo: '/assistant/actions/{action}/undo',
        review: '/assistant/review/{plan}/{verb}',
        conversation: '/assistant/conversation',
        csrf: 'token',
    });
    document.body.append(script);

    await import('../src/index');
    await flush();
    window.UnifiedAssistant!.open();
});

describe('widget: links in our team\'s replies', () => {
    it('makes an address a teammate pasted clickable and leaves the person\'s own text plain', () => {
        const anchors = staffTurn(2).querySelectorAll<HTMLAnchorElement>('.bubble a');

        expect(anchors).toHaveLength(2);
        expect(anchors[0].getAttribute('href')).toBe('https://cloudpcr.unified-apps.com/facilities');
        expect(anchors[0].textContent).toBe('cloudpcr.unified-apps.com/facilities');
        expect(anchors[0].target).toBe('_blank');
        expect(anchors[0].rel).toBe('noopener');
        expect(anchors[1].textContent).toBe('guide');
        expect(anchors[1].getAttribute('href')).toBe('https://wiki.unified-apps.com/cloudpcr');
        expect(shadow().querySelector('.turn.user a')).toBeNull();
    });

    it('shows an attached help article as a button with its label, and other links as chips', () => {
        const turn = staffTurn(3);
        const links = child(turn, 'links')!;
        const article = links.querySelector<HTMLAnchorElement>('a.link-chip.article')!;

        expect(child(turn, 'bubble')!.nextElementSibling).toBe(links);
        expect(article.textContent).toBe('Add a facility');
        expect(article.getAttribute('aria-label')).toBe('Open the guide: Add a facility');
        expect(article.getAttribute('href')).toBe(ARTICLE.url);
        expect(article.target).toBe('_blank');
        expect(article.rel).toBe('noopener');
        expect(article.querySelector('svg')).not.toBeNull();

        const chips = links.querySelectorAll<HTMLAnchorElement>('a.link-chip');
        expect(chips).toHaveLength(2);
        expect(chips[1].classList.contains('article')).toBe(false);
        expect(chips[1].textContent).toBe('Facilities page');
    });

    it('adds nothing to a reply without links', () => {
        expect(staffTurn(4).querySelector('.links')).toBeNull();
        expect(staffTurn(4).querySelector('.bubble a')).toBeNull();
    });
});

describe('a live reply from our team', () => {
    it('takes its links from the broadcast', () => {
        const message = liveToMessage({ id: 9, author_type: 'staff', author_name: 'Val Ramos', text: 'See this', links: [ARTICLE] });

        expect(message!.links).toEqual([ARTICLE]);
    });

    it('has none when the broadcast carries none, and a system line never has them', () => {
        expect(liveToMessage({ id: 10, author_type: 'staff', text: 'Hi', links: [] })!.links).toBeUndefined();
        expect(liveToMessage({ id: 11, author_type: 'staff', text: 'Hi' })!.links).toBeUndefined();
        expect(liveToMessage({ id: 12, author_type: 'system', text: 'Handed over', links: [ARTICLE] })!.links).toBeUndefined();
    });
});
