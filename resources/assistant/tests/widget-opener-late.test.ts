import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';
import { addOpener, addScript, bootstrap, callout, intro, launcher, mockProxy, screenSize, wait } from './opener-page';

const html = document.documentElement;

beforeAll(async () => {
    vi.useFakeTimers();
    screenSize(390, 844);
    mockProxy(bootstrap({ intro }));
    addScript();

    await import('../src/index');
    await wait(0);
});

afterAll(() => {
    vi.useRealTimers();
});

describe('widget: no app button on the page, then one drawn late', () => {
    it('without one: the floating launcher, its page padding and its callout, as before', async () => {
        const host = document.querySelector('unified-assistant')! as HTMLElement;

        expect(launcher().hidden).toBe(false);
        expect(launcher().querySelector('.badge')!.textContent).toBe('1');
        expect(html.getAttribute('data-unified-assistant')).toBe('docked');
        expect(document.querySelector('[data-unified-assistant-scroller]')).toBe(document.body);
        expect(host.style.getPropertyValue('--ua-lift')).toBe('0px');
        expect(host.id).toBe('');

        await wait(1600);
        expect(callout()!.className).toBe('callout in');
        expect(callout()!.getAttribute('style')).toBeNull();
    });

    it('one drawn later takes over: launcher and padding go, badge and first-run callout move to it', async () => {
        const wrapper = document.createElement('div');
        const opener = addOpener({ rect: { left: 330, width: 44, top: 2, height: 44 } });
        const bar = opener.parentElement!;
        wrapper.append(bar);
        document.body.prepend(wrapper);
        await wait(0);

        expect(opener.hidden).toBe(false);
        expect(launcher().hidden).toBe(true);
        expect(html.hasAttribute('data-unified-assistant')).toBe(false);
        expect(document.querySelector('[data-unified-assistant-scroller]')).toBeNull();

        const badge = opener.querySelector<HTMLElement>('[data-unified-assistant-badge]')!;
        expect(badge.textContent).toBe('1');
        expect(badge.style.display).toBe('inline-flex');
        expect(badge.getAttribute('aria-hidden')).toBe('true');

        const box = callout()!;
        expect(box.classList.contains('anchored')).toBe(true);
        expect(box.style.left).toBe('16px');
        expect(box.style.width).toBe('358px');
        expect(box.style.top).toBe('60px');
        expect(box.style.getPropertyValue('--ua-arrow')).toBe('336px');
    });

    it('dismissing the first-run callout clears the count', async () => {
        callout()!.querySelector<HTMLButtonElement>('.dismiss')!.click();
        await wait(0);

        const opener = document.querySelector<HTMLElement>('[data-unified-assistant-opener]')!;
        expect(callout()).toBeNull();
        expect(opener.dataset.unread).toBeUndefined();
        expect(opener.querySelector<HTMLElement>('[data-unified-assistant-badge]')!.style.display).toBe('none');
    });
});
