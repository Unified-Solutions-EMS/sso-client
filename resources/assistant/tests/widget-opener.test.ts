import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';
import { addOpener, addScript, bootstrap, callout, drawerOpen, intro, launcher, mockProxy, screenSize, shadow, teamReply, wait } from './opener-page';

const html = document.documentElement;
let opener: HTMLButtonElement;

function badge(of: HTMLElement): HTMLElement {
    return of.querySelector<HTMLElement>('[data-unified-assistant-badge]')!;
}

function noTraceOfTheLauncher(): void {
    expect(launcher().hidden).toBe(true);
    expect(html.hasAttribute('data-unified-assistant')).toBe(false);
    expect(document.querySelector('[data-unified-assistant-scroller]')).toBeNull();
    expect(document.querySelector<HTMLElement>('unified-assistant')!.style.getPropertyValue('--ua-lift')).toBe('');
}

beforeAll(async () => {
    vi.useFakeTimers();
    screenSize(1440, 900);
    mockProxy(bootstrap({ intro, unseen: { count: 1, items: [teamReply] } }), 200);
    opener = addOpener({ badge: true, rect: { left: 1300 } });
    addScript();

    await import('../src/index');
    await wait(100);
    // Still asking SSO: the button does not show before the answer.
    expect(opener.hidden).toBe(true);
    await wait(100);
});

afterAll(() => {
    vi.useRealTimers();
});

describe('widget: the app has its own Assistant button', () => {
    it('reveals the button and draws no launcher, page padding or bar avoidance', () => {
        expect(opener.hidden).toBe(false);
        expect(opener.getAttribute('aria-haspopup')).toBe('dialog');
        expect(opener.getAttribute('aria-expanded')).toBe('false');
        expect(document.getElementById(opener.getAttribute('aria-controls')!)).toBe(document.querySelector('unified-assistant'));
        noTraceOfTheLauncher();
    });

    it("shows the count in the app's own badge", () => {
        expect(opener.dataset.unread).toBe('1');
        expect(badge(opener).hidden).toBe(false);
        expect(badge(opener).textContent).toBe('1');
        expect(opener.querySelectorAll('[data-unified-assistant-badge]')).toHaveLength(1);
    });

    it('puts the callout for our team under the button, kept on screen, the arrow at the button', async () => {
        await wait(1600);

        const box = callout()!;
        expect(box.classList.contains('team-callout')).toBe(true);
        expect(box.classList.contains('anchored')).toBe(true);
        expect(box.classList.contains('above')).toBe(false);
        expect(box.hidden).toBe(false);
        // The button's middle is at 1350; a 300px box centered there would leave the screen at 1500.
        expect(box.style.left).toBe('1124px');
        expect(box.style.width).toBe('300px');
        expect(box.style.top).toBe('54px');
        expect(box.style.getPropertyValue('--ua-arrow')).toBe('226px');
    });

    it('a click opens the drawer, a second click closes it and focus is back on the button', async () => {
        opener.click();
        await wait(100);

        expect(drawerOpen()).toBe(true);
        expect(opener.getAttribute('aria-expanded')).toBe('true');
        expect(opener.dataset.unread).toBeUndefined();
        expect(badge(opener).hidden).toBe(true);
        expect(callout()).toBeNull();
        noTraceOfTheLauncher();

        opener.click();
        await wait(100);

        expect(drawerOpen()).toBe(false);
        expect(opener.getAttribute('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(opener);
        expect(opener.dataset.unread).toBe('1');
        noTraceOfTheLauncher();
    });

    it('follows the button through a page change that draws a new one, drawer open or closed', async () => {
        opener.click();
        await wait(100);

        const old = opener;
        opener = addOpener({ badge: true, rect: { left: 600 } });
        old.parentElement!.remove();
        await wait(0);

        expect(opener.hidden).toBe(false);
        expect(opener.getAttribute('aria-expanded')).toBe('true');
        expect(drawerOpen()).toBe(true);

        old.click();
        expect(drawerOpen()).toBe(true);

        shadow().querySelector<HTMLButtonElement>('.header [aria-label^="Close"]')!.click();
        await wait(0);

        expect(drawerOpen()).toBe(false);
        expect(document.activeElement).toBe(opener);
        expect(badge(opener).textContent).toBe('1');
        expect(callout()!.style.left).toBe('500px');
        noTraceOfTheLauncher();
    });

    it('goes above a button in the lower half of the screen, and waits for one with no box', async () => {
        const box = callout()!;

        opener.getBoundingClientRect = () => ({ left: 600, width: 100, right: 700, top: 850, bottom: 882, height: 32 }) as DOMRect;
        window.dispatchEvent(new Event('resize'));
        await wait(50);
        expect(box.classList.contains('above')).toBe(true);
        expect(box.style.bottom).toBe('64px');

        opener.getBoundingClientRect = () => ({ left: 0, width: 0, right: 0, top: 0, bottom: 0, height: 0 }) as DOMRect;
        window.dispatchEvent(new Event('resize'));
        await wait(50);
        expect(box.hidden).toBe(true);
    });

    it('falls back to the floating launcher when the button leaves the page, and gives way again when it returns', async () => {
        opener.parentElement!.remove();
        await wait(0);

        expect(launcher().hidden).toBe(false);
        expect(html.getAttribute('data-unified-assistant')).toBe('docked');
        expect(document.querySelector('[data-unified-assistant-scroller]')).not.toBeNull();
        expect(callout()!.hidden).toBe(false);
        expect(callout()!.classList.contains('anchored')).toBe(false);
        expect(callout()!.getAttribute('style')).toBeNull();

        launcher().click();
        await wait(100);
        expect(drawerOpen()).toBe(true);
        window.UnifiedAssistant!.close();

        opener = addOpener({ badge: true });
        await wait(0);

        expect(opener.hidden).toBe(false);
        expect(callout()!.classList.contains('anchored')).toBe(true);
        noTraceOfTheLauncher();
    });

    it('hides the button again when only the attribute goes', async () => {
        opener.removeAttribute('data-unified-assistant-opener');
        await wait(0);

        expect(opener.hidden).toBe(true);
        expect(opener.hasAttribute('aria-expanded')).toBe(false);
        expect(launcher().hidden).toBe(false);
    });
});
