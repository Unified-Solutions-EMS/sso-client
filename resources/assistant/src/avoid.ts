/** The launcher's size and its inset from the bottom-right corner (styles.ts), wide and under 640px. */
const LAUNCHER = { size: 44, inset: 20 };
const LAUNCHER_SMALL = { size: 40, inset: 16 };
const SMALL_QUERY = '(max-width: 639px)';
/** Space kept between the launcher and the top of a pinned bar. */
const GAP = 12;
/** Probe column: from the viewport bottom up to this many px above it. */
const PROBE_DEPTH = 160;
const PROBE_STEP = 40;
/** An element only counts as a bottom bar when its box reaches this band. */
const BAR_BAND = 200;
/** A lift this large is a full-screen layer, not a bar: leave the defaults. */
const MAX_LIFT_RATIO = 0.4;
/** An app shell's own navigation row; see `shellNavTop`. */
const NAV_SELECTOR = 'nav, [role="navigation"]';
/** Rounding slack when a shell's last row is compared with the viewport bottom. */
const EDGE_SLACK = 2;
const RESIZE_MS = 150;
const SCROLL_MS = 150;
const MUTATION_MS = 250;

/** Marks the element the dock padding goes on; `--ua-scroller-padding` carries its own padding. */
export const SCROLLER_ATTRIBUTE = 'data-unified-assistant-scroller';
export const SCROLLER_PADDING_VAR = '--ua-scroller-padding';

function isPinned(element: Element): boolean {
    const position = getComputedStyle(element).position;

    return position === 'fixed' || position === 'sticky';
}

function isScroller(element: Element): boolean {
    const overflow = getComputedStyle(element).overflowY;

    return overflow === 'auto' || overflow === 'scroll';
}

/** A page whose html or body clips overflow scrolls somewhere inside, never on the body. */
function bodyScrolls(): boolean {
    return [document.documentElement, document.body].every((element) => {
        const overflow = getComputedStyle(element).overflowY;

        return overflow !== 'hidden' && overflow !== 'clip';
    });
}

/** The lift that puts the launcher GAP px above `top`, or null when that is a full-screen layer and not a bar. */
function liftOver(top: number | null, viewportHeight: number): number | null {
    if (top === null) {
        return null;
    }

    const bottom = Math.round(viewportHeight - top + GAP);

    return bottom <= viewportHeight * MAX_LIFT_RATIO ? Math.max(0, bottom - launcherBox().inset) : null;
}

function launcherBox(): { size: number; inset: number } {
    return window.matchMedia?.(SMALL_QUERY).matches ? LAUNCHER_SMALL : LAUNCHER;
}

/**
 * Keeps the launcher clear of bars pinned to the bottom of the viewport: fixed
 * or sticky form action bars, Filament / Livewire footers, modal footers. The
 * page's own bottom padding only helps content that scrolls; a pinned bar
 * needs the launcher lifted above it. The launcher (plus the first-run callout
 * above it) follows `--ua-lift`, set on the host so every child inherits it.
 * The same goes for a phone shell's bottom navigation that is not pinned but
 * simply the last row of a page that does not scroll (CAD).
 */
export class BarAvoidance {
    private lifted = false;

    private scroller: HTMLElement | null = null;

    private active = false;

    private started = false;

    private timers: Record<'resize' | 'scroll' | 'mutation', number | null> = { resize: null, scroll: null, mutation: null };

    private observer: MutationObserver | null = null;

    constructor(
        private readonly host: HTMLElement,
        private readonly onLift: (lifted: boolean) => void,
    ) {}

