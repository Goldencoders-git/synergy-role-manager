# Phase 3 — Acceptance Corrections & Evidence

Scope: AUD-24, AUD-20, F-02A/AUD-09, AUD-17. No commit, push, deploy, package, migration or
production access was performed. Existing reports were not modified; this is a new file.

## 1. Repository state

**Initial** (recorded 2026-11-15 03:47 IST, before any Phase 3 edit): branch `main`, HEAD `f26a772`,
**49 changed paths = 37 modified + 12 untracked**, 0 deleted. `.phpunit.result.cache` mtime
`2026-11-14 04:55:40` (unchanged throughout; every run used `--do-not-cache-result`).

**Final** (recorded 2026-11-15 21:12 UTC, `docs/phase3-evidence/git-status-final.txt`): **55 changed
paths = 41 modified + 14 untracked**, 0 deleted. `git diff --stat`: **41 files changed, 3147
insertions(+), 427 deletions(-)**. The Phase 3 additions (`RoleCountAggregationTest.php`,
`docs/phase3-evidence/`, this report) are already inside those 14 untracked paths.
Nothing was staged, reset, stashed, checked out or removed.

> Note: the snapshots differ by **+6** paths (37→41 modified, 12→14 untracked). The initial snapshot
> was taken before Phase 3 began and cannot be re-taken; both are recorded as measured rather than
> reconciled, and the final snapshot (`git-status-final.txt`, full path list) is the auditable one.
> No path was deleted or renamed by Phase 3 in any case (`git status` shows 0 deletions).

New paths added by Phase 3: `tests/phpunit/RoleCountAggregationTest.php`,
`docs/phase3-evidence/` (13 captured files: concurrency ×2, corrective ×2, EXPLAIN ×3, phpunit ×2,
lint, WP role-model source, environment, final git status), this report. Outside the plugin:
`srm-verify/verify-concurrency.php`, `srm-verify/verify-concurrency-worker.php` (new) and a
schema-variant option added to `srm-verify/verify-explain.php`.

### Files changed and why

| File | Reason |
|---|---|
| `src/Core/OwnedRoleRegistry.php` | AUD-24: generation token (`GENERATION_FIELD` L60, `establish_generation` L118, `mint_generation` L155, `stamp_generation` L170, `current_generation` L206, `recorded_generation` L233) |
| `src/Audit/RollbackService.php` | AUD-24: `expected_create_generation()` L172 and the generation gate (`expected_generation` L257, live-token comparison L267) before `remove_role()` L276; delete-role restore establishes a fresh generation |
| `src/Rest/RolesController.php` | AUD-24: `establish_generation()` at creation with fail-closed rollback, `generation_token` in `after_state` (L304), lease release on rollback |
| `tests/phpunit/bootstrap.php` | AUD-17 `count_users()` double + counters; AUD-24 role-entry token mirroring (roles option ⇄ live role store); targeted option-failure flag |
| `tests/support/WordPressTestUser.php` | AUD-17: `WP_User_Query::$instances` counter (N+1 guard) |
| `tests/phpunit/RollbackIntegrityTest.php` | AUD-24: 6 new tests (external recreation, identical recreation, matching generation, missing generation, no identity evidence, capability-edit survival); success seeds now establish a generation |
| `tests/phpunit/OwnedRoleRegistryTest.php` | AUD-24: 4 new registry tests |
| `tests/phpunit/RollbackProtectionTest.php` | AUD-24: success seed establishes a generation |
| `tests/phpunit/UninstallContractTest.php` | AUD-20: 1 lifecycle-matrix test |
| `tests/phpunit/RoleCreateOwnershipContractTest.php` | AUD-24: stamp-failure (fail-closed) test |
| `tests/phpunit/RollbackRestStatusContractTest.php` | AUD-24/rollback REST status contract: 8 tests (503/404/409/403/400/200, foreign role, audit-write reporting); pre-existing untracked file, cited as evidence |
| `tests/phpunit/RoleCountAggregationTest.php` (new) | AUD-17: 5 dedicated aggregation tests |

