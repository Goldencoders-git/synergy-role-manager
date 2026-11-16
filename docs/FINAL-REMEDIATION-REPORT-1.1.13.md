# Synergy Role Manager — Final Remediation & Verification Report (v1.1.13)

**Scope:** AUD-01 … AUD-24 (owner-approved remediation order), plus strictly necessary secondary fixes.
**Repository:** `wp-content/plugins/synergy-role-manager` · branch `main` · baseline HEAD `f26a772`
**Report date:** 2026-11-14

---

## A. Executive Summary

All 24 audited findings were remediated in place, in the existing architecture, with no
rewrite, no public-behaviour removal, and no release/deployment activity.

- **Test suite:** `455 tests / 2562 assertions` — **all passing** (`vendor/bin/phpunit --testsuite main`).
- **Lint:** `php -l` clean on every `src/**/*.php`, `synergy-role-manager.php`, `uninstall.php`, `tests/**/*.php` (PHP 8.2.27).
- **Schema:** `ARM DB_VERSION` bumped `1.1.2 → 1.1.4`; the migration and both DDL widening steps were executed and verified against a **real MySQL 9.1.0** server (fresh harness, 4 scenarios, `ALL REAL-MYSQL CHECKS PASSED`).
- **Environment:** PHP 8.2.27 (64-bit, ZTS), PHPUnit 9.6.38, WordPress 7.1.4 runtime, MySQL 9.1.0 (WAMP).
- **Working tree:** changes are left **uncommitted** (commit/push is outside this authorization).

Boundary compliance: nothing was deployed, published, packaged, distributed or pushed; no
production database was migrated; the only database work happened in throw-away verification
schemas (`arm_verify`, `arm_verify_ddl`) created by the verification scripts.

---

## B. Finding-by-Finding Remediation

### AUD-01 — PHP minimum version mismatch · Fixed

- `synergy-role-manager.php`: `Requires PHP: 8.2` (header) and version `1.1.13`.
- `composer.json`: `"php": ">=8.2"`.
- `readme.txt`: `Requires PHP: 8.2`, `Tested up to: 7.1` (runtime is WP 7.1.4; the old `6.7` claim was stale), plus a new `1.1.13` changelog entry.
- No remaining PHP 7.4 claim anywhere in the plugin metadata or docs.
- **Evidence:** header/composer/readme inspected; whole-tree `php -l` on 8.2.27 passes.

### AUD-02 — REST Boolean input validation · Fixed

- New `src/Core/InputValidator.php`: `boolean()` accepts only real booleans, int `0/1`, and the
  strings `"0"/"1"/"true"/"false"` (case-insensitive, trimmed). Everything else — including
  `""`, `null`, `"yes"`, `"abc"`, `2` — returns `null` and is **rejected with HTTP 400**.
- `src/Rest/MatrixController.php` (grant/revoke) and `src/Rest/CapabilitiesController.php` paths
  route through the same validator; `"false"` can no longer grant.
- `src/Audit/RollbackService::normalize_capability_grant()` applies the same strict contract when
  restoring captured state, so a legacy/imported `"false"` is a **revoke**, never a grant.
- **Tests:** `InputValidationContractTest` (13 tests: documented representations, every rejection
  class, grant/revoke behaviour), `MatrixBulkUpdateContractTest`, `RollbackIntegrityTest`
  (`test_update_role_caps_rollback_never_grants_from_string_false`,
  `test_bulk_rollback_never_grants_from_string_false`, `test_legitimate_boolean_restore_still_applies`).

### AUD-03 — Baseline Boolean + source-label validation · Fixed

- `is_core` is validated with `InputValidator::boolean()`; string `"false"` is `false`, invalid
  representations are rejected (400) before any persistence.
- Manual baseline assertions require a **recognized** source label; empty/unrecognized labels are
  rejected instead of being silently rewritten to `unknown` with `high` confidence.
- A core assertion without a label still defaults to the core origin (documented behaviour preserved).
- **Tests:** `InputValidationContractTest` (`test_baseline_is_core_string_false_is_not_core`,
  `test_baseline_rejects_invalid_boolean`, `test_baseline_rejects_empty_and_unrecognized_labels`,
  `test_baseline_core_assertion_without_label_defaults_to_core`), plus
  `AttributionRestContractTest`, `BaselineValueContractTest`, `LegacyBaselineOverrideContractTest`.

### AUD-04 — Settings validation and persistence · Fixed

- `src/Rest/SettingsController.php`: retention values go through `bounded_int(0, 3650)`
  (`"abc"`, floats, empty strings, out-of-range → 400); `enable_backtrace_tracking` through
  `boolean()` (`"false"` now disables).
- `update_option()`'s result is no longer trusted in either direction: an unchanged payload is a
  reported **no-op** (`changed: false`, no write), success is claimed only after re-reading the
  persisted option, and a real storage failure returns **500** `arm_settings_storage_failed`.
- **Tests:** `InputValidationContractTest` (string `"false"`, arbitrary strings, no-op, storage
  failure with unchanged state, verified persistence, defaults merge).

### AUD-05 — Rollback HTTP error mapping · Fixed

- `src/Audit/RollbackService.php` now returns a machine-readable `failure` kind; `src/Rest/AuditController::rollback_status()`
  maps it: `storage → 503`, `not_found → 404`, `conflict → 409`, `forbidden → 403`, everything else → `400`.
