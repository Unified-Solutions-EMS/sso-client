import { ApiError, AssistantApi, type ReviewVerb } from './api';
import { pendingChoices, renderChoice, setRowBusy, showRowError, stillNeedText } from './choice';
import { BarAvoidance, SCROLLER_ATTRIBUTE, SCROLLER_PADDING_VAR } from './avoid';
import { dayLabel, fileSize, h, icons, link, paragraphs, shortUrl, svg, timeLabel } from './dom';
import { AppOpener } from './opener';
import { BusyPoller, DRAFT_NAME_PREFIX, type FailedTurnHandlers, SlowTurnTimer, clearDraftIfSent, draftName, failedTurnError, isBusy, readDraft, renderFailedTurn, saveDraft, showRetryButtons } from './retry';
import { type LiveConversation, type LiveMessage, type LiveMessageUpdate, type LiveTyping, SupportSocket, liveToMessage } from './realtime';
import { RatingCard } from './rating';
import { SeenTracker } from './seen';
import { MessageSound } from './sound';
import { styles } from './styles';
import { UNSEEN_DELAY_MS, UNSEEN_POLL_MAX_MS, UNSEEN_POLL_MS, badgeText, elsewhereLabel, renderUnseenCallout, unseenItems } from './unseen';
import { UPLOAD_COPY, stillReading, waitUntilRead } from './upload';
import { type TableRegistration, applyTableCommand, registerTable, unregisterTable, validTableCommands } from './tables';
import { type DataGridLike, type DataGridOptions, dataGridRegistration } from './tables-devextreme';
import type { Action, BootstrapResponse, CallbackResponse, Confirm, Conversation, ConversationSummary, Handoff, Intro, Message, MessageAttachment, MessageLink, Offer, PlanChange, Rating, Reach, ReviewPlan, ReviewResponse, Suggestion, Support, TableChange, Tour, TourStep, TurnResponse, Unseen, UnseenItem, WidgetSettings } from './types';

/** Where the handoff points when no team is behind the Assistant. */
const SUPPORT_EMAIL = 'support@unified-solutions.io';

const COPY = {
    launcher: 'Assistant',
    title: 'Assistant',
    subtitle: 'Tell me what to do, or ask how something works.',
    intro: "I'm your assistant. Tell me what to do and I'll do it: add people, set up facilities, fill a shift, change a setting. You can also ask me how something works.",
    placeholder: 'Tell me what to do',
    send: 'Send',
    attach: 'Add a file',
    close: 'Close',
    working: 'Working on it',
    handoff: "I can't do that one, but our team can help.",
    emailUs: `Email ${SUPPORT_EMAIL}`,
    teamHandoff: "I can't finish this one, but our team can.",
    talkToTeam: 'Talk to our team',
    teamPrompt: 'Tell me what you need and I will pass it to our team.',
    toOurTeam: 'To our team',
    teamHasConversation: 'Our team has this conversation',
    isTyping: 'is typing',
    assigned: 'from our team has your conversation',
    resolved: 'Our team marked this resolved.',
    teamTag: 'Unified',
    openGuide: 'Open the guide: {label}',
    automatedTag: 'AI agent',
    someoneFromAgency: 'Someone from your agency',
    updateYes: "Yes, it's fixed",
    updateNo: 'Not yet',
    updateSaidYes: "You said: Yes, it's fixed. Thanks for letting us know.",
    updateSaidNo: 'You said: Not yet. A person from our team will follow up with you here.',
    updateReply: 'Reply here to tell us if it is working.',
    updateFailed: 'That did not go through. Try again.',
    removeFile: 'Remove',
    copy: 'Copy',
    copied: 'Copied',
    undo: 'Undo',
    undone: 'Undone',
    undoing: 'Undoing',
    tableMissing: 'That table is not on this page any more, so nothing changed.',
    tableFailed: 'I could not change that table. It is back the way it was.',
    tableUndoMissing: 'That table is not on this page any more, so there is nothing to undo.',
    reviewTitle: 'Review these changes',
    reviewHint: 'Take out anything you do not want, then approve.',
    needsCare: 'Needs extra care. Check to include it.',
    approve: 'Approve and apply',
    setAside: 'Set aside',
    remove: 'Remove',
    applying: 'Applying your changes.',
    setAsideDone: 'Set aside. Ask me when you want to pick it up again.',
    nothingLeft: 'Nothing left to apply.',
    fileAdded: 'I added a file',
    uploading: 'Adding your file',
    enterHint: 'Enter to send, Shift+Enter for a new line',
    conversations: 'Conversations',
    newConversation: 'New conversation',
    noConversations: 'No previous conversations yet.',
    untitled: 'Untitled conversation',
    earlierConversation: 'Earlier conversation',
    startedFrom: 'Started from',
    groupOpen: 'Open',
    groupEarlier: 'Earlier',
    groupResolved: 'Resolved',
    tagWithTeam: 'With our team',
    tagNewReply: 'New reply',
    tagResolved: 'Resolved',
    newReplies: 'New reply from our team',
    closedTitle: 'This conversation is resolved.',
    startNewConversation: 'Start a new conversation',
    notFixedYet: "This isn't fixed yet",
    closedNote: 'A new message starts a new conversation.',
    teamHasItLead: 'Our team has this conversation. For anything else, ',
    teamHasItAction: 'start a new conversation',
    keepItHere: 'Keep it here',
    thingsICanDo: 'Things I can do',
    ideas: 'Ideas',
    hideIdeas: 'Hide ideas',
    introTitle: 'Meet your Assistant',
    introBody: 'Tell it what to do and it does it: add people, set up facilities, fill a shift, change a setting.',
    tryIt: 'Try it',
    dismiss: 'Dismiss',
    walkthrough: 'Walkthrough',
    feedbackQuestion: 'Did I handle that correctly?',
    yes: 'Yes',
    no: 'No',
    feedbackThanks: 'Thanks for letting me know.',
    feedbackSorry: 'Sorry about that. Our team will look at this conversation.',
    feedbackFollowUp: 'Would you like someone from our team to follow up with you?',
    followUpYes: 'Yes, please',
    followUpNo: 'No thanks',
    feedbackWillContact: "Thanks. We'll be in touch.",
    feedbackNoted: 'Thanks for letting us know.',
    sounds: 'Sounds',
    on: 'On',
    off: 'Off',
};

/**
 * The words that change for someone the Assistant only answers questions for
 * (`reach: none`, every member of the agency who is not an administrator): it
 * changes nothing for them, so it never says "tell me what to do".
 */
const MEMBER_COPY = {
    subtitle: 'Ask how something works, or talk to our team.',
    subtitleNoTeam: 'Ask how something works in your apps.',
    intro: 'Hi. Ask me how something works in your apps, or tell me what is going on and I will pass it to our team.',
    introNoTeam: 'Hi. Ask me how something works in your apps.',
    placeholder: 'Ask a question',
};

/**
 * The words for a visitor on the public website (component `visitor: true` or
 * SSO's `reach: visitor`): product, pricing and test drive questions, never
 * "does tasks for you".
 */
const VISITOR_COPY = {
    title: 'Unified Assistant',
    subtitle: 'Ask about our products, pricing, or a test drive.',
    intro: 'Hi. Ask me about our products, pricing, or a test drive, or talk to our team.',
    placeholder: 'Ask a question',
};

/**
 * An Assistant-only conversation is offered the rating card once the person
 * has done nothing for this long after a reply.
 */
const RATING_IDLE_MS = 2 * 60 * 1000;

const SUPPORT_STATUSES: Array<Support['status']> = ['assistant', 'needs_teammate', 'resolved'];

/** After a 4 or 5 sent from New conversation, the thanks shows this long before the new thread. */
const RATING_THEN_NEW_MS = 1500;

/** Skip hides the rating card for that thread in this tab (`rating-skipped:<conversation id>`). */
const RATING_SKIPPED_PREFIX = 'rating-skipped:';

/** How long the thank-you after a yes stays before the card goes. */
const FEEDBACK_THANKS_MS = 4000;

/**
 * Everything the widget keeps in sessionStorage sits under this prefix, scoped
 * to the bootstrap's `viewer` (`unified-assistant:<viewer>:<name>`): SSO
 * changes `viewer` for every user and every login, so a different person, or
 * the same person after signing in again, starts clean in the same tab. An SSO
 * that sends no `viewer` gets the unscoped names (`unified-assistant:<name>`).
 */
const STORAGE_PREFIX = 'unified-assistant:';

const OPEN_NAME = 'open';

/**
 * Set when the admin closes the first-run callout (X) or sends a first message,
 * so callout and badge stay away for this tab and login. SSO keeps sending
 * `intro.show` until the admin's first real turn, which it records itself; the
 * widget never tells SSO to stop.
 */
const INTRO_HIDDEN_NAME = 'intro-dismissed';

const INTRO_DELAY_MS = 1500;

/** The next walkthrough step follows the reply after a beat, so it reads as a follow-up. */
const TOUR_ADVANCE_DELAY_MS = 600;

/**
 * Walkthrough progress per thread (`tour:<conversation id>`), so a page change
 * inside the app resumes at the same step. Holds the steps too: once the
 * callout is dismissed SSO stops sending `tour`.
 */
const TOUR_NAME_PREFIX = 'tour:';

const UNSCOPED_NAMES = [OPEN_NAME, INTRO_HIDDEN_NAME];

function viewerOf(bootstrap: BootstrapResponse): string | null {
    return typeof bootstrap.viewer === 'string' && bootstrap.viewer.trim() !== '' ? bootstrap.viewer.trim() : null;
}

/** Whether a stored key (minus the prefix) belongs to this viewer's set of names. */
function belongsToViewer(rest: string, viewer: string | null): boolean {
    if (viewer !== null) {
        return rest.startsWith(`${viewer}:`);
    }

    return UNSCOPED_NAMES.includes(rest) || rest.startsWith(TOUR_NAME_PREFIX) || rest.startsWith(DRAFT_NAME_PREFIX);
}

/** Drops what earlier viewers (other people, earlier logins) left in this tab. */
function pruneStorage(viewer: string | null): void {
    try {
        const stale: string[] = [];

        for (let i = 0; i < sessionStorage.length; i++) {
            const key = sessionStorage.key(i);

            if (key !== null && key.startsWith(STORAGE_PREFIX) && !belongsToViewer(key.slice(STORAGE_PREFIX.length), viewer)) {
                stale.push(key);
            }
        }

        stale.forEach((key) => sessionStorage.removeItem(key));
    } catch {
        /* private mode: nothing stored to prune */
    }
}

interface StoredTour {
    step: number;
    tour: Tour;
}

function validTour(tour: Tour | null | undefined): Tour | null {
    if (!tour || !Array.isArray(tour.steps)) {
        return null;
    }

    const steps = tour.steps
        .filter((step): step is TourStep => Boolean(step) && typeof step.text === 'string' && step.text.trim() !== '')
        .map((step) => ({
            text: step.text,
            kind: (step.kind === 'action' ? 'action' : 'question') as TourStep['kind'],
            suggestions: (Array.isArray(step.suggestions) ? step.suggestions : []).filter((s) => s && typeof s.prompt === 'string' && s.prompt.trim() !== ''),
        }));

    return steps.length > 0 ? { steps, closing: typeof tour.closing === 'string' ? tour.closing : '' } : null;
}

const DOCK_ATTRIBUTE = 'data-unified-assistant';

const DOCK_STYLE_ID = 'unified-assistant-dock';

function ensureDockStyle(): void {
    if (document.getElementById(DOCK_STYLE_ID)) {
        return;
    }

    const style = document.createElement('style');
    style.id = DOCK_STYLE_ID;
    const target = `html[${DOCK_ATTRIBUTE}="docked"] [${SCROLLER_ATTRIBUTE}]`;
    const padding = (extra: number): string => `padding-bottom: calc(var(${SCROLLER_PADDING_VAR}, 0px) + ${extra}px) !important;`;

    style.textContent = `${target} { ${padding(90)} }
@media (max-width: 639px) { ${target} { ${padding(70)} } }`;
    document.head.append(style);
}

/**
 * SSO's review plan is an ai-core proposal: 'drafted' and 'refined' are still
 * open for the admin; 'approved' / 'executing' are being applied; 'rejected'
 * is set aside. The widget's own optimistic words are kept alongside.
 */
const OPEN_PLAN_STATUSES = ['drafted', 'refined', 'proposed', 'draft', 'pending'];
const SET_ASIDE_PLAN_STATUSES = ['rejected', 'set_aside'];
const APPLIED_PLAN_STATUSES = ['approved', 'executing', 'applied', 'completed'];

/** Host pages listen for this to refetch what the assistant just changed. */
const ACTION_EVENT = 'unified-assistant:action';

/** Fired once window.UnifiedAssistant exists, so a page that mounted first can register its tables. */
const READY_EVENT = 'unified-assistant:ready';

/** How often to ask for our team's replies: drawer open and showing, or not. */
const TEAM_POLL_OPEN_MS = 5000;
const TEAM_POLL_HIDDEN_MS = 20000;
/** While the socket is connected, polling is only a safety net. */
const TEAM_POLL_LIVE_MS = 60000;
/** "{name} is typing" goes when no typing event has come for this long. */
const TYPING_SHOWN_MS = 6000;

/** An update sent for our team that a fix shipped. Any other `kind` is an ordinary teammate message. */
function isAutomated(message: Message): boolean {
    return message.role === 'staff' && message.kind === 'automated';
}

/**
 * Takes a newer answer state onto a message the widget already shows. An
 * answer is final, so one that is already recorded never goes back to
 * pending (a poll can lag the socket). True when something changed.
 */
function mergeConfirm(known: Message, incoming: Confirm | null | undefined): boolean {
    if (!incoming || typeof incoming.state !== 'string') {
        return false;
    }

    const current = known.confirm?.state;

    if (current === incoming.state || (current !== undefined && current !== 'pending' && incoming.state === 'pending')) {
        return false;
    }

    known.confirm = incoming;

    return true;
}

function initials(name: string): string {
    const parts = name.trim().split(/\s+/).filter(Boolean);
    const letters = parts.length > 1 ? parts[0][0] + parts[parts.length - 1][0] : (parts[0] ?? '?').slice(0, 2);

    return letters.toUpperCase();
}

/** Files on a message: a link that opens in a new tab when there is one to download from. */
function renderAttachments(files: MessageAttachment[]): HTMLElement {
    return h(
        'div',
        { class: 'attachments' },
        ...files.map((file) => {
            const parts = [svg(icons.paperclip, 14), h('span', { class: 'name' }, file.name), file.size ? h('span', { class: 'size' }, fileSize(file.size)) : null];

            return file.url && /^https?:\/\//i.test(file.url)
                ? h('a', { class: 'file-chip', href: file.url, target: '_blank', rel: 'noopener noreferrer' }, ...parts)
                : h('span', { class: 'file-chip' }, ...parts);
        }),
    );
}

/** Pages to open with a reply: small chips under the message, each opening in a new tab. */
function renderLinks(links: MessageLink[] | null | undefined): HTMLElement | null {
    const chips = (links ?? []).flatMap((item) => {
        let url: URL;

        try {
            url = new URL(item.url);
        } catch {
            return [];
        }

        if (url.protocol !== 'https:' && url.protocol !== 'http:') {
            return [];
        }

        const label = typeof item.label === 'string' && item.label.trim() !== '' ? item.label.trim() : shortUrl(url);

        if (item.kind === 'article') {
            const button = link(url, '', 'link-chip article');
            button.setAttribute('aria-label', COPY.openGuide.replace('{label}', label));
            button.append(svg(icons.book, 16), h('span', { class: 'label' }, label));

            return [button];
        }

        const chip = link(url, label, 'link-chip');
        chip.prepend(svg(icons.external, 14));

        return [chip];
    });

    return chips.length > 0 ? h('div', { class: 'links' }, ...chips) : null;
}

/** Only the offer this widget knows: anything else is a plain reply. */
/**
 * Someone else at the agency in this conversation (our team merged their
 * conversation with this one): their initials and name over a plain bubble
 * on the far side from the person's own messages. No tag: they are neither
 * our team nor the Assistant.
 */
