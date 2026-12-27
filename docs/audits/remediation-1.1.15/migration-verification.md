# Migration Verification — Synergy Role Manager v1.1.15 Remediation

Related finding: `SRM-1115-003` (High — migration ordering and failure paths can block upgrades or damage schema/index), plus schema-recovery behavior underpinning `024` and `020`.

Verification date: 2026-12-27 (UTC). Target schema version: `1.1.6`. Isolated disposable database: `srm_mig_1115` (never main `wordpress_projects`). Harness source preserved at `evidence/harness/migration-scenarios.php`; raw results in `evidence/mig-*.json`.

## 1. Summary

| Scenario | Evidence file | Checks | Passed | Failed | Verdict |
|---|---|---:|---:|---:|---|
| Fresh activation | `evidence/mig-fresh_activation.json` | 12 | 12 | 0 | PASS |
| Upgrade missing columns | `evidence/mig-upgrade_missing_columns.json` | 13 | 13 | 0 | PASS |
| Current version missing tables | `evidence/mig-current_version_missing_tables.json` | 5 | 5 | 0 | PASS |
| Interrupted partial migration | `evidence/mig-interrupted_partial.json` | 11 | 11 | 0 | PASS |
| Populated legacy tables (batch) | `evidence/mig-populated_legacy_batch.json` | 21 | 21 | 0 | PASS |
| Duplicate stop recovery | `evidence/mig-duplicate_stop_recovery.json` | 13 | 13 | 0 | PASS |
| Audit widening failure recovery | `evidence/mig-audit_widen_failure_recovery.json` | 13 | 13 | 0 | PASS |
| **Total** | **7 scenario files** | **88** | **88** | **0** | **PASS** |

Each JSON records `"scenario"`, `"database": "srm_mig_1115"`, `"checks"` array with `name`/`pass`/`detail`, and `"passed": true` with empty `failed_checks`.

## 2. Remediation context (what these scenarios verify)

Fix in `src/Core/Database.php`:
- Missing legacy columns are added additively before base `dbDelta()` recovery so partially created tables do not abort upgrades.
- Identity migration (`source_attribution`/`core_baseline`) is keyset-paginated and reads only needed columns (no `SELECT *` full-table memory/timeout risk) and tolerates missing legacy columns (`role_key`, `item_hash`).
- Audit `object_key` widening adds the new column before index work; if widening fails, the dropped lookup index is restored to its original definition before returning false so a failed migration never leaves the lookup index lost.
- `schema_health()` is column-existence aware (does not query missing columns such as `item_hash`).
- `ensure_schema()`/`create_tables()`/`maybe_upgrade()` verify receipts, do not advance `arm_db_version` on failure, record `arm_schema_error`, and support idempotent retry after fixing blockers.

## 3. Per-scenario check detail

### 3.1 `fresh_activation` (12 checks)
Verified eight required plugin tables exist, `arm_db_version = 1.1.6`, baseline captured flag set, `schema_health` empty, no `arm_schema_error`, baseline rows captured, attribution rows seeded, unique canonical hash indexes on `source_attribution` and `core_baseline`, audit `object_key` widened to `varchar(420)`, `object_lookup` prefix(200) index, and audit list indexes exist. Baseline snapshot includes 117 baseline/attribution rows and canonical `item_hash` column shape.

### 3.2 `upgrade_missing_columns` (13 checks)
Legacy tables missing `role_key`, `item_hash`, audit `object_key`, and indexes. Verified `ensure_schema` returns true, `schema_health` empty, `role_key` added, `item_hash` added as `CHAR(64)`, both legacy attribution rows preserved, canonical hashes computed, unique hash index created, audit `object_key` added as `varchar(420)`, audit lookup prefix index + audit list indexes created, existing audit row preserved, version advanced to `1.1.6`, `arm_schema_error` cleared.

### 3.3 `current_version_missing_tables` (5 checks)
Schema version claims current while tables are missing. Verified `ensure_schema` repairs missing tables, all required tables exist afterward, `schema_health` empty, existing audit rows survived repair, version remains current.

### 3.4 `interrupted_partial` (11 checks)
Simulates an interrupted earlier migration (partial columns/indexes and existing attribution/baseline/audit rows in legacy format). Verified `ensure_schema` resumes and becomes healthy, preserves 3 attribution rows + core baseline row + audit row, rewrites all hashes canonically (including core baseline), creates unique indexes and rebuilds audit indexes, advances version, clears `arm_schema_error`.

### 3.5 `populated_legacy_batch` (21 checks)
Populated legacy tables with 1205 `source_attribution` rows, 620 `core_baseline` rows, and 300 audit rows. Verified all rows preserved, `item_hash` widened to `CHAR(64)`, canonical hashes verified at first/last attribution rows and baseline row 620, unique indexes created after rewrite on both tables, audit `object_key` widened to `varchar(420)`, `object_lookup` rebuilt as prefix(200), audit list indexes added, audit `object_key` values preserved, schema healthy, version `1.1.6`, schema error clear; repeated `ensure_schema` and `create_tables` remain true and idempotent (counts unchanged).

### 3.6 `duplicate_stop_recovery` (13 checks)
Legacy rows contain canonicalization duplicates. Verified duplicate scan stops migration (returns false) without deleting rows, mutating columns, or creating a unique index; records schema error; does not advance version. After resolving the duplicate, retry succeeds: surviving rows preserved with canonical hashes, unique index created, version advanced, schema error cleared, schema healthy.

### 3.7 `audit_widen_failure_recovery` (13 checks)
Simulates failure of the audit `object_key` widening ALTER. Verified widening failure returns false, audit `object_key` remains `varchar(191)`, dropped `object_lookup` index restored on failure, failure recorded in `arm_schema_error`, existing audit row preserved, version not advanced. After removing the blocker, retry succeeds: `object_key` widened to `varchar(420)`, `object_lookup` now prefix(200), row preserved, version advanced, schema healthy, `arm_schema_error` cleared.

## 4. Evidence integrity note

An earlier preliminary run produced a truncated/invalid `mig-fresh.json` in the temporary harness directory (interrupted write). It was excluded and is not present in `docs/audits/remediation-1.1.15/evidence/`; the complete authoritative fresh-activation result is `evidence/mig-fresh_activation.json`. All 7 delivered JSON files parse cleanly and report 0 failed checks.

## 5. Related regression tests

- `tests/phpunit/SchemaRecoveryTest.php` (26 tests) covers recovery ordering, missing tables/columns, `dbDelta` failure detection, version not advanced on failure, idempotent recovery, `maybe_upgrade` frontend/cron behavior, storage read failures distinguishing empty vs missing, and `create_tables` column declarations.
- `tests/phpunit/AttributionSeedTest.php::test_activator_skips_reconciliation_when_schema_fails` and `SchemaRecoveryTest::test_activator_does_not_claim_success_or_advance_version_on_failed_schema` cover `SRM-1115-024` activation guard.
- Main PHPUnit suite result: `OK (774 tests, 4971 assertions)` (`evidence/phpunit-main-final.log`).