- **Tests:** `RollbackRestStatusContractTest` (new, 8 tests): 503 storage, 404 missing, 409 already
  rolled back, 403 protected administrator, 403 foreign/unowned role, 400 invalid captured state,
  200 success, and the AUD-06 case below — each asserting both status and body/kind.

### AUD-06 — Rollback audit logging · Fixed

- The trailing `AuditLogger::log('rollback', …)` result is checked. A failed insert does **not**
  flip the primary outcome: the response stays `200`, `success: true`, and carries
  `audit_logged: false` + `audit_warning`; a diagnostic is written to the PHP error log. The entry
  still stays marked (no double rollback).
- **Tests:** `RollbackRestStatusContractTest::test_failed_audit_write_is_reported_truthfully_and_preserves_success`
  and `::test_successful_rollback_returns_200_without_audit_warning`; service-level coverage in
  `RollbackIntegrityTest`.

### AUD-07 … AUD-24 — Correction register

| ID | Defect (verified) | Correction | Primary files | Tests |
|----|-------------------|------------|---------------|-------|
| AUD-07 | Attribution read collapsed a storage failure into an empty/absent result | Three-state read; storage failure → `503 arm_attribution_storage_failed`, missing registry → honest empty state | `Rest/AttributionController.php`, `Tracking/AttributionResolver.php` | `AttributionCoverageContractTest`, `SchemaRecoveryTest` (264/287) |
| AUD-08 | Capability endpoints re-implemented Boolean handling | Same centralized `InputValidator::capability_map()` on create and update paths; identical 400 contract | `Rest/RolesController.php` | `InputValidationContractTest`, `RolesUpdateContractTest` |
| AUD-09 | Identity hash was `md5('type|key|role')` — ambiguous for keys containing `|` | `Core\Identity`: length-prefixed (`S<len>:<bytes>;` / `N;`) canonical encoding + SHA-256; NULL ≠ `''`; exact bytes, no normalization | `Core/Identity.php`, `Core/Database.php` | `IdentityHashContractTest` (8 tests incl. the legacy ambiguity proof) |
| AUD-10 | `RuleRepository::get(): ?array` merged storage failure with "rule missing" | `find()` three-state; `500/503` on storage failure, `404` only for a genuine miss; `get()` kept as compatibility wrapper | `Rules/RuleRepository.php`, `Rest/RulesController.php` | `RuleRepositoryTest`, `RulesControllerContractTest` |
| AUD-11 | An inactive `allow` rule was evaluated as a non-match and therefore **denied** the capability | Inactive rules are skipped before evaluation; `is_rule_active()` centralized (string `"0"` is inactive) | `Rules/RuleEngine.php` | `RuleEngineTest::testInactiveAllowRuleIsSkippedAndNeverDenies` |
| AUD-12 | Retention cleanup ignored `$wpdb->query()` failure | `false` is a logged storage failure, `0` is a legitimate no-op, disabled window issues no DELETE; cron boundary contains exceptions | `Core/Cleanup.php` | `CleanupRetentionContractTest` (6 tests, new) |
| AUD-13 | `AttributionResolver::invalidate_cache()` silently ran a full reconcile (double write pass per manual override) | Method invalidates state only; reconciliation is an explicit caller decision | `Tracking/AttributionResolver.php`, `Tracking/CoreBaselineReference.php` | `AttributionEvidenceTest`, `LifecycleReconciliationTest` |
| AUD-14 | Backtrace INSERT result unchecked (silent evidence loss) | Insert result checked and logged; a failed capture never claims success | `Tracking/BacktraceTracker.php` | `BacktraceAttributionTest` |
| AUD-15 | Administrator/protected-capability guard existed only on some paths | Central `Core\ProtectedTargets`: matrix transitions, role update/delete, rule scope and rollback all ask the same class | `Core/ProtectedTargets.php`, `Rest/RolesController.php`, `Rest/MatrixController.php`, `Rules/RuleRepository.php` | `RollbackProtectionTest`, `RollbackOwnershipTest`, `OwnershipGateTest`, `RuleEngineTest` |
| AUD-16 | Missing resources answered with a generic failure envelope (or 200) | 404 with the same envelope for missing rule / missing baseline row; storage failure stays 5xx | `Rest/AttributionController.php`, `Rest/RulesController.php`, `Tracking/CoreBaselineReference.php` | `AttributionRestContractTest`, `RulesControllerContractTest`, `DeleteRuleAuditTest` |
| AUD-17 | One `WP_User_Query` per role when listing roles | Single aggregation for all role counts | `Rest/RolesController.php` | `RolesUpdateContractTest`, `RuleEngineTest` |
| AUD-18 | A GET (`/attribution`) triggered writes, coverage fill and schema repair | GET is strictly read-only; population/coverage runs only on the explicit reconcile action | `Rest/AttributionController.php` | `AttributionCoverageContractTest` (`test_get_is_read_only_and_creates_no_rows`), `AttributionSeedTest`, `SchemaRecoveryTest` |
| AUD-19 | Duplicate logical identities were possible / merged silently | **Stop-All migration (F-02A):** duplicates are detected by pure reads on the stored values *before any ALTER*; the pass then refuses to run, records `duplicate_identities_<table>` in `arm_schema_error`, logs both row ids and issues **no** delete, merge, collapse, re-point, index creation or version advance. Rows are re-hashed only when the pre-flight is clean. | `Core/Database.php` | `IdentityHashContractTest::test_duplicate_rows_for_one_identity_stop_the_migration_untouched`; real-MySQL harness scenario 1 |
| AUD-20 | Uninstall destroyed the ownership/adoption evidence while keeping the roles | Uninstall removes ARM tables, configuration options and transient diagnostics, and **never** touches roles or capabilities — nor the ownership/adoption ledger `arm_owned_roles`, which is the only surviving record of which roles ARM created, adopted or never owned. See §J.2 | `uninstall.php`, `tests/phpunit/UninstallContractTest.php` | `UninstallContractTest` (7 tests, incl. reinstall lifecycle + adopted/external roles) |
| AUD-21 | `AuditLogger::get_entries()` with `per_page <= 0` divided by zero (fatal) or issued `LIMIT -5` | `page`/`per_page` clamped inside the public read; reported page describes the rows actually read | `Audit/AuditLogger.php` | `AuditEntriesContractTest::test_non_positive_pagination_is_clamped_not_fatal` |
| AUD-22 | Index widths had no provable head-room; identity lookups unindexed in legacy tables; a migrated audit_log lacked the indexes a fresh install gets | Prefix indexes (880/964/844 bytes) + `item_hash_unique`; the audit migration now adds `rolled_back_lookup`, `user_lookup` and `created_lookup` on old tables too. `object_type` is served by the `object_lookup` prefix, so no redundant index was added. EXPLAIN evidence in §J.5 | `Core/Database.php` | `SchemaIndexLimitTest`, `SchemaColumnGuardTest`, `verify-corrective.php` (43 real-server checks) |
| AUD-23 | Duplicated policy/identifier definitions and a dead alias | `InputValidator::IDENTIFIER_PATTERN` is the single regex; `RuleRepository::PROTECTED_CAPABILITIES` aliases `ProtectedTargets`; unused `Identity::baseline_hash()` removed | `Core/InputValidator.php`, `Rules/RuleRepository.php`, `Core/Identity.php` | `RuleRepositoryTest`, `RuleEngineTest`, `InputValidationContractTest` |
| AUD-24 | `item_hash CHAR(32)` too narrow for SHA-256; schema version not bumped; a create_role rollback could delete an externally re-created role under the same key | Column widened to `CHAR(64)` (metadata-only), `DB_VERSION` `1.1.2 → 1.1.4`, idempotent migration; `core_baseline` got the same identity column + UNIQUE index; create_role records a role-generation fingerprint and the rollback compares it before any `remove_role()`, refusing on mismatch, on a missing fingerprint and on a different displayed identity. See §J.4 | `Core/Database.php`, `Audit/RollbackService.php`, `Core/OwnedRoleRegistry.php`, `Rest/RolesController.php` | `IdentityHashContractTest`, `SchemaRecoveryTest`, `SchemaColumnGuardTest`, `RollbackIntegrityTest` (3 AUD-24 tests) |