    start(): void {
        this.active = true;
        this.started = true;

        window.addEventListener('resize', () => this.schedule('resize', RESIZE_MS), { passive: true });
        window.addEventListener('scroll', () => this.schedule('scroll', SCROLL_MS), { passive: true, capture: true });

        this.observer = new MutationObserver((records) => {
            if (records.some((record) => this.isForeignMutation(record))) {
                this.schedule('mutation', MUTATION_MS);
            }
        });
        this.observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'style', 'hidden'] });

        this.measure();

        if (document.readyState !== 'complete') {
            window.addEventListener('load', () => this.schedule('mutation', MUTATION_MS), { once: true });
        }
    }

    /** The drawer hides the launcher: nothing to lift while it is open. */
    setActive(active: boolean): void {
        if (active && !this.started) {
            this.start();

            return;
        }

        this.active = active;

        if (active) {
            this.measure();
        } else {
            this.cancelAll();
        }
    }

    /** The app has its own button, so there is no launcher: leaves the page with none of our marks. */
    stop(): void {
        this.setActive(false);
        this.apply(0, false);
        this.host.style.removeProperty('--ua-lift');
        this.unmarkScroller();
    }

    measure(): void {
        if (!this.active) {
            return;
        }

        const viewportWidth = document.documentElement.clientWidth;
        const viewportHeight = window.innerHeight;
        const pinned = liftOver(this.findBarTop(viewportWidth, viewportHeight), viewportHeight) ?? 0;
        const shellNav = liftOver(this.shellNavTop(viewportWidth, viewportHeight), viewportHeight) ?? 0;

        this.apply(Math.max(pinned, shellNav), pinned > 0);
        this.markScroller(viewportWidth, viewportHeight);
    }

    /**
     * The dock padding (see `ensureDockStyle`) goes on the element that scrolls
     * the page, not on the body: every Unified app shell is a fixed-height body
     * with its own scrolling <main>, so body padding only shrank the shell and
     * cut the page off 150px above the fold (CloudPCR, 2026-11-01). The mark
     * follows the page: a swapped <main> (wire:navigate, Inertia) is re-marked
     * on the next measure.
     */
    private markScroller(viewportWidth: number, viewportHeight: number): void {
        const scroller = this.findScroller(viewportWidth, viewportHeight);

        if (scroller === this.scroller) {
            return;
        }

        this.unmarkScroller();
        this.scroller = scroller;

        const own = parseFloat(getComputedStyle(scroller).paddingBottom);

        scroller.style.setProperty(SCROLLER_PADDING_VAR, `${Number.isFinite(own) ? own : 0}px`);
        scroller.setAttribute(SCROLLER_ATTRIBUTE, '');
    }

    private unmarkScroller(): void {
        this.scroller?.removeAttribute(SCROLLER_ATTRIBUTE);
        this.scroller?.style.removeProperty(SCROLLER_PADDING_VAR);
        this.scroller = null;
    }

    /**
     * The body when the page scrolls on it. Otherwise the outermost scrolling
     * ancestor of whatever sits under the launcher (a pinned toast or bar
     * on top of it is skipped; the main area beneath is still in the stack),
     * then a scrolling <main>, then the body as a last resort.
     */
    private findScroller(viewportWidth: number, viewportHeight: number): HTMLElement {
        if (bodyScrolls()) {
            return document.body;
        }

        for (const [x, y] of this.probePoints(viewportWidth, viewportHeight)) {
            for (const element of document.elementsFromPoint(x, y)) {
                if (!this.isForeign(element)) {
                    continue;
                }

                let found: HTMLElement | null = null;
                let node: Element | null = element;

                while (node && node !== document.body) {
                    if (node instanceof HTMLElement && isScroller(node)) {
                        found = node;
                    }

                    node = node.parentElement;
                }

                if (found) {
                    return found;
                }
            }
        }

        const main = document.querySelector('main');

        return main instanceof HTMLElement && isScroller(main) ? main : document.body;
    }

    /**
     * `lifted` drops the page padding, which is right over a pinned bar only.
     * A page above a shell navigation row ends where that row starts, so its
     * last buttons still need the padding to scroll clear of the launcher.
     */
    private apply(lift: number, lifted: boolean): void {
        this.host.style.setProperty('--ua-lift', `${lift}px`);

        if (lifted !== this.lifted) {
            this.lifted = lifted;
            this.onLift(lifted);
        }
    }

    /** The strip under the launcher's corner, every point inside the viewport. */
    private probePoints(viewportWidth: number, viewportHeight: number): Array<[number, number]> {
        const { size, inset } = launcherBox();
        const xs = [inset, inset + size / 2, inset + size].map((offset) => viewportWidth - offset);
        const points: Array<[number, number]> = [];

        for (const x of xs) {
            for (let depth = 1; depth <= PROBE_DEPTH; depth += PROBE_STEP) {
                const y = viewportHeight - depth;

                if (x >= 0 && y >= 0 && x < viewportWidth && y < viewportHeight) {
                    points.push([x, y]);
                }
            }
        }

        return points;
    }

    private findBarTop(viewportWidth: number, viewportHeight: number): number | null {
        const seen = new Set<Element>();
        let top: number | null = null;

        for (const [x, y] of this.probePoints(viewportWidth, viewportHeight)) {
            for (const element of document.elementsFromPoint(x, y)) {
                if (seen.has(element)) {
                    continue;
                }

                seen.add(element);

                if (!this.isForeign(element)) {
                    continue;
                }

                const barRect = this.pinnedBarRect(element, viewportHeight);

                if (barRect && (top === null || barRect.top < top)) {
                    top = barRect.top;
                }
            }
        }

        return top;
    }

    /**
     * The top of a navigation row that ends the app shell: the body does not
     * scroll, nothing above the row in the tree does, and it reaches the
     * viewport bottom. Only when it is what the person sees there: under a
     * window or scrim it needs no room.
     */
    private shellNavTop(viewportWidth: number, viewportHeight: number): number | null {
        if (bodyScrolls()) {
            return null;
        }

        for (const [x, y] of this.probePoints(viewportWidth, viewportHeight)) {
            const nav = document
                .elementsFromPoint(x, y)
                .find((element) => this.isForeign(element))
                ?.closest(NAV_SELECTOR);

            if (!nav || this.isInsideScroller(nav)) {
                continue;
            }

            const rect = nav.getBoundingClientRect();

            if (rect.height > 0 && rect.bottom >= viewportHeight - EDGE_SLACK) {
                return rect.top;
            }
        }

        return null;
    }

    private isInsideScroller(element: Element): boolean {
        for (let node = element.parentElement; node && node !== document.body; node = node.parentElement) {
            if (isScroller(node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Walks up to the nearest fixed / sticky ancestor. The bar is the outermost
     * element on that path that reads as a bottom bar (reaches the bottom band
     * and is not taller than the lift limit); a full-screen fixed layer with no
     * bar-like child yields its own rect, which the lift limit then rejects.
     */
    private pinnedBarRect(element: Element, viewportHeight: number): DOMRect | null {
        const chain: Element[] = [];
        let node: Element | null = element;

        while (node && node !== document.body && node !== document.documentElement) {
            chain.push(node);

            if (isPinned(node)) {
                for (let i = chain.length - 1; i >= 0; i--) {
                    const rect = chain[i].getBoundingClientRect();

                    if (rect.height > 0 && rect.bottom >= viewportHeight - BAR_BAND && rect.top < viewportHeight && rect.height <= viewportHeight * MAX_LIFT_RATIO) {
                        return rect;
                    }
                }

                const rootRect = node.getBoundingClientRect();

                return rootRect.height > 0 && rootRect.bottom >= viewportHeight - BAR_BAND ? rootRect : null;
            }

            node = node.parentElement;
        }

        return null;
    }

    /** A change to the page itself, not to our host. */
    private isForeignMutation(record: MutationRecord): boolean {
        if (record.type === 'childList') {
            const nodes = [...record.addedNodes, ...record.removedNodes];

            return nodes.some((node) => node instanceof Element && node !== this.host) || this.isForeign(record.target);
        }

        return this.isForeign(record.target);
    }

    /** Not ours, not the document itself. */
    private isForeign(node: Node): boolean {
        const element = node instanceof Element ? node : node.parentElement;

        if (!element || element === document.documentElement || element === document.body) {
            return false;
        }

        return element !== this.host && !this.host.contains(element);
    }

    private schedule(kind: 'resize' | 'scroll' | 'mutation', delay: number): void {
        if (!this.active) {
            return;
        }

        const pending = this.timers[kind];

        if (pending !== null) {
            window.clearTimeout(pending);
        }

        this.timers[kind] = window.setTimeout(() => {
            this.timers[kind] = null;
            this.measure();
        }, delay);
    }

    private cancelAll(): void {
        for (const kind of Object.keys(this.timers) as Array<keyof typeof this.timers>) {
            const pending = this.timers[kind];

            if (pending !== null) {
                window.clearTimeout(pending);
                this.timers[kind] = null;
            }
        }
    }
}
