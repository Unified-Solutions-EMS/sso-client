# Unified Assistant: our team, updates, visitors

Moved verbatim from this repo's `CLAUDE.md` on 2026-11-30. Covers: Talk to our team, every agency member's reach, live replies (Reverb/Pusher), message sound, links, read receipts, unseen badge, one problem per conversation (UNI-2086), automated updates from Halligan, and website visitors. Continues `assistant-drawer.md`; continued in `assistant-proxy-and-tools.md`.

Read when your task touches: Talk to our team, escalate, support, `SUPPORT-CONTRACT.md`, `REALTIME-CONTRACT.md`, `HALLIGAN-CONTRACT.md`, `VISITOR-CONTRACT.md`, read receipts, conversations list, closed conversations, automated updates, "Yes, it's fixed", `ASSISTANT_VISITOR_MODE`, Public_Website guests.

---

## Unified Assistant (part 2 of 3) (was CLAUDE.md "What this package provides")

     **Our team behind the Assistant (2026-11-16, contract `SUPPORT-CONTRACT.md`; SSO side
     `feature/assistant-support-handoff`, CRM inbox in the `crm` repo).** Bootstrap and turn answers carry
     `support: {enabled, status: assistant | needs_teammate | resolved, last_message_id}` (absent from an older
     SSO). With `support.enabled` the handoff card reads "I can't finish this one, but our team can." with
     **Talk to our team** (`POST {escalate} {conversation_id, question}`; the answer is the bootstrap shape with
     the "Handed to our team" line, applied in place); with it off (or absent) the card offers Copy and the
     support email address (see **Handoff** above). While `status === 'needs_teammate'` the widget polls
     `GET {updates}?conversation=ID&after=<newest numeric message id it has>` every 5 s while the drawer is open
     and the page is showing, every 20 s otherwise (`visibilitychange` and open/close reschedule it), appends
     the staff / assistant / system messages it does not have (by id), badges the launcher for a staff reply
     while the drawer is closed, and stops once the status is `resolved` or `assistant`. A thread change
     (`applyBootstrap`: New conversation, reopening one, escalate) starts it over; a turn that hands the
     conversation over polls at once to fetch the line. Messages: `role: 'staff'` renders on the left with the
     author's initials, name and a small "Unified" tag in a brand-bordered bubble; `role: 'system'` is a
     centered muted line; `attachments [{id?, name, mime?, size?, url?}]` render as chips (name + size), a link
     opening in a new tab only for an `http(s)` `url`. **Files go with the next message:** with an SSO that
     sends `support`, an added file (read as before, or only carried while our team has the thread) becomes a
     chip above the composer (`.pending-files`, X to take it off) and the next message posts `attachments:
     [ids]` (a message with only files sends "I added a file: name"); an older SSO keeps the old "I added a
     file (file N): name" message. The component and SSO's own settings send `escalate` and `updates`; a
     component without them gets the paths derived from `messages`. Tests:
     `resources/assistant/tests/widget-support.test.ts`, `widget-support-off.test.ts`.
     **Talk to our team at any time (2026-11-16, James: "chat messages must be able to reach the team").**
     With `support.enabled` and the thread not already with our team, the Conversations panel carries a
     **Talk to our team** button at its top (`.team-entry .talk-to-team`; under the panel's own New
     conversation button until UNI-2086 moved that to the toolbar) and the "Things I can do"
     pills always end with a **Talk to our team** pill (`.pill.team`, shown even when SSO sends no other
     suggestions, so Ideas shows too). Choosing either escalates nothing: it appends one local assistant bubble
     "Tell me what you need and I will pass it to our team." (never persisted) and puts the composer in team
     mode, a removable "To our team" chip above the input (`.team-mode`). The next message goes to
     `POST {escalate} {conversation_id, question: text, message: text, attachments: [ids]}` instead of a turn;
     SSO stores it as the administrator's message, hands over (`asked_for_person`), syncs once and answers the
     bootstrap shape with "Our team has your message. Replies show up here.", which is applied in place and
     polling starts as for any handover. A failed send keeps the text, the chip and Try again (which escalates
     again). While the thread is `needs_teammate` the button is replaced by the line "Our team has this
     conversation" and the pill is left out; a poll or turn that changes the status updates both. **Older
     components:** the widget is served by SSO to every app, but the proxy that forwards `message` is this
     package, so the component sends `escalate_message: true`; without it (an app not yet on this version) the
     widget escalates with `question` only and then sends the text as an ordinary turn, which SSO keeps for our
     team, so nothing typed is lost. Tests: `widget-team.test.ts`, `widget-team-older-component.test.ts`.
     **Every member of the agency (2026-11-16, James: "we want to replace Intercom").** SSO now answers
     `enabled: true` for any signed-in member of the company, not only administrators, and the bootstrap
     carries `reach: full | apps | none` (SSO's `AssistantReach`; absent from an older SSO = `full`). For
     `reach: none` (no admin role anywhere: crews, dispatchers, billers) SSO only answers how-do-I questions
     and passes everything else to our team, and the widget follows it: subtitle "Ask how something works, or
     talk to our team." ("Ask how something works in your apps." when `support.enabled` is
     off), an intro bubble that never says "tell me what to do", placeholder "Ask a question", and the file
     button (`.composer` paperclip) hidden until the thread is `needs_teammate` (files are then for our team;
     the same rule hides it for `reach: apps`, whose uploads SSO refuses). A suggestion with `kind: 'team'`
     (SSO sends "Talk to our team" with an empty prompt as the third member pill) renders as the team pill in
     its place and the widget does not append a second one; an older widget drops it for the empty prompt and
     appends its own, so either way there is one. The first-run callout text is SSO's (`intro.title` "Need a
     hand? Ask here." for members); the widget has no per-reach callout copy. Tests: `widget-reach.test.ts`.
     **Our team's replies live (2026-11-16, contract `REALTIME-CONTRACT.md`; SSO side `feature/assistant-realtime`,
     broadcasting in the `crm` repo).** `support.realtime` (bootstrap, turn, escalate, and the `support` block SSO
     now adds to the updates answer) is `{host, port, scheme, key, channel, auth_url, token, name}` or null. While
     the thread is `needs_teammate` and a block is present, `realtime.ts` (`SupportSocket`, pusher-js 8.6.0 pinned,
     bundled) connects to the CRM's Reverb cluster (`wsHost`/`wsPort`/`wssPort`, `forceTLS` for https,
     `enabledTransports: ['ws','wss']`, stats off) and subscribes to `private-{channel}`, authorized by
     `POST auth_url` with `X-Support-Token` (sent through `channelAuthorization.headersProvider`, so the fresher
     token from each answer is used on any later re-subscribe; tokens last an hour). `message.created`: staff and
     system lines render (customer and assistant lines are already on screen); the id is `sso_message_id` when the
     CRM has it, else `crm-{id}`, the message keeps `crm_message_id` and is marked `live`, which keeps it out of
     the poll's `after`; a poll that brings the same line (same id, or a staff message with the same
     `crm_message_id`, which SSO now includes) takes SSO's id instead of adding a second bubble.
     `conversation.updated`: a new `assignee_name` adds the local line "{name} from our team has your
     conversation", a `support_status` change applies like a polled one (resolved also adds "Our team marked this
     resolved." and leaves the channel). `client-typing` from staff shows "{name} is typing" below the last message
     (6 s, or until their message lands); typing in the composer sends `client-typing {who: customer, name}` at
     most every 3 s while connected. Polling never stops: connected and subscribed it runs every 60 s (one poll at
     once on each (re)connect to catch anything missed), and on a drop or a refused subscription it is back to
     5 s / 20 s. A refused channel is not retried until SSO names another one. A new conversation, a resolved one,
     or one back with the Assistant disconnects. No socket for threads the Assistant has (keeps the cluster's
     connection count to people actually waiting on our team). Bundle 78.6 KB -> 145.4 KB minified (22 KB -> 42 KB
     gzip). Tests: `resources/assistant/tests/widget-realtime.test.ts` (fake pusher via `vi.mock`).
     The realtime cluster must list every app host in its Reverb `allowed_origins`: the drawer connects from
     each app's own host, and an empty list admits only the CRM's (`pusher:error 4009 Origin not allowed`, so
     the drawer quietly polls and typing never shows; that was the CRM production cluster until 2026-11-17).
     **Message sound (2026-11-17).** `sound.ts` (`MessageSound`) plays `resources/assistant/sounds/message.wav`
     (original synthesized E5 then A5 two-tone, generator `scripts/make-message-sound.py`; the same bytes ship in
     the CRM and Unified-Mobile, so regenerate all three or none), bundled as a data URL
     (`--loader:.wav=dataurl`), when a staff message arrives that the widget did not already have: a new
     `message.created` staff line or a new staff message from `/assistant/updates`. Never for history, an
     opened thread, the person's own lines, Assistant replies or status lines. Silent (no Audio element) until
     the first `pointerdown`/`keydown`/`touchstart` on the page, at most once per 2 s (so the socket copy and
     the poll copy chime once), volume 0.6, a refused `play()` is swallowed. The **Sounds** switch
     (`.sound-switch`, `role="switch"`) sits in the Conversations panel header; localStorage
     `unified-assistant.sounds` = `off` mutes (default on). Tests: `sound.test.ts`, `widget-sound.test.ts`
     (they replace `HTMLMediaElement.prototype.play` with a plain function, not a spy: a spy handles the
     returned promise and would hide an unhandled rejection).
     **Links (2026-11-17, James saw "Open in Analytics: https://unifiedreporting.unified-apps.com/dashboard?analyst=95"
     as plain text).** An assistant message (bootstrap / updates `messages[]`) and a turn answer may carry
     `links: [{label, url}]` (SSO fills it from a tool result's `open_url` / `open_label` and keeps the address out
     of the reply; absent from an older SSO). They render as `.links` > `a.link-chip` under the message (external
     icon + label, `target="_blank"`, `rel="noopener"`, http(s) only, anything else dropped), and a turn that is
     only links still renders. In the Assistant's own text (`paragraphs(text, {links: true})`, assistant and
     staff roles; the person's own messages stay plain) `[label](https://...)` becomes a link with the label
     and a bare `http(s)://` address becomes a link whose text is the host plus path, no scheme, no query, a path
     over 32 characters cut with an ellipsis ("unifiedreporting.unified-apps.com/dashboard"), with the sentence's
     closing punctuation and an unmatched `)` left outside; never the raw address spelled out. Anchors are built
     as elements with `textContent`, never `innerHTML`. Tests: `links.test.ts`, `widget-links.test.ts`.
     **Links in our team's replies (2026-11-29, James: a pasted link must be clickable, and a help article a
     teammate attaches shows as a button with its label).** Staff text renders with `paragraphs(text, {links:
     true})` too (only the person's own messages stay plain). Wire contract (CRM, SSO, widget and Unified-Mobile
     change together): a staff message may carry `links`, at most 5 items `{label (1..120), url (https only, max
     2000), kind?: 'article'}` (the only kind today); the CRM sends it in the staff-messages POST body, SSO keeps
     it in `result.links` and sends it on the staff row (absent when none), and the CRM's `message.created`
     carries it next to `text` (`liveToMessage` copies it for staff lines). A `kind: 'article'` link renders as
     `a.link-chip.article` (book icon, the label, `aria-label` "Open the guide: {label}", new tab,
     `rel="noopener"`); any other kind is the ordinary chip. A reply heard live without links (an older CRM)
     takes them from the poll's copy (`refreshLinks`). Tests: `widget-staff-links.test.ts`,
     `widget-realtime.test.ts`.
     **Other people in a merged conversation, "like a group chat" (2026-12-04, James: "if the merge goes to
     chat, then it needs to be able to message both recipients in the chat at the same time"; branches
     `feature/assistant-group-replies` in sso-client, SSO and the CRM).** When our team merges conversations
     of two or more people at the same agency in the CRM inbox, each person keeps their own conversation and
     the CRM relays what the others write into it. SSO sends those rows as `role: 'participant'` with
     `author` (the writer's name), `content`, `at` and no `crm_message_id`; the drawer renders them on the
     left like a teammate's reply but with a neutral bubble, the writer's initials and name and **no tag**
     (`renderParticipantTurn`, `.turn.participant`; they are neither our team nor the Assistant), and badges
     and chimes for one like for a teammate's reply. The CRM's socket sends them as `author_type: 'system'`
     with `kind: 'participant'` and `author_name`; `liveToMessage` turns that into the same participant
     message (id = SSO's id, which the CRM already has, so the poll's copy is recognized). The one-off
     line "{Name} from your agency is also in this conversation." ("{Name} and {Name} ... are also ...") is an
     ordinary `system` row from SSO; `support.participants [{name}]` lists who else is in it (unused by the
     drawer today). An older bundle draws a participant row as an unstyled bubble with no name, and a live one
     as a centered line, so SSO must serve this bundle before the CRM starts relaying. Tests:
     `widget-participant.test.ts`.
     **Read receipts for our team (2026-11-17, James: "can we show whether or not a message was seen by the
     user"; SSO, CRM and Unified Mobile on `feature/seen-receipts`).** `seen.ts` (`SeenTracker`) watches every
     staff turn with an `IntersectionObserver` rooted on the message list (a reply counts once half of it, or
     half the list's height, is showing). When one is on screen while the drawer is open, the page is showing
     and the Conversations menu is not over the thread, it posts `POST {seen} {conversation_id, last_message_id}`
     with the newest such reply's id, 1 s after the last one came into view (`SEEN_DEBOUNCE_MS`), and only when
     that id is newer than anything already reported (SSO's `support.seen.message_id` seeds it on every thread
     change). Ids are read from `data-id` when the check runs, so a reply heard live (`crm-{id}`) counts once a
     poll gives it SSO's id. A failed post lets the same reply be reported again. Opening the drawer, the page
     becoming visible and closing the menu re-check. No observer (old browsers): a rendered reply counts as
     on screen. The person never sees a receipt; our team sees "Seen" / "Delivered" in the CRM. Proxy
     `POST /assistant/seen` (throttle 60/min, forwards `conversation_id` + `last_message_id` with the stamped
     identity; SSO ignores receipts while impersonating) and component setting `seen`; an older component sends
     neither and the widget sends no receipts. Tests: `seen.test.ts`, `widget-seen.test.ts`, `AssistantProxyTest`.
     **Badge for an unopened reply (2026-11-20; SSO #312 added `support.unseen_from_team`).** SSO's bootstrap,
     turn and updates `support` block carries `unseen_from_team: true` when a staff message is newer than the
     person's seen pointer (a conversation our team started from the CRM, or a reply they have not opened). With
     the drawer closed the launcher badges on load and on an updates poll that reports it; opening the drawer
     clears the badge for this page (`threadOpened`), and because SSO keeps reporting the flag until the receipt
     lands (forever, from an app whose component sends none), a later poll badges again only for a new staff
     reply (`badgeFor`). Tests: `widget-badge-unseen.test.ts`, `widget-badge-unseen-poll.test.ts`,
     `widget-badge-unseen-open.test.ts`.
     **Since 2026-12-08 SSO also sends `unseen`** (every unread message from our team across the person's
     conversations, with an excerpt) and, when it does, the launcher badge is that count and the callout
     over the launcher shows the newest one; the single "1" badge above is what an SSO without `unseen`
     still gets. A resolve from the CRM now writes a system row "Our team marked this resolved." (or
     "{name} from our team marked this resolved." when the CRM sends `staff.name`) in SSO, with
     `kind: resolved`; the widget drops its own local copy of that line when SSO's row arrives, and the read
     receipt counts the row. Detail: `assistant-drawer.md`, "What our team wrote, over the launcher".
     **One problem per conversation (2026-11-29, UNI-2086; SSO, CRM and
     Unified-Mobile change together under UNI-2086/2088/2089).** People kept one conversation for many
     unrelated problems because nothing in the drawer showed that separate conversations exist, so our team
     could not resolve one and have it stay resolved. Widget only; the proxy and the component are unchanged,
     so no app needs a package bump, and every new key may be absent (an older SSO renders as before).
     - **Visible controls.** The toolbar above (Conversations + New conversation, readable at 390px and
       1280px). When a listed conversation other than the open one has `unseen_from_team`, the Conversations
       button carries a dot (`.dot`, `aria-label` "Conversations, New reply from our team") and, with the
       drawer closed, the launcher badges (`badgeOtherConversations()`, the existing badge).
     - **Grouped list.** `ConversationSummary.status` / `unseen_from_team`: groups **Open**
       (`needs_teammate`), **Earlier** (`assistant`), **Resolved** (`resolved`), each a `section` labelled by
       its `h3`, empty groups left out; row tags "With our team", "New reply", "Resolved". A summary without
       `status` goes under Earlier untagged, and when Earlier is the only group its heading is hidden, so an
       older SSO's list looks as it did.
     - **Closed conversations.** `support.status === 'resolved' && support.closed === true` adds, at the very
       end of the thread (after the rating card and "Our team marked this resolved."), "This conversation is
       resolved." with **Start a new conversation** (the New conversation flow, rating first) and **This isn't
       fixed yet** (`POST escalate {conversation_id, question: null}`, no `message`; the bootstrap-shaped
       answer is applied in place), and the line "A new message starts a new conversation." above the
       composer (`.composer-note`). `closed` absent or false changes nothing. `closed` is never guessed
       from a status: the CRM's live `conversation.updated` and an automated update's answer carry only the
       status, so when either turns the open conversation `resolved` the widget reads `GET updates` once
       (`learnClosed()`) and takes its `support` block, which carries `closed`; a poll's own `support` block
       is merged whole. An updates answer without `support` (an older SSO) leaves it not closed.
     - **A turn stored in another conversation.** A turn answer whose `conversation_id` differs from the one
       sent (rule 1: the open one was closed) re-reads `bootstrap?conversation=<id>` and shows it (it holds
       the message and the reply), then the feedback card, action event and rating timer as for any reply;
       if it cannot be read, the reply shows in place. Escalate answers already switch conversations through
       `applyBootstrap`.
     - **"Started from".** `conversation.continued_from {id, title}` shows "Started from: {title}" in the bar
       as a button that opens that conversation.
     - **While our team has it.** `needs_teammate` puts "Our team has this conversation. For anything else,
       start a new conversation." above the composer; the link is the New conversation flow without the
       rating card.
     - **The offer.** A turn answer with `offer: {kind: 'new_conversation', message}` shows `reply` with
       **Start a new conversation** (DELETE conversation, apply it, then send `offer.message` there with the
       files the held message carried plus any still waiting) and **Keep it here** (`POST escalate
       {conversation_id, question: null}`); one press disables both. Typing anything else sends a normal turn
       and removes the buttons. No feedback or rating card for an offer turn; any other `kind` is a plain reply.
     - **Rating answers** may carry `support` (a 4 or 5 marks an Assistant-only conversation resolved, not
       closed); it is taken and runs `supportChanged()`.
     The panel's own New conversation button was dropped (the toolbar has it; `widget-team.test.ts` updated
     for that). Verified headless at 390x844 and 1280x800, light and dark, against a mocked proxy (toolbar,
     grouped list, closed conversation, the with-our-team line, the offer). Tests:
     `widget-conversations.test.ts`, `widget-closed-live.test.ts` (the extra updates read also shows in
     `widget-automated.test.ts`).
     **Automated updates from our team (2026-11-20, UNI-1672, contract `HALLIGAN-CONTRACT.md`; CRM sends, SSO
     relays, Unified Mobile mirrors).** When a fix ships, the CRM posts one message into the person's
     conversation. On the wire it stays a teammate message (`role: 'staff'`, `author` = the sender's name, which
     the CRM chooses; the widget never hardcodes it) with two optional keys: `kind: 'automated'` and `confirm:
     {state: pending | fixed | not_fixed, answered_at}`. `renderStaffTurn` gives it `.turn.staff.automated`
     (teal tokens `--ua-auto-*` in both token blocks of `styles.ts`, never the teammate blue), the first letter of
     the name as the avatar, and the tag "AI agent" in place of "Unified" (`COPY.automatedTag`; "Automated
     update" until 2026-11-21, when James decided Halligan is named plainly as an AI agent: the one exception to
     the never-"AI" wording rule, and only for Halligan). Under the text
     (`renderConfirm`, state read from the message, so a reload shows the recorded answer): while `pending`,
     **Yes, it's fixed** (filled) and **Not yet** (outlined); after `fixed`, "You said: Yes, it's fixed. Thanks
     for letting us know."; after `not_fixed`, "You said: Not yet. A person from our team will follow up with you
     here."; any other state, or no `confirm`, nothing. A tap disables both buttons and posts the EXISTING
     feedback route, `POST {feedback} {conversation_id, message_id, helpful}` (`helpful: true` = fixed), so no
     app needs a package bump; SSO answers `{ok, confirm, status, rating}` (no `id`), the widget stores
     `confirm` on the message, takes `rating` and `status`, and runs `supportChanged()`: `resolved` brings the
     existing rating card, `needs_teammate` puts the thread back with our team (no rating). Any failure
     re-enables the buttons under "That did not go through. Try again.". A component without the `feedback`
     setting shows "Reply here to tell us if it is working." and no buttons. An update heard on the socket
     before SSO has given it an id (`crm-{id}`) is polled once before the answer is sent. **Compatibility
     rules:** `kind` missing, null or unknown = an ordinary teammate message ("Unified" tag, no question); the
     message is never dropped. `liveToMessage` copies `kind` and `confirm`; `confirmLive` now merges both from
     the polled row into a message first heard live (it used to swap the id only, so anything the socket copy
     lacked was lost); the socket's `message.updated` `{message: {id (CRM's), confirm}}` updates the matching
     turn by `crm_message_id` (an answer given on another device or from the link in the email), and one
     without `confirm` (a delivery status) is ignored. An answer is final: a recorded one never goes back to
     pending (`mergeConfirm`). **Rating:** while the newest message in the thread is an update still waiting
     for its answer, the rating card is held back (the rating comes after "Yes, it's fixed"); once the person
     writes anything after it the usual rules apply. The update never triggers "Did I handle that correctly?".
     Tests: `widget-automated.test.ts`, `widget-automated-older-component.test.ts`, `AssistantProxyTest`
     (the feedback proxy passes SSO's answer through unchanged).
     **Website visitors (2026-11-19, James: "get it installed on the public website; those users will not be
     logged in"; contract `VISITOR-CONTRACT.md`, SSO / Public_Website / CRM on `feature/visitor-assistant`).**
     `sso.assistant.visitor` (env `ASSISTANT_VISITOR_MODE`, default false; only Public_Website turns it on).
     With it on, `<x-unified-assistant />` also renders for a guest and adds `"visitor": true` to the settings,
     and the proxy stamps a guest as `{visitor_id, app_slug, impersonating: false}` (no `sso_user_id` /
     `sso_company_id`). `visitor_id` is a UUID v4 from the cookie `unified_visitor` (`AssistantVisitor::COOKIE`),
     encrypted by the web group's EncryptCookies; missing or not a UUID → a new one is minted and queued for one
     year (HttpOnly, SameSite=Lax). Never read from the body. The proxy group's `auth` is swapped for
     `AuthenticateAssistant`: a signed-in user passes as before (same identity, same 204 without a selected
     company); a guest passes only in visitor mode, at most 60 requests a minute per IP (429 after); with
     visitor mode off a guest goes through Laravel's own `auth` exactly as before. Uploads work for visitors
     with the same 20 MB limit. The widget switches when the settings say `visitor` or SSO's bootstrap says
     `reach: 'visitor'`: title "Unified Assistant", subtitle "Ask about our products, pricing, or a test
     drive.", intro bubble "Hi. Ask me about our products, pricing, or a test drive, or talk to our team.",
     placeholder "Ask a question", file button shown, no review cards, no Undo on action chips (the chip and
     its summary still show), no `setup_app` on turns or uploads; Conversations, suggestions, Talk to our
     team, rating, realtime and SSO's `intro` callout work as for members. SSO should send its "Talk to
     someone on your team" pill as `kind: 'team'` so the widget does not add a second team pill. Tool calls:
     SSO sends `visitor_id` instead of `sso_user_id` / `sso_company_id`; see Visitor actors under item 3.
     Verified headless at 1280 and 390 against a mocked proxy. Tests: `AssistantVisitorTest`,
     `widget-visitor.test.ts`, `widget-visitor-reach.test.ts`.
