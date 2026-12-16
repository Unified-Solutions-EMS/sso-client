<?php

namespace Unified\SsoClient\Assistant\Http;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Unified\SsoClient\Assistant\AssistantVisitor;

/**
 * Same-origin face of the assistant for the widget. Every request is
 * forwarded to SSO's internal assistant API with CORE_APP_API_KEY and the
 * identity stamped from this app's session: the signed-in user's sso_id,
 * the selected company's sso_company_id, this app's slug and whether staff
 * are impersonating. Nothing identifying is ever read from the request body.
 * On the public website (sso.assistant.visitor) a guest is stamped as a
 * visitor instead: the anonymous id from the encrypted `unified_visitor`
 * cookie, minted on the first request.
 *
 * SSO itself turns these routes off (sso.assistant.proxy = false) and serves
 * the same paths in-process.
 */
class AssistantProxyController extends Controller
{
    /**
     * The current thread, or with ?conversation=ID a previous one reopened.
     */
    public function bootstrap(Request $request): JsonResponse|Response
    {
        $query = $request->validate([
            'conversation' => ['sometimes', 'nullable', 'integer'],
        ]);

        return $this->forward($request, 'get', '/conversation', array_filter($query, fn ($value): bool => $value !== null));
    }

    public function message(Request $request): JsonResponse|Response
    {
        $body = $request->validate([
            'message' => ['required', 'string', 'max:20000'],
            'page' => ['sometimes', 'array'],
            'page.url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'page.title' => ['sometimes', 'nullable', 'string', 'max:512'],
            ...self::pageTableRules(),
            'setup_app' => ['sometimes', 'nullable', 'string', 'max:64'],
            'conversation_id' => ['sometimes', 'nullable', 'integer'],
            'attachments' => ['sometimes', 'nullable', 'array', 'max:10'],
            'attachments.*' => ['integer'],
        ]);

        return $this->forward($request, 'post', '/turn', $body);
    }