function renderParticipantTurn(message: Message): HTMLElement {
    const name = message.author?.trim() || COPY.someoneFromAgency;
    const turn = h(
        'div',
        { class: 'turn participant', 'data-id': String(message.id) },
        h('div', { class: 'staff-head' }, h('span', { class: 'avatar', 'aria-hidden': 'true' }, initials(name)), h('span', { class: 'staff-name' }, name)),
    );

    if (message.content) {
        const bubble = h('div', { class: 'bubble' });
        bubble.append(paragraphs(message.content, { links: false }));
        turn.append(bubble);
    }

    const time = timeLabel(message.at);

    if (time) {
        turn.append(h('div', { class: 'time' }, time));
    }

    return turn;
}

function validOffer(offer: Offer | null | undefined): Offer | null {
    return offer && offer.kind === 'new_conversation' && typeof offer.message === 'string' && offer.message.trim() !== '' ? offer : null;
}

/** An action with no summary is not an action: nothing to show, nothing to announce. */
function realActions(actions: Action[] | null | undefined): Action[] {
    return (actions ?? []).filter((action) => typeof action.summary === 'string' && action.summary.trim() !== '');
}

function announceActions(actions: Action[], undone?: number): void {
    const detail: { actions: Action[]; undone?: number } = { actions };

    if (undone !== undefined) {
        detail.undone = undone;
    }

    window.dispatchEvent(new CustomEvent(ACTION_EVENT, { detail }));
}

/** A table change on the page: no SSO action, so `actions` is empty and `table` says what changed. */
function announceTableChange(change: TableChange): void {
    window.dispatchEvent(new CustomEvent(ACTION_EVENT, { detail: { actions: [], table: { id: change.table, change: change.id, summary: change.summary, undone: change.undone } } }));
}

interface SettingsWithContext extends WidgetSettings {
    setup_app?: string | null;
}

class AssistantWidget {
    private api: AssistantApi;

    private root: ShadowRoot;

    private host: HTMLElement;

    private launcher!: HTMLButtonElement;

    private scrim!: HTMLDivElement;

    private drawer!: HTMLElement;

    private list!: HTMLDivElement;

    private input!: HTMLTextAreaElement;

    private sendButton!: HTMLButtonElement;

    private attachButton!: HTMLButtonElement;

    private subtitleEl!: HTMLElement;

    private titleEl!: HTMLElement;

    /** SSO's AssistantReach for this person; null from an older SSO (the admin drawer). */
    private reach: Reach | null = null;

    private fileInput!: HTMLInputElement;

    private messages: Message[] = [];

    private pendingReview: ReviewPlan | null = null;

    private conversation: Conversation | null = null;

    private conversations: ConversationSummary[] = [];

    private suggestions: Suggestion[] = [];

    /** The Ideas link forces the pills on; otherwise they show only on an empty thread. */
    private ideasOpen = false;

    private suggestionsEl: HTMLElement | null = null;

    private panel!: HTMLElement;

    private panelList!: HTMLDivElement;

    private panelOpen = false;

    /** The labeled Conversations control under the header (class `history`, as the clock icon was). */
    private historyButton!: HTMLButtonElement;

    /** The dot on the Conversations control: another conversation has a reply from our team not seen yet. */
    private conversationsDot!: HTMLSpanElement;

    /** The bar under the header: "Earlier conversation: …" and "Started from: …". */
    private reopenedBar!: HTMLDivElement;

    /** The earlier conversation picked from the list, so the bar names it while it is open. */
    private earlier: { id: string; title: string } | null = null;

    /** "This conversation is resolved." at the end of a closed conversation. */
    private closedCard: HTMLElement | null = null;

    /** The line above the composer: a closed conversation, or one our team has. */
    private composerNote!: HTMLDivElement;

    /** The reply carrying an offer whose buttons are still showing, with the files the held message carried. */
    private offerState: { message: Message; offer: Offer; files: Array<{ id: number; name: string; size: number }> } | null = null;

    private open = false;

    private busy = false;

    private booted = false;

    private setupApp: string | null;

    /** The component rendered the drawer for a guest on the public website. */
    private visitorPage = false;

    private waitingRow: HTMLElement | null = null;

    /** The error bubble under the last message that got no answer; never part of the saved thread. */
    private failedRow: HTMLElement | null = null;

    private retryHandlers: FailedTurnHandlers | null = null;

    private slowTimer = new SlowTurnTimer();

    private busyPoller: BusyPoller;

    private lastFocus: Element | null = null;

    private lifted = false;

    private avoidance: BarAvoidance;

    /** The app's own Assistant button, when the page has one: it replaces the floating launcher. */
    private opener: AppOpener;

    private badge!: HTMLSpanElement;

    private callout: HTMLElement | null = null;

    /** Which callout is over the launcher: the first-run one, or what our team wrote. */
    private calloutKind: 'intro' | 'team' | null = null;

    /** Set while the first-run intro is unseen: badge on, callout pending or showing. */
    private introPending = false;

    private intro: Intro | null = null;

    private introTimer: number | null = null;

    /** The walkthrough SSO offered with this boot's intro; only Try it starts it. */
    private tour: Tour | null = null;

    /** SSO's opaque per-user, per-login token that scopes this tab's storage; null from an older SSO. */
    private viewer: string | null = null;

    private tourActive = false;

    /** Index of the step whose pills are showing (awaiting the admin's turn). */
    private tourStep = 0;

    private tourPillsEl: HTMLElement | null = null;

    /** The pause before the next step is appended; cleared when the tour ends. */
    private tourAdvanceTimer: number | null = null;

    /** SSO's say on whether to ask "Did I handle that correctly?" after a completed task. */
    private askFeedback = false;

    /** The one feedback card showing; a new task or a new message replaces it. */
    private feedbackCard: HTMLElement | null = null;

    /** The end-of-conversation rating from SSO. Null: an older SSO, never asked. */
    private rating: Rating | null = null;

    /** The closing card showing at the bottom of the thread, if any. */
    private ratingCard: RatingCard | null = null;

    private ratingIdleTimer: number | null = null;

    /** The idle time passed while the drawer was closed: show the card when it opens. */
    private ratingDue = false;

    /** What to do once the card is answered or skipped (New conversation pressed before rating). */
    private afterRating: (() => void) | null = null;

    /** Our team behind the Assistant, from SSO. Null: an older SSO (no team, files sent at once). */
    private support: Support | null = null;

    /** Files added and read, waiting to go with the next message. */
    private pendingFiles: Array<{ id: number; name: string; size: number }> = [];
    /** Undo for each table change made in this page view (DEV-410): the saved view, kept only here. */
    private tableUndos = new Map<string, () => void>();

    private pendingEl!: HTMLDivElement;

    /** The next poll for our team's replies while a teammate has the conversation. */
    private pollTimer: number | null = null;

    /**
     * "Talk to our team" was chosen: the next message goes to our team
     * (escalate) instead of to the Assistant, until the chip is removed.
     */
    private teamMode = false;

    private teamChipEl!: HTMLDivElement;

    /** The standing "Talk to our team" item in the Conversations menu, or the status line once our team has it. */
    private teamEntryEl!: HTMLDivElement;

    /** Our team's replies the moment they are written, over the CRM's socket. */
    private socket: SupportSocket;

    /** "{name} is typing" below the last message. */
    private typingEl!: HTMLDivElement;

    private typingTimer: number | null = null;

    /** The teammate the CRM last said has the conversation. */
    private assignee: string | null = null;

    /** A soft chime when a reply from our team arrives. */
    private sound = new MessageSound();

    /** The Sounds switch in the Conversations panel. */
    private soundSwitch!: HTMLButtonElement;

    /** Read receipts: tells our team which of their replies the person has had on screen. */
    private seen!: SeenTracker;

    /** The person has opened the thread on this page since it was loaded: SSO's `unseen_from_team` no longer badges (new replies still do). */
    private threadOpened = false;

    /** The older badge rule wants the launcher marked (a reply came in while closed); cleared when the drawer opens. */
    private replyBadge = false;

    /**
     * What our team wrote that the person has not seen, in any conversation,
     * from SSO (bootstrap, the updates poll, the read receipt). Null: an
     * older SSO that sends no list, so the older badge rules stand.
     */
    private unseen: UnseenItem[] | null = null;

    /**
     * Items that were on screen in the open drawer during this page view.
     * SSO clears them through the read receipt; for impersonating staff it
     * never does (the person has not seen them), so this keeps them from
     * coming straight back while staff look at the same page.
     */
    private readHere = new Set<number>();

    /** The X on the callout: hides items up to this message id for this page view; a newer one shows again. */
    private unseenHiddenUpTo = 0;

    /** The callout for our team's messages waits UNSEEN_DELAY_MS after the page loads, like the first-run one. */
    private unseenReady = false;

    /** The closed drawer's light ask for our team's messages (every minute while the page is showing). */
    private watchTimer: number | null = null;

    private watchDelay = UNSEEN_POLL_MS;

    private lastWatchAt = 0;

    constructor(settings: SettingsWithContext) {
        this.api = new AssistantApi(settings);
        this.setupApp = settings.setup_app ?? null;
        this.visitorPage = settings.visitor === true;
        this.host = document.createElement('unified-assistant');
        this.root = this.host.attachShadow({ mode: 'open' });
        this.syncTheme();
        this.build();
        this.seen = new SeenTracker(this.list, {
            send: (messageId) => this.sendSeen(messageId),
            visible: () => this.threadVisible(),
        });
        this.busyPoller = new BusyPoller(
            () => this.api.bootstrap(this.conversation?.id ?? null),
            () => this.messages,
            (bootstrap) => this.applyBootstrap(bootstrap),
            () => this.busyGaveUp(),
        );
        this.socket = new SupportSocket({
            live: (live) => this.onLive(live),
            message: (message) => this.onLiveMessage(message),
            updated: (update) => this.onLiveUpdated(update),
            conversation: (update) => this.onLiveConversation(update),
            typing: (typing) => this.onLiveTyping(typing),
        });
        this.avoidance = new BarAvoidance(this.host, (lifted) => {
            this.lifted = lifted;
            this.syncDock();
        });
        this.opener = new AppOpener(this.host, {
            toggle: () => this.setOpen(!this.open),
            changed: () => this.syncTrigger(),
        });
    }

    async boot(): Promise<void> {
        let bootstrap;

        try {
            bootstrap = await this.api.bootstrap();
        } catch {
            return;
        }

        if (!bootstrap || bootstrap.enabled === false) {
            return;
        }

        this.booted = true;
        this.viewer = viewerOf(bootstrap);
        pruneStorage(this.viewer);
        this.askFeedback = bootstrap.feedback?.ask === true && Boolean(this.api.canRecordFeedback());
        this.tour = bootstrap.intro?.show === true ? validTour(bootstrap.tour) : null;

        document.body.append(this.host);
        this.applyBootstrap(bootstrap);
        this.opener.start();
        this.syncTrigger();

        let wasOpen = false;

        try {
            wasOpen = sessionStorage.getItem(this.storageKey(OPEN_NAME)) === '1';
        } catch {
            wasOpen = false;
        }

        if (bootstrap.intro?.show === true) {
            this.offerIntro(bootstrap.intro);
        }

        window.setTimeout(() => {
            this.unseenReady = true;
            this.renderCorner();
        }, UNSEEN_DELAY_MS);

        if (wasOpen) {
            this.setOpen(true, false);
        }

        this.scheduleWatch(UNSEEN_POLL_MS);

        document.addEventListener('visibilitychange', () => {
            this.reschedulePoll();
            this.seen.check();
            this.watchVisibility();
        });
    }

    /* Public API (window.UnifiedAssistant) */

    openDrawer(): void {
        if (this.booted) {
            this.setOpen(true);
        }
    }

    closeDrawer(): void {
        this.setOpen(false);
    }

    ask(text: string): void {
        if (!this.booted) {
            return;
        }

        this.setOpen(true);
        void this.send(text);
    }

    setSetupApp(slug: string | null): void {
        this.setupApp = slug;
    }

    /**
     * Hides the first-run callout and badge for this tab and login (the X, or
     * the first message sent). SSO is not told: it keeps `intro.show` on until
     * it sees the admin's first turn, so a new login shows the callout again
     * until then.
     */
    dismissIntro(): void {
        if (this.introTimer !== null) {
            window.clearTimeout(this.introTimer);
            this.introTimer = null;
        }

        this.replyBadge = false;

        if (this.calloutKind === 'intro') {
            this.hideCallout();
        }

        if (!this.introPending) {
            this.renderBadge();

            return;
        }

        this.introPending = false;
        this.intro = null;
        this.renderBadge();

        try {
            sessionStorage.setItem(this.storageKey(INTRO_HIDDEN_NAME), '1');
        } catch {
            /* private mode: the callout returns on the next page */
        }
    }

    /* First-run callout */

    private offerIntro(intro: Intro): void {
        let hidden = false;

        try {
            hidden = sessionStorage.getItem(this.storageKey(INTRO_HIDDEN_NAME)) === '1';
        } catch {
            hidden = false;
        }

        if (hidden) {
            return;
        }

        this.intro = intro;
        this.introPending = true;
        this.renderBadge();

        this.introTimer = window.setTimeout(() => {
            this.introTimer = null;
            this.renderCorner();
        }, INTRO_DELAY_MS);
    }

    private showCallout(intro: Intro): void {
        this.hideCallout();
        this.calloutKind = 'intro';

        this.callout = h(
            'div',
            { class: 'callout', role: 'region', 'aria-labelledby': 'ua-callout-title' },
            h(
                'div',
                { class: 'callout-head' },
                h('div', { class: 'callout-title', id: 'ua-callout-title' }, intro.title?.trim() || COPY.introTitle),
                h('button', { class: 'icon-btn dismiss', type: 'button', 'aria-label': COPY.dismiss, onclick: () => this.dismissIntro() }, svg(icons.close, 16)),
            ),
            h('div', { class: 'callout-body' }, intro.body?.trim() || COPY.introBody),
            h('div', { class: 'callout-actions' }, h('button', { class: 'btn primary', type: 'button', onclick: () => this.tryIt() }, intro.cta?.trim() || COPY.tryIt)),
        );

        this.root.append(this.callout);
        this.opener.anchor(this.callout);
        window.requestAnimationFrame(() => this.callout?.classList.add('in'));
    }

    private hideCallout(): void {
        this.opener.anchor(null);
        this.callout?.remove();
        this.callout = null;
        this.calloutKind = null;
    }

    /* Walkthrough */

    /** The callout's button (SSO's `intro.cta`): open the drawer and, when SSO sent a tour, begin it. */
    private tryIt(): void {
        this.setOpen(true);

        if (!this.tour || this.tourActive || this.busy) {
            return;
        }

        this.tourActive = true;
        this.tourStep = 0;
        this.ideasOpen = false;
        this.renderSuggestions();
        this.renderTourStep();
        this.saveTour();
    }

    private storageKey(name: string): string {
        return this.viewer === null ? `${STORAGE_PREFIX}${name}` : `${STORAGE_PREFIX}${this.viewer}:${name}`;
    }

    private tourKey(): string | null {
        return this.conversation ? this.storageKey(`${TOUR_NAME_PREFIX}${String(this.conversation.id)}`) : null;
    }

    private saveTour(): void {
        const key = this.tourKey();

        if (!key || !this.tour) {
            return;
        }

        try {
            sessionStorage.setItem(key, JSON.stringify({ step: this.tourStep, tour: this.tour } satisfies StoredTour));
        } catch {
            /* private mode: the walkthrough lasts this page only */
        }
    }

    private cancelTourAdvance(): void {
        if (this.tourAdvanceTimer !== null) {
            window.clearTimeout(this.tourAdvanceTimer);
            this.tourAdvanceTimer = null;
        }
    }

    private clearStoredTour(): void {
        this.cancelTourAdvance();

        const key = this.tourKey();

        if (!key) {
            return;
        }

        try {
            sessionStorage.removeItem(key);
        } catch {
            /* nothing stored */
        }
    }

