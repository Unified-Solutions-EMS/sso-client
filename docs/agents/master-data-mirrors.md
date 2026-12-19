# Master data mirrors: framework and first entities

Moved verbatim from this repo's `CLAUDE.md` on 2026-11-30. Covers: How SSO's master data reaches apps (`src/MasterData/`): opt-in config, snapshots and webhooks, ordering and retries, child-row policy, name adoption, per-app cutover order, and the qualifications, divisions, locations and vehicles mirrors. Later entities are in `master-data-entities.md`.

Read when your task touches: `src/MasterData/**`, `SSO_MASTER_DATA_*`, `CatalogMirror`, `ChildRowPolicy`, mirror cutover, `sso_*_id` link columns, qualifications, divisions, locations (stations), vehicles.

---

## Master data mirrors (part 1 of 2) (was CLAUDE.md "What this package provides")

- **Master data mirrors** (`src/MasterData/`) — SSO is canonical for shared master data; apps hold
  a read-only mirror per entity, opted into with `config('sso.master_data.<entity>')` (env
  `SSO_MASTER_DATA_QUALIFICATIONS`, `SSO_MASTER_DATA_DIVISIONS`, `SSO_MASTER_DATA_LOCATIONS`, `SSO_MASTER_DATA_VEHICLES`,
  `SSO_MASTER_DATA_FACILITIES`, `SSO_MASTER_DATA_MEDICATIONS`, `SSO_MASTER_DATA_PROCEDURES`,
  `SSO_MASTER_DATA_PERSONNEL`, `SSO_MASTER_DATA_AGENCY`, `SSO_MASTER_DATA_CONTACTS`, `SSO_MASTER_DATA_DEVICES`,
  `SSO_MASTER_DATA_STATE_CONFIGURATIONS`, `SSO_MASTER_DATA_UNITS`, `SSO_MASTER_DATA_ROTATIONS`,
  `SSO_MASTER_DATA_OTHER_AGENCIES`, all default false).
  `mergeConfigFrom()` is shallow, so an app whose own `config/sso.php` defines `master_data` replaces the
  package's whole array. That is safe: every reader defaults per key (`MasterDataRegistry::enabled()` reads
  `config("sso.master_data.{$entity}", false)`, `schedule_resync` defaults true, `timeout` 120), so an app may
  list only the entities it uses and the rest stay off (pinned by `PartialMasterDataConfigTest`). Any new
  `master_data` key must be read with an explicit default for the same reason. Pieces:
  `Contracts\EntityMirror` (one class per entity: table, SSO id column, publish tag, webhook apply,
  resync, link-by-name), `CatalogMirror` (the shared base: linking, name adoption, `sso_link_pending`,
  the `sso_updated_at` stale guard, deactivate-never-delete, link-by-name, the push mapping; each
  entity adds its columns and its assignment rules), `MasterDataRegistry`
  (known entities + opt-in check; mirrors resolve through the container so an app can bind a
  subclass), `MasterDataWebhookHandler` (the webhook controller's `match` sends `qualification.*`,
  `user.qualifications_changed`, `division.*`, `user.division_changed`, `location.*`, `vehicle.*`, `facility.*`, `medication.*`,
  `procedure.*`, `person.updated|deactivated`, `agency.*`, `contact.*`, `device.created|updated|deactivated|batch_updated`
  (not `device.revoked`, which is the sessions handler), `state_configuration.*`, `unit.*`, `rotation.*` and
  `other_agency.*` here; a disabled entity, an unmigrated mirror, or an unknown company is a 200 ack, except that an event a
  mirror lists in `Contracts\ContinuesPush::pushEvents()` (the code lists' `review_completed`) is applied while the entity is
  still off, because it finishes the push), `MasterDataClient` (`GET {SSO_BASE_URL}/api/internal/companies/{id}/{entity}`,
  bearer `CORE_APP_API_KEY`), `sso:resync-master-data {entity} {--company=} {--link-by-name}` and the
  one-time upward seed `sso:push-master-data {entity} {--company=} {--dry-run} {--review=} {--batch=}` (mirrors that
  implement `Contracts\SeedsSso`; `--review=ID --company=X` links a finished code-list review instead of pushing;
  `--batch=N` sends N rows per import request instead of the entity's `importBatchSize()`, 1 up to that cap, for an
  SSO import that runs close to its 30 s limit).
  **A 404 on a company's collection** (the snapshot GET or `/import`) means SSO no longer has that company
  (deleted/merged, stale local `sso_company_id`): `MasterDataClient` throws `Exceptions\CompanyNotInSsoException`
  (a `MasterDataSyncException`), and both commands count it as `skipped (not in SSO)`, never `report()` it, log one
  warning per run listing the local/SSO id pairs, and exit 0 when skips are the only problem. A 404 on one record
  or review, and every other 4xx/5xx, still fails and reports as before.
  Every mirror write is query-builder SQL pinned to the local company resolved from the
  authoritative SSO company id (§4a); rows SSO deleted or dropped are deactivated, never deleted.
  **Deliveries for one company and entity are applied one at a time, and each row is retried on a
  deadlock (UNI-1668).** SSO's queue POSTs a bulk change's `{entity}.batch_updated` events (200 rows
  each) in parallel, and a facility import is followed seconds later by a second wave announcing the
  resolved state codes. On 2026-11-20 CloudPCR applied eight such batches for one company at once; its
  phone write (delete then insert, one transaction) took the same gap lock for every new entry, the
  inserts deadlocked, five deliveries answered 500 and SSO never resends a 5xx, so the agency had 440 of
  618 facilities until a manual resync. `MasterDataWebhookHandler` now runs `applyWebhook()` inside
  `Support\MirrorApplyLock` (`Cache::lock("sso-master-data-apply:{entity}:{local company}")` in
  `sso.coordination_store`, waits `sso.master_data.apply_lock_wait_seconds` (20, under SSO's 30 s
  timeout), TTL `apply_lock_ttl_seconds` (120)). It **fails open**: a lock still held after the wait, or
  a cache that cannot be reached, lets the delivery run unserialized with a log line. And
  `CatalogMirror::upsertDelivery()` (used by `applyBatch()`, `applyUpsertWebhook()` and
  `fetchMissingCatalogRows()`, so every catalog and projected mirror) writes each delivered row and its
  projection's `written()` children in one `DB::transaction(..., CatalogMirror::DELIVERY_ATTEMPTS)` (5),
  which reruns the row on a deadlock or lock wait timeout. A row is now written whole or not at all:
  before, a row whose child write failed stayed inserted without its phones and every later delivery
  found it `unchanged`, so only a resync wrote them. Personnel's webhook path is not wrapped yet (it
  takes the lock, not the per-row retry). Test: `FacilityBatchConcurrencyTest`.
  **Child rows SSO removes are never hard-deleted unless the table says so** (`Support\ChildRowPolicy`).
  A child-table definition (`PersonnelChildTable`, `VehicleChildTable`) implements
  `Support\DeclaresChildRowPolicy::onRemoved()` to choose: `unlink()` (clear the SSO child id, stamp
  `sso_removed_at`, keep the row and everything the app keeps on it), `deactivate($column, $inactive = false,
  $active = true)` (set the app's own column, stamp `sso_removed_at`, keep the link so SSO listing the child
  again writes `$active` back over `$inactive`) or `delete()`. A definition that declares nothing is
  **unlinked**. `delete` is only for a pure mirror table: one the package owns, or an app table whose every
  column is written from SSO and that holds nothing of the app's own (CloudPCR's dem_* children once its
  editors are read-only, so a removed licence or crew level leaves the DEM export). **An app mapping SSO
  children onto its own tables (HR's licence rows carry approval history and card images) must choose
  `unlink` or `deactivate`.** Rows stamped `sso_removed_at` are left out of the push, so a removed licence
  HR still shows as pending is not sent back up as new (and removed, and sent again); they are not counted
  as `unlinked_children` either. SSO listing a child with the same key later adopts the kept row again and
  clears the stamp. The stamp column comes from
  `database/master-data/2026_10_13_200000_add_sso_removed_at_to_mirror_child_tables.php`, published with
  both `sso-master-data-personnel` and `sso-master-data-vehicles` (idempotent; it reads the bound
  projections' child tables, so bind them first). Without it, unlink still keeps the row but cannot keep
  it out of the push. The reconcile itself lives in `Support\LinkedChildRows`, shared by both mirrors.
  **Qualifications** (first entity) mirror into the app's existing `qualifications` +
  `company_user_qualifications` tables. Events: `qualification.created|updated` (upsert),
  `qualification.deleted` (`is_active=false`), `user.qualifications_changed` (the user's full set
  in that company). The payload's `updated_at` is stored (UTC) in `sso_updated_at`; a
  `qualification.created|updated` delivery older than the stored value is ignored and acked
  `"status": "stale"` (SSO queues deliveries, so they can arrive out of order). A resync always wins.
  SSO gives no ordering guarantee across events either: a `user.qualifications_changed` naming an
  SSO id the mirror lacks pulls the company's catalog once from the internal endpoint, inserts the
  missing rows, then applies the assignment (if SSO is unreachable, unknown ids are skipped and
  logged; the next resync heals). `applies_to` is a hint for readers, not a delivery filter: SSO
  sends every qualification event to every app that has the entity enabled, and the mirror stores
  them all; `HasMirroredQualifications` / `QualificationCatalog` apply the filter when reading.
  A `user.qualifications_changed` for a user this app has not provisioned yet is acked `skipped`;
  the nightly resync (below) heals it for people who never log in.
  `/api/user` `companies[].qualifications: [{id, name}]` (also on SSO's roster endpoint
  `GET /api/internal/companies/{id}/users`) is mirrored on login by `SsoUserSynchronizer` (no-op when the key is
  absent). That payload carries only ACTIVE qualifications, while webhooks and the internal
  endpoint carry the full set, so the login sync only adds/removes assignments to active rows and
  never touches assignments to inactive ones; a login cannot undo a webhook. Assignment replacement only
  touches confirmed SSO-linked rows, so unlinked pre-cutover rows keep their assignments.
  **Name adoption is non-destructive.** An SSO row with no linked local row adopts a single unlinked
  local row of the same name (case-insensitive) instead of inserting a duplicate. In the webhook
  and login paths that only sets `sso_qualification_id` and `sso_link_pending=true`: the local
  name, description, `applies_to` and `is_active` are kept, later deliveries for the row
  (update/delete) are acked `pending` and skipped, and assignments to it are never removed (only
  added). SSO's set for an adopted row does not yet include this app's holders, so replacing from
  it would delete them (the PR #17 review reproduced exactly that for the second app to cut over).
  The push mapping, `--link-by-name` and a full resync confirm the link (`sso_link_pending=false`);
  only a resync overwrites the local fields. Read side: `MasterData\Qualifications\HasMirroredQualifications` on the User model
  (`companyQualifications()`, `companyQualificationNames()`, `companyQualificationIds()`,
  `hasQualificationInCompany()`) and `QualificationCatalog::usableForCompany()` for pickers; both
  return only active rows whose `applies_to` is empty or contains `sso.app_slug`.
  Resync fetches and the push import use `sso.master_data.timeout` (`SSO_MASTER_DATA_TIMEOUT`,
  default 120 s, not the 10 s login timeout); a timeout prints a clear message and changes nothing
  locally. With `sso.master_data.schedule_resync` (default true) the package schedules
  `sso:resync-master-data <entity>` daily at 03:15 (`withoutOverlapping`) for every enabled entity.
  **Per-app cutover order** (the second and later apps lose data if the mirror is enabled before
  the push; see "Name adoption" above):
  1. `php artisan vendor:publish --tag=sso-master-data` and `php artisan migrate` (adds
     `sso_qualification_id`, `applies_to`, `is_active`, `sso_updated_at`, `sso_link_pending`,
     skipping any column already present). Leave `SSO_MASTER_DATA_QUALIFICATIONS` unset/false.
  2. `php artisan sso:push-master-data qualifications --dry-run`, then without `--dry-run`. The
     push requires only the migration and is meant to run with the entity still disabled. It seeds
     SSO with the app's local catalog + assignments via
     `POST /api/internal/companies/{id}/qualifications/import` and links each local row to the SSO
     id in the response `mapping` (`{local_id: sso_id}` or `{local_id: {sso_id, updated_at}}`;
     `sso_updated_at` is taken from SSO, never the app clock, so the import's own webhooks are not
     stale). It prints SSO's created / matched / assignments_added / conflicts (name, both
     descriptions, and whether SSO cut the incoming description to 500 characters; the summary
     counts those as truncated_descriptions) / unknown_users, plus local users skipped for having no `sso_id` and any mapping
     it refused to apply (a row already linked elsewhere, or two local spellings SSO folded into
     one row). **Applying the mapping never throws on an SSO id two local rows claim**
     (`Support\MappingLinker`, used by every catalog mirror, personnel and the vehicle / personnel
     child maps): an agency's duplicates (the same facility code or VIN listed twice) come back
     from SSO mapped to ONE SSO row, so the first local row by id gets the link and every other row
     mapped to an SSO id already held is counted in `link_collisions` and printed in a table
     (local id, name, SSO id, the local id that holds the link, reason) for an operator to merge by
     hand; duplicates are never deleted or changed. "Held" is asked of the rows the link's unique
     index spans (`CatalogMirror::linkHolders()`), not the mirror's read scope: CloudPCR's
     `dem_facility_entries` has no company_id, so its index spans every company while the
     projection scope sees only the company's non-deleted type groups, and an entry outside that
     scope holding the id used to abort the push on the unique index (CloudPCR 2026-10-14,
     "Duplicate entry '6176'"). Each link is written in a savepoint, so a link another process
     writes between the check and the write is reported the same way. Names longer than SSO's 255-character limit are sent cut, with a warning (the local name is
     unchanged). Rerunning creates nothing new in SSO and re-applies the same mapping.
  3. Review the conflicts in SSO `/system`, **and resolve every `unknown_users` and skipped local
     user** (no `sso_id`, or not a member of the company in SSO) before step 5: the full resync
     treats SSO as authoritative and clears the linked assignments of every local user SSO does not
     list, so those users' assignments are lost locally and SSO never had them.
  4. Set `SSO_MASTER_DATA_QUALIFICATIONS=true`. Webhooks, logins and the nightly resync start.
  5. `php artisan sso:resync-master-data qualifications` (full) pulls the catalog + assignments and
     confirms any pending links. Idempotent; rerun any time as the healer. (`--link-by-name`
     remains for an app whose rows were never pushed: it links by name without creating, merging
     or deleting.)
  6. Switch the app's qualifications editor to SSO (delete the local settings panel) and read
     through `HasMirroredQualifications`.

  **Divisions** (second entity, `MasterData\Divisions\DivisionMirror`, branch
  `feature/divisions-mirror`; SSO side on `feature/divisions-sync`). A division is an agency list
  row; whatever an agency already calls a division in Crew or HR is imported as-is (James,
  2026-10-09: platoon-style names such as "Alpha Shift" included, no review gate). Local storage:
  a `divisions` table (`company_id`, `name`, plus `sso_division_id`, `code`, `is_active`,
  `sort_order`, `sso_updated_at`, `sso_link_pending`) and **one division per person per company**
  in `company_user.division_id`. The migration (`vendor:publish --tag=sso-master-data-divisions`)
  extends Crew's existing table and pivot column and creates both for an app that has none (HR);
  existing rows start active. An app whose table/column names differ binds a `DivisionMirror`
  subclass overriding `table()`, `assignmentTable()` or `assignmentColumn()`.
  - SSO contract (the qualifications shapes): `GET /api/internal/companies/{id}/divisions` ->
    `{company: {id, division_label}, divisions: [{id, name, code, is_active, sort_order, updated_at}],
    assignments: [{user_id, division_id}]}` (whole list, turned-off rows included, not paged);
    `POST .../divisions/import` `{app_slug, divisions: [{local_id, name, code?, is_active?}],
    assignments: [{user_sso_id, local_division_id}]}` -> `{created, matched, assignments_added,
    conflicts: [{name, reason}], assignment_conflicts: [{user_sso_id, sso_division_id,
    incoming_division_id}], unknown_users, invalid: [{local_id, name, message}], mapping: {local_id:
    {sso_id, updated_at}}}`. Names are capped at 100 in SSO; the push cuts longer local names and
    warns (the local name is unchanged until a resync).
  - Events: `division.created|updated|deactivated` (full row; all three upsert, deactivated carries
    `is_active: false`; SSO never deletes divisions), `division.batch_updated` `{ids, divisions: [...]}` (an app's
    push, up to 200 rows, applied like a resync page, nothing turned off) and `user.division_changed`
    `{company: {id}, user: {id}, division_id: int|null}`. `/api/user` and the roster endpoint carry
    `companies[].division: {id, name} | null`, sent whether or not the division is turned on (the
    same value the webhook and snapshot carry), so the login sync simply applies it.
  - **Never deleted.** Crew's `locations`/`resources` cascade-delete with their division, so SSO
    removing or a resync dropping a row only sets `is_active = false`; people stay recorded in it.
  - **Assignment writes only replace a confirmed linked division (or none).** A person whose local
    division is unlinked (pre-cutover) or pending keeps it (`kept_unconfirmed`) until the push
    mapping or a resync confirms the link, so the second app to cut over cannot lose anyone.
    `assignment_conflicts` on the push are people SSO already places in a different division; SSO
    keeps its value and the resync applies it locally, so settle those in SSO before step 4.
  - Read side: `MasterData\Divisions\HasMirroredDivision` on the User model (`companyDivision()`,
    `companyDivisionId()`, `companyDivisionName()`, `isInDivision()`) and
    `DivisionCatalog::usableForCompany()` (active rows, SSO order) for pickers.
  - Cutover order is the qualifications one with the entity swapped: publish the
    `sso-master-data-divisions` migration and migrate; `sso:push-master-data divisions --dry-run`,
    then for real (flag still off); settle conflicts / unknown users / skipped users; set
    `SSO_MASTER_DATA_DIVISIONS=true`; `sso:resync-master-data divisions`; move the app's division
    editor to SSO's Settings > Divisions page and filter pickers by `is_active`.

  **Locations** (third entity, formerly "stations"; `MasterData\Locations\LocationMirror`, branch
  `feature/locations-mirror`; SSO side on `feature/locations-sync`). James 2026-10-09: the platform
  word is Locations (Crew, CloudPCR and CAD already said it); "Station" is only a location type now.
  An agency's own places: stations, headquarters, staging posts. **No person assignment.**
  - **Shape is a projection, not an assumption.** `Locations\LocationProjection` says which table,
    name / number / division columns, how an SSO record lands on the row (`toColumns()`), what lives
    outside it (`written()`, e.g. phones in a child table; must be idempotent, it also runs for every
    row on a full resync) and what the push sends (`pushColumns()`, `toImport()`). The package binds
    `TextAddressLocationProjection` (Crew's `locations`: `name`, `phone_number`, one free-text Google
    address, `division_id`; `UsAddress` formats SSO's address as one line and splits a line back into
    fields for the push). An app with another shape binds its own in `AppServiceProvider::register()`
    BEFORE running the migration; `tests/Stubs/DemLocationProjection.php` is the CloudPCR-shaped
    template (`dem_locations`: dlocation_01 type, 02 name, 03 number, 04 GPS "lat,lng", 06/06b
    street, 07 city GNIS + `mailing_city`, 08 state FIPS, 09 ZIP, 10 county FIPS, 11 country;
    phones in `dem_location_phones`; `deleted_at` forced null because SSO's off switch is `is_active`).
  - `CatalogMirror` gained `nameColumn()`, `activeColumn()`, `attributesFor($company, $record)` and
    `findAdoptableFor($company, $record)` hooks (defaults keep qualifications and divisions as they
    were). Locations adopt an unlinked local row by **number first** (when the projection has a number
    column and exactly one row has it), then by name; `--link-by-name` links by number first too.
  - Migration (`vendor:publish --tag=sso-master-data-locations`) adds `sso_location_id`, `is_active`
    (existing rows start on), `sort_order`, `sso_updated_at`, `sso_link_pending` to the projection's
    table, each skipped when present, unique `(company_id, sso_location_id)`; creates a minimal table
    only for an app with none. It changes no existing column: Crew must make `locations.division_id`
    nullable with restrict-on-delete itself (design PR 6) before enabling.
  - SSO contract: `GET /api/internal/companies/{id}/locations` -> `{company: {id, division_label},
    locations: [{id, name, number, location_type, location_type_name, division_id, division_name,
    address: {street, street2, city_gnis, city_name, state, state_name, zip, county, county_name,
    country}, latitude, longitude, phones: [{id, number (E.164), type}], is_active, sort_order,
    updated_at}]}` (whole list, not paged); `POST .../locations/import` `{app_slug, locations:
    [{local_id, name, is_active, division_local_id?, division_sso_id?, number?, location_type?,
    address?, latitude?, longitude?, phones?}]}` -> `{created, matched, filled, partial, conflicts,
    unresolved_divisions, refused, invalid, mapping}`. SSO matches by number then name, never
    overwrites, fills only empty fields on a match, records the seeding app. An address SSO cannot
    file but that has words (Crew's free text) is kept as the street with `address.incomplete: true`
    and reported in `partial`, so the first resync gives the app its text back. The push prints
    `filled`, `partial`, `unresolved_divisions` and `refused` counts plus tables for the last three.
  - Events `location.created|updated|deactivated`, full row, all upsert (deactivated carries
    `is_active: false`); stale and pending guards as for every catalog. An app's push reaches the other apps
    as `location.batch_updated` `{ids, locations: [...]}` (up to 200 rows, applied like a resync page, nothing
    turned off). Never deleted: Crew's resources
    and shift templates, CAD units and CloudPCR scenes point at these rows.
  - **Division translation** goes through the divisions mirror's links (`sso_division_id`): SSO's
    `division_id` becomes the local division id; `null` clears it; an id this app has not linked yet
    leaves the local value alone (new rows get none). The push sends `division_local_id` always and
    `division_sso_id` when the local division's link is confirmed; SSO also maps local ids through the
    links its divisions import recorded. So push **divisions before locations**.
  - Read side: `LocationCatalog::usableForCompany()` (active rows, SSO order).
  - Cutover: bind the projection (if not Crew-shaped); publish `sso-master-data-locations` and migrate;
    `sso:push-master-data locations --dry-run`, then for real (flag off); fix `refused` /
    `unresolved_divisions` in SSO Settings > Locations; `SSO_MASTER_DATA_LOCATIONS=true`;
    `sso:resync-master-data locations`; make the app's location editor read-only with an "Edit in
    Settings" link and filter pickers by `is_active`.

  **Vehicles** (fourth entity, `MasterData\Vehicles\VehicleMirror`, branch `feature/vehicles-mirror`;
  SSO side on `feature/vehicles`). NEMSIS dVehicle; Fleet (`vehicles`) and CloudPCR (`dem_vehicles`)
  are the first consumers. Same projection idea as locations: `Vehicles\VehicleProjection` names the
  table and the unit number / VIN / call sign / home location / division columns, maps an SSO row to
  columns (`toColumns()`; columns the app owns alone, like Fleet's mileage and notes, never appear) and
  back for the push (`pushColumns()`, `toImport()`), and lists child tables (`childTables()`: a
  `Vehicles\VehicleChildTable` each for `crew_levels` and `yearly_usage`). The package binds
  `StandardVehicleProjection` (a `vehicles` table with the contract's column names, read and written
  only where the column exists, no children; the migration creates the full table for an app with
  none). `tests/Stubs/DemVehicleProjection.php` is the CloudPCR template (dvehicle_01 unit, 02 VIN,
  03 call sign, 04 type, 09 cost, 10 year, `export_vehicle_number` / `export_call_sign`, children
  `dem_vehicle_cert_levels` dvehicle_05..08 and `dem_vehicle_years` dvehicle_11..13);
  `tests/Stubs/FleetVehicleProjection.php` the Fleet one (standard + free-text `category`, a Fleet
  extension field that is push-only: SSO uses it to suggest a NEMSIS type at import, and nothing from
  SSO is ever written into it). `distance_unit` is left to the real CloudPCR projection.
  - **Child rows are updated in place**, keyed by SSO's stable child id in `sso_crew_level_id` /
    `sso_yearly_usage_id` (added by the migration). Never delete-and-recreate: CloudPCR derives NEMSIS
    group UUIDs from the local child row id. A linked child SSO stops listing is handled by the child
    table's `ChildRowPolicy` (unlink unless it declares otherwise; the CloudPCR template declares
    `delete`); an unlinked local child is adopted by level / year when exactly one fits, otherwise kept and
    counted as `unlinked_children` on the resync. A row whose only change is a child reports `updated`.
  - **Vehicle identity never depends on VIN** (DEV-533, James 2026-12-19). A vehicle is identified by
    SSO's uuid (NEMSIS needs one per vehicle); the VIN is an optional attribute, because not every
    agency enters one and two vehicles can carry the same VIN by mistake. Never add a step that
    matches, links or merges vehicles by VIN, here or in an app.
  - SSO's uuid is kept in `sso_vehicle_uuid` (nullable, plain `(company_id, sso_vehicle_uuid)` index,
    migration `2026_12_19_100000_add_sso_vehicle_uuid_to_vehicles_mirror`, published with
    `sso-master-data-vehicles`). The mirror writes it wherever it writes `sso_updated_at` (webhook,
    `vehicle.batch_updated`, resync) and with the link when a delivery adopts a row, so projections
    need no change; the next resync fills it on rows linked before it existed. A record without a
    uuid keeps the stored one. An app that has not run the migration keeps mirroring without it
    (`Schema::hasColumn` guard). The push sends the stored uuid as `uuid` when the projection does
    not send its own (CloudPCR's sends the DEM export's uuid).
  - Adoption goes SSO uuid (an unlinked row holding it) first, then unit number, then call sign,
    each only when exactly one unlinked row fits, normalized like SSO (trim, uppercase, no spaces or
    hyphens). The VIN only vetoes: a unit number or call sign candidate whose VIN differs from SSO's
    is never adopted (a replacement rig that kept the unit number). `--link-by-name` links by unit
    number only. Rows linked by VIN before DEV-533 stay linked: the link is the SSO id, and nothing
    re-matches a linked row.
  - `home_location_id` / `division_id` are translated through the locations and divisions mirrors'
    links (null clears; an id not linked here leaves the local value). The push sends
    `home_location_sso_id` / `division_sso_id` when the local row's link is confirmed, otherwise
    `*_local_id`; push **divisions and locations before vehicles**.
  - SSO contract: `GET /api/internal/companies/{id}/vehicles` -> `{company, vehicles: [row]}` (row:
    `id, uuid, unit_number, call_sign, export_unit_number, export_call_sign, reported_*, vin,
    vehicle_type(_name), model_year, initial_cost, make, model, color, license_plate(_state)(_name),
    fuel_type(_name), status(_name), home_location_id(_name), division_id(_name), crew_levels: [{id,
    uuid, level, on_911_ambulance, on_911_non_transport, on_non_911_transport}], yearly_usage: [{id,
    uuid, year, hours, distance, distance_unit}], is_active, sort_order, updated_at`);
    `POST .../vehicles/import` `{app_slug, vehicles: [{local_id, unit_number, ..., crew_levels:
    [{local_id, ...}], yearly_usage: [{local_id, ...}]}]}` -> `{created, matched, filled, conflicts,
    unresolved_locations, unresolved_divisions, partial (with kept), refused, invalid, mapping:
    {local_id: {sso_id, updated_at, crew_levels: {child_local_id: sso_child_id}, yearly_usage: {...}}}}`.
    SSO matches the row an earlier push linked, then (before SSO's DEV-533 change) VIN, unit number and
    call sign; never overwrites a match. Unit numbers are cut
    at 25 on push. Events `vehicle.created|updated|deactivated`, full row, all upsert; an app's push reaches the
    other apps as `vehicle.batch_updated` `{ids, vehicles: [...]}` (up to 200 rows, child rows included, applied
    like a resync page, nothing turned off).
  - Cutover: bind the projection (unless the standard one fits); publish `sso-master-data-vehicles` and
    migrate (an app already mirroring publishes the tag again after a package update: `vendor:publish`
    skips the files it has and adds new ones such as the uuid migration); push divisions and locations first; `sso:push-master-data vehicles --dry-run`, then for
    real (flag off); settle `conflicts` (a `unit_number_differs` means the resync will write SSO's unit
    number, so set the export override in SSO first if the state must keep seeing the old one),
    `unresolved_*`, `partial` and `refused` in SSO Settings > Vehicles; `SSO_MASTER_DATA_VEHICLES=true`;
    `sso:resync-master-data vehicles`; make the app's vehicle editor read-only. Read side:
    `VehicleCatalog::usableForCompany()`. Fleet ships through its alpha / beta / stable release channels like the other apps.