## 2. AUD-24 — generation identity (VERIFIED)

### Why the old check could not work
The previous proof was a **content** fingerprint (`sha256(display_name \0 cap=1…)`), so an external
re-creation with the same key, name and capabilities produced an identical value and was deleted.

### What the platform actually offers
Verified against the running WordPress **7.1.4** source
(`docs/phase3-evidence/wp-roles-model.txt`, `wp-includes/class-wp-roles.php`):

- `WP_Roles::add_role()` (L176) refuses when the key exists, and otherwise **assigns a fresh array**
  `['name','capabilities']` — every other key on that entry is discarded;
- `WP_Roles::remove_role()` (L193) **unsets the whole entry**;
- `WP_Roles::add_cap()` (L231) mutates `['capabilities'][$cap]` and rewrites the outer array, so
  unknown keys on the entry **survive**.

There is no generation counter, so the only positively verifiable generation identity is a token
stored **inside the role's own entry**: it survives ordinary capability edits (the same object) and
is necessarily destroyed by any re-creation. Capabilities are never touched.

### Implementation
1. At creation, after `add_role()` + ownership registration, `establish_generation()` mints a
   128-bit token, writes it into the role entry (`arm_generation`), records it in the
   `arm_owned_roles` lease, and re-reads both. Any failure ⇒ the new role is removed, the lease is
   released, HTTP 500 (`arm_role_registration_failed`), and no audit row claims creation.
2. `create_role` writes the token into the audit `after_state.generation_token`.
3. `create_role` rollback (`apply_state`) now requires, before `remove_role()`, in order:
   - administrator guard → ownership lease → recorded content fingerprint present → **content
     fingerprint matches** → an expected generation token exists (audit row, else the lease) →
     the **live role entry still carries that exact token**.
   Missing expected evidence ⇒ `forbidden`; missing/different live token ⇒ `conflict`; nothing is
   removed and the entry stays retryable.
4. `delete_role` rollback (which re-creates the role) establishes a fresh generation.

### Test mapping (all five required cases)

| Case | Test |
|---|---|
| 1. Legitimate rollback of a plugin-created role | `RollbackIntegrityTest::test_create_rollback_with_role_present_verifies_removal_and_marks` (:83), `::test_create_role_rollback_still_applies_to_the_matching_generation` (:561, with `generation_token`), `RollbackProtectionTest::test_non_protected_role_creation_rollback_round_trip` |
| 2. Re-created externally, **different** contents | `RollbackIntegrityTest::test_create_role_rollback_never_deletes_an_externally_recreated_role` (:528) → `conflict` via the content gate |
| 3. Re-created externally, **identical** contents | `RollbackIntegrityTest::test_create_role_rollback_refuses_an_identical_external_recreation` (:587) → `conflict` via the token gate; role byte-identical, entry retryable |
| 4. Missing / incomplete evidence | `::test_create_role_rollback_without_identity_evidence_is_refused` (:675) and `::test_create_role_rollback_refuses_a_role_without_generation_evidence` (:621) → `forbidden` |
| 5. Compatibility / failure behaviour | `RollbackRestStatusContractTest` (8: 503/404/409/403/400/200), `RollbackIntegrityTest` mark-race + storage suite, `::test_capability_edits_preserve_the_recorded_generation` (:645), `RoleCreateOwnershipContractTest::test_generation_stamp_failure_rolls_back_and_releases_the_lease` (:209) |

Registry-level proof: `OwnedRoleRegistryTest` (:160 one token in both stores and verified,
:177 requires a lease, :190 a re-creation makes the generation unprovable, :205 malformed tokens
ignored).

## 3. AUD-20 — ownership & adoption evidence (VERIFIED)

### The actual data model (read, not assumed)
`src/Core/OwnedRoleRegistry.php` keeps evidence in **one** option, `arm_owned_roles`:

- a live lease per role key: `{ display_name, registered_at, generation }` (the `generation` field is
  the AUD-24 token, added by `establish_generation()`);
