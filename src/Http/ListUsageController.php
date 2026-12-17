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
use Unified\SsoClient\Contracts\ListUsageDetails;
use Unified\SsoClient\MasterData\CatalogMirror;
use Unified\SsoClient\MasterData\LocalTenantResolver;
use Unified\SsoClient\MasterData\MasterDataRegistry;

/**
 * "Used by" on SSO's vehicle and location pages (DEV-451): does this app
 * hold these SSO vehicles or locations for one SSO company?
 *
 * Answered from the mirror with no app code: a row counts when it is linked
 * to one of the asked SSO ids, turned on, and (where the table soft-deletes)
 * not deleted. `keeps_list: false` means this app does not mirror the list,
 * which SSO reads as "not applicable", never as "not using it". An app may
 * bind ListUsageDetails to add a short counts-only line per row.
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
            'provisioned' => $localCompanyId !== null,
            'used' => [],
        ];

        if (! $answer['keeps_list'] || $localCompanyId === null) {
            return response()->json($answer);
        }

        $mirror = $registry->mirror($entity);
        assert($mirror instanceof CatalogMirror);

        if (! $mirror->isInstalled()) {
            return response()->json([
                'app_slug' => $answer['app_slug'],
                'entity' => $entity,
                'error' => 'This list is switched on here but not set up yet.',
            ], 503);
        }

        $localIds = $this->held($mirror, $localCompanyId, $ssoIds);
        $details = $this->details($entity, $localCompanyId, $localIds);

        foreach (array_keys($localIds) as $ssoId) {
            $answer['used'][] = ['id' => $ssoId, 'detail' => $details[$ssoId] ?? null];
        }

        return response()->json($answer);
    }

    /**
     * @param  list<int>  $ssoIds
     * @return array<int, int> local row id keyed by SSO id, in SSO id order
     */
    private function held(CatalogMirror $mirror, int $localCompanyId, array $ssoIds): array
    {
        $table = $mirror->table();
        $ssoColumn = $mirror->ssoIdColumn();

        $rows = DB::table($table)
            ->where('company_id', $localCompanyId)
            ->whereIn($ssoColumn, $ssoIds)
            ->where($mirror->activeColumn(), true)
            ->when(Schema::hasColumn($table, 'deleted_at'), fn ($query) => $query->whereNull('deleted_at'))
            ->orderBy('id')
            ->get(['id', $ssoColumn]);

        $held = [];
        foreach ($rows as $row) {
            $held[(int) $row->{$ssoColumn}] ??= (int) $row->id;
        }
        ksort($held);

        return $held;
    }

    /**
     * @param  array<int, int>  $localIds
     * @return array<int, string>
     */
    private function details(string $entity, int $localCompanyId, array $localIds): array
    {
        if ($localIds === [] || ! app()->bound(ListUsageDetails::class)) {
            return [];
        }

        try {
            $lines = app(ListUsageDetails::class)->details($entity, $localCompanyId, $localIds);
        } catch (Throwable $e) {
            Log::warning('List usage: the app could not add its details', ['entity' => $entity, 'exception' => $e::class]);

            return [];
        }

        $clean = [];
        foreach ($lines as $ssoId => $line) {
            if (! isset($localIds[$ssoId]) || ! is_string($line)) {
                continue;
            }

            $line = trim((string) preg_replace('/\s+/u', ' ', $line));
            if ($line !== '') {
                $clean[(int) $ssoId] = Str::limit($line, self::MAX_DETAIL_LENGTH - 3, '...');
            }
        }

        return $clean;
    }
}
