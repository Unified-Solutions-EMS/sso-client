# Unified Assistant: proxy and tools

Moved verbatim from this repo's `CLAUDE.md` on 2026-11-30. Covers: The same-origin `/assistant/*` proxy, the tool contract apps implement for SSO (`AssistantToolProvider`, `AssistantTool`, results, hidden tools, actor preparation, visitor actors), the wording rules, tests, and the per-app install sweep.

Read when your task touches: `src/Assistant/**`, `AssistantToolProvider`, `AssistantTool`, `AssistantToolResult`, `HiddenAssistantTool`, `VisitorAssistantTool`, `AssistantActorResolver`, `/api/internal/assistant/tools*`, `/assistant/*` proxy routes, writing a tool, assistant wording, `tests/Feature/Assistant/*`.

---

## Unified Assistant (part 3 of 3) (was CLAUDE.md "What this package provides")

  2. **The same-origin proxy** `/assistant/{bootstrap, messages, escalate, updates, seen, uploads, uploads/{id}, actions/{id}/undo,
     review/{plan}/{approve|remove|choose|set-aside}, intro/dismiss, feedback, feedback/{id}/follow-up, DELETE conversation}` under `sso.assistant.middleware`
     (`['web','auth']`, with `auth` swapped for `AuthenticateAssistant`, which lets website visitors through
     in visitor mode), registered only when `assistant.enabled && assistant.proxy`. The package appends
     `KeepSessionWritesOfOtherRequests` to those routes: the proxy only reads the session, but Laravel
     saves the whole session as it was when the request began, so a proxy request that overlapped a
     page action (or landed between an action and the page it redirects to) wiped that action's flash
     message and any other session write (Check Sheets alpha, 2026-12-08). A proxy request that changed nothing
     in the session therefore does not write it at all (`SkipsOneSessionWrite` drops that one save); on
     the database driver it still moves `last_activity` forward, so sign-in lifetime is unchanged. Reading
     the session again before the save was tried first and was not enough: the two requests end within
     milliseconds of each other. A session write made by other middleware during a proxy request is
     dropped with it. Do not take it off, and do not write to the session in a proxy action. It forwards to
     `SSO_BASE_URL/api/internal/assistant/{conversation, turn, escalate, updates, seen, uploads, uploads/{id}, actions/…, review/…, intro/dismiss, feedback, feedback/{id}/follow-up}` with
     `Http::withToken(config('app.core_api_key'))` and stamps `sso_user_id` (auth user's `sso_id`),
     `sso_company_id` (`session('selected_company_id')` → `companies.sso_company_id`), `app_slug`
     (`sso.app_slug`) and `impersonating` (`session()->has('impersonator_id')`). **Identity never comes
     from the request body**; anything the body says about those keys is dropped. Bootstrap forwards the
     optional `conversation` query parameter (integer, 422 otherwise) and a turn passes `conversation_id`
     through; both are thread selectors, not identity. A turn may also carry `page.tables` (DEV-410): the
     tables the page registered, columns and view flags only. The proxy validates it as untrusted page input
     (`AssistantProxyController::pageTableRules()`: at most 5 tables, 60 columns, 60 filtered fields and 20
     totals each; ids, titles, captions and dataFields capped at 64 / 120 / 128 / 128 characters, dataFields
     limited to field-path characters, dataType / sortOrder / fixedPosition / summaryType from fixed lists)
     and forwards only those keys (anything else the browser adds, such as rows, values or a filter
     expression, is dropped). Over the limits is a 422. An older widget sends no tables and an older proxy
     drops them, so SSO simply does not offer `change_table`. A turn also passes `attachments` (up to 10 integer file
     ids); `POST escalate` forwards `conversation_id`, `question` (≤2000), `message` (≤20000) and
     `attachments` (up to 10 file ids), `GET updates` forwards
     `conversation` (required) and `after`, nothing else from the browser. An upload forwards `setup_app` and the page as the
     flat multipart fields `page[url]` / `page[title]` (nested arrays become `page[]` in Laravel's multipart
     encoder), and the widget sends them with every file, so SSO files the upload under the app whose setup
     page is open rather than the agency's first app (Val's 2026-11-01 roster test: files landed on the
     Analytics session while the turns ran for CloudPCR, so the model was told no file existed). The widget's
     follow-up message carries the file number from the upload reply ("I added a file (file 17): name.csv")
     so the model never guesses it. SSO's status and JSON
     pass straight back; an unreachable SSO is a 502 with a customer-facing line. SSO itself sets
     `'proxy' => false` and serves the same paths in-process.
  3. **This app's tools for SSO.** `GET /api/internal/assistant/tools?sso_user_id&sso_company_id&impersonating[&include_hidden=1]`
     → `{app, tools: [{name, kind, definition}]}` and `POST /api/internal/assistant/tools/{name}`
     `{sso_user_id, sso_company_id, impersonating, undo_replay, args}` → the tool's result, both behind
     `ValidateCoreApiKey`. Implement `Contracts\AssistantToolProvider::tools(AssistantActor): list<AssistantTool>`
     and bind it (`$this->app->bind(AssistantToolProvider::class, \App\Assistant\CrewAssistantTools::class)`
     or `'tool_provider' => FQCN` in config). Nothing bound → `{app, tools: []}` (normal answer: SSO's own
     tools, how-do-I answers and Talk to our team still work everywhere).
     - **Actor preparation (package, before any provider call):** `AssistantActorResolver` finds the local
       company by `companies.sso_company_id` and the user by `users.sso_id` (the Metrics model/column
       config in `config/metrics.php`), checks membership (`$user->companies()` if the model has it, else
       the `company_user` pivot), signs the user in on the default guard (`Auth::setUser`), calls
       `loadRolesForCompany($company->id)`, sets `session('selected_company_id')`, then calls the
       provider's `prepare(AssistantActor)` if it implements `Assistant\PreparesAssistantActor` (for apps
       whose login establishes the tenant differently). Company or user missing locally → empty catalog /
       404 on execute; user present but **not a member** → 404 + `SecurityEvents::warning('assistant.tool_denied')`.
       `HasCompanyScope` therefore works inside tools exactly as it does for the signed-in UI.
     - **Visitor actors (public website):** `GET tools?visitor_id=` / `POST tools/{name} {visitor_id, args}`
       (`visitor_id` a UUID, `required_without:sso_user_id`; the sso ids become `required_without:visitor_id`)
       build `AssistantActor::visitor($id)`: `isVisitor()` true, `visitorId` set, `user`, `company`,
       `ssoUserId`, `ssoCompanyId` null, `impersonating` and `undoReplay` false. Nobody is signed in, no
       `selected_company_id` is set and the provider's `prepare()` is not called. Only tools implementing
       `Assistant\VisitorAssistantTool` (marker interface extending `AssistantTool`) are listed for a visitor;
       calling any other tool as a visitor answers `failed('Sign in to do that.')` without running it, so
       app tools that read `$actor->user` are safe. With `sso.assistant.visitor` off in the app, a visitor
       gets an empty catalog and a 404 on execute. A provider's `tools()` receives the visitor actor, so a
       provider in visitor mode must not assume `$actor->user` there.
     - **`AssistantTool`:** `name()` (snake_case, unique in the app), `definition()` (`{description,
       parameters}` JSON Schema, same shape as ai-core `Tool::definition()`; description written for the
       model: what it does, needs, returns; fixed lists as `enum`), `kind()` (`AssistantTool::READ|WRITE`),
       `execute(array $args, AssistantActor $actor): AssistantToolResult`. Authorize with
       `$actor->user->can('…')` as the UI does; not allowed →
       `AssistantToolResult::failed('You do not have permission to do that here.')`.
     - **Results:** `AssistantToolResult::ok($content, $summary = null, $undo = null)` (`content` is what the
       model sees, no secrets, PHI only when the job needs it; `summary` is the one customer-facing line on
       the action chip, "Assigned John Smith to C shift (Paramedic), Sat Nov 1"; `undo` is
       `['tool' => …, 'args' => […]]`, a single tool call that reverses the write, or null).
       `::confirm($question, $content = [])` when the change is one the app's UI treats as needing extra
       care (bulk, reaches every user, deletions): the model asks, then re-calls with `confirmed: true`, so
       **every write tool's schema accepts an optional boolean `confirmed`**. `::failed($message)` with a
       plain message, never exception text. Write tools act immediately otherwise. A tool that throws is
       answered as `failed('That did not go through. Try again in a minute.')` and logged without `args`.
     - **Hidden tools** (the one mechanism): implement `Assistant\HiddenAssistantTool` (a marker interface
       extending `AssistantTool`). Hidden tools are left out of the catalog unless `?include_hidden=1` and
       are always executable, which is how SSO replays a stored `undo` call. Use them for reverse
       operations the model should not pick itself (`unassign_by_assignment_id`).
     - **Undo replays are marked (DEV-672).** When a person presses **Undo**, SSO replays the stored
       `undo` call with `undo_replay: 1` in the body (next to `impersonating`, outside `args`); every
       other call carries `undo_replay: 0`. The package puts it on the actor as
       `$actor->undoReplay` / `$actor->isUndoReplay()`. Only SSO sets it, from its own stored action:
       the model's arguments never reach it (an `undo_replay` key inside `args` is just an argument),
       and the widget cannot send it (the proxy has no route that forwards it). Mixed versions: an older
       SSO sends nothing and an older package drops the key, so the actor reads `false`, which is the
       ordinary model behavior. Use it only where an undo stored before a change must still be read the
       way it was saved (CAD's `UnitLookup` reads a bare number as the internal unit number on a
       replay, because Undo chips issued before DEV-668 carry one); never to skip a permission check.
       A non-boolean value is a 422.
     - **Never log `args`** (may carry PHI). The wire format: ok → `{ok: true, content, summary, undo}`;
       confirm → `{ok: false, needs_confirmation: true, question, content}`; failed → `{ok: false, message}`;
       unknown tool / not a member → 404 `{ok: false, message}`; malformed body → 422.
  - **Wording (rendered UI, binding, DEV_GUIDELINES §2d):** the feature is **Assistant**; never "chat",
    "bot", "AI", "support" (the address support@unified-solutions.io is fine; the Halligan tag below is the one
    exception). There is no "Help" any more.
    Subtitle "Tell me what to do, or ask how something works." Handoff with our team behind the Assistant
    "I can't finish this one, but our team can." / **Talk to our team**; without it "I can't do that one,
    but our team can help." / **Copy** + "Email support@unified-solutions.io"; a teammate's reply carries a "Unified" tag; an automated update carries the sender's name and an
    "AI agent" tag, never "Unified", with the buttons **Yes, it's fixed** / **Not yet** (Halligan is labelled
    "AI agent" by James's decision of 2026-11-21; the never-"AI" rule still stands for the Assistant itself). The standing entry: **Talk to our team** (menu item
    and last pill), "Tell me what you need and I will pass it to our team.", chip "To our team", and "Our team
    has this conversation". Chips "Undo" / "Undone". No em dashes, US English, no developer words, no tenant-isolation
    narration. Tool `summary` and `failed()` text are rendered UI too.
  - **Tests:** `tests/Feature/Assistant/*` with `tests/Fixtures/FakeAssistantToolProvider.php` (catalog +
    execute auth/membership/hidden/confirm/failed/exception, proxy stamping from the session never the
    body, 204 cases, pass-through, 502, multipart upload, widget headers, component hidden when disabled /
    signed out). An app's own test: bind its provider, seed a member, hit both routes with the core key.
  - **Install sweep per app:** `composer update unified/sso-client --prefer-dist`; add
    `<x-unified-assistant />` (and remove any `<x-intercom-widget />`); confirm `SSO_APP_SLUG` and
    `CORE_APP_API_KEY`; nothing else. Tools are optional and come later per app.
