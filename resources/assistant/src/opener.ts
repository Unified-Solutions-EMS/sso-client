/**
 * An app-owned opener (DEV-746): an element of the app's own, usually a
 * button in its top bar, that opens the Assistant in place of the floating
 * launcher. The app ships it hidden; the widget reveals it once SSO says the
 * Assistant is on for the person.
 */
export const OPENER_ATTRIBUTE = 'data-unified-assistant-opener';

/** Optional child of the opener that shows the count; without one the widget adds its own. */
export const OPENER_BADGE_ATTRIBUTE = 'data-unified-assistant-badge';

/** Set on the opener while there is a count, holding the same text as the badge. */
export const UNREAD_ATTRIBUTE = 'data-unread';

/** The widget's host in the page. `aria-controls` cannot reach the drawer itself inside the shadow root. */
const HOST_ID = 'unified-assistant';

/** The widget's own badge sits in the app's page, outside the widget's stylesheet. */
const BADGE_CSS =
    'display:inline-flex;align-items:center;justify-content:center;box-sizing:border-box;min-width:18px;height:18px;padding:0 5px;margin-left:6px;border-radius:9999px;background:rgb(37 99 235);color:rgb(255 255 255);font-size:11px;font-weight:600;line-height:1;';

/** Space between the opener and the callout (the arrow is in it), and between the callout and the edge of the screen. */
const CALLOUT_GAP = 14;
const CALLOUT_EDGE = 16;
const CALLOUT_WIDTH = 300;
/** The closest the arrow's tip comes to the callout's own rounded corners. */
const ARROW_EDGE = 22;

interface OpenerHandlers {
    toggle: () => void;
    /** An opener came, went or was replaced. */
    changed: () => void;
}

export class AppOpener {
    private element: HTMLElement | null = null;

    private badge: HTMLElement | null = null;

    private ownBadge = false;

    private callout: HTMLElement | null = null;

    private frame: number | null = null;

    private readonly onClick = (): void => this.handlers.toggle();

    private readonly onMove = (): void => this.schedulePlace();

    constructor(
        private readonly host: HTMLElement,
        private readonly handlers: OpenerHandlers,
    ) {}

    get current(): HTMLElement | null {
        return this.element;
    }

