import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { BarAvoidance } from '../src/avoid';

/** A phone page 390 x 844, laid out by hand: happy-dom has no layout of its own. */
const WIDTH = 390;
const HEIGHT = 844;

type Box = { top: number; bottom: number; left?: number; right?: number };

/** What sits at the bottom of the page, topmost first, as elementsFromPoint answers. */
let layers: HTMLElement[] = [];

function place<T extends HTMLElement>(element: T, box: Box): T {
    const rect = { left: 0, right: WIDTH, ...box };
    element.getBoundingClientRect = () => ({ ...rect, x: rect.left, y: rect.top, width: rect.right - rect.left, height: rect.bottom - rect.top, toJSON: () => rect }) as DOMRect;
    layers.push(element);

    return element;
}

function add(tag: string, style: string, parent: HTMLElement, box: Box): HTMLElement {
    const element = document.createElement(tag);
    element.setAttribute('style', style);
    parent.append(element);

    return place(element, box);
}

function measure(): { lift: string; lifted: boolean } {
    const host = document.createElement('unified-assistant');
    document.body.append(host);
    let lifted = false;
    const avoidance = new BarAvoidance(host, (value) => (lifted = value));
    avoidance.start();
    avoidance.setActive(false);

    return { lift: host.style.getPropertyValue('--ua-lift'), lifted };
}

beforeEach(() => {
    layers = [];
    document.body.innerHTML = '';
    document.body.style.overflowY = 'hidden';
    Object.defineProperty(document.documentElement, 'clientWidth', { value: WIDTH, configurable: true });
    vi.stubGlobal('innerHeight', HEIGHT);
    vi.stubGlobal('matchMedia', () => ({ matches: true }));
    document.elementsFromPoint = (x, y) =>
        layers.filter((element) => {
            const rect = element.getBoundingClientRect();

            return x >= rect.left && x < rect.right && y >= rect.top && y < rect.bottom;
        });
});

afterEach(() => vi.unstubAllGlobals());

describe('a bottom navigation row that is part of the page', () => {
    it('lifts the launcher above the row and keeps the page padding', () => {
        add('nav', 'position: relative', document.body, { top: 787, bottom: HEIGHT });
        add('main', 'overflow-y: auto', document.body, { top: 48, bottom: 787 });

        // 57px of row + 12px gap - the launcher's own 16px inset.
        expect(measure()).toEqual({ lift: '53px', lifted: false });
    });

    it('stays above the row while a tall sheet is open over the page', () => {
        add('nav', 'position: relative', document.body, { top: 787, bottom: HEIGHT });
        add('div', 'position: fixed', document.body, { top: 300, bottom: 788 });
        add('div', 'position: fixed', document.body, { top: 0, bottom: HEIGHT });

        expect(measure().lift).toBe('53px');
    });

    it('clears a short pinned bar that stands above the row', () => {
        add('nav', 'position: relative', document.body, { top: 787, bottom: HEIGHT });
        add('div', 'position: fixed', document.body, { top: 727, bottom: 787 });

        expect(measure()).toEqual({ lift: '113px', lifted: true });
    });

    it('leaves the launcher alone when a window covers the row', () => {
        add('div', 'position: fixed', document.body, { top: 0, bottom: HEIGHT });
        add('nav', 'position: relative', document.body, { top: 787, bottom: HEIGHT });

        expect(measure().lift).toBe('0px');
    });

    it('ignores a navigation that scrolls with the page, a tall one and one that ends higher up', () => {
        const main = add('main', 'overflow-y: auto', document.body, { top: 48, bottom: HEIGHT });
        layers = [];
        add('nav', '', main, { top: 787, bottom: HEIGHT });
        expect(measure().lift).toBe('0px');

        layers = [];
        add('nav', '', document.body, { top: 48, bottom: HEIGHT });
        expect(measure().lift).toBe('0px');

        layers = [];
        add('nav', '', document.body, { top: 700, bottom: 750 });
        expect(measure().lift).toBe('0px');
    });

    it('ignores the last navigation of a page whose body scrolls', () => {
        document.body.style.overflowY = '';
        add('nav', '', document.body, { top: 787, bottom: HEIGHT });

        expect(measure().lift).toBe('0px');
    });

    it('treats a pinned bar as before: lifted, without the page padding', () => {
        add('div', 'position: fixed', document.body, { top: 780, bottom: HEIGHT });

        expect(measure()).toEqual({ lift: '60px', lifted: true });
    });
});