    /** After a bootstrap: pick the walkthrough up where this thread left it. */
    private resumeTour(): void {
        this.tourActive = false;
        this.tourPillsEl = null;

        const key = this.tourKey();

        if (!key) {
            return;
        }

        let stored: StoredTour | null = null;

        try {
            const raw = sessionStorage.getItem(key);
            stored = raw ? (JSON.parse(raw) as StoredTour) : null;
        } catch {
            stored = null;
        }

        const tour = validTour(stored?.tour);

        if (!tour || typeof stored?.step !== 'number' || stored.step < 0 || stored.step >= tour.steps.length) {
            return;
        }

        this.tour = tour;
        this.tourActive = true;
        this.tourStep = stored.step;
        this.renderSuggestions();
        this.renderTourStep();
    }

    private renderTourStep(): void {
        if (!this.tour) {
            return;
        }

        const step = this.tour.steps[this.tourStep];
        const pills = step.suggestions.map((suggestion) => {
            const pill = h('button', { class: 'pill', type: 'button' }, suggestion.label?.trim() || suggestion.prompt);
            pill.addEventListener('click', () => {
                // One click per step: the pills go at once and never come back, while the
                // step itself waits for a reply that finishes the exchange.
                this.tourPillsEl?.remove();
                this.tourPillsEl = null;
                void this.send(suggestion.prompt);
            });

            return pill;
        });

        this.tourPillsEl = pills.length > 0 ? h('div', { class: 'tour-pills' }, ...pills) : null;
        this.list.append(this.renderTourBubble(step.text, this.tourPillsEl));
        this.scrollToEnd();
    }

    private renderTourBubble(text: string, pills: HTMLElement | null): HTMLElement {
        const bubble = h('div', { class: 'bubble' });
        bubble.append(paragraphs(text));

        return h('div', { class: 'turn assistant tour' }, h('div', { class: 'tour-label' }, svg(icons.sparkles, 12), COPY.walkthrough), bubble, pills);
    }

    /**
     * A reply landed during the walkthrough. The step moves on only when the
     * exchange it started is finished: a `question` step after a reply SSO
     * marks complete (not a question, no confirmation gate) with no review
     * list open; an `action` step only once the reply carries a change (an
     * action chip or an approved review). Otherwise the step waits: the admin's
     * answers keep flowing as normal turns and the next complete reply is
     * checked again. The next step follows after a short pause.
     */
    private advanceTour(turn: TurnResponse): void {
        if (!this.tourActive || !this.tour || this.tourAdvanceTimer !== null) {
            return;
        }

        const step = this.tour.steps[this.tourStep];
        const reviewOpen = this.pendingReview !== null && OPEN_PLAN_STATUSES.includes(this.pendingReview.status);
        const applied = turn.review !== null && turn.review !== undefined && APPLIED_PLAN_STATUSES.includes(turn.review.status);
        const finished =
            step.kind === 'action'
                ? realActions(turn.actions).length > 0 || applied
                : (turn.turn_state ?? 'complete') === 'complete' && !reviewOpen;

        if (!finished) {
            return;
        }

        this.tourAdvanceTimer = window.setTimeout(() => {
            this.tourAdvanceTimer = null;
            this.nextTourStep();
        }, TOUR_ADVANCE_DELAY_MS);
    }

    private nextTourStep(): void {
        if (!this.tourActive || !this.tour) {
            return;
        }

        this.tourPillsEl?.remove();
        this.tourPillsEl = null;
        this.tourStep += 1;

        if (this.tourStep < this.tour.steps.length) {
            this.renderTourStep();
            this.saveTour();

            return;
        }

        if (this.tour.closing.trim() !== '') {
            this.list.append(this.renderTourBubble(this.tour.closing, null));
        }

        this.endTour();
        this.scrollToEnd();
    }

    private endTour(): void {
        this.clearStoredTour();
        this.cancelTourAdvance();
        this.tourActive = false;
        this.tourPillsEl?.remove();
        this.tourPillsEl = null;
        this.renderSuggestions();
    }

    /* Rendering */

    private build(): void {
        const style = document.createElement('style');
        style.textContent = styles;

        this.launcher = h(
            'button',
            {
                class: 'launcher',
                type: 'button',
                hidden: true,
                'aria-label': COPY.launcher,
                title: COPY.launcher,
                'aria-haspopup': 'dialog',
                'aria-expanded': 'false',
                onclick: () => this.setOpen(true),
            },
            svg(icons.sparkles, 20),
            h('span', { class: 'tip', 'aria-hidden': 'true' }, COPY.launcher),
        );

        this.badge = h('span', { class: 'badge', hidden: true });
        this.launcher.append(this.badge);

        this.scrim = h('div', { class: 'scrim', onclick: () => this.setOpen(false) });

        this.list = h('div', { class: 'list', role: 'log', 'aria-live': 'polite', 'aria-relevant': 'additions' });
        this.typingEl = h('div', { class: 'typing', role: 'status', hidden: true });

        this.input = h('textarea', {
            rows: '1',
            placeholder: COPY.placeholder,
            'aria-label': COPY.placeholder,
            onkeydown: (event: Event) => this.onComposerKey(event as KeyboardEvent),
            oninput: () => {
                this.stopRatingIdle();
                this.autosize();
                saveDraft(this.draftKey(), this.input.value);

                if (this.input.value.trim() !== '') {
                    this.socket.typing();
                }
            },
        });

        this.sendButton = h('button', { class: 'icon-btn send', type: 'button', 'aria-label': COPY.send, onclick: () => void this.send() }, svg(icons.send));

        this.pendingEl = h('div', { class: 'pending-files', hidden: true, 'aria-live': 'polite' });

        this.teamChipEl = h('div', { class: 'team-mode', hidden: true });
        this.teamEntryEl = h('div', { class: 'team-entry', hidden: true });

        this.fileInput = h('input', { type: 'file', class: 'sr', tabindex: '-1', 'aria-hidden': 'true', onchange: () => void this.onFilePicked() });
        this.attachButton = h('button', { class: 'icon-btn', type: 'button', 'aria-label': COPY.attach, title: COPY.attach, onclick: () => this.fileInput.click() }, svg(icons.paperclip));

        this.conversationsDot = h('span', { class: 'dot', hidden: true });
        this.historyButton = h(
            'button',
            {
                class: 'tool history',
                type: 'button',
                'aria-expanded': 'false',
                onclick: () => this.setPanelOpen(!this.panelOpen),
            },
            svg(icons.list, 16),
            h('span', { class: 'tool-label' }, COPY.conversations),
            this.conversationsDot,
        );

        this.subtitleEl = h('div', { class: 'subtitle' }, COPY.subtitle);
        this.titleEl = h('span', {}, COPY.title);

        const header = h(
            'header',
            { class: 'header' },
            h('div', { class: 'title-wrap' }, h('h2', { id: 'ua-title' }, svg(icons.sparkles, 16), this.titleEl), this.subtitleEl),
            h('button', { class: 'icon-btn', type: 'button', 'aria-label': COPY.close, onclick: () => this.setOpen(false) }, svg(icons.close)),
        );

        // Always visible, with their words: people need to see that separate conversations exist.
        const toolbar = h(
            'div',
            { class: 'toolbar' },
            this.historyButton,
            h('button', { class: 'tool new-conversation', type: 'button', onclick: () => void this.newConversation() }, svg(icons.plus, 16), h('span', { class: 'tool-label' }, COPY.newConversation)),
        );

        this.reopenedBar = h('div', { class: 'reopened', hidden: true });
        this.composerNote = h('div', { class: 'composer-note', hidden: true, role: 'status' });

        this.panelList = h('div', { class: 'thread-groups' });
        this.panel = h(
            'section',
            { class: 'panel', 'aria-label': COPY.conversations, hidden: true },
            h('div', { class: 'panel-head' }, h('div', { class: 'panel-title' }, COPY.conversations), this.buildSoundSwitch()),
            h(
                'div',
                { class: 'panel-body' },
                this.teamEntryEl,
                this.panelList,
            ),
        );

        const footer = h(
            'footer',
            { class: 'footer' },
            this.composerNote,
            this.teamChipEl,
            this.pendingEl,
            h('div', { class: 'composer' }, this.attachButton, this.input, this.sendButton),
            h(
                'div',
                { class: 'footer-row' },
                h('span', {}, COPY.enterHint),
                h(
                    'span',
                    { class: 'footer-links' },
                    h('button', { class: 'link ideas', type: 'button', 'aria-pressed': 'false', onclick: () => this.toggleIdeas() }, COPY.ideas),
                ),
            ),
            this.fileInput,
        );

        const body = h('div', { class: 'body' }, this.reopenedBar, this.list, footer, this.panel);

        this.drawer = h('section', { class: 'drawer', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'ua-title', 'aria-hidden': 'true' }, header, toolbar, body);

        this.drawer.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape') {
                return;
            }

            if (this.panelOpen) {
                event.stopPropagation();
                this.setPanelOpen(false);

                return;
            }

