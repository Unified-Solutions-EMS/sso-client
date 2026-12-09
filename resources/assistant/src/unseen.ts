import { h, icons, svg, type Child } from './dom';
import type { Unseen, UnseenItem } from './types';

/** The pause before the callout slides in, the same as the first-run callout's. */
export const UNSEEN_DELAY_MS = 1500;

/** How often the closed drawer asks SSO whether our team wrote (only while the page is showing). */
export const UNSEEN_POLL_MS = 60000;

/** The longest wait between asks after repeated failures. */
export const UNSEEN_POLL_MAX_MS = 10 * 60 * 1000;

export const UNSEEN_COPY = {
    viewReply: 'View reply',
    viewAnswer: 'View answer',
    view: 'View',
    more: 'and {n} more',
    teamTag: 'Unified',
    automatedTag: 'AI agent',
    ourTeam: 'Our team',
    dismiss: 'Dismiss',
    newReplyFrom: 'New reply from {from}',
    markedResolvedBy: '{from} marked a conversation resolved',
    answerReady: 'Your answer is ready',
};

/** SSO's list, keeping only well-formed items. Null: SSO sent none (an older SSO). */
export function unseenItems(unseen: Unseen | null | undefined): UnseenItem[] | null {
    if (!unseen || !Array.isArray(unseen.items)) {
        return null;
    }

    return unseen.items.filter(
        (item) => item && Number.isFinite(Number(item.conversation_id)) && Number.isFinite(Number(item.message_id)) && typeof item.excerpt === 'string',
    );
}

function fromOf(item: UnseenItem): string {
    return item.from?.trim() || UNSEEN_COPY.ourTeam;
}

/** The tag after the sender's name; none for the Assistant's own answer, which is not from our team. */
function tagOf(item: UnseenItem): string | null {
    if (item.kind === 'answer') {
        return null;
    }

    return item.kind === 'update' ? UNSEEN_COPY.automatedTag : UNSEEN_COPY.teamTag;
}

/** "View reply" for a teammate's reply; "View answer" for the Assistant's answer that arrived later; "View" for a resolved line or an automated update. */
export function actionLabel(item: UnseenItem): string {
    if (item.kind === 'answer') {
        return UNSEEN_COPY.viewAnswer;
    }

    return item.kind === 'reply' ? UNSEEN_COPY.viewReply : UNSEEN_COPY.view;
}

/** The line in the drawer that points at a reply waiting in another conversation. */
export function elsewhereLabel(item: UnseenItem): string {
    if (item.kind === 'answer') {
        return UNSEEN_COPY.answerReady;
    }

    return (item.kind === 'solved' ? UNSEEN_COPY.markedResolvedBy : UNSEEN_COPY.newReplyFrom).replace('{from}', fromOf(item));
}

function tagParts(item: UnseenItem): Child[] {
    const tag = tagOf(item);

    return tag === null ? [] : [' ', h('span', { class: 'tag' }, tag)];
}

/**
 * The callout over the launcher for what our team wrote: who it is from with
 * the drawer's own tag ("Unified", or "AI agent" for an automated update),
 * the excerpt, "and N more" when there are others, and one button. It sits in
 * the same place, and looks the same, as the first-run callout.
 */
export function renderUnseenCallout(items: UnseenItem[], handlers: { view: (item: UnseenItem) => void; dismiss: () => void }): HTMLElement {
    const newest = items[0];
    const others = items.length - 1;

    const callout = h(
        'div',
        {
            class: `callout team-callout${newest.kind === 'update' ? ' automated' : ''}${newest.kind === 'answer' ? ' answer' : ''}`,
            role: 'region',
            'aria-labelledby': 'ua-team-callout-title',
            'aria-describedby': 'ua-team-callout-body',
            'aria-live': 'polite',
            'data-message-id': String(newest.message_id),
            'data-count': String(items.length),
        },
        h(
            'div',
            { class: 'callout-head' },
            h('div', { class: 'callout-title from', id: 'ua-team-callout-title' }, h('span', { class: 'from-name' }, fromOf(newest)), ...tagParts(newest)),
            h('button', { class: 'icon-btn dismiss', type: 'button', 'aria-label': UNSEEN_COPY.dismiss, onclick: () => handlers.dismiss() }, svg(icons.close, 16)),
        ),
        h('div', { class: 'callout-body', id: 'ua-team-callout-body' }, newest.excerpt),
        others > 0 ? h('div', { class: 'callout-more' }, UNSEEN_COPY.more.replace('{n}', String(others))) : null,
        h('div', { class: 'callout-actions' }, h('button', { class: 'btn primary view-unseen', type: 'button', onclick: () => handlers.view(newest) }, actionLabel(newest))),
    );

    return callout;
}

/** The launcher badge text: the count, "9+" past nine. */
export function badgeText(count: number): string {
    return count > 9 ? '9+' : String(count);
}
