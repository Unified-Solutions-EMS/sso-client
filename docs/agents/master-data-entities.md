# Master data mirrors: later entities

Moved verbatim from this repo's `CLAUDE.md` on 2026-11-30. Covers: Facilities, medications and procedures, personnel (write-through, partial values), agency information, contacts, devices, state configurations (`ProjectedMirror`), units and seats, rotations, and other agencies (`pushRow`). Framework rules are in `master-data-mirrors.md`.

Read when your task touches: `MasterData\Facilities`, `Medications`, `Procedures`, `CodeLists`, `Personnel\PersonnelMirror`, `writeThrough`, `ProjectedMirror`, agency, contacts, devices, `state_configurations`, `Units\UnitMirror`, seats, `Rotations`, `OtherAgencies\OtherAgencyMirror`, `pushRow`.

---

## Master data mirrors (part 2 of 2) (was CLAUDE.md "What this package provides")

  **Facilities** (fifth entity, `MasterData\Facilities\FacilityMirror`, branch `feature/lists-mirrors`;
  SSO side on `feature/vehicles` and later). Destinations (hospitals, nursing homes, other receiving
  facilities, NEMSIS dFacility); facility-as-destination only, never facility-as-company. Same projection idea:
  `Facilities\FacilityProjection` names the table and the name / code / ZIP columns, **scopes a query to a
  company** (`scope()`: a table may reach its company through a parent, as CloudPCR's entries do through their
  type group), gives the owner columns of a new row (`insertColumns()`), maps an SSO row to columns
  (`toColumns($company, $facility)`, which may find-or-create the type group), writes what lives outside the
  row (`written()`: phones, fax, designations / NPIs kept as rows; `Support\ChildRows::sync()` compares and
  writes in place, by position: extras are deleted by default, which is only right for a pure copy of
  SSO's list; a table carrying the app's own data passes `onRemoved: ChildRowPolicy::deactivate(...)`, so
  extras are switched off and stamped and an inactive row is never reused; `unlink` is refused, there is no
  child id to clear) and maps back for the push (`pushColumns()`, `toImport()`). The package binds
  `StandardFacilityProjection` (a `facilities` table with company_id and the contract's column names,
  `designations` / `npis` as JSON text, written only where the column exists; the migration creates it for an
  app with none). `tests/Stubs/DemFacilityProjection.php` is the CloudPCR template (`dem_facility_entries`
  dfacility_02..13 + `dfacility_07b` + `mailing_city`, under `dem_facilities` dfacility_01 type groups, phones
  in `dem_facility_entry_phones` with SSO's `fax` kept as a 9913001 phone). Entry ids never change (CAD
  incidents, Billing claims, mobile bundles hold them); a type change moves the entry to another group.
  - Adoption mirrors SSO's import match: code (ignoring case), then exact name with the same ZIP, exactly one
    candidate each, pending until confirmed; no name-only adoption. Since SSO allows several facilities to
    share a code that does not name one place (a state's catch-all such as PA OTH00001, or a code the state's
    list uses for several places; UNI-1741, facilities are unique by code, not by name), a code already held
    by a linked local row no longer adopts by code: the next SSO facility with it adopts only by name + ZIP. `--link-by-name` links by code, then name.
  - Migration (`vendor:publish --tag=sso-master-data-facilities`) adds `sso_facility_id`, `is_active`,
    `sort_order`, `sso_updated_at`, `sso_link_pending` (each skipped when present); the SSO link is unique per
    company where the table has company_id, else on its own (`{table}_sso_facility_unique`).
  - SSO contract: `GET /api/internal/companies/{id}/facilities` -> `{company, facilities: [{id, type, name,
    display_name (DEV-834), location_code, registry: {state, code, synced_at}|null, designations, npis, address: {suite, street,
    street2, city_gnis, city_name, state(_name), zip, county(_name), country}, latitude, longitude, fax, phones:
    [{id, number, type}], pending: {field: {app_slug: value}}, is_active, sort_order, updated_at}]}`;
    `POST .../facilities/import` `{app_slug, facilities: [{local_id, name ≤100, type?, location_code?,
    designations?, npis?, fax?, address?, latitude?, longitude?, phones?, is_active?}]}` (500 max) -> `{created,
    matched, filled, conflicts (turned_off_in_sso | code_differs), partial [{local_id, name, fields, kept}],
    refused, invalid, mapping}`. SSO matches by this app's earlier `list_links`, then code, then name + ZIP;
    never overwrites a match but fills its empty fields (`filled`). A value SSO's rules refuse is kept on the
    row per field and per app and reported in `partial`; every row then carries it in `pending` (`gps` =
    `{latitude, longitude}`, `phones` = the refused phones) until the agency fixes or dismisses it, and
    `FacilityMirror::withOwnPending()` writes this app's own kept value over SSO's empty one, so a resync or
    delivery never blanks what the app sent (another app's kept values are never applied). Events
    `facility.created|updated|deactivated` (full row) and `facility.batch_updated` `{ids, facilities: [...]}` (state-list adds and an app's push, up to 200, applied like a resync page).
    **`facility.deleted`** `{company, ids: [sso id], facilities: [{id, uuid, name, location_code}], deleted_at}`
    (up to 200 ids, UNI-1723/1725): SSO deletes a facility from its list only after every app that can hold a
    reference (CloudPCR, CAD, Billing: their `POST /api/internal/facilities/usage`) said nothing uses it, and
    turns used ones off instead. The mirror checks again here: a projection that implements
    `Facilities\DeletesFacilities::deleteUnreferenced($company, $localIds)` deletes the rows it confirms nothing
    references (with their child rows) and returns their ids; every other linked row is turned off and
    unlinked (`sso_facility_id` null, `sso_link_pending` false), so records that hold its id keep it and a
    later SSO facility with the same code can adopt it again. A projection without the interface never loses
    a row. CloudPCR handles the event in its own `AppWebhookController` (it was built before this package
    version), so only apps that mirror facilities through the package need the update (Billing).
    Every list's batch goes through `CatalogMirror::applyBatch()` (the code lists add their projection on top).
  - Read side: `FacilityCatalog::usableForCompany()` (active rows, SSO order, through the projection's scope).
  - **Name crews see** (DEV-821; SSO side DEV-834). `display_name` on every facility row is the agency's own name for
    the facility, text (100) or null; `name` and `state_codes[]` are unchanged. Screens only: claims, printed charts
    and state files keep the facility's name and each state's `state_codes[]` name.
    - **Turn it on per app:** `php artisan vendor:publish --tag=sso-master-data-facility-display-name`, `migrate`, then
      `sso:resync-master-data facilities` (or wait for the nightly one). No flag and no projection change. It is also
      in the `sso-master-data-facilities` tag for an app that has no mirror yet.
    - Column **`sso_display_name`** on the bound projection's table (`FacilityMirror::DISPLAY_NAME_COLUMN`), written by
      `FacilityMirror`, not by the projection. It is prefixed so an app's own `display_name` is never touched. No column:
      the key is ignored. Key absent (an older SSO): the stored value stays. Key present and null: null. Never pushed.
      A table with `registry_state` and no `state_codes` (the standard `facilities` table) also gets `state_codes` (JSON
      text, SSO's list as sent; kept when the key is absent), because the rule below needs it.
    - **Label a facility with `Facilities\FacilityCrewName`, never with the name column.** It is the one copy of SSO's
      `Facility::crewName()`: the agency's name; else, when the facility came from another state's list
      (`registry_state` is not its address state) and the state it is in has a `state_codes[]` entry with `source: listed`
      and `status: accepts`, that entry's name; else the facility's name. A facility with no address state counts as in
      the agency's home state, which the caller passes.
      `forRow(object $row, ?string $homeState = null, array $columns = STANDARD_COLUMNS): string` takes a query row or a
      model; `resolve(string $name, ?string $displayName, ?string $registryState, ?string $addressState, mixed
      $stateCodes, ?string $homeState = null): string` takes the values. States are FIPS codes.
    - **Every column the rule reads has to be in the query's select list;** one left out reads as empty and the answer
      falls back to the facility's name without an error.
    - **CloudPCR** has its own mapping (`DemFacilityProjection`, `dem_facility_entries`). It reads `dfacility_02`,
      `sso_display_name`, `registry_state`, `dfacility_09` and `state_codes`: pass `FacilityCrewName::DEM_COLUMNS`. What a
      pick saves on the chart stays `dfacility_02` / the chart name.
    - **Dispatch** has no facility mirror; it reads CloudPCR's `dem_facility_entries` over its `cloudpcr` connection, so
      it uses the same `DEM_COLUMNS` (or `resolve()` where the query aliases columns) and must check that
      `sso_display_name` exists there before selecting it, because CloudPCR may not have migrated yet.
    - **Billing** has its own mapping too (`BillingFacilityProjection`, `facilities` per agency) and publishes nothing:
      claims keep the facility's `name`. Were it ever to show the crews' name, it would have to publish the column and
      also store `registry_state`, a FIPS address state (its `state` is the two letters) and `state_codes`, none of which
      its projection writes; without them the helper can only answer the agency's own name or `name`.

  **Medications and procedures** (sixth and seventh, `MasterData\Medications\MedicationMirror` and
  `MasterData\Procedures\ProcedureMirror` on the shared `CodeLists\CodeListMirror`; SSO side
  `feature/vehicles` + `feature/lists-import-direct`). No app keeps these lists flat (CloudPCR repeats each
  code per state configuration and per level, Drug Tracking hangs products off ingredients), so **the mirror
  is a package-owned table**, one row per code: `sso_medications` / `sso_procedures` (code verbatim,
  code_system, code_type, name, display_name, label, levels, member_levels, only_states as JSON text, source,
  is_active, sort_order, link columns; medications add ingredient_rxcui, is_controlled, dea_schedule,
  is_blood_product). `vendor:publish --tag=sso-master-data-medications` / `-procedures` creates them.
  - **The projection is the bridge** (`CodeLists\CodeListProjection`, bound as `MedicationProjection` /
    `ProcedureProjection`; package default `MirrorOnly*Projection` does nothing): `localItems($company)` is the
    app's list collapsed to one entry per code (`key?`, `code`, `label`, `levels`, `is_active?`,
    `only_states?`, medications `is_controlled`, `dea_schedule`) for the push; `project($company, $items)`
    writes the whole mirrored list into the app after every webhook that changed a row, every batch and every
    resync (never while the entity is off). `tests/Stubs/DemFormularyProjection.php` (+
    `DemMedicationProjection`, `DemProcedureProjection`) is the CloudPCR template;
    `tests/Stubs/DrugTrackingMedicationProjection.php` the Drug Tracking one.
  - Rows without levels stay on the list (a medication with none is stock only); `is_chartable` says which.
    "Only report in" (`only_states`, FIPS, empty = every state) limits a code to some reporting states.
  - **The push may wait for the agency.** The first app to send its list to an empty agency list gets
    `created` + mapping at once (SSO `feature/lists-import-direct`). A later app's new codes wait in the
    agency's review: the push prints `in_review` and the review id. When the agency finishes it, SSO sends
    `{entity}.review_completed` `{review: {id, entity, mapping: {app_slug: [{local_id, sso_id|null}]}}}`,
    applied **even while the entity is off** (`ContinuesPush`); a null sso_id is an entry the agency left out.
    `sso:push-master-data medications --company=X --review=ID` reads the same mapping from
    `GET .../medications/reviews/{id}` when the webhook was missed. Linking needs no local row: a mapped entry
    links the mirror row with that code or creates it from the app's entry (no `sso_updated_at`, so SSO's next
    delivery or the resync replaces it); the projection is not called before the flag is on. The whole list
    goes in one request (SSO takes 500), because a second request from the same app replaces its rows in the
    review; a longer list is refused locally.
  - SSO contract: `GET /api/internal/companies/{id}/{medications|procedures}` -> `{company, medications: [{id,
    code, code_system, code_type, name, display_name, label, source, levels, member_levels, is_chartable,
    only_states, states? (levels per state, below), (ingredient_rxcui, is_controlled, dea_schedule, is_blood_product), is_active, sort_order,
    updated_at}]}`; `POST .../import` `{app_slug, medications: [{local_id, code?, label, levels?,
    is_controlled?, dea_schedule?, only_states?}]}` -> `{created, matched, in_review, invalid, partial?
    [{local_id, name, fields, dropped}], review_id, mapping}`; events `{entity}.created|updated|deactivated`,
    `{entity}.batch_updated` `{medications|procedures: [...]}` and `{entity}.review_completed`.
  - Read side: `MedicationCatalog` / `ProcedureCatalog` (`usableForCompany()`, `chartableForCompany($company,
    $stateFips)`), for apps that read the mirror directly.
  - **Levels per state** (DEV-821; SSO side DEV-835). For an agency that reports to several states each row also has
    `states: [{state (FIPS), is_home, levels, member_levels, is_chartable}]`: only the states the row is reported in,
    home first, the whole set. The plain `levels`, `member_levels` and `is_chartable` are then the first listed state's.
    No `states` key = one set of levels, which is every agency with one state.
    - **Turn it on per app:** `php artisan vendor:publish --tag=sso-master-data-code-list-states`, `migrate`, then
      `sso:resync-master-data medications` and `procedures`. No flag. One migration for both tables, a missing table is
      skipped; it is also in the `-medications` and `-procedures` tags for an app that has neither yet. Without the
      column the key is ignored and everything works as before.
    - Nullable JSON text column **`states`** on `sso_medications` and `sso_procedures`, replaced whole. Null = the payload
      had no key. `[]` is different: the agency reports to several states and this row is reported in none of them.
    - **SSO resends the turned-on rows with an unmoved `updated_at`** (`{entity}.batch_updated`) when a state is added,
      removed or becomes the home state. Only a strictly older timestamp is stale, and the changed `states` makes the row
      `updated`, so it is stored and projected; the same payload twice is `unchanged`. Two such batches delivered out of
      order cannot be told apart by their timestamps; the nightly resync settles it. Turned-off rows are not resent and
      keep their old `states` until they change or the resync runs.
    - Readers: `items()` / `usableForCompany()` / `project($items)` entries carry `states` **only** when the row has it, so
      a one-state agency's entries are what they were. `CodeLists\CodeListItem::inState(array $item, string $stateFips):
      ?array` answers the entry with that state's `levels`, `member_levels` and `is_chartable`, or null when it is not
      reported there, and handles both forms (with no `states` it applies `only_states` and returns the entry as is).
      `chartableForCompany($company, $stateFips)` goes through it; without a state it is unchanged.
    - **CloudPCR's `DemFormularyProjection` (DEV-826)** has to change in `wanted()`: start each item with
      `$item = CodeListItem::inState($item, $state)`, skip null (this replaces its own `only_states` check), and use that
      entry's `levels`. Then drop any level the state's own list does not have: a state still on the home state's levels
      can carry one (Virginia has no Critical Care Paramedic), and SSO sends it as is. Check the level as `levelFor()`
      returns it, against the list `GET /api/internal/nemsis/value-sets` answers SSO with; keep every level when that list
      is empty or cannot be read, and only do this for an item that has `states`, so a one-state agency's file does not
      change. A configuration of a state that no item's `states` names must be left alone, not emptied: the state is no
      longer reported to, and emptying it would drop the groups whose ids give the exported group UUIDs.
      `hasChartableCode()` reads the plain `levels`, which are the first listed state's, so it must also accept an item
      with levels in any of its `states`.
  - Cutover per company (facilities and code lists alike): publish the migration and migrate; bind the
    projection; `sso:push-master-data <entity> --dry-run`, then for real with the flag off; settle what it
    prints (`invalid`, `partial`, `refused`, conflicts) in SSO Settings and, for a code list sent second, wait
    for the agency to finish the review; set the flag; `sso:resync-master-data <entity>`; make the app's
    editor read-only with an "Edit in Settings" link (`{SSO_BASE_URL}/system#facilities`, `#medications`,
    `#procedures`).

  **Personnel** (eighth entity, `MasterData\Personnel\PersonnelMirror`, branch `feature/personnel-mirror`;
  design `/Sites/docs/design/personnel-design.md` §3b/§3c/§3e). NEMSIS dPersonnel, one record per person per
  company; CloudPCR (`dem_personnel` + children) and HR (`personnel_profiles` + children) are the consumers.
  SSO is the editor; apps mirror. Not a name-keyed catalog: the mirror implements `EntityMirror`,
  `SeedsSso` and `Contracts\FetchesSnapshot` itself (no `CatalogMirror`), keyed by SSO user id + company.
  - **The contract apps implement is `Personnel\PersonnelProjection`** (the design's
    `PersonnelMirrorWriter`): `table()` (one row per person per company, `id` + `company_id`),
    `activeColumn()`, `userColumn()` (local users.id or null), `emailColumn()` (match key or null),
    `toColumns($company, $snapshot)` (leave out columns whose snapshot section is absent; JSON as text),
    `written($company, $rowId, $snapshot)` (idempotent extras: CloudPCR's sign-in contact rows, HR's
    `users.name`), `pushColumns()` / `toImport($company, $row)` (snapshot-shaped `user` / `profile` /
    `membership`) and `childTables()`: a `Personnel\PersonnelChildTable` (`table`, `parentColumn`,
    `keyColumns`, `toColumns`, `pushColumns`, `toImport`; `toImport` returning `[]` keeps a row out of the
    push, e.g. HR's driver's licences) each for `licenses`, `practice_levels`, `phones`, `emails`,
    `immunizations`. Before calling it the mirror adds `user.local_id` and, when the divisions mirror can
    translate it, `membership.local_division_id` (absent = leave the local value). The package binds
    `StandardPersonnelProjection` (package-owned `sso_personnel` read model, licences and practice levels as
    JSON text, no children). Templates: `tests/Stubs/DemPersonnelProjection.php` (CloudPCR, incl. the
    `_nv = 7701003` rule for blank nillable recommended elements, D12) and `tests/Stubs/HrPersonnelProjection.php`.
  - The mirror owns: link `sso_user_id` (unique per company), `sso_updated_at` stale guard,
    `sso_link_pending`, the active column (`membership.is_member && is_active`), the user column (never
    taken from another local row that holds the user), division translation, and **child rows reconciled in
    place by SSO child ids** (`sso_license_id`, `sso_practice_level_id`, `sso_phone_id`, `sso_email_id`,
    `sso_immunization_id`; sort_order from SSO's order where the table has it). A linked child SSO stops
    listing is unlinked, deactivated or deleted by the child table's `ChildRowPolicy` (the CloudPCR
    template declares `delete`, the HR template `unlink`); an unlinked local child is adopted by `keyColumns` when exactly one fits,
    otherwise kept (`unlinked_children`). A child list SSO leaves out is not touched.
  - **Adoption:** local user link first (users.sso_id), then email (case-insensitive), exactly one unlinked
    candidate each, **never by name**; two candidates = `ambiguous` (nothing linked or created). A delivery
    only links + pending; a resync or the push mapping confirms. No local row: created for an active member
    (`user_not_found` while `userColumn()` is set and the user is not provisioned yet; `not_member` for
    someone who left). **Never deleted:** `person.deactivated`, an inactive membership in the snapshot, or a
    complete resync that no longer lists a confirmed person turns the active column off. Local people SSO
    never knew (CloudPCR's name-only crew stubs, D3) are never touched (`unlinked_local`).
  - **Per-field partial values:** the snapshot's `pending` `{path: {app_slug: value}}` (paths under
    `user.`, `profile.`, `membership.`) puts this app's kept value over SSO's EMPTY value
    (`PersonnelMirror::withOwnPending()`); SSO's own value wins once it has one; other apps' are never applied.
  - Events: `person.updated` `{company, personnel: <PersonnelSnapshot>, updated_at}` (upsert),
    `person.deactivated` `{company, user: {id}, updated_at}`. Resync walks `GET .../personnel?cursor=`
    (`{company, data, next_cursor}`, 200 a page); a page failing or a cursor not advancing throws and
    changes nothing, and only a complete set turns anyone off.
  - **Login staleness hint:** `/api/user` `companies[].personnel_updated_at` newer than the mirror's
    `sso_updated_at` (or no row yet) queues `Personnel\Jobs\PullPersonnelRecord` after the login commits
    (`GET .../personnel/{ssoUserId}`, login timeout, applied as a delivery). One pull per hint per 5 min
    (`Cache::add`, fails open); every failure is logged, never fails the login. A pending row never pulls.
  - **Write-through:** `PersonnelMirror::writeThrough($company, $ssoCompanyId, $ssoUserId, $patch,
    $actorSsoUserId)` PATCHes `.../personnel/{ssoUserId}` `{patch, source: app_slug, actor_sso_user_id}`
    (SSO's flat keys: `hire_date`, `licenses.{id|new}`, `address`, ...) and applies the answered snapshot at
    once; returns SSO's per-key `results`.
  - Push: `POST .../personnel/import` `{app_slug, personnel: [{local_id, user_sso_id?, is_active, user?,
    profile?, membership? (practice_levels with local_id), phones?, emails?, immunizations?, licenses?}]}` ->
    `{matched, filled, conflicts: [{local_id, name, field, local_value, sso_value}], partial: [{local_id,
    name, fields, kept}], unmatched: [{local_id, name, reason}], invalid, mapping: {local_id: {sso_id
    (SSO user id), updated_at, licenses|practice_levels|phones|emails|immunizations: {child_local_id:
    sso_child_id}}}}`. Every local row is sent; rows SSO cannot match wait in SSO's review.
    **Not on SSO main yet** (nor `personnel_updated_at`, nor snapshot `pending`): see the PR for the spec.
  - Cutover per company (design §3d): bind the projection; publish `sso-master-data-personnel` and migrate;
    push divisions first; CloudPCR `sso:push-master-data personnel --dry-run`, then for real (flag off);
    HR the same; settle `conflicts` / `partial` / `unmatched` in SSO; `SSO_MASTER_DATA_PERSONNEL=true` in
    CloudPCR; `sso:resync-master-data personnel`; DEM golden diff empty; then HR; then switch the editors to
    `writeThrough()`.

  **Agency information, contacts, devices and state configurations** (ninth to twelfth entities: the CloudPCR
  Demographics move to SSO Settings; build spec `/Sites/docs/design/demographics-sso-contracts.md`, plan
  `demographics-to-sso-plan.md`). Registry keys `agency`, `contacts`, `devices`, `state_configurations`; flags
  `SSO_MASTER_DATA_AGENCY|CONTACTS|DEVICES|STATE_CONFIGURATIONS`. **An app whose `config/sso.php` overrides
  `master_data` must list every key it uses**: the override replaces the package array, and a missing key is off.
  - **One shared base, `MasterData\ProjectedMirror`** (on `CatalogMirror`, `SeedsSso`): the row's shape comes
    entirely from a bound `Contracts\RecordProjection` (`table`, `nameColumn` (reports only), `matchColumns`,
    `scope`, `insertColumns`, `fromSso($company, $row)` (pure: adoption reads the match columns through it),
    `written($company, $localId, $row)` (children; idempotent, `Support\ChildRows` helps), `pushColumns`,
    `toSso($company, $row)`). Each entity has its own interface (`Agency\AgencyProjection`,
    `Contacts\ContactProjection`, `Devices\DeviceProjection` + `vehicleColumn()`,
    `StateConfigurations\StateConfigurationProjection`), and the package binds a `Standard*Projection` on a
    package-owned read model (`sso_agency_profiles`, `sso_agency_contacts`, `sso_devices`,
    `sso_state_configurations`: the contract's field names as columns, lists and objects as JSON text, UTC
    instants, every top-level `<field>_nv` in one `not_values` JSON column, only columns the table has).
    `Support\StandardRecordProjection` is that shared default. CloudPCR binds its own over `dem_agencies` (+
    `dem_agency_service_areas`, `dem_agency_year_stats`, `dem_custom_values`), `dem_contacts`, `dem_devices`,
    `dem_configurations` (.10-.17 only); `tests/Stubs/DemAgencyProjection.php` is the agency template.
  - The base owns: link column (`sso_agency_id`, `sso_contact_id`, `sso_device_id`,
    `sso_state_configuration_id`), adoption of an unlinked local row by the projection's match columns (trimmed,
    ignoring case, exactly one candidate; contacts last + first + type, devices serial, state configurations
    state), pending until the push / `--link-by-name` / a resync confirms it, the `sso_updated_at` stale guard,
    turn off never delete (a resync turns off linked rows SSO no longer lists), this app's kept values
    (`pending: {field: {app_slug: value}}` written over SSO's; a kept list is appended;
    `ProjectedMirror::withOwnPending()`), `{record}.created|updated|deactivated` (full row, upsert) and
    `{record}.batch_updated` `{company, ids, <entity>: [rows], updated_at}` (`CatalogMirror::applyBatch()`),
    and the push `{app_slug, <entity>: [{local_id, is_active, ...toSso()}]}` (500 a request) linked through
    `MappingLinker`. SSO's own `name` field reaches the projection untouched (the report name is kept aside).
  - **agency** is a singleton: snapshot `GET .../agency` -> `{company: {id, name, timezone}, agency: {...profile,
    service_areas: [...], year_stats: [...], custom_values: {element_id: {value, nv}}} | null}` (null changes
    nothing); every record carries `company`, because the agency name is `companies.name` and the time zone
    is SSO's IANA `companies.timezone` (the app maps it, e.g. CloudPCR's dAgency.23). Adoption takes the
    company's only local row when unlinked. No on/off column: nothing is turned off, resync reports
    `deactivated=0`. Events `agency.created|updated|batch_updated` (full payload). Push `POST .../agency/import`
    `{app_slug, agency: {local_id, ...}}`, one request (`ImportBatcher` never splits an object with `local_id`);
    SSO is fill-only and answers `conflicts: [{local_id, name, field, local_value, sso_value}]`, printed as the
    field table. A company with no agency row prints "no local agency to send" and sends nothing.
  - **agency states** (DEV-821; SSO side DEV-822): the states an agency reports to and what each one knows it by.
    `agency` in `agency.created|updated|batch_updated` and in the snapshot carries `states`, home state first:
    `[{state (2-digit FIPS), state_name, is_home, state_agency_id, agency_number, agency_name, custom_values:
    {element_id: {value, nv}}}]`. `agency_name` null = that state lists the agency under the company name. The older
    top-level keys are unchanged and stay the home state's; service areas stay in the top-level `service_areas`,
    each with its own `state`.
    - **Turn it on per app** (separate from the agency tag, so an app that does not want the table never gets it):
      with `SSO_MASTER_DATA_AGENCY` on, `php artisan vendor:publish --tag=sso-master-data-agency-states`,
      `php artisan migrate`, then `php artisan sso:resync-master-data agency` to fill it (or wait for the nightly
      resync). No flag of its own and no projection change: `AgencyMirror` writes the table beside whatever
      projection the app binds. An app without the table ignores `states`.
    - Table `sso_agency_states`: `company_id` (local), `state` 2, `state_name`, `is_home`, `state_agency_id`,
      `agency_number`, `agency_name`, `custom_values` (JSON text, null when empty), `sort_order` (SSO's order),
      timestamps; unique `(company_id, state)`. Read it with `Agency\AgencyStates::forCompany($localCompanyId)`
      (SSO's shape, home first, `custom_values` decoded). An empty answer means SSO has not sent them, not that the
      agency reports nowhere: fall back to the agency row.
    - `states` is the whole set, so the company's rows are replaced: matched by state, a kept state keeps its row, an
      unchanged one is not written, a missing one is **deleted** (`ChildRowPolicy`'s `delete` case: a pure mirror
      table the package owns). Keep an app's own per-state data (reporting rules, credentials) in the app's own
      table keyed by company and state, never on these rows or by their id: a state removed and added again gets a
      new row.
    - A payload **without** the `states` key changes nothing; `states: []` clears the company's rows. A stale
      delivery and a pending adoption leave the rows alone. An `unchanged` profile still writes them, because
      they are not columns of the profile and its row comparison cannot see them.
    - Never pushed: `sso:push-master-data agency` sends the home state's values only.
    - An app with a training cloner decides `sso_agency_states` in its `ClonePlan` (not copied: it
      mirrors SSO).
  - **contacts** `GET .../contacts` -> `{company, contacts: [{id, type, nemsis_type, name, first_name,
    middle_name, last_name, title, is_primary, phones: [{number, type}], emails: [{address, type}], address,
    website, medical_director, fellowship_status, sso_user_id, <field>_nv, pending?, is_active, sort_order,
    updated_at}]}`; events `contact.*`.
  - **devices** `GET .../devices` -> `{company, devices: [{id, serial, name, device_types, manufacturer, model,
    purchase_date, source (integration | manual), last_seen_at, vehicle_id, is_active, sort_order,
    updated_at}]}`; events `device.created|updated|deactivated|batch_updated`. `vehicle_id` is translated
    through the vehicles mirror's links like a location's division (null clears, an id not linked here leaves
    the local value); the push sends `vehicle_sso_id` for a confirmed link, else `vehicle_local_id`, so push
    vehicles first. **`Devices\DeviceWriteThrough::send($localCompanyId, $row)`** is the one place an app
    writes into SSO on its own: CloudPCR's Integrations page (Stryker / ZOLL monitor registered or edited)
    sends that one row to `POST .../devices/import` (`source` defaults to `integration`; `vehicle_local_id`
    becomes `vehicle_sso_id` when confirmed). Queued after commit (`Jobs\WriteThroughDevice`, 15 s timeout,
    one try), fail-silent (logs a warning, returns nothing, never holds up a transmission), and a no-op while
    `SSO_MASTER_DATA_DEVICES` is off (the push carries devices before the cutover). The mapping is not applied:
    the `device.*` webhook that follows brings the mirror row.
  - **state_configurations** `GET .../state_configurations` -> `{company, state_configurations: [{id, state,
    protocols, specialty_service_capabilities, billing_status, emd_performed, emd_vendor,
    patient_monitoring_capabilities, crew_call_signs, dispatch_center, dispatch_center_phone, <field>_nv,
    is_active, sort_order, updated_at}]}`; events `state_configuration.*`. Medications, procedures and
    certification levels stay with their own mirrors.
  - Migrations (`vendor:publish --tag=sso-master-data-agency|contacts|devices|state-configurations`) create the
    standard table for an app with none, else add the link column, `is_active` (not for the agency),
    `sort_order` (not for the agency), `sso_updated_at`, `sso_link_pending`, each skipped when present, and a
    unique `{table}_{link}_unique` per company (`Support\MirrorLinkColumns`). Bind the projection first.
  - Trial: the seed sync resyncs these like any enabled mirror and checks SSO's `counts.agency|contacts|devices|
    state_configurations` for the ones this app has on and migrated (`TrialDemographicsTest`); the purge never
    deletes the agency or state configurations, and cleans listed contacts / devices (SSO lists only the
    seeded ones; the owner's contact stays).
  - "Edit in Settings": `Settings\SettingEntity::{Agency, Contacts, Devices, StateConfigurations}` (values
    `agency`, `contacts`, `devices`, `state_configurations`) with `settingsPath()` `/system/agency`,
    `/system/contacts`, `/system/devices`, `/system/state-configuration` and `settingsUrl()` =
    `{SSO_BASE_URL}{path}`; the older cases name their tabs too. SSO's TS `SettingEntity` type must list the
    new values before a settings schema uses them.
  - Cutover per app and entity, in the order agency, contacts, devices (after vehicles), state configurations:
    bind the projection; publish the migration and migrate; `sso:push-master-data <entity> --dry-run`, then for
    real (flag off); settle conflicts in SSO Settings; set the flag; `sso:resync-master-data <entity>`; make
    the app's editor read-only with "Edit in Settings".

  **Units** (thirteenth entity, `MasterData\Units\UnitMirror` on `ProjectedMirror`; SSO side PR #175, plan
  `/Sites/docs/design/units-rotations-plan.md` phase 2). A unit is a staffed position (Medic 1, Engine 3),
  labelled **"Unit/Resource"** on screen (never "Call sign"); it is not a vehicle and links to its usual
  vehicle, home location and division. Registry key `units`, flag `SSO_MASTER_DATA_UNITS`
  (`config('sso.master_data.units')`), publish tag `sso-master-data-units`, "Edit in Settings"
  `SettingEntity::Units` -> `/system/units`.
  - **`Units\UnitProjection`** (extends `RecordProjection`) adds `vehicleColumn()`, `locationColumn()`,
    `divisionColumn()` (local ids the mirror translates through the vehicles / locations / divisions links:
    null clears, an id not linked here leaves the local value; the push sends `*_sso_id` for a confirmed
    link, else `*_local_id`, so push those lists first), `seatTable(): ?Units\UnitSeatTable` (crew seats),
    `accepts($company, $record)` (a unit with no linked or adoptable row that the app cannot hold is
    `skipped`; Fire keeps units under stations) and `pushable($company, $rows)` (rows the push sends; CAD
    leaves out its untouched trial sample). `written()` is redeclared with `int|string $localId`.
    The package binds `StandardUnitProjection` (`sso_units` + `sso_unit_seats`). Apps bind their own over
    their table (CAD `units`, Crew `resources`, Fire `neris_station_units`) before migrating.
  - **Local ids may be uuids** (CAD). `CatalogMirror::localKey()` keeps a non-numeric id as a string through
    `applyImportMapping`, `linkedMap`, `MappingLinker`, `ProjectedMirror::linkByName` and the push; numeric
    ids behave exactly as before. A seat table needs integer parent ids.
  - **Seats** are linked by SSO's seat id (`sso_unit_seat_id`), updated in place, adopted by position, and a
    seat SSO removed is unlinked and stamped `sso_removed_at` (never deleted unless the seat table declares
    `DeclaresChildRowPolicy`). The qualification is translated through the qualifications links (unknown =
    null); the push sends `qualification_sso_id` and SSO's `mapping.{local_id}.seats` links them. A unit
    whose only change was a seat reports `updated`; the resync adds `unlinked_seats`.
  - SSO contract: `GET .../units` -> `{company: {id, division_label, timezone}, units: [{id, uuid, name,
    display_name, unit_type(_name), level_of_care(_name), capabilities, vehicle_id, vehicle {id,
    unit_number, call_sign}, location_id, location {id, name}, division_id, division {id, name}, crew_size,
    seats: [{id, uuid, position, label, qualification_id, qualification_name, sort_order}], source_app,
    is_active, sort_order, updated_at}]}`; `POST .../units/import` `{app_slug, units: [{local_id, uuid?, name,
    display_name?, unit_type?, level_of_care?, capabilities?, crew_size?, is_active?, vehicle_sso_id? |
    vehicle_local_id?, location_*?, division_*?, seats?: [{local_id, position?, label,
    qualification_sso_id?}]}]}` (500 max) -> `{created, matched, filled, partial, refused, invalid,
    conflicts, unresolved_vehicles, unresolved_locations, unresolved_divisions, mapping: {local_id: {sso_id,
    updated_at, seats: {local: sso}}}}`. SSO matches this app's earlier link, then the name (trimmed, spaces
    collapsed, ignoring case), fill-only. Unit types are SSO's fixed list (ambulance, engine, ladder, rescue,
    supervisor, wheelchair_van, command, support, other); SSO maps common app words. Names are cut at 100 on
    push. Events `unit.created|updated|deactivated` (full row) and `unit.batch_updated` `{units: [...]}`.
  - Trial purge: `units` is cleaned first; the default policy deletes only `sso_units` rows (with their
    seats) and deactivates units in an app's own table; a vehicle, location or division a remaining unit
    names is deactivated, not deleted.
  - Cutover per app: bind the projection; publish `sso-master-data-units` and migrate; push divisions,
    locations, vehicles; `sso:push-master-data units --dry-run`, then for real (flag off); settle conflicts in
    SSO Settings > Units (Review differences); set the flag; `sso:resync-master-data units`; make the app's
    unit editor read-only with "Edit in Settings".
- **Rotations mirror** (`MasterData\Rotations`, units-rotations plan phase 4, SSO PR #176). A rotation is a
  repeating day cycle (`cycle_days`, `anchor_date` = company-local "day 1") with blocks (`day_index`,
  `start_time` HH:MM naive wall clock or null, `duration_minutes` or null, `span_days` or null), assigned to units and people
  (`assignable_type` unit|user, `start_day_index` = **the cycle day the assignee is on at the anchor date**,
  `starts_on`, `ends_on`). Registry key `rotations`, flag `SSO_MASTER_DATA_ROTATIONS`, publish tag
  `sso-master-data-rotations`, `SettingEntity::Rotations` -> `/system/rotations`.
  - `RotationMirror` on `ProjectedMirror` over the bound `RotationProjection` (default
    `StandardRotationProjection` on `sso_rotations`). Blocks and assignments always live in the package's
    `sso_rotation_blocks` / `sso_rotation_assignments` (`RotationChildTable`), linked by SSO's child ids,
    updated in place and **deleted** when SSO drops them (pure mirrors; `ChildRowPolicy::delete()`): a
    stale assignment would put a unit on duty that SSO took off. Assignments keep SSO's `sso_unit_id` /
    `sso_user_id`; readers match them to the units mirror link and `users.sso_id`.
  - Events `rotation.created|updated|deactivated` (full row with blocks and assignments; a block or
    assignment edit in SSO re-sends its rotation) and `rotation.batch_updated` `{rotations: [...]}`. The
    `company` block carries `timezone`; the mirror does not store it, readers pass the app's synced
    `companies.timezone`.
  - Push: `RotationProjection::pushRotations()` supplies the rows (not the mirror table; `sso_rotations` rows
    ARE SSO's) and `linkPushed()` records each mapping (Crew: `shift_templates.sso_rotation_id`). The
    standard projection pushes nothing. SSO's `unresolved_units` is printed as a table.
  - `Unified\SsoClient\Rotations\RotationCalendar` is SSO's `App\Support\Rotations\RotationCalendar` copied
    unchanged plus UNI-2452's days-only additions (D6: a block ends at start wall clock + duration as wall clock; `elapsed_minutes` is the real
    length). `tests/Fixtures/rotations/golden.json` is SSO's file byte for byte and
    `tests/Unit/Rotations/RotationCalendarTest.php` runs it: change both repos together or not at all.
  - `Rotations\MirroredRotations` reads the mirror for one local company: `options()` (picker rows with
    SSO's pattern summary), `rotation()`, `windows($company, $from, $to, $tz, unit|user|rotation)` (active
    rotations and assignments only, SSO ids on every window) and `patternWindows()` (a rotation run with a
    start day of the caller's own, Crew templates), plus `all($company)` (every rotation in `rotation()`'s
    shape in three queries, for callers that would otherwise loop `rotation()`). It returns nothing while
    the entity is off. `available()` probes the schema once per instance (UNI-1378: a per-rotation loop
    paid four information_schema queries per call).
  - Trial purge: `rotations` is cleaned before `units`; sample rotations are deleted with their children.
  - Calendar tint (UNI-1226): the contract carries `color` (`#rrggbb` or null; anything else is stored as
    null) and `show_on_calendar` (bool, absent = false). The standard projection maps both onto
    `sso_rotations`, so a change to either reports `updated`; `MirroredRotations::options()` / `rotation()`
    return them and a push row may carry them (Crew Scheduling reads them to tint its calendars). Fresh
    installs get the columns from the create stub; an app that already published
    `create_or_extend_rotations_mirror` (Crew, CAD, Fire) picks up the separate guarded stub
    `2026_10_27_100000_add_color_and_calendar_to_rotations_mirror` with
    `php artisan vendor:publish --tag=sso-master-data-rotations` then `php artisan migrate` (publishing
    skips files already present, so only the new stub lands), then `sso:resync-master-data rotations` to
    fill the new columns. A new rotation column always ships as a new stub under the same tag; never edit
    the published create stub expecting apps to see it.
  - Days-only rotations (UNI-2452, decision 2026-12-07): a rotation is the DAYS a pattern works; Crew
    Scheduling templates own shift times. A block may arrive with no `start_time` / `duration_minutes`
    and with `span_days` (1..4, calendar days one turn covers). Stub
    `2026_12_07_100000_allow_rotation_blocks_without_times` (same tag) makes both time columns nullable
    and adds `span_days`: loosening only, no row rewritten, a no-op without the blocks table. After it a
    timeless block is stored with null times (never `00:00` / 0, which expanded to a zero-length window at
    midnight or vanished); before it the mirror still falls back to `00:00` / 0 so the delivery lands.
    Blocks with a time are stored exactly as before, and `span_days` is null unless SSO sends 1..4.
  - `RotationCalendar::windows()` skips blocks without a time and is otherwise unchanged.
    `RotationCalendar::onDays($rotation, $assignment, $from, $to)` lists every on-duty local date
    (`date`, `day_index`, `label`, `span_days`), timed or not, with the same cycle day and assignment
    bounds and no time zone; `span_days` = given, else `ceil(duration_minutes / 1440)` min 1, else 1, and
    a turn that started before `$from` and still covers it is listed. Readers: `MirroredRotations::days()`
    (windows()'s filters, no time zone) and `patternDays()`. Block rows from `rotation()` / `all()` carry
    nullable `start_time` / `duration_minutes` plus `span_days`. The golden file gained timeless `cases`
    and a `day_cases` list; SSO's copy of the calendar and fixture follows in UNI-2455.
- **Other agencies mirror** (`MasterData\OtherAgencies\OtherAgencyMirror` on `ProjectedMirror`, modeled on
  contacts; Non-Agency Crew work, Pine Grove 2026-11). SSO's agency-owned list of the agencies its crews work
  with (mutual aid, intercepts), picked from the state's agency list or added by hand, edited in SSO
  `/system` > Agency lists > Other agencies. Registry key `other_agencies`, flag
  `SSO_MASTER_DATA_OTHER_AGENCIES`, publish tag `sso-master-data-other-agencies`, link column
  `sso_other_agency_id`, `SettingEntity::OtherAgencies` -> `/system/other-agencies`.
  - Snapshot `GET .../other_agencies` -> `{company, other_agencies: [{id, uuid, name, state, state_agency_id,
    agency_number, service_type, is_active, sort_order, updated_at, source}]}` (`source` is `state_list` when
    `state_agency_id` is set, else `manual`; not stored). Events `other_agency.created|updated|deactivated`
    (`{company, other_agency: {...}, updated_at}`) and `other_agency.batch_updated` (`{company,
    other_agencies: [...], updated_at}`, like `facility.batch_updated`). Push `POST .../other_agencies/import` `{app_slug, other_agencies:
    [{local_id, is_active, name, state, state_agency_id, agency_number, service_type, uuid}]}`.
  - Adoption and SSO's import dedupe both key on name + state (trimmed, ignoring case): a row with the same
    name in another state is a different agency.
  - The package binds `StandardOtherAgencyProjection` on `sso_other_agencies` (`company_id`,
    `sso_other_agency_id`, `uuid`, `name` 200, `state` 2, `state_agency_id` 50, `agency_number` 50,
    `service_type` 10, `is_active`, `sort_order`, `sso_updated_at`, `sso_link_pending`, timestamps). CloudPCR
    uses it as is (no `dem_` table); its Non-Agency Crew rows point at it.
  - **`OtherAgencyMirror::pushRow(int $localCompanyId, int $localId): ?int`** pushes ONE row the app created
    itself (a chart picks an agency from the state list before SSO has it) through the same import endpoint
    and applies the returned mapping. Returns the SSO id (or the existing one when already linked, without a
    request), or null when the row is not that company's, the company has no `sso_company_id`, SSO is
    unreachable or answers an error (15 s timeout), or the link is refused (another row holds that SSO id).
    It never throws; it logs a warning and leaves the row unlinked, and the next resync adopts it by name +
    state. Call it after the local row is committed, never inside the chart save transaction.
