# Unified Assistant: the drawer

Moved verbatim from this repo's `CLAUDE.md` on 2026-11-30. Covers: The opening of the Unified Assistant section (what the package gives every app) and the drawer widget itself: bundle origin, launcher layout, pinned-bar avoidance, handoff, threads, first-run callout, walkthrough, host-page event, feedback survey, rating, review rows, unanswered messages, background file reads. Parts 2 and 3 of the same section are in `assistant-our-team.md` and `assistant-proxy-and-tools.md`.

Read when your task touches: `resources/assistant/**`, `dist/assistant.js`, `<x-unified-assistant />`, `AssistantWidgetController`, `routes/assistant.php`, launcher, `data-unified-assistant-opener`, drawer, callout, walkthrough, tour, rating, "Did I handle that correctly?", uploads in the drawer.

---

## Unified Assistant (part 1 of 3) (was CLAUDE.md "What this package provides")

- **Unified Assistant** — the one platform-wide assistant: it *does tasks* for agency admins, answers
  how-do-I questions for everyone from the wiki, and hands a conversation to our team (**Talk to our
  team**). Intercom was removed from every app on 2026-11-19 (James: "rely solely on this new assistant
  for both chat and assistant"); nothing in the widget references it. The model runs in SSO; this package gives every app three
  things (`routes/assistant.php`, `src/Assistant/*`, config `sso.assistant`):
  1. **The drawer.** `<x-unified-assistant />` renders
     `<script src="/assistant/widget.js?v=…" defer data-unified-assistant='{…proxy paths, csrf}'>` when
     `sso.assistant.enabled` and a user is signed in; nothing otherwise. Since DEV-423 it also draws the training banner in front of the script tag in a training account (also when the Assistant is off); see `training-accounts.md`. Inertia/React apps put it in the
     root `app.blade.php`; Blade apps in the main layout; Filament panels via a `panels::body.end` render
     hook. Optional `setup-app="crew-scheduling"`
     prop makes every turn carry `setup_app`. The bundle is `dist/assistant.js` (vanilla TypeScript,
     shadow DOM, one runtime dependency (pusher-js, bundled, for our team's live replies), committed; rebuild with `npm ci && npm run build`, `npm run typecheck`
     first). **SSO is the bundle's origin.** An app's `GET /assistant/widget.js`
     (`AssistantWidgetController`) fetches `{SSO_BASE_URL}/assistant/widget.js`, keeps body + ETag in the
     app cache for `sso.assistant.bundle_cache_seconds` (3600) and serves it with
     `Cache-Control: public, max-age=3600` + ETag/304; when SSO is unreachable or answers non-200 it serves
     the committed `dist/assistant.js` instead (cached 60 s so a down SSO is not asked on every load). SSO
     sets `'bundle_source' => 'local'` (and `proxy => false` implies it) and serves its own dist. So
     **widget fixes ship by deploying SSO; apps pick them up within an hour; the committed dist is only the
     fallback and SSO's copy.** The tag's URL carries `?v=<12-char hash>` from `AssistantBundle::version()`
     (md5 of the committed dist in local mode; the cached SSO bundle's ETag in SSO mode, else the dist hash
     until the first widget request warms the cache), so a changed bundle is a new URL and browsers refetch. The widget boots from
     `GET /assistant/bootstrap`: a **204** (no `sso_id`, no selected company) or `{enabled: false}` (SSO
     says this person is not a member of the agency, or the Assistant is off) leaves the page untouched. `window.UnifiedAssistant = {open, close, ask(text),
     setSetupApp(slug)}` for an "Ask the assistant" button.
     **Launcher layout + page padding (2026-11-19):** the closed-state launcher is a round 44px icon-only
     button (sparkles, `aria-label` and `title` "Assistant", hover tooltip with the word; neutral gray-900,
     brand accent on hover) fixed in the bottom-right corner at right 20px / bottom 20px; under 640px it is
     40px at right 16px / bottom 16px. (Until 2026-11-19 it sat at bottom 92px / 80px, stacked above the
     Intercom bubble.) While the launcher is showing (bootstrap enabled, drawer closed) the widget sets
     `html[data-unified-assistant="docked"]` and injects one `<style id="unified-assistant-dock">` giving
     **the element that scrolls the page** 90px of extra bottom padding (70px under 640px) so a page's own
     bottom-right buttons can scroll above the launcher; the attribute is removed while the drawer is open
     (it hides the launcher) and never set when the widget does not boot. `BarAvoidance` marks that element with
     `data-unified-assistant-scroller` on every measure: the body when html and body scroll, otherwise the
     outermost `overflow-y: auto|scroll` ancestor under the launcher, then a scrolling `<main>`, then
     the body. The rule is `calc(var(--ua-scroller-padding) + 90px) !important`, the variable holding the
     element's own computed padding (app shells set safe-area insets inline), and a swapped `<main>`
     (wire:navigate, Inertia) is re-marked on the next measure. It was body padding until 2026-11-01: every
     Unified app shell is a fixed-height `overflow-hidden` body with its own scrolling `<main>`, so the
     padding shrank the shell instead and cut every list page off above the fold (CloudPCR, James).
     **Pinned-bar avoidance** (`avoid.ts`, `BarAvoidance`): the page padding only helps content that
     scrolls, so a bar pinned to the bottom of the viewport (fixed or sticky form action bars, Filament /
     Livewire footers, modal footers) would still sit under the launcher. While the launcher is showing
     the widget measures at start, on `resize` (150 ms), after scrolling (150 ms, capture, so inner
     scrollers count) and on body mutations (`MutationObserver`, childList + class/style/hidden, 250 ms,
     ignoring our own host). `measure()` probes `document.elementsFromPoint()` in a strip under the
     launcher's corner (x = right edge minus inset, inset + size/2, inset + size, i.e. 20 / 42 / 64, or
     16 / 36 / 56 under 640px; y every 40px from the bottom up to 160px) and, for every element that is
     not ours and not html/body, walks up to the nearest `position: fixed|sticky` ancestor and takes the
     outermost element on that path whose box reaches the bottom 200px and is no taller than 40% of the
     viewport; the smallest `rect.top` among them is the bar top. Found: the launcher lifts so its bottom
     edge sits 12px above the bar (`--ua-lift` on the host element = viewport height - bar top + 12 - the
     launcher's inset; `bottom: calc(20px + var(--ua-lift))`, 16px under 640px; the first-run callout
     inherits the same variable), and the html attribute becomes `data-unified-assistant="lifted"`, which
     carries no page padding (the bar already keeps the launcher off the content). Not found: lift 0 and
     the attribute back to `docked`. The drawer deactivates measuring; closing re-measures. A lift that
     would exceed 40% of the viewport height (a full-screen scrim, a right-hand slide-over) is a layer, not
     a bar: the default stays and nothing is logged. Verified headless at 1280 and 390 (2026-11-19):
     launcher at 20/20 (16/16 at 390), dock padding 90px / 70px, and against a 64px fixed bar the
     launcher's bottom edge sits 12px above it.
     **In-flow bottom navigation (DEV-748):** a phone shell can also end in a `<nav>` that is not pinned at
     all, just the last flex row of a body that does not scroll (CAD's React shell, `position: relative`).
     The pinned walk never sees it, so the launcher sat on the bar's last item (More). `shellNavTop()`
     counts a `nav` / `role="navigation"` when the body does not scroll, no ancestor scrolls, the row reaches
     the viewport bottom, and it is the topmost page element under the launcher's corner (a window over it
     cancels it). The launcher lifts 12px above it as for a pinned bar, but the attribute stays `docked`:
     the page ends where the row starts, so its last buttons still need the padding to scroll clear.
     The larger of the two lifts wins, so a tall sheet opened above the row does not drop the launcher
     back onto it. A plain `div` or `footer` row is not counted; mark up a bottom bar as a `nav`.
     **An app's own button instead of the launcher (DEV-746, 2026-12-25; CAD first, James: the floating
     button covered working space).** `src/opener.ts` (`AppOpener`). When the page holds an element with
     `data-unified-assistant-opener`, that element opens the Assistant and there is no floating launcher, no
     page padding (`html[data-unified-assistant]` and `data-unified-assistant-scroller` are not set) and no
     bar avoidance (`--ua-lift` unset, nothing measured). A page with no such element is exactly as described
     above.
     ```html
     <button type="button" hidden data-unified-assistant-opener>
         Assistant
         <span hidden data-unified-assistant-badge></span>
     </button>
     ```
     - **The app** ships it `hidden`, names it "Assistant" (`aria-label` on an icon) and styles it, including
       `aria-expanded="true"` and `data-unread`. One per page: the first in the document counts. No click
       handler, and nothing for React to pass for the attributes below (React leaves alone what it never set).
       To keep the bar from moving when the button appears, reserve its space on a wrapper.
     - **The widget** removes `hidden` once bootstrap says the Assistant is on for the person (never for
       `enabled: false`, a 204, or a widget that did not load), and sets `aria-haspopup="dialog"`,
       `aria-controls` (the `<unified-assistant>` host, which gets that id; an id inside the shadow root cannot
       be referenced) and `aria-expanded`. A click opens the drawer, the next one closes it; closing puts focus
       back on the button. The drawer lies over the right 420px of the page (all of it on a phone), so a button
       under it can only be pressed again with the keyboard; keep the button left of that if a second click matters.
     - **Count:** the text the launcher's badge would show (unread replies, "9+", or the first-run "1") goes
       in `data-unread` and in the child marked `data-unified-assistant-badge`, whose `hidden` the widget
       toggles; without such a child the widget appends its own small blue one. The badge is `aria-hidden`, so
       the button's name stays "Assistant". No count while the drawer is open.
     - **Callouts** (first-run and our team's) sit 14px under the button with the arrow at its middle, kept
       16px inside the screen (full width under 640px); above it when the button is in the lower half of the
       screen. They follow resize, scroll and page changes, and wait while the button has no box or is out of view.
     - **Late and replaced buttons:** a `MutationObserver` on the document finds one drawn after the widget
       started and the new one after an Inertia page change (drawer state, count and callout carry over).
       When the last one leaves the page the floating launcher comes back, so a screen without the app's bar
       needs its own opener if the launcher is unwanted there. An opener inside a hidden parent still counts.
     - It needs the widget from this version on: an older bundle leaves the button hidden and draws the
       launcher, so the app and SSO may ship in either order.
     Tests: `widget-opener.test.ts`, `widget-opener-late.test.ts` (also the page without one),
     `widget-opener-disabled.test.ts`.
     **Handoff:** when the Assistant cannot finish, its reply carries `handoff: {question}`. With our team
     behind the Assistant (`support.enabled`) the card offers **Talk to our team** (below). Without it the
     card reads "I can't do that one, but our team can help.", quotes the question, and offers a **Copy**
     button (copies the question) and an "Email support@unified-solutions.io" mailto link with the question
     as the body. There is no Help / Ask Help path any more.
     **Threads + suggestions (2026-10-30):** bootstrap answers `{enabled, conversation: {id, title,
     started_at, messages}, conversations: [{id, title, last_activity_at, message_count}], suggestions:
     [{label, prompt}], review, notice}`; `GET /assistant/bootstrap?conversation=ID` reopens a previous
     thread and `DELETE /assistant/conversation` ends the current one and answers the same shape with a
     new empty thread. Every turn carries `conversation_id` (the open thread). A toolbar under the header
     holds two labeled buttons, **Conversations** (`.tool.history`, `aria-expanded`) and **New conversation**
     (`.tool.new-conversation`, the DELETE call, no confirm); the clock icon in the header is gone (UNI-2086,
     below). Conversations opens an in-drawer panel: the previous threads (title, "Today" / "Yesterday" /
     "Oct 28", message count; the current thread is left out, grouped by status since UNI-2086) or "No
     previous conversations yet." Picking one loads it and shows a thin "Earlier conversation: <title>" bar
     under the toolbar while it is open (it said "Reopened:" until 2026-11-29, which was wrong: opening one
     only shows it). On an empty
     thread the `suggestions` render as wrap-around pill buttons under the intro bubble, titled "Things I
     can do"; a pill sends its `prompt` as the user's message. **Ideas** in the footer row (hidden when
     SSO sends no suggestions, reads "Hide ideas" while on) toggles the pills at
     any time; after a reply they stay hidden unless toggled. Verified headless at 1280 and 390 against a
     mocked proxy.
     **First-run callout (2026-10-30):** bootstrap may carry `intro: {show, title, body, cta, badge}`. With
     `show === true` and the drawer closed, the launcher gets a brand badge ("1", or `badge`) at once and,
     1.5 s later, a 300px speech-bubble callout (`.callout`, arrow at the launcher, title + 13px body +
     primary **Try it** + an X with `aria-label` "Dismiss") slides in above the launcher column (fade/slide
     gated by `prefers-reduced-motion`; under 640px it spans the width minus 16px margins each side). It
     follows the pinned-bar lift because `--ua-lift` is now set on the HOST (`avoid.ts`), not the launcher,
     so launcher and callout inherit it together. The button reads SSO's `intro.cta` (SSO sends "Click
     here"; "Try it" is only the fallback when none is sent). **The callout comes back on every login until
     the admin actually does something** (James, 2026-10-30): the widget never calls `intro/dismiss`. SSO
     keeps `intro.show` true until it records the admin's first real turn, and the widget only hides per
     tab: the X, or the first message sent in this tab, runs `dismissIntro()` (callout + badge go,
     `sessionStorage['unified-assistant:<viewer>:intro-dismissed']` keeps them away for the tab). **Every
     sessionStorage key (`intro-dismissed`, `open`, `tour:<conversation id>`, `draft:<conversation id>`) is scoped to the bootstrap's
     `viewer`** (SSO's opaque hash of the user id + their latest login, 2026-10-30): a new login or another
     user in the same tab starts clean, boot prunes keys left by other viewers, and an SSO that sends no
     `viewer` falls back to the unscoped names. Opening the drawer
     hides the callout (the drawer covers that corner) and closing it before any message brings the callout
     back at once; the badge stays on the launcher until the first message. `intro.show === false` shows
     nothing, and only the boot bootstrap is read for it (a reopened thread or a new conversation never
     re-shows it). `window.UnifiedAssistant.dismissIntro()` is the session-hide helper. The proxy route
     `POST /assistant/intro/dismiss` and the component's `intro_dismiss` setting still exist (nothing in
     the widget sends it). Verified headless at 1280 and 390 against a mocked proxy.
     **What our team wrote, over the launcher (2026-12-08, James: "when we resolve an issue we need to show
     a notification on the user's assistant ... with an excerpt until they open the assistant and see it.
     Same with all replies from our team"):** bootstrap, `GET /assistant/updates` and `POST /assistant/seen`
     answers may carry `unseen: {count, items: [{conversation_id, message_id, kind: reply|solved|update,
     from, excerpt, at}]}`, newest first. SSO builds it (`AssistantUnseen` in SSO): every message from our
     team (a teammate, Halligan's automated update, or the "Our team marked this resolved." line SSO writes
     when the CRM resolves a thread) in the person's own conversations past each conversation's read
     receipt, last 14 days, never the Assistant's own replies, notes, attachment names or anything in the
     CRM staff Assistant. The excerpt is SSO's: plain text, about 140 characters, cut on a word, links
     reduced to their text, redacted like the CRM copy. In `src/unseen.ts` (`renderUnseenCallout`,
     `UNSEEN_COPY`): the launcher badge shows the count at once ("9+" past nine) and, 1.5 s later, the
     same `.callout` slot shows `.team-callout`: sender name + tag ("Unified", or "AI agent" for an
     update), the excerpt, "and N more" when there are others, and one button, **View reply** for a reply
     or **View** for a resolved line or update. It has `role="region"` + `aria-live="polite"`, an X
     ("Dismiss") that hides it for this page view only (nothing stored; the badge stays; something newer
     brings it back), and while anything from our team is unseen the first-run callout waits (its badge
     too). View opens the drawer on that conversation (a bootstrap with `?conversation=` when it is not
     the current one); the existing read receipt (`SeenTracker` + `POST /assistant/seen`, now also
     watching resolved lines) is what clears it, so it clears in every tab and app on their next poll.
     Opening the drawer on another conversation does not clear it: the context bar then shows
     `.context-line.unseen-elsewhere` ("New reply from {from}" / "{from} marked a conversation resolved")
     which opens it. Under impersonation SSO marks nothing seen, so the widget only hides what was opened
     in this page view (`readHere`). **Poll:** while the page is visible the widget asks
     `/assistant/updates` every 60 s (skipped when the live team poll already ran in the last 30 s, paused
     while hidden, doubling to 10 min on errors). An SSO that sends no `unseen` gets no poll and the older
     badges ("1" for the intro, the team-reply badge) exactly as before. Tests:
     `widget-unseen-callout.test.ts`, `widget-unseen-older-sso.test.ts`, `widget-unseen-impersonating.test.ts`.
     **Walkthrough (2026-10-30):** with `intro.show`, bootstrap may also carry `tour: {steps: [{text,
     suggestions: [{label, prompt}]}], closing} | null` (SSO curates 3 steps, 2 pills each, per app). Only
     the callout button starts it (never the launcher, never on its own; `tour: null` means the button just
     opens the drawer as before). Each step is a local assistant-style bubble (`.turn.assistant.tour`, same
     bubble, secondary text, a small sparkles "Walkthrough" label above, never persisted) with the step's
     pills under it (`.tour-pills`); the regular "Things I can do" pills and the Ideas link are hidden while
     the tour is active. A tour pill, a typed message, or anything else that reaches `send()` is a normal
     turn. **Pacing (2026-10-30):** a pill click removes the step's pills at once (one click per step) and
     never advances by itself; `advanceTour(turn)` runs after the reply renders and moves on only when the
     exchange is finished: a `question` step (`steps[].kind`, SSO sends `question` for steps 1 and 3,
     `action` for step 2; missing = question) needs `turn_state === "complete"` (SSO's verdict on the
     turn: `awaiting_user` when the reply asks something, a tool stopped to confirm, or a review list is
     open; missing = complete) and no open review; an `action` step needs a reply with at least one action
     chip or an approved review (approving a card counts), whatever `turn_state` says. Otherwise the step
     waits, the admin's typed answers flow as normal turns, and the next reply is checked again. The next
     step is appended 600 ms after the reply (`TOUR_ADVANCE_DELAY_MS`); after the last step the `closing`
     bubble is appended and the tour ends (Ideas works again). Progress lives in `sessionStorage['unified-assistant:<viewer>:tour:<conversation
     id>']` as `{step, tour}` (the steps too, because the bootstrap stops carrying `tour` once
     `intro.show` is false) so a page change inside the app resumes at the same step; it is cleared when the
     tour ends and by **New conversation** (`clearStoredTour()` before the new thread is applied). Verified
     headless at 1280 and 390 against a mocked proxy: step 1 + 2 pills + no regular pills, pill and typed
     message each advance, reload resumes at the same step, closing bubble then Ideas reveals the pills, New
     conversation clears it, `tour: null` and the launcher never start it.
     **Host-page event:** after a turn whose response carries actions, and after a successful undo, the
     widget dispatches `window.dispatchEvent(new CustomEvent('unified-assistant:action', {detail:
     {actions, undone?: id}}))` (`undone` is the action id that was just reversed) so pages refetch what
     changed (Crew's Scheduling page listens for it). An action whose `summary` is empty is not an
     action: no chip, not announced.
     **"Did I handle that correctly?" (2026-11-08, James: a simple survey for a while, not forever):** when
     SSO's bootstrap carries `feedback: {ask: true}` (SSO's `ASSISTANT_FEEDBACK_ENABLED`, default on) and the
     component sends the `feedback` / `feedback_follow_up` settings, every completed task (a `complete` turn
     whose reply made a change, i.e. real action chips or an applied review; approving a review card counts)
     is followed by a small `.card.feedback-card` with Yes / No. Yes → `POST /assistant/feedback {conversation_id,
     message_id?, helpful: true}`, "Thanks for letting me know." and the card goes after 4 s. No → the same
     POST with `helpful: false` (SSO snapshots the conversation and queues the review email to the staff
     address), then "Sorry about that. Our team will look at this conversation." and one more question,
     "Would you like someone from our team to follow up with you?" with Yes, please / No thanks →
     `POST /assistant/feedback/{id}/follow-up {follow_up}` → "Thanks. We'll be in touch." / "Thanks for
     letting us know.". One card at a time: the next message or the next task replaces an unanswered one;
     a reopened thread or new conversation shows none; any failure removes the card silently, the question
     must never block the work. An older SSO (no `feedback` in bootstrap) or an older component (no
     settings) never shows it. SSO keeps the score and the review list at `/admin/assistant-feedback`.
     **Rating at the end of a conversation (2026-11-17, Jay: "thumbs up / down, and on a thumbs down offer a
     call"; final shape from Jay and James: 1 to 5 faces; contract `RATING-CALLBACK-CONTRACT.md`).** One rating
     per conversation, given at its end, for threads the Assistant handled and threads our team handled; a later
     rating overwrites. Bootstrap (and clear, escalate, callback, updates) carry `rating: {enabled, score, note,
     rated_at, phone}` (`phone` = the person's number on file, formatted, to prefill the call form). `rating.ts`
     renders the closing card (`.card.rating-card`, a light inline card at the bottom of the thread, never a
     modal): "Thanks for talking with us. If you can, rate this conversation and leave a note." (the sentence
     named the scale, "from 1 to 5", until 2026-11-21; James: the numbers belong under the faces), five emoji
     faces as a radio group, each with its number 1 to 5 under it (`.face-number`, `aria-hidden`; arrow keys move
     and pick, `aria-label` "1 of 5, very poor" … "5 of 5, great"),
     an optional note, **Send** and **Skip**. 4 or 5 → "Thanks, glad it helped." for 3 s, then "You rated this n
     of 5."; 3 or less → "Sorry about that. Want someone from our team to call you?" **Yes, call me** / **No
     thanks** (only with `support.enabled` and the `callback` route; otherwise "Thanks for telling us. Our team
     will read this conversation."). The call form: Phone number (prefilled, checked as a US number in the widget
     and again by SSO, whose 422 field error is shown under the field), Best time chips Now / This morning / This
     afternoon / Tomorrow morning, **Request a call** / **Cancel**. `POST {callback} {conversation_id, phone,
     best_time, note}` answers the bootstrap shape (now `needs_teammate`, with "Call requested: (814) 555-0100,
     this afternoon") plus `callback.message`, shown as a local line "Our team will call you at … Replies also
     show up here.". **When:** eligible = route + `rating.enabled` + unrated + an assistant or staff reply with a
     numeric id + not `needs_teammate` + not `support.working` + not skipped for that thread in this tab
     (`rating-skipped:<id>`). While SSO says the Assistant is still working on a reply in the background (DEV-566),
     the card never shows and the 2 minute timer does not run; the poll that sees `working` turn false (with the
     answer, or SSO gave up) starts the 2 minutes from then (DEV-570, James: "make both wait for the real
     answer"; the phone app does the same, Unified-Mobile DEV-571). Shown
     when the status turns `resolved` (after "Our team marked this resolved."), on a bootstrap of a resolved
     thread, on reopening an earlier thread, 2 minutes after a reply with no typing (Assistant-only; while the
     drawer is closed it waits for the next open), when the drawer is closed, and when New conversation is
     pressed (the card shows first; Skip, No thanks or a 4-5 then starts the new thread, a second press goes
     straight on). A new message drops an unanswered card; a handover drops it. Routes: proxy `POST
     /assistant/rating {conversation_id, score 1..5, note?}` and `POST /assistant/callback {conversation_id, phone,
     best_time, note?}` (component settings `rating`, `callback`); an older component sends neither and never
     shows the card. Tests: `resources/assistant/tests/widget-rating.test.ts`,
     `widget-rating-older-component.test.ts`, `widget-rating-working.test.ts`, `AssistantProxyTest`.
     **Review rows that need a choice** (2026-11-14): a row with `choice: {candidates: [{code, label, detail}]}`
     (a medication name that matched several codes, or none) renders the candidates as a radio group
     (`choice.ts`; arrow keys move focus, Enter / Space / click picks, because each pick is sent at once) plus
     "Leave it out". A pick posts `review/{plan}/choose` `{plan_hash, index, code|null}` (null = remove) and
     re-renders from the answer like a removal; busy and errors stay on that row. Approve stays disabled with
     "{n} still need a choice" while any row has a `choice`. Widget unit tests: `npm test` (vitest + happy-dom,
     `resources/assistant/tests`).
     **A message that got no answer (2026-11-14, Jordan: "not reachable, unable to resend, refresh clears
     it"):** `retry.ts`. A failed `POST /assistant/messages` (network error, 5xx / 502 / 504 from the proxy,
     or a 200 that carries only `error`, such as "not available right now") keeps the admin's text back in
     the composer and shows an error bubble (`.turn.failed`, drawer only, never in the saved thread) with
     **Try again** (removes the unanswered bubble and re-sends the same text) and **Dismiss** (text stays in
     the composer to edit). The composer is saved per thread as `draft:<conversation id>` on every keystroke
     and restored when a thread is applied, so a refresh loses nothing; it is cleared only once that text
     got an answer. A **409** (SSO's `SetupSessionBusy`: another request is still on this thread) shows the
     message with "Checking again…" and re-reads the thread through `GET /assistant/bootstrap?conversation=ID`
     every 5 s for up to 60 s; when the thread's last message is an assistant message the drawer does not
     have, the thread is applied (notice gone, the admin's text still in the composer); after 60 s the bubble
     offers Try again / Dismiss. A turn in flight moves its waiting line from "Working on it" to "Still
     working… this one is taking a little longer" at 8 s and "Almost there" at 20 s (`activity[]` only
     arrives with the final answer today).
     **A file is read in the background (2026-11-16: SSO used to read it inside the upload request, and two
     uploads died at 31.8 s and 33.5 s under Octane's 30 s limit, answering 500 = "not reachable").** SSO now
     answers the upload at once with `upload: {id, status: 'reading'}`; `upload.ts` shows the file as a chip
     (`.chip.file.reading`, "Reading file…", composer locked as for a turn) and polls `GET {uploads}/{id}` (the
     status URL is derived from the `uploads` setting, so no component change) every 2 s for 30 s, then every
     5 s, giving up at 5 minutes with "That file took too long to read. Try a smaller file." A network blip or
     5xx is asked again; a 404 ends it ("That file is no longer here. Add it again."). `ready` removes the chip
     and sends the same "I added a file (file N): name" message as before; `failed` turns the chip red with
     SSO's `error` and sends nothing. An upload answer without `status: 'reading'` (an older SSO that read the
     file in the request) sends the message at once, as before. Tests: `resources/assistant/tests/upload.test.ts`,
     `widget-upload.test.ts`.
     **Tables on the page (DEV-410, 2026-12-16):** the Assistant can filter, search, sort, group, total
     and show, hide, move or pin the columns of a grid the person is looking at. `src/tables.ts` keeps the
     registry on `window.__unifiedAssistantTables` (a `Map`, so a page that registers before the bundle
     loads, or across an Inertia page change, is still found) and `window.UnifiedAssistant` gains
     `registerTable(id, {title, columns, status?, getState, setState, apply, element?})` (answers an
     unregister function that only removes that same registration), `unregisterTable(id)` and
     `registerDataGrid(id, dxDataGridInstance, {title?, exclude?})`, which wraps a DevExtreme grid through
     `src/tables-devextreme.ts` (public grid API only: `columnOption`, `option('filterValue' |
     'summary.totalItems' | 'searchPanel.text')`, `state()`, `clearFilter`, `searchByText`, `clearSorting`,
     `clearGrouping`, `beginUpdate`/`endUpdate`; the bundle does not depend on DevExtreme). The widget fires
     `unified-assistant:ready` once `window.UnifiedAssistant` exists. A registration with `element` counts only
     while that element is connected. **What is sent:** every turn's `page.tables` holds, per table (at most
     5), its id, title and columns (at most 60: dataField, caption, dataType, visible, allowSorting /
     allowFiltering / allowGrouping, sortOrder / sortIndex, groupIndex, visibleIndex, fixed / fixedPosition)
     plus `filtered`, `filtered_fields`, `searching` and `totals` (field + summary type). **Never a row, a
     cell value, the filter's values or the search text.** A table that throws or describes no columns is
     left out; no table means no `page.tables` key at all. **What comes back:** a turn may carry
     `table_commands: [{id, table, summary, commands: [{name, args}]}]`, `name` one of DevExtreme's
     predefined commands (`filterValue` {expression, combine: 'and'|null}, `clearFilter`, `searching`
     {text}, `sorting` {dataField, sortOrder asc|desc|none}, `clearSorting`, `grouping` {dataField,
     groupIndex, -1 ungroups}, `clearGrouping`, `summary` {totalItems: [{column, summaryType}]},
     `clearSummary`, `columnsVisibility`, `columnsReorder`, `columnsPinning`). For each, the widget saves
     the table's `getState()`, calls `apply(commands)` and shows the summary as a chip (`.chip.table-change`)
     with **Undo**, which calls `setState(saved)` in the browser without asking SSO and turns the chip to
     "Undone". If `apply` throws, the saved state is put back and the drawer says "I could not change that
     table. It is back the way it was."; a table no longer on the page gets "That table is not on this page
     any more, so nothing changed." (and, on Undo, "... so there is nothing to undo."). Each change and each
     undo fires `unified-assistant:action` with `{actions: [], table: {id, change, summary, undone}}`.
     Table chips live only in this page view (SSO does not store them), and a table change counts as a
     finished task for the feedback card. Tests: `resources/assistant/tests/widget-tables.test.ts`,
     `tables-devextreme.test.ts`.
     **Wiring a React page (Reporting first):**
     ```tsx
     useEffect(() => {
         const grid = gridRef.current?.instance();
         let off: (() => void) | undefined;
         const register = () => { off = window.UnifiedAssistant?.registerDataGrid?.('runs', grid, { title: 'Runs this week' }); };
         if (grid) {
             if (window.UnifiedAssistant) register(); else window.addEventListener('unified-assistant:ready', register, { once: true });
         }
         return () => { window.removeEventListener('unified-assistant:ready', register); off?.(); };
     }, []);
     ```
     Give each grid a stable id per page and the title shown above it. Columns that hold controlled React
     props (`sortOrder`, `groupIndex`, `visible`, `filterValue` passed as props on every render) will be put
     back by React on the next render: leave those uncontrolled on a registered grid.