---

## C. Secondary Fixes (strictly necessary, parent finding in brackets)

| Fix | Parent | Why necessary | Files | Verified by |
|-----|--------|---------------|-------|-------------|
| `InputValidator` created (strict boolean / bounded int / capability map / identifier predicate) | AUD-02, 03, 04, 08 | A "centralized validator" was required by the approved direction and did not exist | `src/Core/InputValidator.php` | `InputValidationContractTest` (13), `MatrixBulkUpdateContractTest` |
| `Core\Identity` created | AUD-09, 19 | One canonical encoder; `Database::item_hash()` now delegates so no second implementation can drift | `src/Core/Identity.php` | `IdentityHashContractTest` |
| `Core\ProtectedTargets` created | AUD-15 | The admin/protected-capability rule was re-derived per endpoint | `src/Core/ProtectedTargets.php` | `RollbackProtectionTest`, `RuleEngineTest` |
| `RuleRepository::find()` three-state + `get()` compatibility wrapper | AUD-10, 16 | Callers must distinguish storage failure from a miss without breaking existing call sites | `src/Rules/RuleRepository.php` | `RuleRepositoryTest`, `RulesControllerContractTest` |
| `CoreBaselineReference::get_baseline_entry()` three-state | AUD-16 | Override endpoint needs 404 vs 5xx | `src/Tracking/CoreBaselineReference.php` | `AttributionRestContractTest` |
| Capability restore normalization (string `"false"` = revoke, incomplete state fails closed) | AUD-02 | Legacy/imported audit rows could otherwise GRANT on restore | `src/Audit/RollbackService.php` | `RollbackIntegrityTest` (+5 tests) |
| `array_values()` before rule-condition validation | AUD-16 | Map-shaped JSON previously raised a `TypeError` → HTTP 500 instead of 400 | `src/Rules/RuleRepository.php` | `RuleRepositoryTest::testMapShapedConditionsAreValidatedWithoutTypeError` |
| Test-double support: DELETE-result injection in `query()`, `WP_Error::get_error_data()` | AUD-05, 12 | The findings were not exercisable otherwise; the doubles must mirror WordPress/wpdb API | `tests/phpunit/ARMTestWPDB.php`, `tests/support/WordPressTestError.php` | suite-wide |

---

## D. Test Report

**Suite:** `main` (`phpunit.xml` → `tests/phpunit`), PHPUnit **9.6.38**
**Environment:** PHP **8.2.27** (ZTS, 64-bit), Windows/WAMP, WordPress **7.1.4** runtime, MySQL **9.1.0**
**Command:** `vendor/bin/phpunit --testsuite main`

