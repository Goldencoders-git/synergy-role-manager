# Phase 4 — Final QA, Permission Matrix & Release Readiness

**Plugin:** Synergy Role Manager (`synergy-role-manager`) · **Version under review:** 1.1.13
**Repository:** `D:\wamp64\www\wordpressProjects\wp-content\plugins\synergy-role-manager`
**Branch / HEAD:** `main` / `f26a772045daee2c2f70720e33ed92fa79d985fd`
**Date:** 2026-11-16 · **Environment:** PHP 8.2.27 (CLI), PHPUnit 9.6.38, Node 26.13.1, npm 12.2.2, webpack 5.107.2

**Boundary compliance:** no commit, push, publish, upload, deploy or release; no production database
touched; no cluster/browser-binary installs; every test ran against the PHPUnit WordPress doubles; the
Release Candidate was assembled **outside** the working tree. Nothing was reset, cleaned, stashed or
discarded. `.phpunit.result.cache` was not written (mtime still `2026-11-14 04:55:40`, all runs used
`--do-not-cache-result`).

Evidence files (this phase): [`docs/phase4-evidence/`](phase4-evidence/)

---

## A. Status of the original 24 findings

Status vocabulary: **VERIFIED** (behaviour confirmed against current code + passing tests),
**PARTIALLY VERIFIED** (approved behaviour holds, with a demonstrated residual case), **NOT FIXED**,
**CONFLICTS WITH APPROVED DECISION**.