    /**
     * The tables the page registered for the Assistant (DEV-410): columns and
     * whether the view is sorted, grouped, filtered or searched, never a row
     * or a cell value. Untrusted page input: only these keys are forwarded
     * (validate() keeps nothing else) and every list and string is capped.
     *
     * @return array<string, list<string>>
     */
    public static function pageTableRules(): array
    {
        $field = 'regex:/^[A-Za-z0-9_.$\[\]-]+$/';

        return [
            'page.tables' => ['sometimes', 'nullable', 'array', 'max:5'],
            'page.tables.*.id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.:-]+$/'],
            'page.tables.*.title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'page.tables.*.columns' => ['required', 'array', 'min:1', 'max:60'],
            'page.tables.*.columns.*.dataField' => ['required', 'string', 'max:128', $field],
            'page.tables.*.columns.*.caption' => ['sometimes', 'nullable', 'string', 'max:128'],
            'page.tables.*.columns.*.dataType' => ['sometimes', 'nullable', 'string', 'in:string,number,date,datetime,boolean,object'],
            'page.tables.*.columns.*.visible' => ['sometimes', 'boolean'],
            'page.tables.*.columns.*.allowSorting' => ['sometimes', 'boolean'],
            'page.tables.*.columns.*.allowFiltering' => ['sometimes', 'boolean'],
            'page.tables.*.columns.*.allowGrouping' => ['sometimes', 'boolean'],
            'page.tables.*.columns.*.sortOrder' => ['sometimes', 'nullable', 'in:asc,desc'],
            'page.tables.*.columns.*.sortIndex' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'],
            'page.tables.*.columns.*.groupIndex' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'],
            'page.tables.*.columns.*.visibleIndex' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'],
            'page.tables.*.columns.*.fixed' => ['sometimes', 'boolean'],
            'page.tables.*.columns.*.fixedPosition' => ['sometimes', 'nullable', 'in:left,right'],
            'page.tables.*.filtered' => ['sometimes', 'boolean'],
            'page.tables.*.filtered_fields' => ['sometimes', 'array', 'max:60'],
            'page.tables.*.filtered_fields.*' => ['string', 'max:128', $field],
            'page.tables.*.searching' => ['sometimes', 'boolean'],
            'page.tables.*.totals' => ['sometimes', 'array', 'max:20'],
            'page.tables.*.totals.*.dataField' => ['required', 'string', 'max:128', $field],
            'page.tables.*.totals.*.summaryType' => ['required', 'in:sum,min,max,avg,count'],
        ];
    }

    /**
     * "Talk to our team": SSO hands the conversation to a teammate and
     * answers the bootstrap shape. The thread id is a selector SSO checks
     * against the stamped identity. `message` (with its files) is what the
     * administrator typed after choosing Talk to our team; SSO stores it as
     * their message in the same handover.
     */
    public function escalate(Request $request): JsonResponse|Response
    {
        $body = $request->validate([
            'conversation_id' => ['sometimes', 'nullable', 'integer'],
            'question' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'message' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'attachments' => ['sometimes', 'nullable', 'array', 'max:10'],
            'attachments.*' => ['integer'],
        ]);

        return $this->forward($request, 'post', '/escalate', $body);
    }

    /**
     * Our team's replies newer than the last message the widget has, polled
     * while a teammate has the conversation.
     */
    public function updates(Request $request): JsonResponse|Response
    {
        $query = $request->validate([
            'conversation' => ['required', 'integer'],
            'after' => ['sometimes', 'nullable', 'integer'],
        ]);

        return $this->forward($request, 'get', '/updates', array_filter($query, fn ($value): bool => $value !== null));
    }

    /**
     * A read receipt: our team's replies up to this message were on the
     * person's screen. Only the thread and the message id go through; SSO
     * decides whether it moves the pointer (never while impersonating).
     */
    public function seen(Request $request): JsonResponse|Response
    {
        $body = $request->validate([
            'conversation_id' => ['required', 'integer', 'min:1'],
            'last_message_id' => ['required', 'integer', 'min:1'],
        ]);

        return $this->forward($request, 'post', '/seen', $body);
    }

    public function upload(Request $request): JsonResponse|Response
    {
        $body = $request->validate([
            'file' => ['required', 'file', 'max:20480'],
            'page' => ['sometimes', 'array'],
            'page.url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'page.title' => ['sometimes', 'nullable', 'string', 'max:512'],
            'setup_app' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);

        $file = $request->file('file');

        // Multipart fields are flat, so the page goes as page[url] / page[title].
        $fields = array_filter([
            'setup_app' => $body['setup_app'] ?? null,
            'page[url]' => $body['page']['url'] ?? null,
            'page[title]' => $body['page']['title'] ?? null,
        ], fn (mixed $v): bool => is_string($v) && $v !== '');

        return $this->forward(
            $request,
            'post',
            '/uploads',
            $fields,
            fn (PendingRequest $http): PendingRequest => $http->attach(
                'file',
                (string) file_get_contents($file->getRealPath()),
                $file->getClientOriginalName(),
            ),
        );
    }

    /**
     * SSO reads an added file in a queued job; the widget polls this until
     * the file is read.
     */
    public function uploadStatus(Request $request, int $upload): JsonResponse|Response
    {
        return $this->forward($request, 'get', "/uploads/{$upload}");
    }

    public function undo(Request $request, int $action): JsonResponse|Response
    {
        return $this->forward($request, 'post', "/actions/{$action}/undo");
    }

    public function approveReview(Request $request, string $plan): JsonResponse|Response
    {
        $body = $request->validate([
            'plan_hash' => ['required', 'string', 'max:128'],
            'confirmed_danger' => ['sometimes', 'array'],
            'confirmed_danger.*' => ['integer'],
        ]);

        return $this->forward($request, 'post', "/review/{$plan}/approve", $body);
    }

    public function removeFromReview(Request $request, string $plan): JsonResponse|Response
    {
        $body = $request->validate([
            'plan_hash' => ['required', 'string', 'max:128'],
            'index' => ['required', 'integer'],
        ]);

        return $this->forward($request, 'post', "/review/{$plan}/remove", $body);
    }

    /**
     * Picks the code for a review row that needs a choice. A null code leaves
     * the row out, the same as removing it.
     */
    public function chooseInReview(Request $request, string $plan): JsonResponse|Response
    {
        $body = $request->validate([
            'plan_hash' => ['required', 'string', 'max:128'],
            'index' => ['required', 'integer'],
            'code' => ['present', 'nullable', 'string', 'max:64'],
        ]);

        return $this->forward($request, 'post', "/review/{$plan}/choose", $body);
    }

    public function setAsideReview(Request $request, string $plan): JsonResponse|Response
    {
        return $this->forward($request, 'post', "/review/{$plan}/set-aside");
    }

    /**
     * Ends the current thread. SSO answers with the bootstrap shape (a new
     * empty conversation plus the thread list), passed straight back.
     */
    public function clearConversation(Request $request): JsonResponse|Response
    {
        return $this->forward($request, 'delete', '/conversation');
    }

    /**
     * The admin has seen the first-run callout (closed it or opened the
     * drawer); SSO stops sending intro.show for them.
     */
    public function dismissIntro(Request $request): JsonResponse|Response
    {
        return $this->forward($request, 'post', '/intro/dismiss');
    }

    /**
     * "Did I handle that correctly?" The thread and reply ids are selectors SSO
     * checks against the stamped identity, never identity themselves.
     */
    public function feedback(Request $request): JsonResponse|Response
    {
        $body = $request->validate([
            'conversation_id' => ['required', 'integer'],
            'message_id' => ['sometimes', 'nullable', 'integer'],
            'helpful' => ['required', 'boolean'],
        ]);

        return $this->forward($request, 'post', '/feedback', $body);
    }

    /**
     * The 1 to 5 rating at the end of a conversation, with an optional note.
     * The thread id is a selector SSO checks against the stamped identity.
     */
    public function rating(Request $request): JsonResponse|Response
    {
        $body = $request->validate([
            'conversation_id' => ['required', 'integer'],
            'score' => ['required', 'integer', 'min:1', 'max:5'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->forward($request, 'post', '/rating', $body);
    }

    /**
     * "Yes, call me" after a low rating: the number, the best time and the
     * note go to SSO, which checks the number is a US one and hands the
     * conversation to our team. Its 422 (with the field errors) comes back
     * as is.
     */
    public function callback(Request $request): JsonResponse|Response
    {
        $body = $request->validate([
            'conversation_id' => ['required', 'integer'],
            'phone' => ['required', 'string', 'max:32'],
            'best_time' => ['required', 'string', 'in:now,this_morning,this_afternoon,tomorrow_morning'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->forward($request, 'post', '/callback', $body);
    }

    public function feedbackFollowUp(Request $request, int $feedback): JsonResponse|Response
    {
        $body = $request->validate([
            'follow_up' => ['required', 'boolean'],
        ]);

        return $this->forward($request, 'post', "/feedback/{$feedback}/follow-up", $body);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  (callable(PendingRequest): PendingRequest)|null  $attach
     */
    private function forward(Request $request, string $method, string $path, array $body = [], ?callable $attach = null): JsonResponse|Response
    {
        $identity = $this->identity($request);

        if ($identity === null) {
            return response()->noContent();
        }

        $http = Http::withToken((string) config('app.core_api_key'))
            ->acceptJson()
            ->timeout((int) config('sso.assistant.timeout', 120))
            ->baseUrl(rtrim((string) config('sso.base_url'), '/').'/api/internal/assistant');

        if ($attach !== null) {
            $http = $attach($http);
        }

        $payload = [...$body, ...$identity];

        try {
            /** @var ClientResponse $response */
            $response = match ($method) {
                'get' => $http->get($path, $payload),
                'delete' => $http->delete($path, $payload),
                default => $http->post($path, $payload),
            };
        } catch (ConnectionException $e) {
            Log::warning('assistant proxy could not reach SSO', ['path' => $path, 'error' => $e->getMessage()]);

            return response()->json(['error' => 'The assistant is not reachable right now. Try again in a minute.'], 502);
        }

        return response()->json($response->json() ?? (object) [], $response->status());
    }

    /**
     * Null when this session cannot be vouched for: the widget then stays
     * hidden (204).
     *
     * @return array{sso_user_id: int, sso_company_id: int, app_slug: string, impersonating: bool}|array{visitor_id: string, app_slug: string, impersonating: false}|null
     */
    private function identity(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null && AssistantVisitor::enabled()) {
            return [
                'visitor_id' => AssistantVisitor::id($request),
                'app_slug' => (string) config('sso.app_slug'),
                'impersonating' => false,
            ];
        }

        $ssoUserId = $user?->getAttribute((string) config('metrics.user_sso_id_column', 'sso_id'));
        $companyId = $request->session()->get('selected_company_id');

        if ($user === null || ! $ssoUserId || ! $companyId) {
            return null;
        }

        $companyModel = (string) config('metrics.company_model');

        if (! class_exists($companyModel)) {
            return null;
        }

        $company = $companyModel::query()->withoutGlobalScopes()->whereKey($companyId)->first();
        $ssoCompanyId = $company?->getAttribute((string) config('metrics.company_sso_id_column', 'sso_company_id'));

        if (! $ssoCompanyId) {
            return null;
        }

        return [
            'sso_user_id' => (int) $ssoUserId,
            'sso_company_id' => (int) $ssoCompanyId,
            'app_slug' => (string) config('sso.app_slug'),
            'impersonating' => $request->session()->has('impersonator_id'),
        ];
    }
}