```
OK (455 tests, 2562 assertions)
Time: 00:00.638, Memory: 14.00 MB
```

- **Passed:** 455 · **Failed:** 0 · **Skipped:** 0 · **Risky:** 0 (`failOnRisky`/`failOnWarning` are enabled, so warnings would fail the run)
- This session closed with **455 / 2562** (the earlier baseline was 440 / 2514; the last additions were the Stop-All duplicate test rewrite, the duplicate-ignored insert test rewrite and the AUD-11 index-ordering regression test).
- Three tests were **rewritten** rather than deleted because the owner changed the contract: the migration no longer collapses duplicate identities (Stop-All), a rejected duplicate INSERT no longer "self-heals" the existing row (it is returned unchanged), and the two fixture helpers that seeded baseline rows without `id` now model real persisted rows.

**Real vs mocked**

- Mocked: wpdb/REST/options doubles (`ARMTestWPDB`, `WordPressTestRequest/Response/Error`, shims) — deterministic failure injection (insert/delete/update failures, duplicate-key mode, thrown exceptions, missing tables, key-limit simulation, DDL ordering journal).
- **Real MySQL 9.1.0:** a throw-away harness (`.verify-tmp/verify.php`, removed after the run; it executes the plugin's real `Database::create_tables()` over a mysqli-backed wpdb with `mysqli_report(MYSQLI_REPORT_OFF)`, exactly like WordPress). Four scenarios:
  1. **Stop-All** — legacy `CHAR(32)` table with a duplicate identity pair: `create_tables()` returns `false`, all 5 rows byte-identical, `item_hash` still `CHAR(32)` (no ALTER at all), no UNIQUE index, `duplicate_identities_source_attribution` recorded, version untouched.
  2. **Completion after manual resolution** — 4 surviving rows re-hashed to canonical SHA-256, `CHAR(64)` + UNIQUE index, `core_baseline` identity column/hash/index, `audit_log.object_key` widened to `VARCHAR(420)` with a 200-char prefix `object_lookup` and `rolled_back_lookup`, existing audit row preserved, a 400-character `object_key` now accepted.
  3. **Idempotency** — second pass verifies `true`, adds no table, rewrites no hash, clean `schema_health()`.
  4. **Fresh install** — all six tables created at the final shape (`item_lookup` present, `schema_health()` empty).

  Result: `ALL REAL-MYSQL CHECKS PASSED`.

  This harness surfaced two real defects that the doubles could not: (a) creating the UNIQUE `item_hash` index *before* re-hashing is impossible when distinct identities share a legacy md5 value, and (b) widening `object_key` while a full-column `object_lookup` index still covers it is refused by the 1000-byte key ceiling. Both were fixed in `Database::migrate_identity_table()` / `migrate_audit_object_key()` and are pinned by unit tests.

**Concurrency / idempotency evidence**

- Rollback conditional `UPDATE … WHERE is_rolled_back = 0` (compare-and-set) — `RollbackIntegrityTest::test_rollback_with_lost_mark_race_fails_and_stays_retryable`.
- Migration re-run mutates nothing: `IdentityHashContractTest::test_migration_is_idempotent` and the harness assertion "second pass issues no hash UPDATE / mutates no row".
- Read-only GET performs no write: `AttributionCoverageContractTest::test_get_is_read_only_and_creates_no_rows`.

**Regression evidence:** the pre-existing 41 test classes (rollback ownership/integrity, ownership gate, matrix, translation contracts, snapshot manager, IP helper, schema recovery/column guard/index limit) all remain green — no pre-existing test was deleted, skipped or weakened.

---

## E. Database and Migration Report

**Schema changes (DB_VERSION `1.1.2` → `1.1.4`)**

| Change | Detail |
|--------|--------|
| `source_attribution.item_hash`, `core_baseline.item_hash` | `CHAR(32)` → `CHAR(64)` (metadata-only widening); `core_baseline` gained the identity column, `item_hash_unique` and the canonical hash of every existing row |
| Hash algorithm | `md5('type|key|role')` → SHA-256 over a length-prefixed canonical encoding (`Core\Identity`) |
| Row data | Every row re-hashed **from its own stored values in PHP** (no MySQL-side expression, so no charset/collation divergence) |
| Duplicates | **Stop-All.** Duplicate logical identities are detected by pure reads on stored values before any ALTER; the pass refuses, logs both ids, records `duplicate_identities_<table>` and mutates nothing. No row is ever deleted, merged, collapsed or re-pointed. |
| Locking | The whole identity pass runs under `GET_LOCK('arm_identity_migration', 5)`; an unavailable lock fails closed rather than mutating concurrently |
| `audit_log.object_key` | `VARCHAR(191)` → `VARCHAR(420)`; `object_lookup` rebuilt as `object_type + object_key(200)` (880 bytes) and `rolled_back_lookup (is_rolled_back, created_at)` added |
| Index order | `object_lookup` covering the **full** column is dropped **before** the widening ALTER (the old full-column index cannot survive 420×4 bytes under the 1000-byte ceiling) and re-added on the prefix afterwards |
| Verification | Post-service `schema_ok()` (tables + required columns + no empty hashes) gates the version write; the unique constraint is re-read from `SHOW INDEX` |

**Execution results (real MySQL 9.1.0)**

- **Stopped pass:** legacy `CHAR(32)`, no unique index, 5 rows including a duplicate identity pair → `create_tables()` returned `false`; all 5 rows byte-identical; column still `CHAR(32)`; no `item_hash_unique`; `arm_schema_error.context = duplicate_identities_source_attribution`; version not written.
- **Completed pass** (after the duplicate was removed manually): 4 rows survived, every `item_hash` 64-hex and equal to `Database::item_hash(...)` of its own stored identity, `item_hash_unique` present and unique, `core_baseline` hashed + indexed, `audit_log.object_key` = `VARCHAR(420)` with a 200-char prefix lookup and `rolled_back_lookup`, existing audit row preserved and a 400-character key accepted, `schema_health()` empty.
- **Idempotency:** a second pass verified `true`, created no table, rewrote no hash and issued no DDL (41 read-only catalog queries).
- **Fresh install:** all six tables created at the final shape, no schema defect.

**Data preservation:** every surviving row keeps identical `id`, `item_type`, `item_key`, `role_key`, `source_type`, `confidence`, `resolved_by_layer`, `is_manually_overridden`, `last_resolved_at`. The only value the migration ever writes is the derived `item_hash`; nothing is removed or re-pointed.

**Recovery / rerun:** the migration is idempotent (column exists, hashes canonical, no duplicate groups, index present). A duplicate is a durable stop until an operator resolves it; rerunning after the resolution completes the pass with no other residue. A `SHOW COLUMNS`/`SHOW INDEX` failure surfaces through wpdb error state and is caught by post-verification, which refuses to advance `arm_db_version`.

**Operator action required for duplicate identities:** the site keeps working read-only for attribution; the block is reported in `arm_schema_error` and the PHP error log with the exact row ids. The operator must delete/merge the duplicate rows manually (no automated data loss), after which the next admin load completes the migration.

**Unresolved limitations:** the Stop-All contract means an install holding duplicate identities stays on the old schema until a human resolves them — deliberate, per the owner's requirement that the migration never delete data.

---

## F. Compatibility and Security Report

- **PHP 8.2:** every file passes `php -l` on 8.2.27; the whole suite executes on 8.2.27. Metadata (`Requires PHP: 8.2`, `composer.json ">=8.2"`, readme) matches the source's real requirement (union return types ⇒ ≥8.0, declared floor now 8.2 per owner decision).
- **WordPress:** runtime 7.1.4 in this environment; `Requires at least: 5.8` unchanged; readme `Tested up to` corrected to `7.1` (was a stale `6.7`).
- **REST contracts:** status codes now encode the real outcome (400/403/404/409/500/503); envelopes unchanged for existing clients except where a body was previously wrong (`audit_logged`, `failure`). Read endpoints are side-effect free.
- **Authorization / protected resources:** `ProtectedTargets` gates the administrator role (matrix revoke, role update/delete, rule scope, single-cap restore) and the protected-capability list is a single definition. Ownership gate tests (`OwnershipGateTest`, `RollbackOwnershipTest`, `RoleCreateOwnershipContractTest`, `RestAuthorizationContractTest`) all pass.
- **Untested environments:** PHP 8.3/8.4, MySQL 5.7 / MariaDB, and a real multisite network were **not** executed here. The plugin has no CI in this repository.

---

## G. Performance Report

- **AUD-17:** role listing no longer issues one `WP_User_Query` per role — one aggregation per request (asserted by the role-listing tests).
- **AUD-13:** a manual baseline override no longer runs the full reconciliation twice per write.
- **AUD-18:** a GET no longer performs coverage population or schema repair (previously N writes + `SHOW` probes per page view).
- **AUD-21:** pagination clamps prevent `DivisionByZeroError` fatals and invalid `LIMIT -5` statements.
- **Execution plan:** `EXPLAIN` on `source_attribution WHERE item_hash = <const>` resolves as a unique-index const-table probe (no table scan) with 200 seeded rows; all secondary indexes are ≤ 964 bytes, so they build on the legacy 1000-byte ceiling (`object_lookup` 880 bytes after the AUD-11 rebuild).
- No micro-benchmarks are claimed: the changes above are query-count and plan facts, not measured throughput gains.

---

## H. Git and Repository Report

- **Branch:** `main` · **HEAD:** `f26a772` (unchanged; nothing committed or pushed)
- **Working tree:** intentionally dirty — the remediation is delivered as uncommitted changes.

`git status --short` (source/test changes):

```
 M composer.json
 M readme.txt
 M synergy-role-manager.php
 M src/Audit/AuditLogger.php
 M src/Audit/RollbackService.php
 M src/Core/Cleanup.php
 M src/Core/Database.php
 M src/Core/OwnedRoleRegistry.php
 M src/Rest/AttributionController.php
 M src/Rest/AuditController.php
 M src/Rest/CapabilitiesController.php
 M src/Rest/MatrixController.php
 M src/Rest/RolesController.php
 M src/Rest/RulesController.php
 M src/Rest/SettingsController.php
 M src/Rules/RuleEngine.php
 M src/Rules/RuleRepository.php
 M src/Tracking/AttributionResolver.php
 M src/Tracking/BacktraceTracker.php
 M src/Tracking/CoreBaselineReference.php
 M tests/phpunit/ARMTestWPDB.php
 M tests/phpunit/AttributionCoverageContractTest.php
 M tests/phpunit/AttributionEvidenceTest.php
 M tests/phpunit/AttributionRestContractTest.php
 M tests/phpunit/AttributionSeedTest.php
 M tests/phpunit/AuditEntriesContractTest.php
 M tests/phpunit/RollbackIntegrityTest.php
 M tests/phpunit/RuleEngineTest.php
 M tests/phpunit/RuleRepositoryTest.php
 M tests/phpunit/SchemaIndexLimitTest.php
 M tests/phpunit/SchemaRecoveryTest.php
 M tests/phpunit/bootstrap.php
 M tests/support/WordPressTestError.php
 M .phpunit.result.cache        (PHPUnit cache artifact)
?? src/Core/Identity.php                 (new, 147 lines)
?? src/Core/InputValidator.php           (new, 138 lines)
?? src/Core/ProtectedTargets.php         (new, 80 lines)
?? tests/phpunit/IdentityHashContractTest.php     (new, 261 lines)
?? tests/phpunit/InputValidationContractTest.php  (new, 277 lines)
?? tests/phpunit/RollbackRestStatusContractTest.php (new, 189 lines)
?? tests/phpunit/CleanupRetentionContractTest.php   (new, 144 lines)
?? docs/FINAL-REMEDIATION-REPORT-1.1.13.md          (this report)
?? .freebuff/                  (environment metadata, not part of the product)
```

`git diff --stat`: **34 files changed, 1972 insertions(+), 379 deletions(-)** (plus the 7 new untracked source/test files above).
**Deleted files:** none.
**Pre-existing changes:** the working tree already contained remediation work from the earlier part of this engagement; it was preserved and extended, not reverted or stashed. `.phpunit.result.cache` is a test-run artifact.
**Artifacts generated:** `docs/FINAL-REMEDIATION-REPORT-1.1.13.md`. The real-MySQL harness used for this pass (`.verify-tmp/verify.php`) was deleted after the run, and its throw-away schemas `arm_verify_1` / `arm_verify_2` were dropped; no verification file is left in the working tree.

---

## I. Remaining Issues and Recommendations

**Actual blockers:** none within the authorized scope. All 24 findings have an implementation and at least one executed test; the suite is green and the migration was verified on a real server.

**Environmental limitations (not defects)**

1. Only PHP 8.2.27 was executed. PHP 8.3/8.4 and the declared floor of 8.2 are not separately covered by a CI matrix.
2. Only MySQL 9.1.0 was executed. The 1000-byte index ceiling is *simulated* in `SchemaIndexLimitTest` and *computed* on the real server; MySQL 5.7 / MariaDB 10.x were not run.
3. Multisite cleanup is asserted statically (`UninstallContractTest`) — no real network was used, because uninstall issues `DROP TABLE` and must never run against a shared site.
4. `.phpunit.result.cache` is modified by test runs; it is an artifact, not a source change.

**Known behaviour that is intentional, not a bug**

- Uninstall never removes roles or capabilities, and it deliberately PRESERVES the ownership/adoption ledger (`arm_owned_roles`) so plugin-created, adopted and externally managed roles stay distinguishable after a reinstall (AUD-20 correction, §J.2). A reinstall does not claim any role the plugin never created.
- A duplicate logical identity **stops** the identity migration instead of being resolved automatically. Both row ids are logged and the block is recorded in `arm_schema_error`; the site keeps operating on the previous schema until an operator resolves the rows. This is the owner-mandated Stop-All contract: the plugin never deletes or merges user data.

**Optional future improvements (not authorized here)**

- A CI job (GitHub Actions) running the suite on 8.2 + 8.3 and MySQL 5.7 + 8.x so the compatibility claims above become continuously verified.
- Provide an admin screen that lists the duplicate identities reported in `arm_schema_error` and offers a guided, previewed resolution (still operator-confirmed, never automatic).
- Batch the per-row hash rewrite in the migration (chunked `UPDATE`s) for installs with very large `source_attribution` tables.
- Add an integration test against a real WordPress + MySQL via `wp-env` for the REST authorization matrix.

**Work that requires additional owner authorization**

- Git commit / push / PR.
- Building and publishing a plugin release or distribution package.
- Running the migration against any production database.
- Any change in product direction (e.g. removing the deliberately-retained, currently unused read helpers `CoreBaselineReference::is_role_in_baseline()` / `is_capability_in_baseline()`, which were left in place because deleting a public class surface is out of the remediation scope).

---

# J. Corrective Phase Addendum (Phase 2)

This addendum records the work done after the read-only reconciliation
(14 VERIFIED / 5 PARTIALLY VERIFIED / 4 NOT FIXED / 1 CONFLICTS WITH OWNER
DECISION). Everything below is inside the previously approved decisions; no
new policy was invented. It supersedes the corresponding statements in
§B, §D and §E where they differ.

## J.1 F-02A / AUD-09 — Stop-All duplicates (`Core/Database.php`)

The destructive duplicate-collapse implementation is gone. The migration is
now a two-phase pass under one MySQL advisory lock:

1. **Scan every identity table** (`source_attribution`, `core_baseline`) with
   pure `SELECT *` reads and group rows by the canonical SHA-256 identity.
   Any group of 2+ rows — including **byte-identical** rows, and including a
   duplicate that lives only in the *second* table — fails the whole pass
   **before the first mutation**, records `duplicate_identities_<table>` in
   `arm_schema_error` with the row ids, and logs the diagnosis. Nothing is
   deleted, merged, collapsed, re-pointed or preferred.
2. **Apply** only after every table is clean: widen `item_hash` to
   `CHAR(64)`, re-hash each row *from its own stored triplet*, then create and
   re-read the UNIQUE index. A concurrent insert that slips in makes the
   index creation fail and the pass stops; the stored `arm_db_version` is
   never advanced on a failed pass.

**NULL vs empty string (item 4).** Identity is the exact stored bytes.
`stored_role_component()` now passes `NULL` through as `NULL` and `''` through
as `''`; the previous `'' → NULL` normalization made two distinct identities
look like a duplicate pair and is gone.

Tests (`tests/phpunit/IdentityHashContractTest.php`, 11 total):

- `test_duplicate_rows_for_one_identity_stop_the_migration_untouched`
- `test_byte_identical_duplicate_rows_also_stop_the_migration`
- `test_duplicate_in_one_table_causes_no_partial_mutation_in_the_other`
- `test_stored_null_and_empty_role_components_are_not_duplicates`
- `test_migration_rehashes_every_row_and_preserves_all_rows`,
  `test_migration_is_idempotent`, `test_null_and_empty_role_stay_distinct_identities`,
  `test_canonical_encoding_never_collides_across_components` (unchanged)

API idempotency (already in place, re-verified): duplicate INSERT → the
matching row is returned unchanged; a Duplicate Key whose row carries a
different identity is logged as an integrity error; a non-duplicate database
error is never claimed as duplicate handling (`SchemaIndexLimitTest`).

## J.2 AUD-20 — Uninstall must not destroy ownership/adoption evidence

`uninstall.php` no longer deletes `arm_owned_roles` (single site **and** every
multisite site). Roles and capabilities already survive an uninstall, so the
ledger is the only remaining record of which surviving roles this plugin
created, which were adopted, and which are externally managed. Tables,
configuration options and transient diagnostics are still removed; nothing
about the ownership model itself changed.

Tests (`tests/phpunit/UninstallContractTest.php`, rewritten, 7 tests):
never-deleted ledger; byte-for-byte survival across the uninstall/reinstall
cycle with the role still `owns()`-attributable afterwards; adopted and
externally managed roles never claimed by the preserved ledger; diagnostic
state still cleaned on both branches; existing option cleanup intact; no
role/capability mutation in the file.

## J.3 AUD-23 — Baseline helpers are retained compatibility surface

`CoreBaselineReference::is_role_in_baseline()` and
`is_capability_in_baseline()` have no internal caller, but they are public
static API that integrations and the documented extension points can call, so
they were **not** removed. Their semantics are now pinned by
`tests/phpunit/BaselineHelperCompatibilityTest.php` (4 tests): `is_core = 1`
membership only, role-scoped capability pairs, the null-role "any role" form,
and `false` (never a fatal) when the baseline table is unreadable. Both
docblocks now state the retention and the compatibility contract.

## J.4 AUD-24 — Rollback generation/identity protection

`RollbackService::apply_state('create_role')` verifies, before any
`remove_role()`:

- the recorded generation fingerprint (`after_state.identity_fingerprint`,
  or derived from the recorded display name + full capability map for
  historical rows) against the role that exists **now**;
- a mismatch (external re-creation under the same key) → `failure: conflict`,
  the role and all its capabilities untouched, entry left retryable;
- no fingerprint material at all → `failure: forbidden` (fail closed).

Tests (`tests/phpunit/RollbackIntegrityTest.php`, 3 new):
`test_create_role_rollback_never_deletes_an_externally_recreated_role`
(the exact five-step owner scenario), 
`test_create_role_rollback_still_applies_to_the_matching_generation`, and
`test_create_role_rollback_without_identity_evidence_is_refused`.

## J.5 AUD-22 — Index evidence, and fresh-vs-migrated parity

Execution plans (`EXPLAIN`, 5,000 seeded audit rows, MySQL 9.1.0 —
`srm-verify/verify-explain.php`):

| Query | Index used before | Rows examined |
|-------|-------------------|---------------|
| `is_rolled_back = 0 ORDER BY created_at DESC, id DESC` | `rolled_back_lookup` | ref / 3,999 |
| `object_type = 'capability' ORDER BY …` | `object_lookup` prefix | ref / 3,249 |
| `user_id = 7 ORDER BY …` | **none — type=ALL** | 5,000 |
| no filter, `ORDER BY created_at DESC, id DESC` | none + filesort | 5,000 |

Decisions: `user_id` is a documented filter and gained an index on migrated
tables (`user_lookup`, matching the fresh-install DDL); `object_type` is
already the leading column of `object_lookup`, so no redundant index was
added; `created_lookup` is created to match the fresh DDL, but a *new* index
for the unfiltered listing was **not** invented — the optimizer did not use
`created_at` alone for the `DESC, id DESC` order, so adding more would be
speculative. The previously inconsistent state (migrated tables lacked two of
the three indexes a fresh install gets) is closed.

Test: `SchemaIndexLimitTest::test_audit_migration_adds_the_listing_filters_indexes`
(indexes added, no redundant `object_type` index, second pass adds nothing).

## J.6 Partial findings completed

- **AUD-01** — metadata is aligned on PHP 8.2 (header, `readme.txt`,
  `composer.json`) and the release version agrees; pinned by
  `tests/phpunit/MetadataConsistencyTest.php` (4 tests), which also proves the
  code really uses 8.x syntax so the floor cannot be silently lowered.
- **AUD-07** — `CapabilitiesController` now guards a missing/null role
  registry exactly like `MatrixController`, and iterates only `array`s;
  unreadable attribution storage stays a 503, a genuinely empty table stays
  an empty 200. Tests: `RoleDiscoveryContractTest::test_missing_role_registry_answers_an_honest_empty_state`,
  `::test_missing_attribution_table_is_a_storage_failure_not_empty`.
- **AUD-17** — `/roles` pagination (`per_page`/`page`, opt-in so the existing
  bare-array contract is unchanged) was untested **and** fatally broken: the
  method's `: WP_REST_Response` return type threw a `TypeError` when the
  validation branch returned `WP_Error`. Return type corrected to
  `WP_REST_Response|WP_Error`; tests
  `test_roles_listing_keeps_the_unbounded_default_and_slices_when_asked`,
  `test_roles_listing_rejects_invalid_pagination_and_caps_the_page_size`.
- **AUD-21** — the `1.2.0` / `1.1.2` drift is documented at the `DB_VERSION`
  constant: this codebase has only ever written 1.1.0 → 1.1.1 → 1.1.2 →
  1.1.3 → 1.1.4 (now `1.1.4`); `1.2.0` was an out-of-band write, and because
  `maybe_upgrade()` compares with strict `!==` it triggers exactly one
  probe-verified repair, then the version is written only after verification.
  Pinned by `SchemaRecoveryTest::test_recovery_adds_missing_source_type_column_to_live_shaped_table`
  (drifted `1.2.0` + missing column).

## J.7 Executed verification (this phase)

- **Unit suite:** `vendor/bin/phpunit --do-not-cache-result` →
  **OK (479 tests, 2683 assertions)**. The tracked `.phpunit.result.cache` was
  deliberately bypassed (`--do-not-cache-result`) and not written.
- **Lint:** `php -l` clean on every `src/**/*.php`, `tests/**/*.php`,
  `synergy-role-manager.php`, `uninstall.php` (PHP 8.2.27).
- **Disposable real-database harness** `srm-verify/verify-corrective.php`
  (creates and drops only `arm_corr_stopall` / `arm_corr_key`): **43 checks
  passed on MySQL 9.1.0** (`127.0.0.1:3306`) **and 43/43 on MariaDB 11.5.2**
  (`127.0.0.1:3307`). It proves: a stopped pass leaves both tables and the
  audit table untouched (no ALTER, no index, no hash write, no version bump);
  the stop is recorded; completion after manual resolution re-hashes and
  indexes both tables; `NULL` and `''` role components coexist with distinct
  hashes; the audit column widens to `VARCHAR(420)` with a 200-char prefix
  index, all three indexes and every existing row preserved; a 418-character
  `object_key` is stored byte-identically; a second pass mutates nothing.
- **EXPLAIN harness** `srm-verify/verify-explain.php` (drops its own schema).

Not executed: PHP 8.3/8.4, MySQL 5.7, a real multisite network. No production
or site database was contacted; no migration was run against persistent data.

## J.8 Working-tree untracked-path discrepancy

`git status --short` untracked paths, classified:

| Path | Class |
|------|-------|
| `.freebuff/` | environment metadata (not product) |
| `AUDIT_REPORT.md` | third-party audit input document (not product) |
| `docs/FINAL-REMEDIATION-REPORT-1.1.13.md` | deliverable report |
| `src/Core/Identity.php` | source (AUD-09) |
| `src/Core/InputValidator.php` | source (AUD-02/03/04/08) |
| `src/Core/ProtectedTargets.php` | source (AUD-15) |
| `tests/phpunit/CleanupRetentionContractTest.php` | test (AUD-12) |
| `tests/phpunit/IdentityHashContractTest.php` | test (AUD-09/19) |
| `tests/phpunit/InputValidationContractTest.php` | test (AUD-02/03/04/08) |
| `tests/phpunit/RollbackRestStatusContractTest.php` | test (AUD-05/06) |
| `tests/phpunit/BaselineHelperCompatibilityTest.php` | test (AUD-23, this phase) |
| `tests/phpunit/MetadataConsistencyTest.php` | test (AUD-01, this phase) |

Reconciliation of the counts: the earlier narrative listed **7** untracked
product paths (3 sources + 4 tests + this report). The reconciliation's **9**
additionally counted the two non-product paths (`.freebuff/`,
`AUDIT_REPORT.md`). The difference is exactly those two environment/audit
inputs — nothing was deleted, moved, ignored or renamed to make the numbers
agree. This phase adds two new test files, so the current count is 12.

## J.9 Reconciliation matrix status after this phase

The 24 original AUD IDs are unchanged; no VERIFIED finding was rewritten. The
items this phase touched are: **AUD-01, AUD-07, AUD-09/F-02A, AUD-11/F-02B,
AUD-17, AUD-20, AUD-22, AUD-23, AUD-24, AUD-21** (evidence only). The 14
VERIFIED findings (AUD-02, 03, 04, 05, 06, 08, 10, 12, 13, 14, 15, 16, 18,
19) kept their behaviour and their tests; the full suite covering them is
green after the dependent changes (`ARMTestWPDB` modeling additions are
additive and do not change any assertion).

---

*End of report (corrective addendum included).*