| ID | Finding (short) | Status | Production file(s) | Decisive test evidence |
|---|---|---|---|---|
| AUD-01 | PHP floor / metadata disagreement | VERIFIED | `synergy-role-manager.php`, `composer.json`, `readme.txt` | `MetadataConsistencyTest` (4 tests: header/readme `Requires PHP: 8.2`, no PHP 7.x claim, `Version`=`Stable tag`, union-type usage proves the floor) |
| AUD-02 | REST Boolean coercion (`"false"` granted) | VERIFIED | `src/Core/InputValidator.php`, `MatrixController`, `RollbackService` | `InputValidationContractTest` (13), `MatrixBulkUpdateContractTest`, `RollbackIntegrityTest` (string-`false` revoke cases) |
| AUD-03 | Baseline `is_core` / label validation | VERIFIED | `src/Rest/AttributionController.php`, `CoreBaselineReference` | `InputValidationContractTest`, `AttributionRestContractTest`, `BaselineValueContractTest`, `LegacyBaselineOverrideContractTest` |
| AUD-04 | Settings validation & persistence honesty | VERIFIED | `src/Rest/SettingsController.php` | `InputValidationContractTest` (no-op vs storage failure, re-read verification) |
| AUD-05 | Rollback HTTP status mapping | VERIFIED | `src/Rest/AuditController.php`, `Audit/RollbackService.php` | `RollbackRestStatusContractTest` (8 tests: 503/404/409/403/400/200) |
| AUD-06 | Rollback audit logging | VERIFIED | `Audit/RollbackService.php`, `Audit/AuditLogger.php` | `RollbackRestStatusContractTest`, `AuditEntriesContractTest` |
| AUD-07 | Attribution read collapsed storage failure | VERIFIED | `Rest/AttributionController.php`, `Tracking/AttributionResolver.php` | `AttributionCoverageContractTest`, `SchemaRecoveryTest` |
| AUD-08 | Duplicated capability Boolean handling | VERIFIED | `Rest/RolesController.php` (+`InputValidator`) | `InputValidationContractTest`, `RolesUpdateContractTest`, `PermissionMatrixContractTest` |
| AUD-09 | Ambiguous `md5` identity hash | VERIFIED | `src/Core/Identity.php`, `Core/Database.php` | `IdentityHashContractTest` (11 tests incl. legacy ambiguity + NULL≠`''`) |
| AUD-10 | `get()` merged storage failure with miss | VERIFIED | `Rules/RuleRepository.php`, `Rest/RulesController.php` | `RuleRepositoryTest`, `RulesControllerContractTest` |
| AUD-11 | Inactive allow rule denied | VERIFIED | `Rules/RuleEngine.php` | `RuleEngineTest` (inactive-allow skip) |
| AUD-12 | Cleanup ignored DELETE failure | VERIFIED | `src/Core/Cleanup.php` | `CleanupRetentionContractTest` (6) |
| AUD-13 | `invalidate_cache()` ran full reconcile | VERIFIED | `Tracking/AttributionResolver.php`, `CoreBaselineReference` | `AttributionEvidenceTest`, `LifecycleReconciliationTest` |
| AUD-14 | Backtrace INSERT unchecked | VERIFIED | `Tracking/BacktraceTracker.php` | `BacktraceAttributionTest` |
| AUD-15 | Protection guard only on some paths | VERIFIED | `src/Core/ProtectedTargets.php` + all mutation paths | `RollbackProtectionTest`, `RollbackOwnershipTest`, `OwnershipGateTest`, `RuleEngineTest`, `PermissionMatrixContractTest` (forged-lease denial) |
| AUD-16 | Missing resources → wrong envelope/200 | VERIFIED | `Rest/AttributionController.php`, `RulesController.php`, `CoreBaselineReference` | `AttributionRestContractTest`, `RulesControllerContractTest`, `DeleteRuleAuditTest` |
| AUD-17 | One `WP_User_Query` per role | VERIFIED | `Rest/RolesController.php` (`user_counts_by_role`) | `RoleCountAggregationTest` (5 tests: one-shot, empty, absent role, unreadable→fallback, pagination) |
| AUD-18 | GET `/attribution` performed writes | VERIFIED | `Rest/AttributionController.php` | `AttributionCoverageContractTest::test_get_is_read_only_and_creates_no_rows`, `AttributionSeedTest`, `SchemaRecoveryTest` |
| AUD-19 | Duplicate identities possible / silently merged | VERIFIED | `Core/Database.php` (Stop-All migration) | `IdentityHashContractTest::test_duplicate_rows_…`, `test_byte_identical_duplicate_rows_…`, `test_duplicate_in_one_table_causes_no_partial_mutation_in_the_other`; Phase 3 real MySQL/MariaDB runs |
| AUD-20 | Uninstall destroyed ownership evidence | VERIFIED | `uninstall.php` | `UninstallContractTest` (7 incl. reinstall lifecycle); code read confirms `arm_owned_roles` preserved on single-site **and** every network site |
| AUD-21 | Pagination division-by-zero / `LIMIT -5` | VERIFIED | `Audit/AuditLogger.php` | `AuditEntriesContractTest::test_non_positive_pagination_is_clamped_not_fatal` |
| AUD-22 | Index width / missing indexes | VERIFIED | `Core/Database.php` | `SchemaIndexLimitTest`, `SchemaColumnGuardTest`, Phase 3 EXPLAIN captures (`explain-mysql-9.1.0-shipped.txt`, `explain-mariadb-11.5.2-shipped.txt`) |
| AUD-23 | Duplicated policy/identifier definitions | VERIFIED | `Core/InputValidator.php`, `Rules/RuleRepository.php`, `Core/Identity.php` | `RuleRepositoryTest`, `RuleEngineTest`, `InputValidationContractTest`, `BaselineHelperCompatibilityTest` |
| AUD-24 | Rollback could delete an externally re-created role | **PARTIALLY VERIFIED** | `Core/OwnedRoleRegistry.php`, `Audit/RollbackService.php`, `Rest/RolesController.php` | `RollbackIntegrityTest` (6 AUD-24 tests) + `docs/phase4-evidence/aud24-realistic-race.txt` — see §E.1 |

No finding is NOT FIXED and none is recorded as CONFLICTS WITH APPROVED DECISION in code. One
**documentation** conflict exists (§D.4, changelog wording about duplicate identities); it does not
change behaviour.

AUD-01…AUD-06 were re-read in `docs/FINAL-REMEDIATION-REPORT-1.1.13.md` and their tests re-run green;
AUD-07…AUD-24 were reconciled row by row against the current source and the suite.

---

## B. Permission test matrix

### B.1 What the plugin actually owns

There is exactly **one** user-authorisation decision in the plugin —
`RestServer::check_permission()` → `current_user_can('manage_options')`, used as the
`permission_callback` of every route. WordPress core owns two other layers:

1. **authentication**, and
2. **user → effective capability resolution** (`WP_User::allcaps`: union of every assigned role's
   granted capabilities plus the user's own direct capabilities).

The supplemental suite therefore models those two core layers faithfully (documented in the test
header) and asserts the *interaction*, which is where false-allow/false-deny bugs live.

### B.2 Capability provenance (user × role combinations)

| # | User's grants | Expected | Actual | Test |
|---|---|---|---|---|
| 1 | single `administrator` role with `manage_options` | allow | allow | `test_gate_accepts_manage_options_from_every_legitimate_grant_path` |
| 2 | two roles, only the second grants it | allow | allow | same |
| 3 | direct user capability only (no role) | allow | allow | same |
| 4 | role + direct capability | allow | allow | same |
| 5 | no roles, no direct caps | deny | deny | `test_gate_denies_everything_that_is_not_the_exact_capability` |
| 6 | ordinary role (`read`) | deny | deny | same |
| 7 | several roles, none grants it | deny | deny | same |
| 8 | misspelled `manage_option` | deny | deny | same |
| 9 | different case `Manage_Options` (WP caps are case-sensitive) | deny | deny | same |
| 10 | role stores `manage_options => false` | deny | deny | same |
| 11 | direct cap `manage_options => false` | deny | deny | same |
| 12 | grant in one role, explicit `false` in a sibling role | allow (union) | allow | `test_a_capability_absent_from_a_sibling_role_does_not_veto_the_grant` |

No role-name, primary-role or “first role” logic is applied by ARM — a capability granted by any
legitimate path opens the gate, and nothing else does.

### B.3 REST layering (authentication → permission_callback → callback)

| # | Actor | Payload | Expected | Actual | Test |
|---|---|---|---|---|---|
| 1 | logged out | valid create | 401 `rest_not_logged_in` | 401 | `test_gate_refuses_before_validation_and_mutates_nothing` |
| 2 | logged in, no `manage_options` | valid create | 403 `rest_forbidden` | 403 | same |
| 3 | logged in, no `manage_options` | **invalid** create (`bad.key`, empty name) | 403 (not 400 → no validation oracle) | 403 | same |
| 4 | admin | invalid key charset | 400 `arm_invalid_params` | 400 | `test_authorised_but_invalid_input_is_400_and_mutates_nothing` |
| 5 | admin | blank display name | 400 | 400 | same |
| 6 | admin | capability `"maybe"` | 400, role not created | 400 | same |
| 7 | admin | rename + invalid cap key on an owned role | 400, **rename not persisted**, no audit row | 400 | same |
| 8 | admin | valid create → update → delete | 201 → 200 → 200, ownership + generation stamped | as expected | `test_authorised_and_valid_requests_succeed_end_to_end` |
| 9 | admin | update/delete unknown role | 404 `arm_role_not_found` | 404 | `test_missing_target_role_is_404_for_writes_and_skipped_in_the_matrix` |
| 10 | admin | matrix row for unknown role | 200, `applied 0`, `skipped 1` | as expected | same |
| 11 | admin | matrix batch with one invalid identifier | 400 `arm_invalid_identifier`, **no** row applied, no audit | as expected | `test_matrix_invalid_row_rejects_the_whole_batch_without_writes` |
| 12 | admin | 191-char role key / 192-char role key | 201 / 400 | as expected | `test_role_key_length_boundary_is_enforced_without_partial_writes` |

### B.4 Protected-role and ownership nesting

| # | Nested condition | Expected | Actual | Test |
|---|---|---|---|---|
| 1 | forged ownership lease naming `administrator` **and** admin `delete_role` | 403 `arm_protected_role`, role intact (protected policy asked first) | as expected | `test_forged_ownership_lease_cannot_unprotect_the_administrator_role` |
| 2 | same lease **and** matrix revoke of `manage_options` | row refused (`protected_role`), capability intact | as expected | same |
| 3 | same lease **and** `update_role` revocation | 403, capability intact | 403 | same |
| 4 | authorised admin, unowned third-party role (`update`/`delete`/matrix) | 403 `arm_not_role_owner` / `not_role_owner`, zero mutation | as expected | `test_authorised_but_unowned_role_is_denied_without_mutation` |
| 5 | **released** lease for that key | still 403 (history is not ownership) | 403 | same |
| 6 | ARM-owned custom role, matrix revoke | applied, persisted as `cap => false` | as expected | `test_protection_is_exact_and_owned_custom_roles_stay_writable` |
| 7 | neighbouring key `administrator_2` (owned) | deletable — protection is exact, not a prefix match | 200 | same |
| 8 | read (`get_role`, `list_roles`) of a foreign role | 200 — ownership gates writes only | 200 | `test_reading_a_foreign_role_is_allowed` |

Coverage is a representative decision table, not a Cartesian product: both false-allow (rows 1–5) and
false-deny (rows 6–8, plus B.2 row 12) directions are pinned.

---

## C. New and changed tests

| File | Change | Purpose |
|---|---|---|
| `tests/phpunit/PermissionMatrixContractTest.php` | **new** (13 tests, 76 assertions) | The matrix above: capability provenance, REST layering (401/403 before 400), protected-role nesting, ownership nesting, reads, identifier boundary, atomic matrix validation |
| `tests/phpunit/AttributionRestContractTest.php` | +55 lines (1 test) | F-02A production duplicate-write path for a **baseline** row: engine 1062 on an existing identity → 503 `arm_baseline_add_failed`, no second row, existing row/provenance untouched |
| `docs/phase4-evidence/verify-aud24-race.php` | new (evidence script, not part of the suite) | Reproduces the two AUD-24 residual windows against the real classes + doubles |
| `docs/phase4-evidence/build-rc.py` | new | Reproducible RC packaging with the archive contract (prefix, forward slashes, no dir entries, required/forbidden content) |

The previously existing additions from earlier phases (`Identity.php`, `InputValidator.php`,
`ProtectedTargets.php`, `RoleCountAggregationTest`, `IdentityHashContractTest`, …) are untouched.

Existing infrastructure was reused throughout (`bootstrap.php` doubles, `ARMTestWPDB`, `ARMTestRole`,
`WP_REST_Request/Response/Error`, `test_reset()` fixtures). No new framework, no Playwright/Jest, no
browser binaries.

---

## D. Test commands, counts and environment

| Command | Result |
|---|---|
| `php vendor/bin/phpunit --do-not-cache-result` | **OK (507 tests, 2841 assertions), exit 0** — `phpunit-full.txt` |
| `php vendor/bin/phpunit --do-not-cache-result --filter "UninstallContractTest\|RollbackIntegrityTest\|RollbackOwnershipTest\|RollbackProtectionTest\|RoleCountAggregationTest\|OwnershipGateTest\|PermissionMatrixContractTest\|IdentityHashContractTest\|SchemaIndexLimitTest\|AttributionRestContractTest\|BaselineCaptureSemanticsTest"` | **OK (134 tests, 741 assertions), exit 0** — `phpunit-phase3-phase4-focused.txt` |
| `php -l` over `src/**.php`, `synergy-role-manager.php`, `uninstall.php` | **29 files, 0 syntax errors, exit 0** — `php-lint.txt` |
| `npm run build -- --output-path <staging>/dist` (production) | **exit 0**, webpack 5.107.2, 3 size warnings only — `npm-build.txt` |
| `php docs/phase4-evidence/verify-aud24-race.php` | 7 checks executed, output archived — `aud24-realistic-race.txt` |

Suite growth from Phase 3: 493 → 507 tests, 2757 → 2841 assertions (exactly the 13 + 1 new tests and
their 76 + 8 assertions). Full-suite runtime 0.57 s.

### D.1 Frontend layers

* **Build:** green (§D). Production bundle: `app.js` 1,194,453 B, `app.css` 434 B, `app.asset.php`
  125 B, `app.js.LICENSE.txt` 1,181 B. No source maps in production output (`devtool:false`).
* **Component/E2E (Cypress):** **NOT RUN — environment limitation.** No Cypress binary is installed
  (`~/AppData/Local/Cypress/` holds only `Cache/`); the recorded install attempt
  (`cypress-install.log`) failed its own checksum/size validation, and `cypress.config.js`'s E2E layer
  additionally requires a running WordPress site (`APP_URL: http://projects.test`) that is not part of
  this task. Downloading a ~250 MB browser runtime and provisioning WordPress were explicitly out of
  scope, so these two layers are reported as unverified rather than as passing.

**Update (2026-11-17, 1.1.14 User Guide QA):** the limitation above no longer applies. The Cypress
binary in the machine's cache verifies, the local WordPress site is running, and both layers were
executed with the already-installed Chrome (no browser or test infrastructure was added):

| Command | Result |
|---|---|
| `npx cypress run --component --browser chrome` | **65 / 65 passing**, 10 specs, exit 0 |
| `npm run test:e2e` | **49 / 49 passing**, 8 specs, exit 0 |
| `npm run build` | **exit 0**, 3 pre-existing size warnings, 12 guide images emitted |
| `npm run test:php` | **OK (507 tests, 3135 assertions)**, exit 0 |

`cypress verify`'s Electron smoke test still hangs, which is why the runs select Chrome explicitly
(`KNOWN-ISSUES.md` KI-11).

### D.2 Database evidence and its limits

* Real-engine evidence is the Phase 3 capture set (MySQL 9.1.0 and MariaDB 11.5.2, disposable
  `arm_conc_*`/`arm_verify*` schemas, separate `proc_open` processes, 36/36 concurrency checks, 43
  corrective checks, EXPLAIN captures). It is retained as-is with its stated limitation: same-host,
  process-level concurrency, not barrier-synchronised, no multi-host locking guarantee.
* This phase added **no** new live-database work; everything new ran on the doubles.

---

## E. Focused Phase 4 checks (the four mandated items)

### E.1 AUD-24 — generation identity in realistic execution · **PARTIALLY VERIFIED**

Verified (passing): the generation token lives **inside** the role entry and rollback requires the live
entry to carry the exact token recorded in the audit row. Externally re-created roles with different
contents are refused as `conflict`, roles with no token/evidence as `forbidden`, capability edits keep
the token, and the legitimate generation still rolls back (`RollbackIntegrityTest`, 6 tests).

The script `verify-aud24-race.php` then reproduced two residual windows the unit tests do not model
(`aud24-realistic-race.txt`, all checks executed):

* **CONTROL 1** genuine create → rollback deletes the role ✔
* **CONTROL 2** external re-creation with **different** contents → `conflict`, role untouched ✔
* **A. create-request window** — `create_role` does `add_role()` → `register()` →
  `establish_generation()`. If an external actor removes and identically re-creates the key *between*
  `add_role()` and the stamp, `establish_generation()` stamps the **foreign** entry, and a later
  `create_role` rollback deletes it (demonstrated: `success=true`). This is the sequence the phase
  brief asked about; it is a real (if microsecond-scale) gap.
* **B. interactive-delete window** — ARM created + stamped + leased a role; later an external actor
  removes and identically re-creates it. The lease is still live and
  `RolesController::delete_role()` consults **only** the lease, so a user-initiated delete removes the
  re-created role (demonstrated: HTTP 200). Window here is days/weeks, not microseconds.

Why this is reported rather than patched:

* **Window A cannot be closed with WordPress's data model.** Core has no generation counter; the
  stamp itself *defines* the generation. An identical re-creation before the stamp is, in principle,
  indistinguishable. A content precondition inside `establish_generation()` (refuse to stamp when the
  live entry's name/capabilities differ from what this request wrote) would only narrow the
  *non-identical* case, which the fingerprint already catches at rollback time.
* **Window B changes approved behaviour.** Gating `delete_role()` on the recorded token would make every
  pre-Phase-3 owned role (no token) undeletable — a product-visible fail-closed change that the approved
  scope does not authorise.

**Smallest safe correction (proposed, NOT implemented — needs owner approval):** in
`RolesController::delete_role()`, after the ownership check, compare
`OwnedRoleRegistry::current_generation()` with `recorded_generation()` **only when a token is recorded**,
returning `409 conflict` on mismatch; roles with no recorded token keep today's lease-only behaviour.
Impact: one extra read on the delete path, one new 409 branch, no change for pre-Phase-3 roles. Window A
remains by design and must be documented.

### E.2 AUD-20 — uninstall/reinstall preserves roles and ownership evidence · **VERIFIED**

`uninstall.php` drops only the six ARM tables and deletes `arm_db_version`, `arm_settings`,
`arm_baseline_captured`, `arm_schema_error` — it never deletes or rewrites a role, a capability, or the
`arm_owned_roles` ledger, on single-site **and** for every network site. Because the ledger survives,
plugin-created (`registered`), released (`__released`) and never-owned keys stay distinguishable after a
reinstall; there is no adoption path, so nothing can be mislabelled as adopted. `UninstallContractTest`
(7 tests) exercises uninstall with/without cleanup and the reinstall lifecycle. No new adoption feature
was added.

### E.3 F-02A — production duplicate-write path · **VERIFIED for the write paths that exist**

* `AttributionResolver::insert_attribution_row()` — on a rejected insert it distinguishes a driver 1062
  **with** a matching three-field identity (idempotent no-op: existing row returned unchanged, no hash
  rewrite, no overlay) from a duplicate key mapping to a **different** identity (integrity error) and
  from any other storage failure (logged, not claimed as success).
  Covered by `SchemaIndexLimitTest::test_rejected_duplicate_insert_leaves_the_existing_row_unchanged`
  and the hash-collision test at `SchemaIndexLimitTest:450`.
* `CoreBaselineReference::capture_initial_baseline()` — identity-deduplicated re-capture
  (`BaselineCaptureSemanticsTest`), and `add_manual_entry()` → **new test this phase**: 1062 on an
  existing identity yields 503 + no second row + no rewrite.
* Stop-All migration remains: any historical duplicate, byte-identical included, aborts before any
  mutation (`IdentityHashContractTest`, real engines in Phase 3).
* **Limitation:** there is no REST/API path that inserts *raw identity rows* beyond those two services;
  no other write path exists to verify, so nothing is claimed for one.

### E.4 AUD-17 — role counts and pagination · **VERIFIED**

`user_counts_by_role()` calls `count_users()` once and builds **zero** `WP_User_Query`
(`RoleCountAggregationTest` asserts `WP_User_Query::$instances === 0` for one-shot, empty, absent-role
and pagination cases; unreadable aggregation falls back to one query per role with the same numbers and
shape). Pagination is opt-in (`per_page`/`page`, capped at 100, validated to 400 on nonsense), so the
unpaged response array stays byte-identical for existing clients. No new EXPLAIN was produced for
`count_users()` (it is a core aggregate); the existing EXPLAIN evidence covers the audit/identity
queries.

---

## F. Release readiness checklist

| Item | Result | Evidence |
|---|---|---|
| Plugin header name/version | `Synergy Role Manager` / `1.1.13`; `ARM_VERSION` 1.1.13 | header read + `MetadataConsistencyTest` |
| Version agreement header ↔ `readme.txt` `Stable tag` | `1.1.13` = `1.1.13` | `MetadataConsistencyTest::test_release_version_agrees_…` |
| PHP requirement | `Requires PHP: 8.2` (header + readme), `composer.json` `>=8.2`, no 7.x claim | `MetadataConsistencyTest` |
| WordPress requirement | `Requires at least: 5.8`, `Tested up to: 7.1` | header/readme read |
| Changelog / release notes present | 1.1.13 entry present — but two inaccuracies, see §G | `readme.txt` |
| Translation files | `languages/advanced-role-manager.pot` (67 msgids) ships; **no** `.po/.mo` | inspected |
| Production dependencies | none at runtime; `vendor/` optional thanks to the PSR-4 fallback autoloader in the main file | main file read |
| Built frontend assets required + present | `app.js`, `app.css`, `app.asset.php`, `app.js.LICENSE.txt` — built from source this phase | `npm-build.txt` |
| Dev-only content excluded from package | no `assets/src`, `tests/`, `cypress/`, `node_modules/`, `vendor/`, `docs/`, `*.map`, lock/composer/webpack files | RC validation output |
| Secrets / local paths in package | none (scanned packaged text for `D:\wamp64`, `localhost`, `127.0.0.1`, `DB_PASSWORD`, api-key literals) | RC scan |
| Clean install behaviour | Activator/Database contracts green (`SchemaRecoveryTest`, `BaselineCaptureSemanticsTest`, `LifecycleReconciliationTest`); real-engine DDL verified in Phase 3 | suite |
| Upgrade behaviour | version-guarded `maybe_upgrade` + idempotent migration green (`SchemaRecoveryTest`, `IdentityHashContractTest`); real engines in Phase 3 | suite |
| Uninstall preserves user data | roles/capabilities untouched, `arm_owned_roles` preserved | `uninstall.php` + `UninstallContractTest` |
| Security/permission checks | single shared `manage_options` gate on every route, ownership + protected-role layers, atomic validation | §B, `RestAuthorizationContractTest` |
| **Full WordPress install/upgrade smoke test** | **NOT PERFORMED** — no disposable WordPress instance was provisioned (out of scope); install/upgrade verified at the contract + real-DDL level only | limitation |
| **Cypress component/E2E** | **Executed 2026-11-17** — 65/65 component and 49/49 E2E green (the earlier NOT RUN finding is kept in §D.1 for the record) | §D.1 update |

---

## G. Known issues found during this review (not fixed — outside the approved scope)

1. **`readme.txt` changelog contradicts approved F-02A (documentation only).** Line 68 says
   duplicate identities "…به‌صورت قطعی و گزارش‌شده یکی می‌شوند" (are unified) while the approved and
   implemented contract is *stop the migration, never merge/delete/select a winner*. Suggested
   replacement clause: «هویت‌های تکراری کل مهاجرت را پیش از هر تغییری متوقف می‌کنند و هرگز ادغام یا حذف
   نمی‌شوند (Stop-All)».
2. **`readme.txt` changelog test counts are stale** (line 73: "۴۵۴ تست / ۲۵۵۱ ادعا"); current suite is
   507 / 2841.
3. **WP.org metadata is placeholder-ish**: `readme.txt` title `=== Advanced Role Manager ===` vs plugin
   header `Synergy Role Manager`, and `Contributors: yourname`. Harmless functionally.
4. **POT file is stale**: `POT-Creation-Date: 2026-10-18`, source references point at `includes\…`
   while the code lives in `src/`; `Project-Id-Version` says "Advanced Role Manager". Only `.pot` ships,
   so no runtime effect.
5. **`app.css` `@import`s Vazirmatn from `cdn.jsdelivr.net`** — an external runtime dependency (offline /
   privacy consideration) worth a release note.
6. **`docs/FINAL-REMEDIATION-REPORT-1.1.13.md` AUD-17 row cites `RolesUpdateContractTest`/`RuleEngineTest`**
   as evidence; the real coverage is `RoleCountAggregationTest`. Existing report left untouched.
7. **`.gitignore` ignores `/assets/dist/` but the build/package output path is `dist/`**, and `dist/`
   (including 5 MB of `.map` files from a dev build) is tracked. The RC built this phase contains no
   maps; the working tree's tracked `dist/` still does.

---

## H. Release Candidate package

Assembled from an isolated staging copy **outside** the repository (working tree untouched):

| Field | Value |
|---|---|
| Path | `C:\Users\Synergy\AppData\Local\Temp\arm-rc\synergy-role-manager-1.1.13-phase4.zip` (`/tmp/arm-rc/…` in Git Bash) |
| Size | 487,598 bytes |
| SHA-256 | `91c9d1d41a68b54cdf60f0576cfabd08dcf1bcf377aea800a0d996a25909f479` |
| Entries | 35, all under `synergy-role-manager/`, forward slashes, no directory entries |
| Contents | 3 root files (`synergy-role-manager.php`, `readme.txt`, `uninstall.php`), 29 `src/**.php`, `languages/advanced-role-manager.pot`, 4 `dist/` assets |
| Source parity | `diff -r src <staging>/src` identical; root files byte-identical |
| Built assets | fresh production build (`npm-build.txt`), `app.asset.php` version `b30d45cba6acff2b11b9` |

Build/package steps are reproducible with `npm run build -- --output-path <staging>/dist` and
`python docs/phase4-evidence/build-rc.py <staging> <out.zip>`. The pre-existing committed package
`publishPackages/v1.1.13/` was **not** touched (it predates Phase 3 and its `src/` is stale).

---

## I. Remaining risk register

**RELEASE BLOCKER** — none identified.

**IMPORTANT BUT NON-BLOCKING**

* AUD-24 window B (interactive `delete_role` relies on the lease alone): proposed token check in §E.1,
  needs approval.
* Documentation conflicts in `readme.txt` (§G.1 stale/safety-contradicting changelog, §G.2 stale test
  counts) should be corrected before publishing to WordPress.org.
* No end-to-end WordPress install/upgrade/uninstall smoke test and no Cypress run were possible in this
  environment (§D.1, §F).

**DOCUMENTED LOW-RISK LIMITATION**

* AUD-24 window A: an identical external re-creation inside the `add_role()`→stamp window cannot be
  distinguished by any mechanism built on WordPress's role storage; rollback would then delete it.
  Sub-millisecond in-request window, no fix possible without a platform generation counter.
* Generation evidence can still be forged by direct `wp_user_roles`/DB access (documented in Phase 3).
* Pre-Phase-3 leases without a token are intentionally not rollback-deletable (fail closed).
* Concurrency evidence is same-host, process-level, not barrier-synchronised.
* No EXPLAIN evidence for `count_users()` (core aggregate).
* `docs/`+`.freebuff/` remain untracked working-tree artefacts, excluded from the package.

---

## J. Git reconciliation

| Snapshot | Untracked | Modified | Deleted | Staged |
|---|---|---|---|---|
| Initial (`git-status-initial.txt`) | 15 | 41 | 0 | 0 |
| Final (`git-status-final.txt`, refreshed after this report was written) | 17 | 41 | 0 | 0 |

Branch `main`, HEAD unchanged (`f26a772`), no staging area entries, no commit/push. Every path is
enumerated verbatim in [`phase4-evidence/git-status-final.txt`](phase4-evidence/git-status-final.txt)
(41 modified, 17 untracked, 0 deleted, 0 staged), and the full unified diff of the 41 modified files is
archived as [`phase4-evidence/git-diff-final.txt`](phase4-evidence/git-diff-final.txt) (5,144 lines, 41
`diff --git` headers). That archive is the diff **as of the end of this phase**; the Phase 3 snapshot it
is compared against is `phase3-evidence/git-status-final.txt`, so this phase's own additions are visible
in it.

**Changes belonging to this phase (4 paths):**

| Path | Reason |
|---|---|
| `tests/phpunit/PermissionMatrixContractTest.php` | new — permission/nested-condition matrix (§B, §C) |
| `tests/phpunit/AttributionRestContractTest.php` | +55 lines, one new test — F-02A production duplicate-write contract for baseline inserts |
| `docs/phase4-evidence/` | new evidence directory (git status, lint, build, PHPUnit outputs, AUD-24 script + output, RC builder); `docs/` is untracked by design |
| `docs/PHASE4-RELEASE-READINESS.md` | new — this report (untracked, like the earlier phase reports) |

**Pre-existing changes (this session did not modify them):** the other 41 modified paths and 15
untracked paths carry the work of the earlier remediation/AUD phases, documented in
`docs/FINAL-REMEDIATION-REPORT-1.1.13.md` and `docs/PHASE3-ACCEPTANCE-EVIDENCE.md`
(`uninstall.php`, the AUD-24 generation mechanism, `InputValidator`/`Identity`/`ProtectedTargets`, the
Phase-3 test files, etc.). Their diffstat is now 41 files, 3,195 insertions(+), 427 deletions(-) — the
`+48` over the Phase 3 snapshot is exactly this phase's `AttributionRestContractTest` addition
(55 lines added; the 3 deletions in that file are pre-existing, `--ignore-space-at-eol` confirms no
whitespace-only churn from this phase).

Unexplained differences: none. `dist/` and `publishPackages/` are unchanged this phase (the RC was built
and packaged outside the tree).

---

## K. Recommendation

**Is Synergy Role Manager ready for a controlled release?**

**Yes — ready for a controlled release on the current 1.1.13 codebase, with no release blockers.** All 24
findings are VERIFIED except AUD-24, which is PARTIALLY VERIFIED: the approved rollback contract holds
for every realistic post-creation re-creation, and the only residual exposures are (a) an in-request,
identical re-creation that WordPress's data model cannot distinguish and (b) the interactive-delete path,
whose smallest safe correction is specified but deliberately left for owner approval because it changes
approved behaviour.

**Smallest remaining set of items before a public/WordPress.org release:** fix the two `readme.txt`
changelog inaccuracies (§G.1, §G.2) and, if desired, run one scripted install → upgrade → uninstall pass
on a throwaway WordPress site (plus, separately authorised, the Cypress component suite once the binary
is installed). None of these is a code blocker.