    /**
     * Finds the opener now and keeps finding it: React may draw it after the
     * widget has started, and an Inertia page change replaces it. While one
     * is on the page a change costs a single check; without one only the
     * nodes just added are searched.
     */
    start(): void {
        this.attach(this.find(document));

        new MutationObserver((records) => {
            if (this.element && this.element.isConnected && this.element.hasAttribute(OPENER_ATTRIBUTE)) {
                this.schedulePlace();

                return;
            }

            if (this.element) {
                this.attach(this.find(document));
                this.handlers.changed();

                return;
            }

            for (const record of records) {
                const candidates = record.type === 'attributes' ? [record.target] : [...record.addedNodes];

                if (candidates.some((node) => node instanceof Element && node.isConnected && this.find(node))) {
                    this.attach(this.find(document));
                    this.handlers.changed();

                    return;
                }
            }
        }).observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: [OPENER_ATTRIBUTE] });

        window.addEventListener('resize', this.onMove, { passive: true });
        window.addEventListener('scroll', this.onMove, { passive: true, capture: true });
    }

    setExpanded(open: boolean): void {
        this.element?.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    /** The count as the launcher's badge would read ("3", "9+"); null for none. */
    setCount(text: string | null): void {
        if (!this.element || !this.badge) {
            return;
        }

        if (text === null) {
            this.element.removeAttribute(UNREAD_ATTRIBUTE);
        } else {
            this.element.setAttribute(UNREAD_ATTRIBUTE, text);
        }

        this.badge.textContent = text ?? '';
        this.badge.hidden = text === null;

        if (this.ownBadge) {
            this.badge.style.display = text === null ? 'none' : 'inline-flex';
        }
    }

    /** Points a callout at the opener, now and as the page moves. Null when it is gone. */
    anchor(callout: HTMLElement | null): void {
        this.callout = callout;
        this.place();
    }

    private find(scope: Document | Element): HTMLElement | null {
        if (scope instanceof HTMLElement && scope.hasAttribute(OPENER_ATTRIBUTE)) {
            return scope;
        }

        return scope.querySelector<HTMLElement>(`[${OPENER_ATTRIBUTE}]`);
    }

    private attach(element: HTMLElement | null): void {
        this.release();
        this.element = element;

        if (!element) {
            return;
        }

        this.host.id = HOST_ID;
        element.setAttribute('aria-haspopup', 'dialog');
        element.setAttribute('aria-controls', HOST_ID);
        element.addEventListener('click', this.onClick);

        this.badge = element.querySelector<HTMLElement>(`[${OPENER_BADGE_ATTRIBUTE}]`);
        this.ownBadge = this.badge === null;

        if (!this.badge) {
            this.badge = document.createElement('span');
            this.badge.setAttribute(OPENER_BADGE_ATTRIBUTE, '');
            this.badge.style.cssText = BADGE_CSS;
            element.append(this.badge);
        }

        // Read out through the callout, as with the launcher: the button's name stays "Assistant".
        this.badge.setAttribute('aria-hidden', 'true');
        element.hidden = false;
    }

    /** Leaves the element as the app drew it, for one that stays on the page without the attribute. */
    private release(): void {
        if (!this.element) {
            return;
        }

        this.element.removeEventListener('click', this.onClick);
        this.element.hidden = true;

        for (const name of ['aria-haspopup', 'aria-controls', 'aria-expanded', UNREAD_ATTRIBUTE]) {
            this.element.removeAttribute(name);
        }

        if (this.ownBadge) {
            this.badge?.remove();
        }

        this.element = null;
        this.badge = null;
    }

    private schedulePlace(): void {
        if (!this.callout || !this.element || this.frame !== null) {
            return;
        }

        this.frame = window.requestAnimationFrame(() => {
            this.frame = null;
            this.place();
        });
    }

    /**
     * Under the opener (above it when the opener is in the lower half of the
     * screen), the arrow at the opener's middle, the whole callout kept on
     * screen. An opener with no box, or scrolled out of view, has nothing to
     * point at, so the callout waits.
     */
    private place(): void {
        const { callout, element } = this;

        if (!callout) {
            return;
        }

        if (!element) {
            callout.classList.remove('anchored', 'above');
            callout.hidden = false;
            callout.removeAttribute('style');

            return;
        }

        const rect = element.getBoundingClientRect();
        const viewportWidth = document.documentElement.clientWidth;
        const viewportHeight = window.innerHeight;
        const middle = rect.left + rect.width / 2;

        callout.hidden = rect.width === 0 || rect.bottom <= 0 || rect.top >= viewportHeight || middle < 0 || middle > viewportWidth;

        if (callout.hidden) {
            return;
        }

        const small = window.matchMedia?.('(max-width: 639px)').matches ?? false;
        const width = small ? viewportWidth - CALLOUT_EDGE * 2 : CALLOUT_WIDTH;
        const left = Math.max(CALLOUT_EDGE, Math.min(middle - width / 2, viewportWidth - CALLOUT_EDGE - width));
        const above = rect.top > viewportHeight / 2;
        const arrow = Math.max(ARROW_EDGE, Math.min(middle - left, width - ARROW_EDGE));

        callout.classList.add('anchored');
        callout.classList.toggle('above', above);
        callout.style.left = `${Math.round(left)}px`;
        callout.style.width = `${Math.round(width)}px`;
        callout.style.top = above ? 'auto' : `${Math.round(rect.bottom + CALLOUT_GAP)}px`;
        callout.style.bottom = above ? `${Math.round(viewportHeight - rect.top + CALLOUT_GAP)}px` : 'auto';
        callout.style.setProperty('--ua-arrow', `${Math.round(arrow)}px`);
    }
}
