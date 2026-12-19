<?php

declare(strict_types=1);

namespace Unified\SsoClient\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;
use Unified\SsoClient\Contracts\ListUsageProvider;
use Unified\SsoClient\MasterData\CatalogMirror;
use Unified\SsoClient\MasterData\LocalTenantResolver;
use Unified\SsoClient\MasterData\MasterDataRegistry;

/**
 * "Used by" on SSO's vehicle and location pages (DEV-451): does anything in
 * this app point at these SSO vehicles or locations for one SSO company?
 *
 * The mirrors copy every row, so holding a copy says nothing. The app's bound
 * ListUsageProvider answers from its own records; this class resolves the
 * company and the local row ids, and cleans the lines. `keeps_list: false`
 * (not mirrored here) means "not applicable". `answers: false` (mirrored, but
 * no provider for it) means this app cannot say, never "not using it".
 *
 * No session user here, so no tenant scope applies: the local company is
 * resolved from the request's sso_company_id (the authoritative source, the
 * caller holds CORE_APP_API_KEY) and every read filters by that id (§4a).
 */
class ListUsageController extends Controller
{
    public const ENTITIES = ['vehicles', 'locations'];

    public const MAX_IDS = 500;

    public const MAX_DETAIL_LENGTH = 120;

    public function __invoke(Request $request, MasterDataRegistry $registry, LocalTenantResolver $tenants): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'sso_company_id' => ['required', 'integer', 'min:1'],
            'entity' => ['required', 'string', 'in:'.implode(',', self::ENTITIES)],
            'ids' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_IDS],
            'ids.*' => ['required', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'The request is not in the expected shape.', 'fields' => array_keys($validator->errors()->toArray())], 422);
        }

        $entity = (string) $request->input('entity');
        $ssoIds = array_values(array_unique(array_map('intval', (array) $request->input('ids'))));
        $localCompanyId = $tenants->companyId((int) $request->input('sso_company_id'));
        $answer = [
            'app_slug' => (string) config('sso.app_slug', ''),
            'entity' => $entity,
            'keeps_list' => $registry->enabled($entity),
            'answers' => app()->bound(ListUsageProvider::class),
            'provisioned' => $localCompanyId !== null,
            'used' => [],
        ];

        if (! $answer['keeps_list'] || ! $answer['answers'] || $localCompanyId === null) {
            return response()->json($answer);
        }

        $mirror = $registry->mirror($entity);
        assert($mirror instanceof CatalogMirror);

        if (! $mirror->isInstalled()) {
            return $this->cannotAnswer($answer, 'This list is switched on here but not set up yet.');
        }

        try {
            $lines = app(ListUsageProvider::class)->usage($entity, $localCompanyId, $this->localIds($mirror, $localCompanyId, $ssoIds));
        } catch (Throwable $e) {
            Log::warning('List usage: the app could not count', ['entity' => $entity, 'exception' => $e::class]);

            return $this->cannotAnswer($answer, 'This app could not count what uses the list.');
        }

        if ($lines === null) {
            return response()->json(['answers' => false] + $answer);
        }

        foreach ($ssoIds as $ssoId) {
            $line = trim((string) preg_replace('/\s+/u', ' ', $lines[$ssoId] ?? ''));

            if ($line !== '') {
                $answer['used'][] = ['id' => $ssoId, 'detail' => Str::limit($line, self::MAX_DETAIL_LENGTH - 3, '...')];
            }
        }

        return response()->json($answer);
    }

    /**
     * @param  array{app_slug: string, entity: string}  $answer
     */
    private function cannotAnswer(array $answer, string $error): JsonResponse
    {
        return response()->json(['app_slug' => $answer['app_slug'], 'entity' => $answer['entity'], 'error' => $error], 503);
    }

    /**
     * @param  list<int>  $ssoIds
     * @return array<int, int> local row id keyed by SSO id, in SSO id order
     */
    private function localIds(CatalogMirror $mirror, int $localCompanyId, array $ssoIds): array
    {
        $table = $mirror->table();
        $ssoColumn = $mirror->ssoIdColumn();

        $rows = DB::table($table)
            ->where('company_id', $localCompanyId)
            ->whereIn($ssoColumn, $ssoIds)
            ->when(Schema::hasColumn($table, 'deleted_at'), fn ($query) => $query->whereNull('deleted_at'))
            ->orderBy('id')
            ->get(['id', $ssoColumn]);

        $localIds = [];
        foreach ($rows as $row) {
            $localIds[(int) $row->{$ssoColumn}] ??= (int) $row->id;
        }
        ksort($localIds);

        return $localIds;
    }
}