            this.setOpen(false);
        });

        this.root.append(style, this.launcher, this.scrim, this.drawer);
    }

    private setOpen(open: boolean, persist = true): void {
        if (open === this.open) {
            return;
        }

        this.open = open;

        if (open) {
            this.hideCallout();
        }

        this.drawer.classList.toggle('open', open);
        this.scrim.classList.toggle('open', open);
        this.drawer.setAttribute('aria-hidden', open ? 'false' : 'true');
        this.syncTrigger();

        if (open) {
            this.threadOpened = true;
            this.replyBadge = false;
        }

        this.renderBadge();

        if (!open) {
            this.renderCorner();
        }

        this.reschedulePoll();
        this.seen.check();

        if (!open && this.booted) {
            this.offerRating();
        } else if (open && this.ratingDue) {
            this.offerRating();
        }

        if (persist) {
            try {
                sessionStorage.setItem(this.storageKey(OPEN_NAME), open ? '1' : '0');
            } catch {
                /* private mode: the drawer simply reopens closed */
            }
        }

        if (open) {
            this.lastFocus = document.activeElement;
            this.scrollToEnd();
            window.setTimeout(() => {
                // A second press of the app's button may have closed it again already.
                if (this.open) {
                    this.input.focus();
                }
            }, 50);
        } else if (this.lastFocus instanceof HTMLElement && this.lastFocus.isConnected && !this.focusBelongsToOpener(this.lastFocus)) {
            this.lastFocus.focus();
        } else {
            this.trigger().focus();
        }
    }

    /** What opens the Assistant on this page: the app's own button, else the floating launcher. */
    private trigger(): HTMLElement {
        return this.opener.current ?? this.launcher;
    }

    /** Opened from a callout, or by a click in a browser that does not focus buttons (Safari): focus goes back to the app's button. */
    private focusBelongsToOpener(last: HTMLElement): boolean {
        return this.opener.current !== null && (last === document.body || last === this.host);
    }

    /**
     * Brings the page in line with what opens the Assistant now: the app's
     * button when it has one (no launcher, no page padding, no bar
     * avoidance), else the floating launcher while the drawer is closed.
     */
    private syncTrigger(): void {
        const hasOpener = this.opener.current !== null;

        this.launcher.setAttribute('aria-expanded', this.open ? 'true' : 'false');
        this.launcher.hidden = this.open || !this.booted || hasOpener;
        this.opener.setExpanded(this.open);
        this.syncDock();

        if (hasOpener) {
            this.avoidance.stop();
        } else if (this.booted) {
            this.avoidance.setActive(!this.open);
        }

        this.renderBadge();
        this.opener.anchor(this.callout);
    }

    private renderMessages(): void {
        this.seen.forget();
        this.list.replaceChildren();

        if (this.messages.length === 0) {
            this.list.append(this.renderTurn({ id: 'intro', role: 'assistant', content: this.copyFor('intro') }));
        }

        for (const message of this.messages) {
            this.list.append(this.renderTurn(message));
        }

        if (this.pendingReview && !this.visitor() && !this.messages.some((m) => m.review?.id === this.pendingReview?.id)) {
            this.list.append(h('div', { class: 'turn assistant' }, this.renderReview(this.pendingReview)));
        }

        this.renderSuggestions();
        this.scrollToEnd();
    }

    /* Threads */

    private applyBootstrap(bootstrap: BootstrapResponse): void {
        this.messages = (bootstrap.conversation?.messages ?? []).slice();
        this.pendingReview = bootstrap.review ?? null;
        this.conversation = bootstrap.conversation ?? null;
        this.conversations = (bootstrap.conversations ?? []).slice();
        this.suggestions = (bootstrap.suggestions ?? []).filter((s) => s && (s.kind === 'team' || (typeof s.prompt === 'string' && s.prompt.trim() !== '')));
        this.ideasOpen = false;
        this.waitingRow = null;
        this.tourActive = false;
        this.tourPillsEl = null;
        this.feedbackCard = null;
        this.closedCard = null;
        this.rating = bootstrap.rating ?? null;
        this.ratingCard = null;
        this.ratingDue = false;
        this.afterRating = null;
        this.stopRatingIdle();
        this.busyPoller.stop();
        this.failedRow = null;
        this.support = bootstrap.support ?? null;
        this.seen.reset(this.support?.seen?.message_id);
        this.threadOpened = this.open;
        this.badgeUnseenFromTeam();
        this.assignee = null;
        this.hideTyping();
        this.reach = bootstrap.reach ?? null;
        this.applyReach();
        this.teamMode = false;
        this.renderTeamMode();
        this.pendingFiles = [];
        this.renderPendingFiles();
        this.input.value = readDraft(this.draftKey());
        this.autosize();
        this.renderMessages();
        this.resumeTour();
        this.renderThreads();
        this.renderTeamEntry();

        if (bootstrap.notice) {
            this.appendNotice(bootstrap.notice);
        }

        this.syncPolling();
        this.offerState = null;
        this.renderContextBar();
        this.badgeOtherConversations();

        if (this.support?.status === 'resolved') {
            this.offerRating();
        }

        this.renderConversationState();
        this.applyUnseen(bootstrap.unseen);
    }

    /** The open conversation is closed: our team resolved it, so a new message starts a new one. */
    private isClosed(): boolean {
        return this.support?.status === 'resolved' && this.support.closed === true;
    }

    /**
     * The closed card goes at the very end of the thread (after the rating
     * card) and the line above the composer follows who has the conversation.
     */
    private renderConversationState(): void {
        if (this.isClosed()) {
            this.closedCard ??= this.buildClosedCard();
            this.list.append(this.closedCard);
        } else {
            this.closedCard?.remove();
            this.closedCard = null;
        }

        this.composerNote.replaceChildren();

        if (this.isClosed()) {
            this.composerNote.append(COPY.closedNote);
        } else if (this.support?.status === 'needs_teammate') {
            const start = h('button', { class: 'link start-new', type: 'button', onclick: () => void this.newConversation(true) }, COPY.teamHasItAction);
            this.composerNote.append(COPY.teamHasItLead, start, '.');
        }

        this.composerNote.hidden = this.composerNote.childNodes.length === 0;
    }

    private buildClosedCard(): HTMLElement {
        const start = h('button', { class: 'btn primary start-new', type: 'button', onclick: () => void this.newConversation() }, COPY.startNewConversation);
        const reopen = h('button', { class: 'btn secondary not-fixed', type: 'button' }, COPY.notFixedYet);
        const card = h('div', { class: 'card closed-card' }, h('div', { class: 'card-title' }, COPY.closedTitle), h('div', { class: 'row-actions' }, start, reopen));
        reopen.addEventListener('click', () => void this.reopenClosed(card));

        return h('div', { class: 'turn assistant closed' }, card);
    }

    /** "This isn't fixed yet": SSO puts the conversation back with our team and answers with it. */
    private async reopenClosed(card: HTMLElement): Promise<void> {
        if (this.busy || this.conversation === null) {
            return;
        }

        const buttons = Array.from(card.querySelectorAll('button'));
        buttons.forEach((button) => (button.disabled = true));
        this.setBusy(true);

        try {
            const bootstrap = await this.api.escalate(this.conversation.id, null);
            this.setBusy(false);
            this.applyBootstrap(bootstrap);
        } catch (error) {
            this.setBusy(false);
            buttons.forEach((button) => (button.disabled = false));
            this.appendNotice(this.errorText(error));
        }
    }

    /**
     * The bar under the header: the earlier conversation picked from the list
     * (opening one only shows it), and the resolved one this conversation was
     * started from, which opens it.
     */
    private renderContextBar(): void {
        const id = this.conversation ? String(this.conversation.id) : null;
        const earlier = this.earlier !== null && this.earlier.id === id ? this.earlier : null;
        this.earlier = earlier;
        const from = this.conversation?.continued_from ?? null;

        this.reopenedBar.replaceChildren();

        if (earlier) {
            this.reopenedBar.append(h('div', { class: 'context-line', role: 'status' }, svg(icons.clock, 14), h('span', { class: 'context-text' }, `${COPY.earlierConversation}: ${earlier.title}`)));
        }

        if (from && from.id !== null && from.id !== undefined) {
            const title = from.title?.trim() || COPY.untitled;
            const button = h('button', { class: 'context-line started-from', type: 'button' }, svg(icons.clock, 14), h('span', { class: 'context-text' }, `${COPY.startedFrom}: ${title}`));
            button.addEventListener('click', () => void this.openConversation({ id: from.id, title: from.title }));
            this.reopenedBar.append(button);
        }

        const elsewhere = this.visibleUnseen().find((item) => String(item.conversation_id) !== id);

        if (elsewhere) {
            const button = h('button', { class: 'context-line unseen-elsewhere', type: 'button' }, svg(icons.send, 14), h('span', { class: 'context-text' }, elsewhereLabel(elsewhere)));
            button.addEventListener('click', () => void this.viewUnseen(elsewhere));
            this.reopenedBar.append(button);
        }

        this.reopenedBar.hidden = this.reopenedBar.childNodes.length === 0;
    }

    /** Other conversations with a reply from our team the person has not seen. */
    private otherUnseen(): boolean {
        const currentId = this.conversation ? String(this.conversation.id) : null;

        return this.conversations.some((thread) => thread.unseen_from_team === true && String(thread.id) !== currentId);
    }

    /** The launcher badge for a reply waiting in another conversation (the open one has its own rule). */
    private badgeOtherConversations(): void {
        if (!this.open && this.otherUnseen() && this.unseen === null) {
            this.replyBadge = true;
            this.renderBadge();
        }
    }

    private setPanelOpen(open: boolean): void {
        if (open === this.panelOpen) {
            return;
        }

        this.panelOpen = open;
        this.panel.hidden = !open;
        this.seen.check();
        this.historyButton.setAttribute('aria-expanded', open ? 'true' : 'false');
        this.list.setAttribute('aria-hidden', open ? 'true' : 'false');

        if (open) {
            this.renderThreads();
            this.renderSoundSwitch();
            window.setTimeout(() => this.panel.querySelector<HTMLElement>('.talk-to-team, .thread, .sound-switch')?.focus(), 30);
        } else {
            this.historyButton.focus();
        }
    }

    private buildSoundSwitch(): HTMLButtonElement {
        this.soundSwitch = h('button', {
            class: 'sound-switch',
            type: 'button',
            role: 'switch',
            onclick: () => {
                this.sound.setMuted(!this.sound.isMuted());
                this.renderSoundSwitch();
            },
        });
        this.renderSoundSwitch();

        return this.soundSwitch;
    }

    private renderSoundSwitch(): void {
        const on = !this.sound.isMuted();
        this.soundSwitch.setAttribute('aria-checked', on ? 'true' : 'false');
        this.soundSwitch.replaceChildren(
            h('span', { class: 'sound-label' }, COPY.sounds),
            h('span', { class: 'sound-track', 'aria-hidden': 'true' }, h('span', { class: 'sound-thumb' })),
            h('span', { class: 'sound-state', 'aria-hidden': 'true' }, on ? COPY.on : COPY.off),
        );
    }

    private renderThreads(): void {
        const currentId = this.conversation ? String(this.conversation.id) : null;
        const previous = this.conversations.filter((thread) => String(thread.id) !== currentId);

        this.conversationsDot.hidden = !this.otherUnseen();
        this.historyButton.setAttribute('aria-label', this.otherUnseen() ? `${COPY.conversations}, ${COPY.newReplies}` : COPY.conversations);
        this.panelList.replaceChildren();

        if (previous.length === 0) {
            this.panelList.append(h('div', { class: 'threads-empty' }, COPY.noConversations));

            return;
        }

        // A summary from an older SSO has no status: Earlier, untagged, so the list looks as it did.
        const groups: Array<{ key: string; title: string; threads: ConversationSummary[] }> = [
            { key: 'open', title: COPY.groupOpen, threads: previous.filter((thread) => thread.status === 'needs_teammate') },
            { key: 'earlier', title: COPY.groupEarlier, threads: previous.filter((thread) => thread.status !== 'needs_teammate' && thread.status !== 'resolved') },
            { key: 'resolved', title: COPY.groupResolved, threads: previous.filter((thread) => thread.status === 'resolved') },
        ].filter((group) => group.threads.length > 0);
        const headed = !(groups.length === 1 && groups[0].key === 'earlier');

        for (const group of groups) {
            const headingId = `ua-group-${group.key}`;
            const section = h('section', { class: `thread-group ${group.key}`, 'data-group': group.key });

            if (headed) {
                section.setAttribute('aria-labelledby', headingId);
                section.append(h('h3', { class: 'thread-group-title', id: headingId }, group.title));
            }

            section.append(h('div', { class: 'threads' }, ...group.threads.map((thread) => this.renderThreadRow(thread))));
            this.panelList.append(section);
        }
    }

    private renderThreadRow(thread: ConversationSummary): HTMLElement {
        const count = thread.message_count === 1 ? '1 message' : `${thread.message_count} messages`;
        const meta = [dayLabel(thread.last_activity_at), count].filter(Boolean).join(' · ');
        const tags = [
            thread.unseen_from_team === true ? h('span', { class: 'tag new-reply' }, COPY.tagNewReply) : null,
            thread.status === 'needs_teammate' ? h('span', { class: 'tag with-team' }, COPY.tagWithTeam) : null,
            thread.status === 'resolved' ? h('span', { class: 'tag resolved' }, COPY.tagResolved) : null,
        ].filter((tag): tag is HTMLSpanElement => tag !== null);
        const button = h(
            'button',
            { class: 'thread', type: 'button', 'data-conversation': String(thread.id) },
            h('div', { class: 'thread-title' }, thread.title?.trim() || COPY.untitled),
            h('div', { class: 'thread-meta' }, h('span', {}, meta), ...tags),
        );
        button.addEventListener('click', () => void this.openConversation(thread));

        return button;
    }

    private async newConversation(rated = false): Promise<void> {
        if (this.busy) {
            return;
        }

        if (!rated && this.offerRating(() => void this.newConversation(true))) {
            this.setPanelOpen(false);

            return;
        }

        this.setBusy(true);

        try {
            const bootstrap = await this.api.clear();
            this.setBusy(false);
            this.clearStoredTour();
            this.earlier = null;
            this.applyBootstrap(bootstrap);
            this.setPanelOpen(false);
            this.input.focus();
        } catch (error) {
            this.setBusy(false);
            this.appendNotice(this.errorText(error));
        }
    }

    private async openConversation(thread: Pick<ConversationSummary, 'id' | 'title'>): Promise<void> {
        if (this.busy) {
            return;
        }

        this.setBusy(true);

        try {
            const bootstrap = await this.api.bootstrap(thread.id);
            this.setBusy(false);

            if (!bootstrap) {
                return;
            }

            this.earlier = { id: String(bootstrap.conversation?.id ?? thread.id), title: bootstrap.conversation?.title?.trim() || thread.title?.trim() || COPY.untitled };
            this.applyBootstrap(bootstrap);
            this.setPanelOpen(false);
            this.offerRating();
        } catch (error) {
            this.setBusy(false);
            this.appendNotice(this.errorText(error));
        }
    }

    /* Suggestions */

    private toggleIdeas(): void {
        this.ideasOpen = !this.ideasOpen;
        this.renderSuggestions();
        this.scrollToEnd();
    }

    private renderSuggestions(): void {
        this.suggestionsEl?.remove();
        this.suggestionsEl = null;

        const ideas = this.drawer.querySelector<HTMLButtonElement>('.link.ideas');
        const offerTeam = this.canTalkToTeam();
        const placedTeam = this.suggestions.some((suggestion) => suggestion.kind === 'team');
        const shown = this.suggestions.filter((suggestion) => suggestion.kind !== 'team' || offerTeam);
        const count = shown.length + (offerTeam && !placedTeam ? 1 : 0);
        const visible = count > 0 && !this.tourActive && (this.ideasOpen || this.messages.length === 0);

        if (ideas) {
            ideas.hidden = count === 0 || this.tourActive;
            ideas.setAttribute('aria-pressed', this.ideasOpen ? 'true' : 'false');
            ideas.textContent = this.ideasOpen ? COPY.hideIdeas : COPY.ideas;
        }

        if (!visible) {
            return;
        }

        const pills = shown.map((suggestion) => {
            if (suggestion.kind === 'team') {
                return this.teamPill(suggestion.label?.trim() || COPY.talkToTeam);
            }

            const pill = h('button', { class: 'pill', type: 'button' }, suggestion.label?.trim() || suggestion.prompt);
            pill.addEventListener('click', () => {
                this.ideasOpen = false;
                void this.send(suggestion.prompt);
            });

            return pill;
        });

        // Always offered while our team is behind the Assistant and does not have this thread yet: where SSO placed it, else last.
        if (offerTeam && !placedTeam) {
            pills.push(this.teamPill(COPY.talkToTeam));
        }

        this.suggestionsEl = h('div', { class: 'suggestions' }, h('div', { class: 'suggestions-title' }, COPY.thingsICanDo), h('div', { class: 'pills' }, ...pills));
        this.list.append(this.suggestionsEl);
    }

    private teamPill(label: string): HTMLElement {
        const pill = h('button', { class: 'pill team', type: 'button' }, label);
        pill.addEventListener('click', () => {
            this.ideasOpen = false;
            this.startTeamMessage();
        });

        return pill;
    }

    /* Reach */

    /** The person only asks questions here (SSO's `reach: none`). */
    private memberOnly(): boolean {
        return this.reach === 'none';
    }

    /** An anonymous visitor on the public website: no review, no undo, no setup app. */
    private visitor(): boolean {
        return this.visitorPage || this.reach === 'visitor';
    }

    /** A visitor never has a setup page open. */
    private activeSetupApp(): string | null {
        return this.visitor() ? null : this.setupApp;
    }

    private copyFor(key: 'subtitle' | 'intro' | 'placeholder'): string {
        if (this.visitor()) {
            return VISITOR_COPY[key];
        }

        if (!this.memberOnly()) {
            return COPY[key];
        }

        if (key === 'placeholder') {
            return MEMBER_COPY.placeholder;
        }

        const team = this.support?.enabled === true;

        return key === 'subtitle' ? (team ? MEMBER_COPY.subtitle : MEMBER_COPY.subtitleNoTeam) : team ? MEMBER_COPY.intro : MEMBER_COPY.introNoTeam;
    }

    /** Header, composer and the file button follow the person's reach. */
    private applyReach(): void {
        this.titleEl.textContent = this.visitor() ? VISITOR_COPY.title : COPY.title;
        this.subtitleEl.textContent = this.copyFor('subtitle');
        this.input.placeholder = this.copyFor('placeholder');
        this.input.setAttribute('aria-label', this.copyFor('placeholder'));
        this.syncAttach();
    }

    /**
     * Files are a list to set up for an agency administrator (any thread), and
     * something to show our team for everyone else: the button shows for them
     * only once our team has the conversation.
     */
    private syncAttach(): void {
        const admin = this.reach === null || this.reach === 'full' || this.visitor();
        const withTeam = this.support?.enabled === true && this.support.status === 'needs_teammate';

        this.attachButton.hidden = !(admin || withTeam);
    }

    private renderTurn(message: Message): HTMLElement {
        if (message.role === 'system') {
            const line = h('div', { class: 'system-line', role: 'status', 'data-id': String(message.id) }, message.content);

            // "Marked this resolved" is what our team wrote too: once it is on screen it counts as read.
            if (message.kind === 'resolved') {
                this.seen.watch(line);
            }

            return line;
        }

        if (message.role === 'staff') {
            return this.renderStaffTurn(message);
        }

        if (message.role === 'participant') {
            return renderParticipantTurn(message);
        }

        const turn = h('div', { class: `turn ${message.role}`, 'data-id': String(message.id) });

        if (message.role === 'assistant' && message.activity && message.activity.length > 0) {
            turn.append(h('div', { class: 'activity' }, ...message.activity.map((line) => h('div', {}, line))));
        }

        if (message.content) {
            const bubble = h('div', { class: `bubble${message.tone ? ` ${message.tone}` : ''}` });
            bubble.append(paragraphs(message.content, { links: message.role === 'assistant' }));
            turn.append(bubble);
        }

        const links = message.role === 'assistant' ? renderLinks(message.links) : null;

        if (links) {
            turn.append(links);
        }

        if (message.attachments && message.attachments.length > 0) {
            turn.append(renderAttachments(message.attachments));
        }

        const actions = realActions(message.actions);
        const tableChanges = message.tableChanges ?? [];

        if (actions.length > 0 || tableChanges.length > 0) {
            turn.append(h('div', { class: 'chips' }, ...actions.map((action) => this.renderChip(action)), ...tableChanges.map((change) => this.renderTableChip(change))));
        }

        if (message.review && !this.visitor()) {
            turn.append(this.renderReview(message.review));
        }

        if (message.handoff) {
            turn.append(this.renderHandoff(message.handoff));
        }

        if (message.offer) {
            turn.append(this.renderOffer(message));
        }

        const time = timeLabel(message.at);

        if (time) {
            turn.append(h('div', { class: 'time' }, time));
        }

        return turn;
    }

    /**
     * A reply from someone on our team: their initials, name and a small
     * Unified tag. An automated update keeps the sender's name and carries
     * its own tag and color, with its question under the text.
     */
    private renderStaffTurn(message: Message): HTMLElement {
        const name = message.author?.trim() || COPY.teamTag;
        const automated = isAutomated(message);
        const turn = h(
            'div',
            { class: `turn staff${automated ? ' automated' : ''}`, 'data-id': String(message.id) },
            h(
                'div',
                { class: 'staff-head' },
                h('span', { class: 'avatar', 'aria-hidden': 'true' }, automated ? name.charAt(0).toUpperCase() : initials(name)),
                h('span', { class: 'staff-name' }, name),
                h('span', { class: 'tag' }, automated ? COPY.automatedTag : COPY.teamTag),
            ),
        );
        const confirm = automated ? this.renderConfirm(message) : null;

        if (message.content || confirm) {
            const bubble = h('div', { class: 'bubble' });

            if (message.content) {
                bubble.append(paragraphs(message.content, { links: true }));
            }

            if (confirm) {
                bubble.append(confirm);
            }

            turn.append(bubble);
        }

        const links = renderLinks(message.links);

        if (links) {
            turn.append(links);
        }

        if (message.attachments && message.attachments.length > 0) {
            turn.append(renderAttachments(message.attachments));
        }

        const time = timeLabel(message.at);

        if (time) {
            turn.append(h('div', { class: 'time' }, time));
        }

        this.seen.watch(turn);

        return turn;
    }

    /**
     * The question under an automated update. What shows comes from the
     * message alone, so a reload shows the recorded answer: both buttons
     * while it waits, the person's own answer once given, nothing for a state
     * this bundle does not know.
     */
    private renderConfirm(message: Message): HTMLElement | null {
        const state = message.confirm?.state;

        if (state === 'fixed' || state === 'not_fixed') {
            return h('div', { class: 'confirm' }, h('div', { class: 'confirm-said', role: 'status' }, state === 'fixed' ? COPY.updateSaidYes : COPY.updateSaidNo));
        }

        if (state !== 'pending') {
            return null;
        }

        if (!this.api.canAnswerUpdate()) {
            return h('div', { class: 'confirm' }, h('div', { class: 'confirm-hint' }, COPY.updateReply));
        }

        const block = h('div', { class: 'confirm' });

        block.append(
            h(
                'div',
                { class: 'confirm-actions' },
                h('button', { class: 'btn yes', type: 'button', onclick: () => void this.answerUpdate(message, true, block) }, COPY.updateYes),
                h('button', { class: 'btn not-yet', type: 'button', onclick: () => void this.answerUpdate(message, false, block) }, COPY.updateNo),
            ),
        );

        return block;
    }

    /**
     * Sends the answer over the feedback route (every app's proxy already has
     * it). SSO answers with the recorded state, who has the conversation now
     * and the rating, so "Yes, it's fixed" is followed by the rating card and
     * "Not yet" puts the thread back with our team.
     */
    private async answerUpdate(message: Message, fixed: boolean, block: HTMLElement): Promise<void> {
        const buttons = Array.from(block.querySelectorAll('button'));
        const conversationId = this.conversation?.id ?? null;

        buttons.forEach((button) => (button.disabled = true));
        block.querySelector('.confirm-error')?.remove();

        try {
            if (typeof message.id !== 'number') {
                // Heard on the socket only: SSO's id for it comes with a poll.
                this.stopPolling();
                await this.pollTeam();
            }

            if (conversationId === null || typeof message.id !== 'number') {
                throw new ApiError(0, COPY.updateFailed);
            }

            const result = await this.api.feedback(conversationId, message.id, fixed);

            if (!result || result.ok === false || typeof result.confirm?.state !== 'string') {
                throw new ApiError(200, COPY.updateFailed);
            }

            if (String(this.conversation?.id ?? '') !== String(conversationId)) {
                return;
            }

            message.confirm = result.confirm;

            if (result.rating) {
                this.rating = result.rating;
            }

            if (this.support && result.status && SUPPORT_STATUSES.includes(result.status) && result.status !== this.support.status) {
                this.support = this.withStatus(result.status);
            }

            this.refreshUpdate(message);
            this.supportChanged();
            this.syncPolling();

            if (result.status === 'resolved') {
                void this.learnClosed();
            }
        } catch {
            if (!block.isConnected) {
                return;
            }

            buttons.forEach((button) => (button.disabled = false));
            block.append(h('div', { class: 'confirm-error', role: 'alert' }, COPY.updateFailed));
            this.scrollToEnd();
        }
    }

    /** Redraws what an automated update adds to a teammate's turn, in place (the turn itself stays, so read receipts keep watching it). */
    /** A teammate's reply heard live without its links (an older CRM), given them by a poll. */
    private refreshLinks(message: Message): void {
        const row = Array.from(this.list.querySelectorAll<HTMLElement>('.turn.staff[data-id]')).find((el) => el.dataset.id === String(message.id));
        const links = renderLinks(message.links);

        if (!row || !links) {
            return;
        }

        const child = (name: string): Element | undefined => Array.from(row.children).find((el) => el.classList.contains(name));
        const shown = child('links');

        if (shown) {
            shown.replaceWith(links);
        } else {
            (child('bubble') ?? child('staff-head'))?.after(links);
        }
    }

    private refreshUpdate(message: Message): void {
        const row = Array.from(this.list.querySelectorAll<HTMLElement>('.turn.staff[data-id]')).find((el) => el.dataset.id === String(message.id));

        if (!row) {
            return;
        }

        const automated = isAutomated(message);
        const tag = row.querySelector('.staff-head .tag');
        const shown = row.querySelector('.confirm');
        const confirm = automated ? this.renderConfirm(message) : null;

        row.classList.toggle('automated', automated);

        if (tag) {
            tag.textContent = automated ? COPY.automatedTag : COPY.teamTag;
        }

        if (shown && confirm) {
            shown.replaceWith(confirm);
        } else if (shown) {
            shown.remove();
        } else if (confirm) {
            let bubble = row.querySelector('.bubble');

            if (!bubble) {
                bubble = h('div', { class: 'bubble' });
                row.querySelector('.staff-head')?.after(bubble);
            }

            bubble.append(confirm);
        }
    }

    private renderChip(action: Action): HTMLElement {
        const undone = Boolean(action.undone_at);
        const chip = h('div', { class: `chip${undone ? ' undone' : ''}` });
        const mark = h('span', { class: 'mark' }, svg(icons.check, 16));
        const meta = [action.app, timeLabel(action.at)].filter(Boolean).join(' · ');
        const text = h('div', { class: 'text' }, h('div', {}, action.summary), meta ? h('div', { class: 'meta' }, meta) : null);

        chip.append(mark, text);

        if (undone) {
            chip.append(h('span', { class: 'status' }, COPY.undone));
        } else if (action.undoable && !this.visitor()) {
            const button = h('button', { class: 'btn ghost sm', type: 'button' }, COPY.undo);
            button.addEventListener('click', () => void this.undo(action, chip, button));
            chip.append(button);
        }

        return chip;
    }

    private renderTableChip(change: TableChange): HTMLElement {
        const chip = h('div', { class: `chip table-change${change.undone ? ' undone' : ''}` });
        chip.append(h('span', { class: 'mark' }, svg(icons.check, 16)), h('div', { class: 'text' }, h('div', {}, change.summary)));

        if (change.undone || !this.tableUndos.has(change.id)) {
            if (change.undone) {
                chip.append(h('span', { class: 'status' }, COPY.undone));
            }

            return chip;
        }

        const button = h('button', { class: 'btn ghost sm', type: 'button' }, COPY.undo);
        button.addEventListener('click', () => {
            const undo = this.tableUndos.get(change.id);

            try {
                undo?.();
            } catch {
                this.tableUndos.delete(change.id);
                button.remove();
                this.appendNotice(COPY.tableUndoMissing);

                return;
            }

            this.tableUndos.delete(change.id);
            change.undone = true;
            chip.classList.add('undone');
            button.replaceWith(h('span', { class: 'status' }, COPY.undone));
            announceTableChange(change);
        });
        chip.append(button);

        return chip;
    }

    /**
     * Runs the reply's table commands on this page's tables. Each that worked
     * becomes a chip with Undo (the saved view, kept here); one that did not
     * gets a plain line instead.
     */
    private applyTableCommands(turn: TurnResponse): { changes: TableChange[]; problems: string[] } {
        const changes: TableChange[] = [];
        const problems: string[] = [];

        for (const command of validTableCommands(turn.table_commands)) {
            const result = applyTableCommand(command);

            if (!result.ok) {
                problems.push(result.reason === 'missing' ? COPY.tableMissing : COPY.tableFailed);
                continue;
            }

            this.tableUndos.set(command.id, result.undo);
            changes.push({ id: command.id, table: command.table, summary: command.summary.trim(), undone: false });
        }

        return { changes, problems: Array.from(new Set(problems)) };
    }

    private async undo(action: Action, chip: HTMLElement, button: HTMLButtonElement): Promise<void> {
        button.disabled = true;
        button.textContent = COPY.undoing;

        try {
            const result = await this.api.undo(action.id);

            if (result.ok === false || result.error) {
                throw new ApiError(200, result.error || result.message || 'That did not go through.');
            }

            action.undone_at = result.undone_at ?? new Date().toISOString();
            chip.classList.add('undone');
            button.replaceWith(h('span', { class: 'status' }, COPY.undone));
            announceActions([action], action.id);
        } catch (error) {
            button.disabled = false;
            button.textContent = COPY.undo;
            this.appendNotice(this.errorText(error));
        }
    }

    private renderHandoff(handoff: Handoff): HTMLElement {
        if (this.support?.enabled) {
            return this.renderTeamHandoff(handoff);
        }

        const copyButton = h('button', { class: 'btn secondary sm', type: 'button' }, svg(icons.copy, 14), COPY.copy);
        copyButton.addEventListener('click', () => {
            void navigator.clipboard?.writeText(handoff.question).then(() => {
                copyButton.replaceChildren(svg(icons.check, 14), COPY.copied);
            });
        });

        const email = h('a', { class: 'link email', href: `mailto:${SUPPORT_EMAIL}?body=${encodeURIComponent(handoff.question)}` }, COPY.emailUs);

        return h(
            'div',
            { class: 'card' },
            h('div', { class: 'card-title' }, COPY.handoff),
            h('div', { class: 'quote' }, handoff.question),
            h('div', { class: 'row-actions' }, copyButton, email),
        );
    }

    /**
     * With our team behind the Assistant the handoff goes to a person: the
     * conversation is handed over in place and their replies show up here.
     */
    private renderTeamHandoff(handoff: Handoff): HTMLElement {
        const card = h('div', { class: 'card' }, h('div', { class: 'card-title' }, COPY.teamHandoff));

        if (this.support?.status === 'needs_teammate') {
            return card;
        }

        const button = h('button', { class: 'btn primary', type: 'button' }, COPY.talkToTeam);
        button.addEventListener('click', () => void this.talkToTeam(handoff.question, button));
        card.append(h('div', { class: 'row-actions' }, button));

        return card;
    }

    private async talkToTeam(question: string, button: HTMLButtonElement): Promise<void> {
        if (this.busy) {
            return;
        }

        button.disabled = true;
        this.setBusy(true);

        try {
            const bootstrap = await this.api.escalate(this.conversation?.id ?? null, question);
            this.setBusy(false);
            this.applyBootstrap(bootstrap);
        } catch (error) {
            this.setBusy(false);
            button.disabled = false;
            this.appendNotice(this.errorText(error));
        }
    }

    private renderReview(plan: ReviewPlan): HTMLElement {
        const card = h('div', { class: 'card review', 'data-plan': plan.id });
        const resolved = !OPEN_PLAN_STATUSES.includes(plan.status);

        card.append(h('div', { class: 'card-title' }, COPY.reviewTitle), h('div', { class: 'hint' }, COPY.reviewHint));

        if (plan.changes.length === 0) {
            card.append(h('div', { class: 'hint' }, COPY.nothingLeft));
        }

        const rows = h('div', { class: 'changes' });
        const careBoxes = new Map<number, HTMLInputElement>();

        for (const change of plan.changes) {
            rows.append(this.renderChange(plan, change, careBoxes, resolved, card));
        }

        card.append(rows);

        if (!resolved) {
            const waiting = pendingChoices(plan);
            const approve = h('button', { class: 'btn primary', type: 'button', disabled: plan.changes.length === 0 || waiting > 0 }, COPY.approve);
            const setAside = h('button', { class: 'btn secondary', type: 'button' }, COPY.setAside);

            approve.addEventListener('click', () => {
                const confirmed = [...careBoxes.entries()].filter(([, box]) => box.checked).map(([index]) => index);
                void this.reviewAction(plan, 'approve', { plan_hash: plan.plan_hash, confirmed_danger: confirmed }, card, COPY.applying);
            });
            setAside.addEventListener('click', () => {
                void this.reviewAction(plan, 'set-aside', {}, card, COPY.setAsideDone);
            });

            card.append(h('div', { class: 'row-actions' }, approve, setAside));

            if (waiting > 0) {
                const line = h('div', { class: 'hint still-need', id: `ua-still-need-${plan.id}` }, stillNeedText(waiting));
                approve.setAttribute('aria-describedby', line.id);
                card.append(line);
            }
        } else {
            card.classList.add('done');
            card.append(h('div', { class: 'hint' }, SET_ASIDE_PLAN_STATUSES.includes(plan.status) ? COPY.setAsideDone : COPY.applying));
        }

        return card;
    }

    private renderChange(plan: ReviewPlan, change: PlanChange, careBoxes: Map<number, HTMLInputElement>, resolved: boolean, card: HTMLElement): HTMLElement {
        const body = h('div', { class: 'body' }, h('div', { class: 'what' }, change.title));
        const delta = change.from ? `${change.from} to ${change.to}` : change.to;

        if (delta) {
            body.append(h('div', { class: 'delta' }, delta));
        }

        if (change.why) {
            body.append(h('div', { class: 'why' }, change.why));
        }

        const needsCare = change.needs_confirmation || change.risk === 'high';

        if (needsCare && !resolved) {
            const box = h('input', { type: 'checkbox', id: `ua-care-${plan.id}-${change.index}` });
            careBoxes.set(change.index, box);
            body.append(h('label', { class: 'care', for: box.id }, box, COPY.needsCare));
        }

        if (change.choice && !resolved) {
            const row = h('div', { class: 'change choosing' }, body);
            body.append(renderChoice(plan.id, change, (code) => void this.chooseAction(plan, change, code, row, card)));

            return row;
        }

        const row = h('div', { class: 'change' }, body);

        if (!resolved) {
            const remove = h('button', { class: 'icon-btn remove', type: 'button', 'aria-label': `${COPY.remove}: ${change.title}`, title: COPY.remove }, svg(icons.close, 14));
            remove.addEventListener('click', () => {
                void this.reviewAction(plan, 'remove', { plan_hash: plan.plan_hash, index: change.index }, card, null);
            });
            row.append(remove);
        }

        return row;
    }

    /**
     * Sends the pick for one row. Busy and errors stay on that row; the answer
     * re-renders the list the same way a removal does.
     */
    private async chooseAction(plan: ReviewPlan, change: PlanChange, code: string | null, row: HTMLElement, card: HTMLElement): Promise<void> {
        const others = [...card.querySelectorAll('button')].filter((button) => !row.contains(button) && !button.disabled);
        others.forEach((button) => (button.disabled = true));
        row.querySelector('.row-error')?.remove();
        setRowBusy(row, true);

        try {
            const result = await this.api.choose(plan.id, plan.plan_hash, change.index, code);

            if (result.error) {
                throw new ApiError(200, result.error);
            }

            this.applyReviewResult(plan, 'choose', result, card, null);
        } catch (error) {
            setRowBusy(row, false);
            row.querySelectorAll('[role="radio"]').forEach((option) => option.setAttribute('aria-checked', 'false'));
            others.forEach((button) => (button.disabled = false));
            showRowError(row, this.errorText(error));
        }
    }

    private async reviewAction(plan: ReviewPlan, verb: 'approve' | 'remove' | 'set-aside', body: Record<string, unknown>, card: HTMLElement, doneText: string | null): Promise<void> {
        const enabled = [...card.querySelectorAll('button')].filter((button) => !button.disabled);
        enabled.forEach((button) => (button.disabled = true));

        try {
            const result = await this.api.review(plan.id, verb, body);

            if (result.error) {
                throw new ApiError(200, result.error);
            }

            this.applyReviewResult(plan, verb, result, card, doneText);
        } catch (error) {
            enabled.forEach((button) => (button.disabled = false));
            this.appendNotice(this.errorText(error));
        }
    }

    private applyReviewResult(plan: ReviewPlan, verb: ReviewVerb, result: ReviewResponse, card: HTMLElement, doneText: string | null): void {
        if (result.review) {
            const next = result.review;
            this.pendingReview = next;
            this.messages.forEach((message) => {
                if (message.review?.id === next.id) {
                    message.review = next;
                }
            });
            card.replaceWith(this.renderReview(next));
        } else {
            this.pendingReview = null;
            this.messages.forEach((message) => {
                if (message.review?.id === plan.id) {
                    message.review = { ...plan, status: verb === 'set-aside' ? 'set_aside' : 'approved' };
                }
            });
            card.classList.add('done');
            card.querySelectorAll('.row-actions, .remove, .care, .choice-block, .still-need').forEach((el) => el.remove());
            card.append(h('div', { class: 'hint' }, doneText ?? COPY.applying));
        }

        if (verb === 'approve') {
            // Approving the list is the change an action step waited for.
            this.advanceTour({ review: result.review ?? { ...plan, status: 'approved' }, turn_state: 'complete' });

            if (!result.review || APPLIED_PLAN_STATUSES.includes(result.review.status)) {
                this.offerFeedback(null);
            }
        }

        if (result.reply) {
            this.push({ id: `r-${Date.now()}`, role: 'assistant', content: result.reply, at: new Date().toISOString() });
        }

        if (result.notice) {
            this.appendNotice(result.notice);
        }
    }

    /* Composer */

    private onComposerKey(event: KeyboardEvent): void {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            void this.send();
        }
    }

    private autosize(): void {
        this.input.style.height = 'auto';
        this.input.style.height = `${Math.min(this.input.scrollHeight, 140)}px`;
    }

    private async send(preset?: string): Promise<void> {
        const files = this.pendingFiles.slice();
        const typed = (preset ?? this.input.value).trim();
        const text = typed || (files.length > 0 ? `${COPY.fileAdded}: ${files.map((file) => file.name).join(', ')}` : '');

        if (!text || this.busy) {
            return;
        }

        if (preset === undefined) {
            this.input.value = '';
            this.autosize();
        }

        if (this.teamMode && this.canTalkToTeam()) {
            await this.sendToTeam(text, files);

            return;
        }

        this.dropFeedbackCard();
        this.dropRatingCard();
        this.dropFailedTurn();
        this.dropOffer();
        const userId = `u-${Date.now()}`;
        const draftKey = this.draftKey();
        const sentTo = this.conversation?.id ?? null;
        this.push({
            id: userId,
            role: 'user',
            content: text,
            at: new Date().toISOString(),
            attachments: files.length > 0 ? files.map((file) => ({ id: file.id, name: file.name, size: file.size })) : null,
        });
        this.dismissIntro();
        this.setBusy(true);
        this.slowTimer.start((label) => this.setWaitingLabel(label));

        try {
            const turn = await this.api.send(text, this.activeSetupApp(), sentTo, files.map((file) => file.id));
            const failure = failedTurnError(turn);

            if (failure !== null) {
                this.showFailedTurn(text, userId, failure, false);

                return;
            }

            this.pendingFiles = this.pendingFiles.filter((file) => !files.some((sentFile) => sentFile.id === file.id));
            this.renderPendingFiles();

            clearDraftIfSent(draftKey, text);

            if (validOffer(turn.offer) === null && sentTo !== null && turn.conversation_id !== null && turn.conversation_id !== undefined && String(turn.conversation_id) !== String(sentTo)) {
                await this.showStoredElsewhere(turn);

                return;
            }

            this.acceptTurn(turn, files);
            this.advanceTour(turn);
        } catch (error) {
            this.showFailedTurn(text, userId, this.errorText(error), isBusy(error));
        } finally {
            this.slowTimer.stop();
            this.setBusy(false);
        }
    }

    /* A message that got no answer */

    private draftKey(): string {
        return this.storageKey(draftName(this.conversation?.id ?? null));
    }

    /**
     * Keeps the admin's text: back in the composer (and the stored draft) so a
     * refresh loses nothing, with Try again and Dismiss under the error. A busy
     * thread is watched first and only offers Try again after a minute.
     */
    private showFailedTurn(text: string, userId: string, error: string, busy: boolean): void {
        if (this.input.value.trim() === '') {
            this.input.value = text;
            this.autosize();
        }

        saveDraft(this.draftKey(), this.input.value);

        const handlers: FailedTurnHandlers = {
            onRetry: () => {
                this.dropFailedTurn(userId);

                if (this.input.value.trim() === text) {
                    this.input.value = '';
                    this.autosize();
                }

                void this.send(text);
            },
            onDismiss: () => {
                this.dropFailedTurn(userId);
                this.input.focus();
            },
        };

        this.failedRow = renderFailedTurn(error, handlers, busy);
        this.failedRow.dataset.retry = userId;
        this.retryHandlers = handlers;
        this.list.append(this.failedRow);
        this.scrollToEnd();

        if (busy) {
            this.busyPoller.start();
        }
    }

    private busyGaveUp(): void {
        if (this.failedRow && this.retryHandlers) {
            showRetryButtons(this.failedRow, this.retryHandlers);
        }
    }

    /** Removes the error bubble and, when given, the unanswered message above it. */
    private dropFailedTurn(userId?: string): void {
        this.busyPoller.stop();
        this.failedRow?.remove();
        this.failedRow = null;
        this.retryHandlers = null;

        if (userId !== undefined) {
            this.messages = this.messages.filter((message) => message.id !== userId);
            this.list.querySelector(`[data-id="${userId}"]`)?.remove();
        }
    }

    /**
     * SSO stored the turn in another conversation (the one sent to was
     * closed): show that one, which already holds the message and the reply,
     * then what usually follows a reply. If it cannot be read, the reply shows
     * here and the next load finds the new conversation.
     */
    private async showStoredElsewhere(turn: TurnResponse): Promise<void> {
        let bootstrap: BootstrapResponse | null = null;

        try {
            bootstrap = await this.api.bootstrap(turn.conversation_id ?? null);
        } catch {
            bootstrap = null;
        }

        if (!bootstrap || bootstrap.enabled === false || !bootstrap.conversation) {
            this.acceptTurn(turn);

            return;
        }

        this.earlier = null;
        this.applyBootstrap(bootstrap);

        const actions = realActions(turn.actions);

        if (actions.length > 0) {
            announceActions(actions);
        }

        const applied = turn.review !== null && turn.review !== undefined && APPLIED_PLAN_STATUSES.includes(turn.review.status);

        if ((turn.turn_state ?? 'complete') === 'complete' && (actions.length > 0 || applied)) {
            this.offerFeedback(typeof turn.message_id === 'number' ? turn.message_id : null);
        }

        this.armRatingIdle();
    }

    private acceptTurn(turn: TurnResponse, files: Array<{ id: number; name: string; size: number }> = []): void {
        const actions = realActions(turn.actions);
        const wasWaiting = this.support?.status === 'needs_teammate';
        const offer = validOffer(turn.offer);

        if (turn.support) {
            this.support = turn.support;
            this.supportChanged();
        }

        const message: Message = {
            id: turn.message_id ?? `a-${Date.now()}`,
            role: 'assistant',
            content: turn.reply ?? '',
            at: new Date().toISOString(),
            activity: turn.activity ?? null,
            actions,
            review: turn.review ?? null,
            handoff: turn.handoff ?? null,
            links: turn.links ?? null,
        };
        const tables = this.applyTableCommands(turn);

        if (tables.changes.length > 0) {
            message.tableChanges = tables.changes;
        }

        if (turn.error) {
            message.content = message.content || turn.error;
            message.tone = 'error';
        }

        if (turn.review) {
            this.pendingReview = turn.review;
        }

        if (offer) {
            // The message is held, not stored: no feedback, no rating, the person picks where it goes.
            message.offer = offer;
            message.content = message.content || offer.message;
            this.offerState = { message, offer, files };
            this.push(message);

            if (turn.notice) {
                this.appendNotice(turn.notice);
            }

            this.syncPolling();

            return;
        }

        if (message.content || message.actions?.length || message.review || message.handoff || message.links?.length || message.tableChanges?.length) {
            this.push(message);
        }

        if (turn.notice) {
            this.appendNotice(turn.notice);
        }

        tables.problems.forEach((problem) => this.appendNotice(problem));

        if (actions.length > 0) {
            announceActions(actions);
        }

        tables.changes.forEach((change) => announceTableChange(change));

        const applied = turn.review !== null && turn.review !== undefined && APPLIED_PLAN_STATUSES.includes(turn.review.status);

        if ((turn.turn_state ?? 'complete') === 'complete' && (actions.length > 0 || tables.changes.length > 0 || applied)) {
            this.offerFeedback(typeof turn.message_id === 'number' ? turn.message_id : null);
        }

        this.armRatingIdle();

        // Handed to our team by this turn: fetch the "Handed to our team" line now.
        // Still working (DEV-566): the answer comes through the same poll.
        this.syncPolling(!wasWaiting && this.support?.status === 'needs_teammate');
    }

    /* A different question while our team has the conversation */

    private renderOffer(message: Message): HTMLElement {
        const start = h('button', { class: 'btn primary sm offer-new', type: 'button' }, COPY.startNewConversation);
        const keep = h('button', { class: 'btn secondary sm offer-keep', type: 'button' }, COPY.keepItHere);
        const row = h('div', { class: 'row-actions offer-actions' }, start, keep);
        start.addEventListener('click', () => void this.takeOffer(message, true, row));
        keep.addEventListener('click', () => void this.takeOffer(message, false, row));

        return row;
    }

    /**
     * Start a new conversation: SSO drops the held message, the new
     * conversation is shown and the message is sent there with its files.
     * Keep it here: SSO stores the held message for our team.
     */
    private async takeOffer(message: Message, startNew: boolean, row: HTMLElement): Promise<void> {
        const state = this.offerState;

        if (this.busy || state === null || state.message !== message || this.conversation === null) {
            return;
        }

        const buttons = Array.from(row.querySelectorAll('button'));
        buttons.forEach((button) => (button.disabled = true));
        this.setBusy(true);

        try {
            if (!startNew) {
                const bootstrap = await this.api.escalate(this.conversation.id, null);
                this.setBusy(false);
                this.applyBootstrap(bootstrap);

                return;
            }

            const waiting = this.pendingFiles.filter((file) => !state.files.some((held) => held.id === file.id));
            const bootstrap = await this.api.clear();
            this.setBusy(false);
            this.clearStoredTour();
            this.earlier = null;
            this.applyBootstrap(bootstrap);
            this.pendingFiles = [...state.files, ...waiting];
            this.renderPendingFiles();
            await this.send(state.offer.message);
        } catch (error) {
            this.setBusy(false);
            buttons.forEach((button) => (button.disabled = false));
            this.appendNotice(this.errorText(error));
        }
    }

    /** The person wrote something else instead: SSO keeps both, so the buttons go. */
    private dropOffer(): void {
        if (this.offerState === null) {
            return;
        }

        const { message } = this.offerState;
        message.offer = null;
        this.offerState = null;
        Array.from(this.list.querySelectorAll<HTMLElement>('.turn[data-id]'))
            .find((el) => el.dataset.id === String(message.id))
            ?.querySelector('.offer-actions')
            ?.remove();
    }

    /* Our team's replies */

    /**
     * Polls while a teammate has the conversation, or while the Assistant is
     * still working on its reply in the background (DEV-566): every 5 s while
     * the drawer is open and the page is showing, every 20 s otherwise. Stops
     * once the conversation is resolved or back with the Assistant and the
     * reply has come, and starts over with every thread change
     * (applyBootstrap).
     */
    private syncPolling(now = false): void {
        const withTeam = this.booted && this.support?.enabled === true && this.support.status === 'needs_teammate' && this.conversation !== null;
        const waiting = withTeam || (this.booted && this.support?.working === true && this.conversation !== null);

        this.syncRealtime(withTeam);

        if (!waiting) {
            this.stopPolling();

            return;
        }

        if (now || this.pollTimer === null) {
            this.schedulePoll(now ? 0 : this.pollDelay());
        }
    }

    private reschedulePoll(): void {
        if (this.pollTimer !== null) {
            this.schedulePoll(this.pollDelay());
        }
    }

    private pollDelay(): number {
        // The background reply is not announced live, so it is always asked for.
        if (this.socket.isLive() && this.support?.working !== true) {
            return TEAM_POLL_LIVE_MS;
        }

        return this.open && document.visibilityState !== 'hidden' ? TEAM_POLL_OPEN_MS : TEAM_POLL_HIDDEN_MS;
    }

    private schedulePoll(delay: number): void {
        this.stopPolling();
        this.pollTimer = window.setTimeout(() => void this.pollTeam(), delay);
    }

    private stopPolling(): void {
        if (this.pollTimer !== null) {
            window.clearTimeout(this.pollTimer);
            this.pollTimer = null;
        }
    }

    private async pollTeam(): Promise<boolean> {
        this.pollTimer = null;
        const conversationId = this.conversation?.id ?? null;

        if (conversationId === null) {
            return false;
        }

        let ok = false;

        try {
            const updates = await this.api.updates(conversationId, this.lastSeenId());
            ok = true;
            this.lastWatchAt = Date.now();

            if (String(this.conversation?.id ?? '') !== String(conversationId)) {
                this.applyUnseen(updates.unseen);

                return true;
            }

            for (const message of updates.messages ?? []) {
                const known = this.findKnown(message);

                if (known) {
                    this.confirmLive(known, message);
                } else {
                    if (message.role === 'system' && message.kind === 'resolved') {
                        this.dropLocalResolvedLine();
                    }

                    this.push(message);
                    this.badgeFor(message);
                    this.chimeFor(message);
                }
            }

            const before = this.support;

            if (this.support && updates.status && updates.status !== this.support.status) {
                this.support = this.withStatus(updates.status);
            }

            // The full support block, when SSO sends one, is the fresh word on status and `closed`.
            if (this.support && updates.support) {
                this.support = { ...this.support, ...updates.support };
            }

            if (updates.support?.unseen_from_team !== undefined) {
                this.badgeUnseenFromTeam();
            }

            if (before && this.support && (before.status !== this.support.status || before.closed !== this.support.closed)) {
                this.supportChanged();
            }

            // The background reply is over, with its answer or without one: the two quiet minutes start now (DEV-570).
            if (before?.working === true && this.support?.working !== true) {
                this.armRatingIdle();
            }

            this.applyUnseen(updates.unseen);
        } catch {
            /* asked again on the next round */
        }

        if (this.pollTimer === null) {
            this.syncPolling();
        }

        return ok;
    }

    /** The newest message id the widget has from SSO (its own sends carry local ids; lines heard live wait for a poll). */
    private lastSeenId(): number {
        const ids = this.messages.map((message) => (typeof message.id === 'number' && !message.live ? message.id : Number.NaN)).filter((id) => Number.isFinite(id));

        return ids.length > 0 ? Math.max(...ids) : (this.support?.last_message_id ?? 0);
    }

    /** A message the widget already shows: the same id, or the same teammate's reply by its CRM id. */
    private findKnown(message: Message): Message | undefined {
        return this.messages.find(
            (known) => String(known.id) === String(message.id) || (typeof message.crm_message_id === 'number' && known.crm_message_id === message.crm_message_id),
        );
    }

    /**
     * A line the widget already shows, now given by SSO. One first heard on
     * the socket takes SSO's id so the next poll starts after it. Either way
     * it keeps what SSO says about an automated update, which the socket copy
     * may not have carried.
     */
    private confirmLive(known: Message, message: Message): void {
        const wasLive = known.live === true;
        let changed = mergeConfirm(known, message.confirm);

        if (typeof message.kind === 'string' && message.kind !== known.kind) {
            known.kind = message.kind;
            changed = true;
        }

        if (!known.links?.length && message.links?.length) {
            known.links = message.links;
            this.refreshLinks(known);
        }

        if (wasLive) {
            const row = Array.from(this.list.querySelectorAll<HTMLElement>('[data-id]')).find((el) => el.dataset.id === String(known.id));
            known.id = message.id;
            known.live = false;
            row?.setAttribute('data-id', String(message.id));
        }

        if (changed) {
            this.refreshUpdate(known);
        }

        if (wasLive) {
            this.seen.check();
        }
    }

    /* Read receipts */

    /** The thread is in front of the person: drawer open, page showing, the Conversations menu not over it. */
    private threadVisible(): boolean {
        return this.open && this.panelOpen === false && document.visibilityState !== 'hidden';
    }

    private sendSeen(messageId: number): Promise<unknown> {
        const conversationId = this.conversation?.id ?? null;

        if (conversationId === null) {
            return Promise.resolve();
        }

        this.markReadHere(conversationId, messageId);

        if (!this.api.canSendSeen()) {
            return Promise.resolve();
        }

        return this.api.seen(conversationId, messageId).then((answer) => {
            this.applyUnseen((answer as { unseen?: Unseen | null } | null)?.unseen);

            return answer;
        });
    }

    private badgeFor(message: Message): void {
        // With SSO's unseen list, our team's own messages badge through it (and clear everywhere once read).
        const counted = this.unseen !== null && message.role === 'staff';

        if (!this.open && !counted && (message.role === 'staff' || message.role === 'participant')) {
            this.replyBadge = true;
            this.renderBadge();
        }
    }

    /**
     * Badges the launcher when SSO says a teammate wrote past the person's
     * seen pointer (a conversation our team started from the CRM, or a reply
     * they have not opened) and the drawer is closed. Opening the thread
     * clears it for this page; SSO keeps reporting it until the read receipt
     * lands (or forever, from an app whose component sends none), so a later
     * poll badges again only for a new reply (badgeFor).
     */
    private badgeUnseenFromTeam(): void {
        if (this.open || this.threadOpened || this.support?.unseen_from_team !== true || this.unseen !== null) {
            return;
        }

        this.replyBadge = true;
        this.renderBadge();
    }

    /* What our team wrote, shown over the launcher until it is read */

    /**
     * The launcher badge: the number of unseen messages from our team when
     * SSO sends the list, else the first-run badge, else the older "a reply
     * came in" mark. Hidden while the drawer is open. The app's own button
     * carries the same count when the page has one.
     */
    private renderBadge(): void {
        const unseen = this.visibleUnseen().length;

        if (unseen > 0 && !this.open) {
            this.badge.textContent = badgeText(unseen);
            this.badge.hidden = false;
        } else if (this.introPending && this.intro) {
            this.badge.textContent = String(this.intro.badge ?? 1);
            this.badge.hidden = false;
        } else if (this.replyBadge && !this.open) {
            this.badge.textContent = '1';
            this.badge.hidden = false;
        } else {
            this.badge.hidden = true;
        }

        this.opener.setCount(this.badge.hidden || this.open ? null : this.badge.textContent);
    }

    /**
     * SSO's latest list. An answer without one (an older SSO, or an answer
     * that does not carry it) changes nothing.
     */
    private applyUnseen(unseen: Unseen | null | undefined): void {
        const items = unseenItems(unseen);

        if (items === null) {
            return;
        }

        this.unseen = items;
        this.renderBadge();
        this.renderCorner();
        this.renderContextBar();
    }

    /** Unseen items not already on screen in this page view. */
    private visibleUnseen(): UnseenItem[] {
        return (this.unseen ?? []).filter((item) => !this.readHere.has(Number(item.message_id)));
    }

    /** The thread was on screen up to this message: its items are read here, whatever SSO records. */
    private markReadHere(conversationId: number | string, messageId: number): void {
        let changed = false;

        for (const item of this.unseen ?? []) {
            if (String(item.conversation_id) === String(conversationId) && Number(item.message_id) <= messageId && !this.readHere.has(Number(item.message_id))) {
                this.readHere.add(Number(item.message_id));
                changed = true;
            }
        }

        if (changed) {
            this.renderBadge();
            this.renderContextBar();
        }
    }

    /**
     * Which callout sits over the launcher while the drawer is closed: what
     * our team wrote comes first, the first-run callout only when there is
     * nothing from our team to show. Both wait for their short delay.
     */
    private renderCorner(): void {
        if (this.open || !this.booted) {
            return;
        }

        const unseen = this.visibleUnseen();

        if (unseen.length > 0) {
            const newer = unseen.some((item) => Number(item.message_id) > this.unseenHiddenUpTo);

            if (this.unseenReady && newer) {
                this.showTeamCallout(unseen);
            } else if (this.calloutKind !== null) {
                this.hideCallout();
            }

            return;
        }

        if (this.calloutKind === 'team') {
            this.hideCallout();
        }

        if (this.introPending && this.intro && this.introTimer === null && this.calloutKind === null) {
            this.showCallout(this.intro);
        }
    }

    private showTeamCallout(items: UnseenItem[]): void {
        const newest = items[0];

        // The same message and the same count: leave it, so a screen reader does not hear it again every minute.
        if (this.calloutKind === 'team' && this.callout?.dataset.messageId === String(newest.message_id) && this.callout.dataset.count === String(items.length)) {
            return;
        }

        const wasShowing = this.calloutKind === 'team';
        this.hideCallout();
        this.callout = renderUnseenCallout(items, {
            view: (item) => void this.viewUnseen(item),
            dismiss: () => this.dismissUnseen(),
        });
        this.calloutKind = 'team';
        this.root.append(this.callout);
        this.opener.anchor(this.callout);

        if (wasShowing) {
            this.callout.classList.add('in');
        } else {
            window.requestAnimationFrame(() => this.callout?.classList.add('in'));
        }
    }

    /** The X: gone for this page view; it comes back on the next page until the person reads it, or now for a newer one. */
    private dismissUnseen(): void {
        for (const item of this.visibleUnseen()) {
            this.unseenHiddenUpTo = Math.max(this.unseenHiddenUpTo, Number(item.message_id));
        }

        this.hideCallout();
        this.renderCorner();
        this.trigger().focus();
    }

    /** "View reply": opens the drawer on that conversation; reading it there is what clears it. */
    private async viewUnseen(item: UnseenItem): Promise<void> {
        this.setOpen(true);

        if (String(this.conversation?.id ?? '') !== String(item.conversation_id)) {
            await this.openConversation({ id: item.conversation_id, title: null });
        }

        this.scrollToEnd();
    }

    /** The "Our team marked this resolved." line heard live gives way to SSO's own copy of it. */
    private dropLocalResolvedLine(): void {
        const local = this.messages.filter((message) => message.live === true && message.role === 'system' && typeof message.id === 'string' && message.content === COPY.resolved);

        for (const message of local) {
            this.messages = this.messages.filter((other) => other !== message);
            Array.from(this.list.querySelectorAll<HTMLElement>('[data-id]'))
                .find((el) => el.dataset.id === String(message.id))
                ?.remove();
        }
    }

    /**
     * While the drawer is closed (and the conversation is not with our team,
     * which has its own faster poll) the widget asks the updates route once a
     * minute, only while the page is showing, so a reply or a resolve
     * written meanwhile reaches the callout in whatever app is open. Waits
     * longer after failures. Never started for an SSO that sends no list.
     */
    private scheduleWatch(delay: number): void {
        if (this.watchTimer !== null) {
            window.clearTimeout(this.watchTimer);
        }

        this.watchTimer = window.setTimeout(() => void this.watchTick(), delay);
    }

    private async watchTick(): Promise<void> {
        this.watchTimer = null;

        if (this.unseen === null) {
            return;
        }

        if (document.visibilityState === 'hidden') {
            return;
        }

        // Our team's own poll is running and carries the same list.
        if (this.pollTimer !== null || Date.now() - this.lastWatchAt < UNSEEN_POLL_MS / 2) {
            this.scheduleWatch(UNSEEN_POLL_MS);

            return;
        }

        const ok = await this.pollTeam();
        this.watchDelay = ok ? UNSEEN_POLL_MS : Math.min(this.watchDelay * 2, UNSEEN_POLL_MAX_MS);
        this.scheduleWatch(this.watchDelay);
    }

    /** Hidden pages ask nothing; coming back asks at once when a minute has passed. */
    private watchVisibility(): void {
        if (this.unseen === null || document.visibilityState === 'hidden' || this.watchTimer !== null) {
            return;
        }

        this.scheduleWatch(Math.max(0, UNSEEN_POLL_MS - (Date.now() - this.lastWatchAt)));
    }

    /* Our team's replies, live */

    /**
     * Listens on the CRM's socket while our team has the conversation and
     * SSO gave a channel; leaves it on a new conversation, a resolved one, or
     * one handed back to the Assistant.
     */
    private syncRealtime(waiting: boolean): void {
        const realtime = this.support?.realtime ?? null;

        if (waiting && realtime) {
            this.socket.connect(realtime);

            return;
        }

        this.socket.close();
        this.hideTyping();
    }

    /** Connected: poll once now for anything missed, then only every 60 s. Dropped: back to every 5 s. */
    private onLive(live: boolean): void {
        if (live) {
            this.syncPolling(true);
        } else {
            this.reschedulePoll();
        }
    }

    private onLiveMessage(live: LiveMessage): void {
        const message = liveToMessage(live);

        if (!message || ((message.role === 'staff' || message.role === 'participant') && !message.content && !message.attachments) || this.findKnown(message)) {
            return;
        }

        if (message.role === 'staff') {
            this.hideTyping();
        }

        this.push(message);
        this.badgeFor(message);
        this.chimeFor(message);
    }

    /** An answer to an automated update was recorded somewhere else (another device, a link in the email): show it here too. */
    private onLiveUpdated(update: LiveMessageUpdate): void {
        const known = this.messages.find((message) => message.crm_message_id === update.id);

        if (!known || !isAutomated(known) || !mergeConfirm(known, update.confirm)) {
            return;
        }

        this.refreshUpdate(known);

        if (this.support?.status === 'resolved') {
            this.offerRating();
        }
    }

    /** Only a reply from our team or a message from someone else in the conversation the widget did not have yet; never history, the person's own lines, the Assistant or status lines. */
    private chimeFor(message: Message): void {
        if (message.role === 'staff' || message.role === 'participant') {
            this.sound.play();
        }
    }

    private onLiveConversation(update: LiveConversation): void {
        if (!this.support) {
            return;
        }

        const status = update.support_status;
        const assignee = update.assignee_name?.trim() || null;

        if (assignee && assignee !== this.assignee && (status ?? this.support.status) === 'needs_teammate') {
            this.pushLocalLine(`${assignee} ${COPY.assigned}`);
        }

        this.assignee = assignee;

        if (status && SUPPORT_STATUSES.includes(status) && status !== this.support.status) {
            this.support = this.withStatus(status);

            if (status === 'resolved') {
                this.pushLocalLine(COPY.resolved);
            }

            this.supportChanged();
            this.syncPolling();

            if (status === 'resolved') {
                void this.learnClosed();
            }
        }
    }

    private onLiveTyping(typing: LiveTyping): void {
        const name = typing.name?.trim() || COPY.teamTag;
        this.typingEl.textContent = `${name} ${COPY.isTyping}`;
        this.typingEl.hidden = false;
        this.list.append(this.typingEl);
        this.scrollToEnd();

        if (this.typingTimer !== null) {
            window.clearTimeout(this.typingTimer);
        }

        this.typingTimer = window.setTimeout(() => this.hideTyping(), TYPING_SHOWN_MS);
    }

    private hideTyping(): void {
        if (this.typingTimer !== null) {
            window.clearTimeout(this.typingTimer);
            this.typingTimer = null;
        }

        this.typingEl.hidden = true;
        this.typingEl.remove();
    }

    /** A status line from the socket: shown now, never persisted (SSO keeps its own lines). */
    private pushLocalLine(text: string): void {
        this.push({ id: `status-${Date.now()}-${this.messages.length}`, role: 'system', content: text, live: true });
    }

    /* "Talk to our team" at any time */

    /** Our team is behind the Assistant and does not have this thread yet. */
    private canTalkToTeam(): boolean {
        return this.support?.enabled === true && this.support.status !== 'needs_teammate';
    }

    /**
     * Nothing is handed over yet: an empty thread is never escalated. The
     * drawer asks what they need and the next message goes to our team.
     */
    private startTeamMessage(): void {
        if (!this.canTalkToTeam() || this.busy) {
            return;
        }

        if (this.panelOpen) {
            this.setPanelOpen(false);
        }

        if (!this.teamMode) {
            this.teamMode = true;
            this.dropFeedbackCard();
            this.push({ id: `team-prompt-${Date.now()}`, role: 'assistant', content: COPY.teamPrompt });
            this.renderTeamMode();
        }

        this.input.focus();
    }

    private leaveTeamMode(): void {
        this.teamMode = false;
        this.renderTeamMode();
        this.input.focus();
    }

    /**
     * The message goes to our team with the conversation. A newer component
     * sends it in the escalate call (SSO stores it, hands over and syncs once);
     * an older one only forwards the question, so the conversation is handed
     * over first and the text follows as an ordinary message, which SSO keeps
     * for our team.
     */
    private async sendToTeam(text: string, files: Array<{ id: number; name: string; size: number }>): Promise<void> {
        this.dropOffer();
        this.dropFeedbackCard();
        this.dropRatingCard();
        this.dropFailedTurn();
        const userId = `u-${Date.now()}`;
        const draftKey = this.draftKey();
        this.push({
            id: userId,
            role: 'user',
            content: text,
            at: new Date().toISOString(),
            attachments: files.length > 0 ? files.map((file) => ({ id: file.id, name: file.name, size: file.size })) : null,
        });
        this.dismissIntro();
        this.setBusy(true);

        const fileIds = files.map((file) => file.id);
        const withMessage = this.api.escalatesWithMessage();

        try {
            const bootstrap = await this.api.escalate(this.conversation?.id ?? null, text, withMessage ? text : null, withMessage ? fileIds : []);
            clearDraftIfSent(draftKey, text);
            this.setBusy(false);
            this.applyBootstrap(bootstrap);

            if (withMessage) {
                return;
            }

            this.pendingFiles = files;
            this.renderPendingFiles();
            await this.send(text);
        } catch (error) {
            this.setBusy(false);
            this.showFailedTurn(text, userId, this.errorText(error), isBusy(error));
        }
    }

    /** The chip above the composer while the next message goes to our team. */
    private renderTeamMode(): void {
        if (!this.teamMode) {
            this.teamChipEl.replaceChildren();
            this.teamChipEl.hidden = true;

            return;
        }

        const remove = h('button', { class: 'remove', type: 'button', 'aria-label': `${COPY.removeFile} ${COPY.toOurTeam}`, title: COPY.removeFile, onclick: () => this.leaveTeamMode() }, svg(icons.close, 14));
        this.teamChipEl.replaceChildren(h('span', { class: 'file-chip team-chip' }, svg(icons.send, 14), h('span', { class: 'name' }, COPY.toOurTeam), remove));
        this.teamChipEl.hidden = false;
    }

    /** "Talk to our team" next to New conversation, or "Our team has this conversation" once they do. */
    private renderTeamEntry(): void {
        this.teamEntryEl.replaceChildren();
        this.teamEntryEl.hidden = this.support?.enabled !== true;

        if (this.support?.enabled !== true) {
            return;
        }

        if (this.support.status === 'needs_teammate') {
            this.teamEntryEl.append(h('div', { class: 'team-status', role: 'status' }, COPY.teamHasConversation));

            return;
        }

        this.teamEntryEl.append(h('button', { class: 'btn secondary talk-to-team', type: 'button', onclick: () => this.startTeamMessage() }, svg(icons.send, 14), COPY.talkToTeam));
    }

    /** The menu item, the pill and the chip follow who has the conversation. */
    private supportChanged(): void {
        if (this.support?.status === 'resolved') {
            this.offerRating();
        } else if (this.support?.status === 'needs_teammate') {
            this.dropRatingCard();
        }

        if (this.teamMode && !this.canTalkToTeam()) {
            this.teamMode = false;
            this.renderTeamMode();
        }

        this.renderTeamEntry();
        this.syncAttach();
        this.renderSuggestions();
        this.renderConversationState();
    }

    /**
     * A bare status heard from the socket or an update's answer. Whether the
     * conversation is closed is never guessed from it: leaving `resolved`
     * clears `closed`, and turning `resolved` keeps what SSO last said until
     * learnClosed() reads the full support block.
     */
    private withStatus(status: Support['status']): Support {
        const current = this.support as Support;
        const closed = status !== 'resolved' && typeof current.closed === 'boolean' ? false : current.closed;

        return { ...current, status, closed };
    }

    /**
     * The status turned `resolved` from an event that does not say whether the
     * conversation is closed (the CRM's `conversation.updated`, an update's
     * answer): read the updates answer once, whose `support` block says.
     */
    private async learnClosed(): Promise<void> {
        if (this.conversation === null || this.support?.status !== 'resolved') {
            return;
        }

        this.stopPolling();
        await this.pollTeam();
    }

    /* Files waiting to go with the next message */

    private renderPendingFiles(): void {
        this.pendingEl.replaceChildren(
            ...this.pendingFiles.map((file) => {
                const remove = h('button', { class: 'remove', type: 'button', 'aria-label': `${COPY.removeFile} ${file.name}`, title: COPY.removeFile }, svg(icons.close, 14));
                remove.addEventListener('click', () => {
                    this.pendingFiles = this.pendingFiles.filter((pending) => pending.id !== file.id);
                    this.renderPendingFiles();
                    this.input.focus();
                });

                return h('span', { class: 'file-chip' }, svg(icons.paperclip, 14), h('span', { class: 'name' }, file.name), h('span', { class: 'size' }, fileSize(file.size)), remove);
            }),
        );
        this.pendingEl.hidden = this.pendingFiles.length === 0;
    }

    /* The rating at the end of a conversation */

    /**
     * Whether the closing card may be shown: SSO and this app's component
     * both know the rating, the thread is unrated, someone (the Assistant or
     * our team) has answered in it, our team does not have it open, and the
     * Assistant is not still working on its reply in the background (DEV-570:
     * "still working" is not the answer; the card waits for the real one).
     */
    private ratingEligible(): boolean {
        const id = this.conversation?.id;

        if (!this.rating?.enabled || this.rating.score !== null || !this.api.canRate() || id === undefined || id === null) {
            return false;
        }

        if (this.support?.status === 'needs_teammate' || this.support?.working === true || this.ratingSkipped() || this.awaitingUpdateAnswer()) {
            return false;
        }

        return this.messages.some((message) => (message.role === 'assistant' || message.role === 'staff') && typeof message.id === 'number' && (message.content ?? '').trim() !== '');
    }

    /**
     * The newest message is an automated update still waiting for its answer:
     * the rating comes after "Yes, it's fixed", never beside the question.
     * Once the person writes anything after it, the usual rules apply again.
     */
    private awaitingUpdateAnswer(): boolean {
        const last = [...this.messages].reverse().find((message) => message.role !== 'system');

        return last !== undefined && isAutomated(last) && last.confirm?.state === 'pending' && this.api.canAnswerUpdate();
    }

    /**
     * Shows the card at the bottom of the thread. `then` runs once it is
     * answered or skipped (New conversation waits for it). False when no card
     * was shown: not eligible, or one is already there.
     */
    private offerRating(then: (() => void) | null = null): boolean {
        if (this.ratingCard !== null || !this.ratingEligible() || this.conversation === null) {
            return false;
        }

        const conversationId = this.conversation.id;
        this.stopRatingIdle();
        this.ratingDue = false;
        this.afterRating = then;
        this.dropFeedbackCard();

        const card = new RatingCard({
            rating: this.rating as Rating,
            callOffered: this.support?.enabled === true && this.api.canRequestCall(),
            rate: (score, note) => this.api.rate(conversationId, score, note).then((answer) => this.ratingSupport(conversationId, answer)),
            requestCall: (phone, bestTime, note) => this.api.requestCall(conversationId, phone, bestTime, note),
            finished: (outcome, rating) => this.ratingFinished(card, outcome, rating),
            called: (answer) => this.callRequested(answer),
            changed: () => this.scrollToEnd(),
        });
        this.ratingCard = card;
        this.list.append(card.element);

        // The rating card first, then "This conversation is resolved."
        if (this.closedCard) {
            this.list.append(this.closedCard);
        }

        this.scrollToEnd();

        return true;
    }

    /** A 4 or 5 marks an Assistant-only conversation resolved: SSO sends the new state with the rating. */
    private ratingSupport<T extends { support?: Support | null }>(conversationId: number | string, answer: T): T {
        if (answer.support && String(this.conversation?.id ?? '') === String(conversationId)) {
            this.support = answer.support;
            this.supportChanged();
            this.syncPolling();
        }

        return answer;
    }

    private ratingFinished(card: RatingCard, outcome: 'skipped' | 'rated' | 'declined', rating: Rating | null): void {
        if (rating) {
            this.rating = rating;
        }

        if (outcome === 'skipped' && this.ratingCard === card) {
            this.markRatingSkipped();
            this.ratingCard = null;
        }

        const then = this.afterRating;
        this.afterRating = null;

        if (then) {
            window.setTimeout(then, outcome === 'rated' ? RATING_THEN_NEW_MS : 0);
        }
    }

    /** "Request a call" went through: the thread is our team's now and says so. */
    private callRequested(answer: CallbackResponse): void {
        this.afterRating = null;
        this.applyBootstrap(answer);

        if (answer.callback?.message) {
            this.push({ id: `callback-${Date.now()}`, role: 'assistant', content: answer.callback.message });
        }
    }

    /** An unanswered card goes when the conversation carries on. */
    private dropRatingCard(): void {
        if (this.ratingCard && !this.ratingCard.isSettled()) {
            this.ratingCard.element.remove();
            this.ratingCard = null;
            this.afterRating = null;
        }
    }

    /** Assistant-only: two quiet minutes after a reply bring the card. */
    private armRatingIdle(): void {
        this.stopRatingIdle();
        this.ratingDue = false;

        if (this.support?.status === 'needs_teammate' || this.support?.status === 'resolved' || !this.ratingEligible()) {
            return;
        }

        this.ratingIdleTimer = window.setTimeout(() => {
            this.ratingIdleTimer = null;

            if (this.busy) {
                return;
            }

            if (this.open) {
                this.offerRating();
            } else {
                this.ratingDue = true;
            }
        }, RATING_IDLE_MS);
    }

    private stopRatingIdle(): void {
        if (this.ratingIdleTimer !== null) {
            window.clearTimeout(this.ratingIdleTimer);
            this.ratingIdleTimer = null;
        }
    }

    private ratingSkipped(): boolean {
        try {
            return this.conversation !== null && sessionStorage.getItem(this.storageKey(`${RATING_SKIPPED_PREFIX}${String(this.conversation.id)}`)) === '1';
        } catch {
            return false;
        }
    }

    private markRatingSkipped(): void {
        try {
            if (this.conversation !== null) {
                sessionStorage.setItem(this.storageKey(`${RATING_SKIPPED_PREFIX}${String(this.conversation.id)}`), '1');
            }
        } catch {
            /* private mode: the card may come back on the next trigger */
        }
    }

    /* "Did I handle that correctly?" */

    /**
     * Asked once per completed task (a reply that made a change, or an
     * approved review list). A yes is recorded and thanked; a no is recorded,
     * sent to the team, and followed by one more question: do they want
     * someone to follow up. Any failure just removes the card: the question
     * must never get in the way of the work.
     */
    private offerFeedback(messageId: number | null): void {
        const conversationId = this.conversation?.id ?? null;

        if (!this.askFeedback || conversationId === null) {
            return;
        }

        this.dropFeedbackCard();

        const card = h('div', { class: 'card feedback-card' });
        const turn = h('div', { class: 'turn assistant feedback' }, card);
        this.feedbackCard = turn;

        const ask = (helpful: boolean) => {
            card.querySelectorAll('button').forEach((button) => (button.disabled = true));

            void this.api
                .feedback(conversationId, messageId, helpful)
                .then((result) => {
                    if (!result || result.ok === false) {
                        this.dropFeedbackCard();

                        return;
                    }

                    if (helpful) {
                        this.showFeedbackClosing(card, COPY.feedbackThanks, true);

                        return;
                    }

                    this.askFollowUp(card, typeof result.id === 'number' ? result.id : null);
                })
                .catch(() => this.dropFeedbackCard());
        };

        card.append(
            h('div', { class: 'question' }, COPY.feedbackQuestion),
            h(
                'div',
                { class: 'row-actions' },
                h('button', { class: 'btn secondary sm', type: 'button', onclick: () => ask(true) }, COPY.yes),
                h('button', { class: 'btn secondary sm', type: 'button', onclick: () => ask(false) }, COPY.no),
            ),
        );

        this.list.append(turn);
        this.scrollToEnd();
    }

    private askFollowUp(card: HTMLElement, feedbackId: number | null): void {
        if (feedbackId === null) {
            this.showFeedbackClosing(card, COPY.feedbackNoted, false);

            return;
        }

        const answer = (wantsFollowUp: boolean) => {
            card.querySelectorAll('button').forEach((button) => (button.disabled = true));

            void this.api
                .feedbackFollowUp(feedbackId, wantsFollowUp)
                .then(() => this.showFeedbackClosing(card, wantsFollowUp ? COPY.feedbackWillContact : COPY.feedbackNoted, false))
                .catch(() => this.showFeedbackClosing(card, COPY.feedbackNoted, false));
        };

        card.replaceChildren(
            h('div', { class: 'hint' }, COPY.feedbackSorry),
            h('div', { class: 'question' }, COPY.feedbackFollowUp),
            h(
                'div',
                { class: 'row-actions' },
                h('button', { class: 'btn primary sm', type: 'button', onclick: () => answer(true) }, COPY.followUpYes),
                h('button', { class: 'btn secondary sm', type: 'button', onclick: () => answer(false) }, COPY.followUpNo),
            ),
        );
        this.scrollToEnd();
    }

    private showFeedbackClosing(card: HTMLElement, text: string, fade: boolean): void {
        card.replaceChildren(h('div', { class: 'hint' }, text));
        card.classList.add('answered');

        if (fade) {
            window.setTimeout(() => {
                if (this.feedbackCard?.contains(card)) {
                    this.dropFeedbackCard();
                }
            }, FEEDBACK_THANKS_MS);
        }
    }

    private dropFeedbackCard(): void {
        this.feedbackCard?.remove();
        this.feedbackCard = null;
    }

    private async onFilePicked(): Promise<void> {
        const file = this.fileInput.files?.[0];
        this.fileInput.value = '';

        if (!file || this.busy) {
            return;
        }

        this.setBusy(true, COPY.uploading);

        try {
            const result = await this.api.upload(file, this.activeSetupApp());

            if (result.ok === false || result.error) {
                throw new ApiError(200, result.error || 'That file did not go through.');
            }

            const upload = result.upload ?? null;

            if (upload && stillReading(upload)) {
                // The composer stays locked while SSO reads the file; the chip is the progress.
                this.setBusy(true, COPY.uploading, false);
                const ready = await this.waitForFile(upload.id, file.name);

                if (!ready) {
                    this.setBusy(false);

                    return;
                }
            }

            this.setBusy(false);

            // An SSO with our team behind it takes the file with the next message.
            if (this.support !== null && upload?.id) {
                this.pendingFiles = [...this.pendingFiles, { id: upload.id, name: file.name, size: file.size }];
                this.renderPendingFiles();
                this.input.focus();

                return;
            }

            // The model reads a file by its number; the name alone leaves it guessing.
            const label = upload?.id ? `${COPY.fileAdded} (file ${upload.id})` : COPY.fileAdded;
            await this.send(`${label}: ${file.name}`);
        } catch (error) {
            this.setBusy(false);
            this.push({ id: `e-${Date.now()}`, role: 'assistant', content: this.errorText(error), tone: 'error', at: new Date().toISOString() });
        }
    }

    /**
     * Shows the file as a chip reading "Reading file..." and asks SSO for its
     * status until it is read. A file that could not be read keeps the chip
     * with the reason and sends nothing; a read file's chip goes, because the
     * "I added a file" message takes its place.
     */
    private async waitForFile(uploadId: number, name: string): Promise<boolean> {
        const status = h('span', { class: 'status' }, UPLOAD_COPY.reading);
        const mark = h('span', { class: 'dots', 'aria-hidden': 'true' }, h('span'), h('span'), h('span'));
        const chip = h('div', { class: 'chip file reading', role: 'status' }, mark, h('div', { class: 'text' }, h('div', {}, name)), status);
        const row = h('div', { class: 'turn user file-turn' }, h('div', { class: 'chips' }, chip));

        this.list.append(row);
        this.scrollToEnd();

        const outcome = await waitUntilRead(() => this.api.uploadStatus(uploadId));

        if (outcome.status === 'ready') {
            row.remove();

            return true;
        }

        chip.classList.remove('reading');
        chip.classList.add('failed');
        chip.removeAttribute('role');
        mark.replaceWith(h('span', { class: 'mark' }, svg(icons.alert, 16)));
        status.remove();
        chip.querySelector('.text')?.append(h('div', { class: 'meta', role: 'alert' }, outcome.error));
        this.scrollToEnd();

        return false;
    }

    /**
     * While the launchers are showing (widget enabled, drawer closed) the page's
     * scroll container (marked by BarAvoidance; the body only when the body
     * scrolls) gets bottom padding so its own buttons can scroll above the
     * launcher. The rule is !important because app shells set the container's
     * padding inline (safe-area insets); that value is carried in the variable.
     * The drawer hides the launcher, so an open drawer needs none; and when the
     * launcher has been lifted over a pinned bar the bar already keeps it off
     * the content, so the padding is dropped too ("lifted"). With the app's own
     * button there is no launcher, so nothing is set.
     */
    private syncDock(): void {
        const docked = this.booted && !this.open && this.opener.current === null;
        const html = document.documentElement;

        if (docked) {
            html.setAttribute(DOCK_ATTRIBUTE, this.lifted ? 'lifted' : 'docked');
            ensureDockStyle();
        } else {
            html.removeAttribute(DOCK_ATTRIBUTE);
        }
    }

    /* Helpers */

    private push(message: Message): void {
        this.messages.push(message);

        if (this.messages.length === 1) {
            this.list.querySelector('[data-id="intro"]')?.remove();
        }

        this.list.append(this.renderTurn(message));

        if (this.closedCard) {
            this.list.append(this.closedCard);
        }

        if (!this.typingEl.hidden) {
            this.list.append(this.typingEl);
        }

        this.renderSuggestions();
        this.scrollToEnd();
    }

    private setBusy(busy: boolean, label: string = COPY.working, showWaiting: boolean = true): void {
        this.busy = busy;
        this.sendButton.disabled = busy;
        this.attachButton.disabled = busy;
        this.waitingRow?.remove();
        this.waitingRow = null;

        if (busy && showWaiting) {
            this.waitingRow = h('div', { class: 'turn assistant' }, h('div', { class: 'waiting', role: 'status' }, h('span', { class: 'dots' }, h('span'), h('span'), h('span')), h('span', { class: 'waiting-label' }, label)));
            this.list.append(this.waitingRow);
            this.scrollToEnd();
        }

        this.panel.querySelectorAll('button').forEach((button) => (button.disabled = busy));
    }

    private setWaitingLabel(label: string): void {
        const target = this.waitingRow?.querySelector('.waiting-label');

        if (target) {
            target.textContent = label;
        }
    }

    private appendNotice(text: string): void {
        this.list.append(h('div', { class: 'notice' }, text));
        this.scrollToEnd();
    }

    private errorText(error: unknown): string {
        if (error instanceof ApiError) {
            return error.message;
        }

        return 'That did not go through. Try again.';
    }

    private scrollToEnd(): void {
        window.requestAnimationFrame(() => {
            this.list.scrollTop = this.list.scrollHeight;
        });
    }

    private syncTheme(): void {
        const apply = (): void => {
            const html = document.documentElement;
            const dark = html.classList.contains('dark') || html.dataset.theme === 'dark';
            const light = html.classList.contains('light') || html.dataset.theme === 'light';
            this.host.dataset.theme = dark ? 'dark' : light ? 'light' : '';

            if (!this.host.dataset.theme) {
                delete this.host.dataset.theme;
            }
        };

        apply();
        new MutationObserver(apply).observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'data-theme'] });
    }
}