- a `__released` map per key: `{ registered_at, released_at }`, written only by `unregister()`
  (ARM's own delete path) and consumed only by `was_owned()`.

The **only** writer of a live lease is `RolesController::create_role` → `OwnedRoleRegistry::register()`,
immediately after `add_role()` succeeded for a key that did not exist. `delete_role` releases it;
`create_role` rollback releases it. Nothing else ever registers a key.

**There is no adoption path in the plugin.** `create_role` returns `arm_role_exists` (409) for a
pre-existing key and registers nothing; `RoleCreateOwnershipContractTest::test_preexisting_role_is_rejected_and_never_claimed`
and `::test_racing_foreign_creator_is_never_claimed_or_harmed` prove it. So the "adopted" category is
not a stored category at all — which is the strongest possible outcome for the preservation contract:
the preserved ledger cannot mislabel an adopted role, because the plugin never creates such a record.
`test_preserved_ledger_never_claims_adopted_or_external_roles` asserts exactly that (`owns()` and
`was_owned()` are both false for a pre-existing and for an external role).

### Lifecycle matrix

| Lifecycle stage | Plugin-created role | Pre-existing ("adopted") role | External role, never adopted |
|---|---|---|---|
| At creation | `register()` + `establish_generation()`: lease + token in the role entry + token in the audit `after_state` | nothing written (creation refused with 409) | nothing written |
| Normal operation | `owns()` true, `current_generation()` == `recorded_generation()` | `owns()` false, no token | `owns()` false, no token |
| Deactivation (`Deactivator`) | untouched — only cron events + rewrite rules | untouched | untouched |
| Uninstall, cleanup **enabled** (plugin deleted → `uninstall.php`) | **tables and configuration dropped** (incl. `arm_audit_log`, so create/delete rollback history is gone); roles option and the `arm_owned_roles` lease+token **preserved** | untouched; no lease to preserve | untouched; never claimed |
| Uninstall, cleanup **disabled** | There is no cleanup toggle: `uninstall.php` always drops its own tables/options and *always* preserves the ledger. "Cleanup disabled" therefore means **deactivation only**, where `Deactivator` drops nothing (`src/Core/Deactivator.php`) — evidence trivially intact. | same | same |
| Reinstall after uninstall | `owns()` still true; `current_generation()` and `recorded_generation()` still equal the original token ⇒ still plugin-created, still rollback-safe | still not owned; no token | still not owned; no token; `was_owned()` false |

Tests: `UninstallContractTest::test_ownership_ledger_is_never_deleted` (0 `delete_option`/`update_option`
for `arm_owned_roles`), `::test_ownership_evidence_survives_the_uninstall_reinstall_cycle`,
`::test_preserved_evidence_distinguishes_all_three_categories_after_reinstall` (Phase 3 addition — the
category matrix above, not just "the option still exists"), `::test_multisite_branch_contains_the_cleanup_calls`,
`::test_uninstall_never_mutates_roles_or_capabilities` (no `add_role`/`remove_role`/`add_cap`/`remove_cap`,
no `wp_user_roles` in `uninstall.php`).

### Verdict and residual risk
The approved preservation contract holds: roles, leases, generation tokens and release history survive
uninstall/reinstall and still separate the three categories. Remaining, non-blocking risks:

1. Uninstall drops `arm_audit_log` while keeping the lease. A plugin-created role therefore stays
   "owned" but its create/delete rollback history is genuinely gone — intentional (the audit log is
   the plugin's own table), and it cannot cause a wrong deletion, only a missing rollback entry.
2. A lease whose role was deleted externally before uninstall survives as a stale positive
   `owns()`. Nothing deletes on `owns()` alone (delete requires the role to exist, and `create_role`
   rollback also requires content + generation match), so this is a false-positive *permission* that
   cannot be exercised, not evidence loss. Not changed in Phase 3 (out of scope).

## 4. F-02A / AUD-09 — concurrency (VERIFIED, with stated limits)

### Method
Harness: `../srm-verify/verify-concurrency.php` + `../srm-verify/verify-concurrency-worker.php`
(outside the plugin tree). Each scenario creates **its own disposable schema** (`arm_conc_*`) on a local
server, then drops it; no shared or production database is touched. The migrator is the real
`SynergyRoleManager\Core\Database::create_tables()` executed by a worker process started with
`proc_open()`; the harness compares the workers' PIDs to prove the writers are **separate OS processes**,
not sequential calls or a static reading.

Engines: **MySQL 9.1.0** (port 3306) and **MariaDB 11.5.2** (port 3307). Both runs:
`docs/phase3-evidence/concurrency-mysql-9.1.0.log`, `.../concurrency-mariadb-11.5.2.log` —
`RESULT: ALL CONCURRENCY CHECKS PASSED (36 checks, server …)` on each.

### Scenarios → required invariants

| Required check | Scenario / check ids | Result |
|---|---|---|
| Two or more concurrent migration writers | S1, S2 (`proc_open`, distinct PIDs — S1.13, S2.3) | pass |
| Duplicate discovery before any mutation | S1.4/S1.5: zero row UPDATEs from either migrator | pass |
| Identical historical duplicates | S1: byte-identical rows in `source_attribution` | pass |
| Duplicate identities across relevant source rows | S1: second duplicate lives only in `core_baseline`; S1.7 no cross-table winner selection | pass |
| No partial mutation on duplicate | S1.6/S1.7 byte-identical rows, S1.8 `item_hash` still `CHAR(32)`, S1.9/S1.10 no UNIQUE index, S1.12 version not advanced | pass |
| Unique-constraint enforcement under concurrent insertion | S4.1/S4.2: exactly one of two simultaneous INSERTs commits, one row exists | pass |
| Correct duplicate-key handling | S4.4: rejected write carries errno **1062**, not a generic failure (exceptions off, as in `wpdb`) | pass |
| Hash-collision discrimination | SQL-level PHPUnit: `SchemaIndexLimitTest::test_hash_hit_with_different_full_identity_is_rejected`, `::test_null_vs_role_keys_coexist_via_distinct_hashes`, `::test_rejected_attribution_write_is_logged_and_never_misattributed`, `::test_rejected_duplicate_insert_leaves_the_existing_row_unchanged` — identity is decided by full stored values, never by hash equality | pass |
| Safe rerun after successful migration | S2.10/S2.11: rerun verifies true and issues zero hash UPDATEs; S5.1–S5.3 rerun after a stopped pass + manual resolution | pass |
| Race between scan and UNIQUE index | S3.2/S3.3: the migration stops, the racing duplicate row **survives** (nothing deleted), S3.4 no row lost, S3.6 recorded as `unique_index_failed_source_attribution` | pass |
| API idempotency / permission | The migration is not a REST endpoint: it runs on activation and in `Database::maybe_upgrade()`, which returns early unless `is_admin()` or `wp_doing_cron()` (`src/Core/Database.php:1100`). Idempotency: `SchemaRecoveryTest::test_repeated_recovery_checks_are_idempotent`, `::test_ensure_schema_is_true_when_nothing_is_missing`, S2.10/S2.11. REST permission is enforced once at the server boundary (`RestServer::permission_check` → `current_user_can( ARM_REQUIRED_CAPABILITY )`) and covered by the REST contract suites (`AuditRestEndpointsContractTest`, `AttributionRestContractTest`, `RollbackRestStatusContractTest`). | pass (indirect: no migration-specific permission surface exists) |

Absolute invariant re-checked: in every duplicate scenario the migration returned `false`, made **no**
row UPDATE, deleted/merged/overwrote nothing, and did not install the UNIQUE index over duplicate data.

### Limitations
- Single host, loopback, password-less local servers. Real cross-host latency, connection loss and
  deadlock timing are not exercised.
- Parallelism is "started within milliseconds of each other", not barrier-synchronised: interleavings
  are observed, not enumerated. The invariant is nevertheless checked structurally (zero mutation
  before the duplicate scan; engine-level 1062 for the racing insert).
- `Database::create_tables()` is invoked directly by the workers; the WP request lifecycle around it
  (activation hook, cron) is covered by PHPUnit, not by this harness.

## 5. AUD-17 — `count_users()` aggregation (VERIFIED)

### Path and consumers
- `RolesController::list_roles` → `user_counts_by_role()` (`src/Rest/RolesController.php:128`):
  **one** `count_users()` call per listing, `avail_roles` mapped to `role_key => int`.
- `RolesController::delete_role` uses `count_users_with_role()` (`:597`) — a single
  `WP_User_Query( role, fields=ID, number=1, count_total )` used only for the in-use guard (409), not a
  per-listing N+1.
- The pre-fix per-role loop survives **only** as the fallback for an environment where `count_users()`
  is missing or returns an unreadable shape; it is unreachable on any supported WordPress (shipped
  since 3.0).
- Response contract unchanged: bare array of role rows with the same keys; `per_page`/`page` are opt-in
  and slice the already-built array (`:100`–`:120`), so existing clients that pass neither receive a
  byte-identical payload.

### Test mapping (`tests/phpunit/RoleCountAggregationTest.php`, new)
| Test | Covers |
|---|---|
| `test_one_aggregation_answers_every_role_with_no_user_query` | exactly 1 `count_users()` call, `WP_User_Query::$instances === 0` (N+1 guard), counts from `avail_roles` |
| `test_empty_registry_uses_one_aggregation_and_builds_no_query` | empty case: one aggregation, empty payload, no query |
| `test_role_absent_from_the_aggregation_reports_zero` | normal/partial case: missing key ⇒ `user_count` 0, no query |
| `test_unreadable_aggregation_falls_back_to_one_query_per_role` | error case (`count_users()` → null): documented fallback, same numbers/shape |
| `test_pagination_slices_without_extra_aggregation_or_queries` | pagination preserves semantics: still 1 aggregation, 0 user queries, correct slice |

Double: `tests/phpunit/bootstrap.php:376` (`count_users`, call counter, failure switch, `avail_roles`
override), reset in `test_reset()`; `tests/support/WordPressTestUser.php` counts
`WP_User_Query::$instances`.

### Query evidence
- Call-level evidence is the counter assertions above (1 aggregation, 0 `WP_User_Query` while it is
  available) — this is the direct proof that the N+1 is gone, and it is what the suite actually runs.
- `count_users()` itself is WordPress core SQL (`usermeta` grouped by `meta_value` for the capability
  key). **No EXPLAIN was captured for it** in this environment — stated as a limitation rather than
  claimed.
- EXPLAIN evidence that does exist (`docs/phase3-evidence/explain-*.txt`, 5,000 seeded `arm_audit_log`
  rows) belongs to the audit **listing/count** queries, not to role user counts. Shipped schema vs
  legacy on MySQL 9.1.0 and MariaDB 11.5.2: `user_id`-only filtering goes from `type=ALL` (5,000 rows,
  legacy) to `type=ref key=user_lookup rows=203` (shipped), `is_rolled_back` uses
  `rolled_back_lookup` (≈3,999 rows), `COUNT(*)` unfiltered is `Select tables optimized away`;
  `object_type`-only still scans ≈3,249 rows via `object_lookup` on both variants (known, unchanged).

## 6. Reproducible commands & captured evidence

| Command | Result |
|---|---|
| `php vendor/bin/phpunit --do-not-cache-result` | `OK (493 tests, 2757 assertions)`, **EXIT=0** — `docs/phase3-evidence/phpunit-final.txt` (re-run at the end of this session; earlier identical run in `phpunit.txt`) |
| `php ../srm-verify/verify-corrective.php` (MySQL 9.1.0, MariaDB 11.5.2) | 43 checks each, `ALL REAL-MYSQL CHECKS PASSED` — `corrective-*.log` |
| `php ../srm-verify/verify-concurrency.php` (3306 / 3307) | 36 checks each, `ALL CONCURRENCY CHECKS PASSED` — `concurrency-*.log` |
| `php ../srm-verify/verify-explain.php` (schema variants) | `explain-*.txt` |
| PHP syntax lint over `src/`, `tests/`, `*.php` | no syntax errors — `lint.txt` |
| WP role-model source capture | `wp-roles-model.txt` (WordPress 7.1.4, `class-wp-roles.php` L176/L204/L232) |

Environment: PHP **8.2.27** (ZTS, Windows), PHPUnit **9.6.38**, MySQL **9.1.0**, MariaDB **11.5.2**,
WordPress source **7.1.4** — `docs/phase3-evidence/environment.txt`. Every PHPUnit run used
`--do-not-cache-result`; `.phpunit.result.cache` was already modified before Phase 3 and was not
touched by these runs (it still appears in `git status`, unchanged by us).

## 7. Final acceptance

| Finding | Status | Decisive evidence |
|---|---|---|
| **AUD-24** — rollback must never delete an externally re-created role, even with identical content | **VERIFIED** | Generation token inside the role entry (`OwnedRoleRegistry::GENERATION_FIELD`), required in addition to the content fingerprint before `remove_role()`. Identical external recreation ⇒ `conflict`, role byte-identical, audit row retryable (`RollbackIntegrityTest::test_create_role_rollback_refuses_an_identical_external_recreation`). Missing token/evidence ⇒ `forbidden` (`::test_create_role_rollback_refuses_a_role_without_generation_evidence`, `::test_create_role_rollback_without_identity_evidence_is_refused`). Matching generation ⇒ removal succeeds (`::test_create_role_rollback_still_applies_to_the_matching_generation`); capability edits keep the token (`::test_capability_edits_preserve_the_recorded_generation`); stamp failure fails creation closed and releases the lease (`RoleCreateOwnershipContractTest::test_generation_stamp_failure_rolls_back_and_releases_the_lease`). |
| **AUD-20** — ownership/adoption evidence preserved across uninstall/reinstall | **VERIFIED** | Matrix in §3; `arm_owned_roles` is never deleted or rewritten by `uninstall.php` (single-site **and** multisite), roles/`wp_user_roles` untouched, and the preserved lease+token still distinguishes plugin-created from never-adopted/external after reinstall. No adoption path exists, so nothing can be mislabelled. |
| **F-02A / AUD-09** — duplicate detection and concurrency | **VERIFIED** (with stated limits) | 36/36 checks on two engines with genuinely separate writer processes (§4); duplicates always stop the pass with zero mutation and no winner selection; engine-level 1062 handling proven. |
| **AUD-17** — `count_users()` aggregation | **VERIFIED** (aggregation); query-plan evidence limited | One `count_users()` per listing, 0 `WP_User_Query` while available, fallback/failure and pagination pinned by 5 new tests (§5). No EXPLAIN for `count_users()` was captured. |

### Deviations from the approved scope
- None in behaviour: only AUD-24 code, AUD-24/AUD-20/AUD-17 tests, the test doubles they need, and this
  report + `docs/phase3-evidence/` were added. Analysis scripts live outside the plugin
  (`../srm-verify/`), as in the earlier phases.
- AUD-20 needed **no** code change in this phase: the ledger-preserving `uninstall.php` was already in
  the working tree from the previous correction; Phase 3 added the lifecycle-matrix test that proves
  the three categories survive, and verified it by reading the data model rather than assuming it.

### Remaining risks
1. Generation identity is only as strong as the roles option: a third party that edits
   `wp_user_roles` directly and *copies* an `arm_generation` value could still forge it. Core's own
   API (`add_role`/`remove_role`) always destroys it, which is what the contract requires; a direct
   DB write is outside any in-process guarantee (documented, not hidden).
2. A pre-Phase-3 role (lease without token) becomes non-rollback-deletable by design (fail closed);
   the audit row stays retryable and the error message says why.
3. The concurrency harness runs on a single host without barrier synchronisation (§4 limitations).
4. No EXPLAIN exists for `count_users()`; the N+1 claim rests on call-count assertions, which is
   stronger than a plan for the eliminated query but does not cover core's aggregation plan.
5. `arm_audit_log` is dropped on uninstall while leases are preserved, so post-reinstall ownership is
   provable but historical rollback entries are not (intentional).

**Phase 3 can be considered complete: AUD-24 is resolved and verified, not blocked.**