declare global {
    interface Window {
        UnifiedAssistant?: {
            open(): void;
            close(): void;
            ask(text: string): void;
            setSetupApp(slug: string | null): void;
            dismissIntro(): void;
            registerTable(id: string, registration: TableRegistration): () => void;
            unregisterTable(id: string): void;
            registerDataGrid(id: string, grid: DataGridLike, options?: DataGridOptions): () => void;
        };
    }
}

function readSettings(): SettingsWithContext | null {
    const script = (document.currentScript as HTMLScriptElement | null) ?? document.querySelector<HTMLScriptElement>('script[data-unified-assistant]');
    const raw = script?.dataset.unifiedAssistant;

    if (!raw) {
        return null;
    }

    try {
        return JSON.parse(raw) as SettingsWithContext;
    } catch {
        return null;
    }
}

(function main(): void {
    if (window.UnifiedAssistant) {
        return;
    }

    const settings = readSettings();

    if (!settings) {
        return;
    }

    const widget = new AssistantWidget(settings);

    window.UnifiedAssistant = {
        open: () => widget.openDrawer(),
        close: () => widget.closeDrawer(),
        ask: (text: string) => widget.ask(text),
        setSetupApp: (slug: string | null) => widget.setSetupApp(slug),
        dismissIntro: () => widget.dismissIntro(),
        registerTable,
        unregisterTable,
        registerDataGrid: (id: string, grid: DataGridLike, options?: DataGridOptions) => registerTable(id, dataGridRegistration(grid, options)),
    };
    window.dispatchEvent(new CustomEvent(READY_EVENT));

    const start = (): void => void widget.boot();

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }
})();
