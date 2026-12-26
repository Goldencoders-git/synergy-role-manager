# Findings Register — Synergy Role Manager v1.1.15

- **Audit date:** 2026-12-25
- **Audit baseline:** current working tree (including pre-existing uncommitted changes), read-only
- **Scope:** all 39 plain production PHP files, all 46 `assets/src` files, 80 test PHP files, 21 Cypress component specs, 21 Cypress E2E specs, build/publish configuration, and packaged v1.1.15 artifact.
- **Excluded from inspection/execution:** `RTL_License_255c7cbb4a805598.php` (untracked, ionCube-encrypted; SHA-1 `134014e533f02db93d96cf014695fc12ecc7ae28`; not packaged).
- **Severity scale:** Critical / High / Medium / Low / Informational.
- **Confidence:** High = directly confirmed by source inspection and/or deterministic static check; Medium = strongly indicated by source inspection but runtime-dependent; findings below are all static-inspection findings unless noted. No exploit attempts or mutating tests were executed.

## Summary table

| ID | Severity | Subsystem | Title | Confidence |
|---|---|---|---|---|
| SRM-1115-001 | Critical | Licensing / bootstrap | License gate disabled by unconditional override; artifact not packaged | High |
| SRM-1115-002 | High | Tests / licensing | Test suite codifies the bypass and masks entry-file license logic | High |
| SRM-1115-003 | High | Database / schema recovery | Migration ordering and failure paths can block upgrades or damage schema/index | High |
| SRM-1115-004 | High | Content access | Evaluator fails open on unknown conditions and mishandles OR with unknown | High |
| SRM-1115-005 | High | Content access | IP condition evaluation ignores rule-action polarity inversion | High |
| SRM-1115-006 | High | Content access | Enforcement gaps in REST routes, archives/search/feeds, and listing queries | High |
| SRM-1115-007 | Medium | Licensing / REST | Settings write endpoint has no license gate; inactive-license tests cover only reads | High |
| SRM-1115-008 | Medium | Authorization / rules | Protected-capability list is incomplete; unscoped rules can apply to administrators | High |
| SRM-1115-009 | Medium | Role lifecycle | Lifecycle assignment/removal lacks protected-role and ownership checks | High |
| SRM-1115-010 | Medium | Role lifecycle | State-machine/atomicity defects: orphan rows, races, false success, 20-user limit | High |
| SRM-1115-011 | Medium | REST / lifecycle | Settings endpoint writes before full validation and ignores option write results | High |
| SRM-1115-012 | Medium | Frontend / settings | Failed settings fetch is hidden and defaults can overwrite stored settings | High |
| SRM-1115-013 | Medium | Data integrity / REST / rollback | Capability mutation and rollback paths do not verify persistence or roll back | High |
| SRM-1115-014 | Medium | Frontend / rules | Condition editor re-serializes IDs per keystroke, breaking multi-ID entry | High |
| SRM-1115-015 | Medium | Frontend / rules | Filtered reorder swaps hidden rules; priority swap is non-atomic and unguarded | High |
| SRM-1115-016 | Medium | Frontend / matrix | Toggles made during save are cleared/overwritten; discard active during save | High |
| SRM-1115-017 | Medium | Frontend / audit | Unprotected `JSON.parse` in render crashes audit detail on malformed JSON | High |
| SRM-1115-018 | Medium | Frontend / lifecycle | User picker capped/error-swallowing, dialog state not reset, save/sweep feedback incomplete | High |
| SRM-1115-019 | Medium | Inspector | Access inspector returns inaccurate page-access and role-scope findings | High |
| SRM-1115-020 | Medium | Tracking / attribution | Evidence integrity gaps on failed writes and snapshot/state transitions | High |
| SRM-1115-021 | Low | REST / rules metadata | Metadata/order inconsistencies: unused attribution lookup, 4-of-10 condition types, tie order | High |
| SRM-1115-022 | Low | Rules validation | Redirect validator accepts protocol-relative URLs as relative (mitigated) | High |
| SRM-1115-023 | Low | Uninstall | Lifecycle options left on single-site; multisite limited to default 100 sites | High |
| SRM-1115-024 | Low | Activation | `reconcile_all()` invoked even when schema check failed | High |
| SRM-1115-025 | Low | Frontend / rule dialog | Index keys with per-card local draft state risk misattached condition inputs | Medium |
| SRM-1115-026 | Low | Frontend / licensing | Protected endpoints are fetched on mount even when license is inactive | High |
| SRM-1115-027 | Low | Frontend / privacy & CSP | External CDN font import in global stylesheet | High |
| SRM-1115-028 | Informational | Repository hygiene | Leftover `.bak-rtl-20261028-004229` backup in `assets/src` | High |
| SRM-1115-029 | Informational | Frontend / user guide | Content text used as React keys; duplicate text could collide | Medium |
| SRM-1115-030 | Informational | Frontend / dashboard | Partial source failures only summarized globally; four-source count assumption | High |

---

## Confirmed findings

### SRM-1115-001 — License gate disabled by unconditional override; artifact not packaged

- **Severity:** Critical
- **Status:** Confirmed defect (static inspection; not executed)
- **Subsystem:** Licensing / plugin bootstrap / packaging
- **Files/lines:**
  - `synergy-role-manager.php:88-152` (commented `require_once` at line 91; `class_exists(..., false)` at 111; unconditional assignments at 142-143; constants at 146-152)
  - `publishPackages/v1.1.15/synergy-role-manager/synergy-role-manager.php:88-152` (same override)
  - `publish.ps1:55-96` (`RootFiles`/`ExcludedPaths`; license artifact not included)
  - `RTL_License_255c7cbb4a805598.php` (present in working tree only; absent from package)
- **Technical explanation:** The loader call is commented out, and the gate then tests `class_exists($rtlLicenseClassName, false)` with autoload disabled, so the license class can never be loaded. Regardless of that check, lines 142-143 unconditionally execute `$rtlLicenseActive = true; $rtlLicenseState = 'active';` before defining `SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE` and `SYNERGY_ROLE_MANAGER_RTL_LICENSE_STATE`. The published v1.1.15 entry file contains the identical override. `publish.ps1` does not include the license artifact in the package, so on a real install the artifact is absent while the entry file still forces the active state.
- **Root cause:** A temporary manual-activation override was left in production code after the real gate, and the release packaging process does not ship the artifact or enforce a non-bypassed entry file.
- **Trigger conditions:** Every WordPress request that loads the plugin; no license or artifact required.
- **Expected vs actual:** Expected: license state derived from authentic artifact, SHA-1 pin check, and `isActive() === true`, with inactive/unverified states enforced. Actual: state is always `active` / constant `true`.
- **Impact:** All license-protected features (Attribution, Audit, Rules mutations, rollback, snapshots/reconciliation gates, etc.) are effectively unlocked for every installation. Licensing policy and paid-feature enforcement are non-functional, and the shipped package cannot even perform real validation because the artifact is excluded.
- **Reproduction/evidence:** `package-v1.1.15-evidence.txt` (lines 86-152 of the packaged entry file; artifact absent from package; SHA-1 of working-tree artifact); direct reading of `synergy-role-manager.php:86-152` and `publish.ps1`.
- **Confidence:** High.
- **Remediation direction:** Restore a single authentic validation path that loads the license artifact via a safe mechanism, removes the unconditional override, verifies SHA-1 and `isActive() === true`, defines constants once from the computed verdict, and either ships the artifact in the release package or explicitly supports a documented build-time license provisioning flow. Add a release-blocking check that fails packaging when the override is present or the artifact is missing.
- **Regression test:** Entry-contract test that loads the real entry file in isolated subprocesses for `active`, `inactive`, `missing`, `tampered`, `truthy`, `no-method`, `throws`, and `production-name-active` fixtures and asserts the resulting constants; a packaging test asserting the artifact presence policy and absence of the override.

### SRM-1115-002 — Test suite codifies the bypass and masks entry-file license logic

- **Severity:** High
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Tests / licensing contract
- **Files/lines:**
  - `tests/phpunit/LicenseEntryContractTest.php:67-91` (`testTheTemporaryManualActivationIsPreserved`)
  - `tests/phpunit/LicenseEntryContractTest.php:120-141` (asserts `src/Licensing/LicenseGate.php` must not exist)
  - `tests/phpunit/bootstrap.php:16-100` (predefines license constants from fixture doubles before entry file loads)
  - `phpunit.xml` (comments/testsuite references to non-existent `LicenseGate.php` / `LicenseGateTest.php`)
  - `tests/fixtures/licenses/{active,inactive,truthy,no-method,throws,production-name-active}.php` (6 files; `missing` is the absence-of-artifact scenario, not a fixture file)
- **Technical explanation:** The main PHPUnit contract explicitly asserts that the temporary manual-activation override remains in the entry file, so fixing SRM-1115-001 would fail the existing test suite. The bootstrap predefines `SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE/STATE` from fixture doubles before the entry file is loaded, masking the entry file's own logic. Only `active`/`inactive` scenarios are mapped in bootstrap despite six fixture files; edge scenarios (`truthy`, `no-method`, `throws`, `production-name-active`) are not exercised through the entry contract.
- **Root cause:** Tests were written to preserve the temporary override and to stub around the missing license gate rather than test the production entry contract.
- **Trigger conditions:** Running PHPUnit/CI; any attempt to restore real gating without updating these tests.
- **Expected vs actual:** Expected: tests assert fail-closed production behavior and cover all fixtures. Actual: tests lock in fail-open override and hide entry-file behavior.
- **Impact:** False-green licensing coverage; a critical security regression is institutionalized as the expected contract.
- **Reproduction/evidence:** Direct reading of the cited test/bootstrap lines; `phpunit.xml` references; fixture inventory in `test-inventory.md`.
- **Confidence:** High.
- **Remediation direction:** Replace the "preserve override" assertion with fail-closed contract tests; remove predefinition of license constants from bootstrap or isolate it to unit tests that explicitly do not test the entry file; wire all fixture scenarios into the entry contract; clean stale `LicenseGate` comments/paths.
- **Regression test:** Rewrite `LicenseEntryContractTest` to run the entry file in clean subprocesses per fixture and assert constants/notices; add CI check that the override string is absent and all fixture scenarios have assertions.

### SRM-1115-003 — Migration ordering and failure paths can block upgrades or damage schema/index

- **Severity:** High
- **Status:** Confirmed defect (static inspection; runtime DB failure paths not executed)
- **Subsystem:** Database / schema recovery
- **Files/lines:**
  - `src/Core/Database.php:1043-1060` (in-place migrations run before `dbDelta()`)
  - `src/Core/Database.php:346-460` (`migrate_identity_storage`: full-table `SELECT *` at 372; per-row `$wpdb->update()` at 436-453; `ADD COLUMN item_hash ... AFTER role_key` at 421)
  - `src/Core/Database.php:649-730` (`migrate_audit_object_key`: returns false when `object_key` missing at 679-682; drops `object_lookup` at 705-708 before widening at 718-722)
  - `src/Core/Database.php:268-294` (`schema_health()` queries `item_hash` at 287 even if column missing)
- **Technical explanation:** `create_tables()` runs `migrate_identity_storage()` and `migrate_audit_object_key()` before `dbDelta()`. If a legacy/partially created table lacks `role_key`, the identity migration's `ADD COLUMN ... AFTER role_key` fails and returns false, so `dbDelta()` never runs and the stored schema version never advances. If `audit_log.object_key` is missing, `migrate_audit_object_key()` returns false and likewise blocks `dbDelta()`. The audit migration drops the `object_lookup` index before widening the column; if the widening ALTER fails, the index remains dropped. `schema_health()` assumes `item_hash` exists and will itself error when the column is missing. The identity migration also loads every row with `SELECT *` and performs one `UPDATE` per changed row, which is a scalability/upgrade-time risk on populated tables.
- **Root cause:** Recovery migrations assume a partially complete table layout and mutate indexes before verifying that the subsequent ALTER can succeed; verification is not resilient to missing columns.
- **Trigger conditions:** Upgrade from an older/partial schema missing `role_key` or `object_key`; failed `ALTER` during widening; large populated identity tables; any table with missing `item_hash` during health check.
- **Expected vs actual:** Expected: recovery is idempotent, adds missing columns via `dbDelta`/guarded DDL, verifies post-state, and never worsens schema on failure. Actual: ordering can deadlock upgrade progress, drop an index before a fallible ALTER, and health check can query absent columns.
- **Impact:** Plugin upgrade can stall with schema version not advanced; audit lookup index may be lost; `schema_health()` can produce SQL errors/misdiagnosis; large tables slow or time out during migration.
- **Reproduction/evidence:** Static reading of cited lines; `SchemaRecoveryTest` only models missing tables and dbDelta-adds-columns, not missing `role_key`/`object_key` ordering or index-loss-on-ALTER-failure paths (coverage gap).
- **Confidence:** High (static); runtime DB engine behavior unverified.
- **Remediation direction:** Run base `dbDelta()`/guarded `ADD COLUMN` before dependent migrations; make migrations check for required columns and create missing ones safely; widen column before dropping/recreating index (or rebuild index in a `finally`/retry path); batch identity rewrites with keyset pagination; make `schema_health()` column-existence-aware.
- **Regression test:** Add `SchemaRecoveryTest` cases for tables missing `role_key`, missing `object_key`, failed widening ALTER (assert index restored), missing `item_hash` health check, and large-row migration batching/idempotency.

### SRM-1115-004 — Content access evaluator fails open on unknown conditions and mishandles OR with unknown

- **Severity:** High
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Content access / rule evaluation
- **Files/lines:**
  - `src/Access/ContentAccessEvaluator.php:30-35` (documented rule: inconclusive rule decides nothing and evaluation continues)
  - `src/Access/ContentAccessEvaluator.php:204-210` (`conditions_result()` returns unknown if any condition is null even under OR)
  - `src/Access/ContentAccessEvaluator.php:486-496` (`decide()` returns `NONE`/inconclusive immediately on unknown)
- **Technical explanation:** The class docblock states that an inconclusive rule decides nothing and evaluation continues with the next rule. In `decide()`, when `conditions_result()` returns unknown, the function immediately returns the "no rule" result instead of continuing to later rules. Therefore an earlier rule with an unevaluable/malformed/unsupported condition suppresses every later restricting rule. Separately, `conditions_result()` marks the whole expression unknown when any condition is null even if another OR branch is definitively true (so `true OR unknown` fails to match).
- **Root cause:** Control flow contradicts the documented continue-on-inconclusive semantics, and OR logic uses "any null => unknown" rather than three-valued logic where a true branch decides.
- **Trigger conditions:** A rule contains an unknown/unsupported/malformed condition, or a context-dependent condition cannot be evaluated (e.g., anonymous user with user-meta condition), and a later rule would restrict the request; or an OR expression has one true branch and one unknown branch.
- **Expected vs actual:** Expected: inconclusive rules are skipped and later rules evaluated; `true OR unknown` is true. Actual: evaluation stops at the first inconclusive rule; `true OR unknown` is unknown/non-match.
- **Impact:** Content restrictions can silently fail open when an unrelated rule is inconclusive; OR rules can fail to protect content or fail to allow as configured.
- **Reproduction/evidence:** Direct reading of the cited lines; `ContentAccessEvaluatorTest` has 20 tests but does not cover continue-after-unknown or `true OR unknown` semantics.
- **Confidence:** High.
- **Remediation direction:** Implement three-valued logic (`true`/`false`/`unknown`) with proper AND/OR truth tables; in `decide()`, continue to the next rule on unknown as documented; add explicit tests for unknown before a restricting rule and OR with true+unknown.
- **Regression test:** Unit tests: unknown-condition rule followed by deny rule => deny applies; `true OR unknown` => match; `false OR unknown` => unknown/inconclusive; `unknown AND true` => unknown; malformed condition does not suppress later rules.

### SRM-1115-005 — IP condition evaluation ignores rule-action polarity inversion

- **Severity:** High
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Content access / rule evaluation
- **Files/lines:**
  - `src/Access/ContentAccessEvaluator.php:387-412` (`evaluate_ip()`)
  - `src/Rules/RuleEngine.php:177-191` (inversion for deny/redirect/message actions)
- **Technical explanation:** `RuleEngine` inverts the condition result for deny/redirect/message actions so that an allow-list style condition under a deny action restricts clients that do not match the listed values. `ContentAccessEvaluator::evaluate_ip()` returns the raw match result without the equivalent inversion. Consequently a content rule with an IP condition and deny/redirect/message action restricts the listed clients instead of the others.
- **Root cause:** The content-access evaluator re-implements IP matching but does not mirror the capability engine's action-polarity handling.
- **Trigger conditions:** A content rule using an IP condition with `deny`, `redirect`, or `message` action (e.g., "deny everyone except these IPs" expressed as a deny rule on the listed IPs).
- **Expected vs actual:** Expected: same polarity semantics as `RuleEngine` for the same action/condition combination. Actual: matched clients are restricted and non-matching clients pass, opposite of the documented deny-list inversion behavior.
- **Impact:** Content access restrictions can protect the wrong audience and leave intended-excluded clients unrestricted.
- **Reproduction/evidence:** Compare `ContentAccessEvaluator.php:387-412` with `RuleEngine.php:177-191`; no test covers action-polarity parity for IP conditions in content rules.
- **Confidence:** High.
- **Remediation direction:** Share one condition-evaluation/polarity helper between `RuleEngine` and `ContentAccessEvaluator`, or apply the same inversion in `evaluate_ip()`/`evaluate_rule()` for deny/redirect/message actions; document semantics for allow rules.
- **Regression test:** Parity tests running the same rule through `RuleEngine` and `ContentAccessEvaluator` for each action (`allow`, `deny`, `redirect`, `message`) and matching/non-matching IP values.

### SRM-1115-006 — Enforcement gaps in REST routes, archives/search/feeds, and listing queries

- **Severity:** High
- **Status:** Confirmed defect (static inspection; runtime hook behavior not executed)
- **Subsystem:** Content access / REST / listings
- **Files/lines:**
  - `src/Access/ContentAccessService.php:607-684` (`filter_rest_dispatch()`: route regex only matches `/wp/v2/<segment>`; `/wp/v2/block-renderer/<name>` and `/oembed/1.0/embed` return early; `/wp/v2/search` and `/wp/v2/comments` match the regex but map to non-post-type targets)
  - `src/Access/ContentAccessService.php:261-319` (`target_for_request()` leaves `post_type` empty for taxonomy archives/search/feeds)
  - `src/Access/ContentAccessService.php:1065-1090` (`filter_listing_clauses()` only excludes item-rule denied IDs)
  - `src/Access/ContentAccessService.php:827-870` (`denied_post_ids()` line 857 checks `current_user_can('edit_post', $post_id)` against the current user, not the passed `$user_id`)
- **Technical explanation:** Several read paths are not covered by content rules:
  1. REST route filter only handles `/wp/v2/<segment>` with optional numeric ID; block-renderer and oEmbed routes bypass evaluation. `/wp/v2/search` and `/wp/v2/comments` match the regex but map to a segment that is not a post type, so post-type/item rules do not apply to the underlying posts/comments.
  2. For taxonomy archives, search, and feeds, `target_for_request()` builds an archive target with empty `post_type` (taxonomy archive explicitly sets `''` at line 296), so post-type-scoped rules do not match those requests.
  3. `filter_listing_clauses()` excludes only posts returned by `denied_post_ids()`, which is based on item-rule candidates (`item_rule_candidates()`); whole-archive post-type or taxonomy rules are not applied to listing queries, so archive/listing output is not filtered according to those rules.
  4. `denied_post_ids()` uses `current_user_can()` for the current user rather than the passed `$user_id`; current callers pass the current user, so this is latent, but any future/non-current use (or inspector/shared call) would evaluate the wrong subject.
- **Root cause:** Route/target mapping is incomplete, listing filtering only considers item-target rules, and the shared denied-ID helper mixes current-user capability checks with an explicit user parameter.
- **Trigger conditions:** Protected content accessed through block-renderer/oEmbed/search/comments REST routes, taxonomy/search/feed archives, or archive/listing queries governed by post-type or taxonomy rules; or a caller invoking `denied_post_ids()` for a user other than the current user.
- **Expected vs actual:** Expected: content rules apply consistently to all read entry points and listings/archives, and per-user evaluation uses the supplied user ID. Actual: listed paths bypass or partially bypass rules, and listing clauses ignore non-item rules.
- **Impact:** Restricted posts/media can be discovered or rendered through uncovered REST/archive/search/feed/listing paths, undermining content protection.
- **Reproduction/evidence:** Direct reading of cited lines; `ContentAccessEnforcementTest` and `ContentVisibilityTest` do not cover block-renderer/oEmbed/search/comments routes or post-type/taxonomy archive rules on listings (coverage gap).
- **Confidence:** High (static); exact WordPress hook ordering/query behavior not executed.
- **Remediation direction:** Centralize request-target resolution and route allow-listing; explicitly handle block-renderer/oEmbed/search/comments routes; populate post_type for taxonomy archives (or evaluate all matching post types); apply post-type/taxonomy rules to listing clauses (e.g., exclude post types/taxonomies denied for the user); pass `$user_id` through capability checks (`user_can($user_id, 'edit_post', $post_id)`).
- **Regression test:** Integration/unit tests for each route shape, archive/search/feed target, listing clause filtering for post-type/taxonomy rules, and `denied_post_ids()` with a non-current user.

### SRM-1115-007 — Settings write endpoint has no license gate; inactive-license tests cover only reads

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Licensing / REST settings
- **Files/lines:**
  - `src/Rest/SettingsController.php:24-46` (GET and PUT both use only `RestServer::check_permission` / `manage_options`)
  - `src/Rest/SettingsController.php:58-130` (`update_settings()` has no `LicenseManager::is_active()` check)
  - `assets/src/pages/SettingsPage.js` (UI locks settings when license inactive; `LicenseLockedStates` PO-4)
  - `tests/phpunit-unlicensed/LicenseInactiveEnforcementTest.php` (tests `get_settings()`, not `update_settings()`)
- **Technical explanation:** The frontend treats settings as license-protected and disables saving when inactive, but the REST `PUT /settings` callback never checks `LicenseManager::is_active()`. Any user with `manage_options` can update retention/tracking settings while the license is inactive. The unlicensed test suite exercises only the read endpoint, so this gap is not caught.
- **Root cause:** License gating was applied inconsistently between read/UI and write endpoint, and tests mirror only the read path.
- **Trigger conditions:** License inactive/unverified and an administrator sends `PUT /settings` directly.
- **Expected vs actual:** Expected: license-protected settings writes return `403/arm_license_required` when license is not active, matching the UI contract. Actual: write succeeds with only capability permission.
- **Impact:** Inconsistent license enforcement; protected subsystem configuration can be changed while the license is inactive despite the UI lock.
- **Reproduction/evidence:** Direct reading of `SettingsController.php`; compare with gated controllers (`AttributionController`, `AuditController`, `RulesController`) and `LicenseInactiveEnforcementTest.php`.
- **Confidence:** High.
- **Remediation direction:** Add a centralized license-required permission callback for protected write routes (and align GET policy), or gate `update_settings()` explicitly; extend inactive-license tests to all protected methods.
- **Regression test:** Unlicensed test asserting `PUT /settings` returns 403 `arm_license_required` and does not change `arm_settings`; licensed test asserting update succeeds; UI contract test unchanged.

### SRM-1115-008 — Protected-capability list is incomplete; unscoped rules can apply to administrators

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection; runtime lockout path depends on rule configuration)
- **Subsystem:** Authorization / rule safety
- **Files/lines:**
  - `src/Core/ProtectedTargets.php:28-38` (`PROTECTED_CAPABILITIES` has 9 capabilities)
  - `src/Rules/RuleRepository.php:544-563` (only rejects protected capabilities for capability targets)
  - `src/Rules/RuleEngine.php:84-132` (`filter_map_meta_cap()` applies unscoped rules to administrators; inactive rules skipped at 104)
- **Technical explanation:** `PROTECTED_CAPABILITIES` protects only `manage_options`, `activate_plugins`, `read`, `edit_users`, `create_users`, `delete_users`, `promote_users`, `list_users`, `remove_users`. Common administrative capabilities such as `edit_posts`, `manage_plugins`, `edit_others_posts`, `edit_published_posts`, `publish_posts`, `delete_posts`, `manage_categories`, etc. are not protected. A capability rule with an empty `role_key` is unscoped and `RuleEngine::filter_map_meta_cap()` applies unscoped rules to administrators as well, so a deny rule on `edit_posts` or `manage_plugins` can restrict administrator capabilities and risk admin lockout. Inactive rules are skipped (line 104), so the trigger requires an active rule.
- **Root cause:** The protected-capability policy is a small denylist that does not cover the capabilities administrators rely on, and unscoped rules are not excluded from applying to the administrator role.
- **Trigger conditions:** An administrator (or someone allowed to create rules) creates an active unscoped deny rule targeting an unprotected but admin-critical capability.
- **Expected vs actual:** Expected: rules cannot target capabilities/roles required for administration or lock out administrators. Actual: allowed for many admin capabilities and unscoped rules apply to admins.
- **Impact:** Administrator lockout / loss of management capabilities; requires DB/manual recovery. Severity depends on who can create rules (currently `manage_options`).
- **Reproduction/evidence:** Direct reading of `ProtectedTargets.php:28-38`, `RuleRepository.php:544-563`, `RuleEngine.php:84-132`.
- **Confidence:** High (static path); runtime lockout not executed.
- **Remediation direction:** Expand the protected capability policy (prefer explicit allowlist of safely targetable capabilities or a comprehensive admin-critical list), reject unscoped rules that match administrators, and add a pre-save impact check warning/blocking rules that would remove admin capabilities.
- **Regression test:** Rule validation tests for each admin-critical capability; evaluator test showing unscoped rules do not restrict administrator subject; rule-creation rejection tests.

### SRM-1115-009 — Lifecycle assignment/removal lacks protected-role and ownership checks

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Role lifecycle / authorization
- **Files/lines:**
  - `src/Lifecycle/RoleLifecycleService.php:134-176` (`assign()` checks only user/role existence, no `ProtectedTargets`, ownership, or `promote_users` check)
  - `src/Lifecycle/RoleLifecycleService.php:267-319` (cancel path removes managed role without protected-role check)
  - `src/Lifecycle/RoleLifecycleService.php:478-493` (expiration removes role without protected-role check)
  - `src/Lifecycle/RoleLifecycleService.php:839-852` (`remove_role()` removes any role)
  - `src/Rest/LifecycleController.php` (route permission is shared `manage_options`)
- **Technical explanation:** `assign()` validates that the user and role exist and the expiry is valid, but does not consult `ProtectedTargets` or verify the actor may assign/promote to that role. The administrator role can therefore be assigned as a time-limited role. Cancellation and expiration call `remove_role()` for the managed role without excluding `administrator`; `keep_reason()` only preserves roles the user held before the grant, so if the role was newly granted by the lifecycle assignment it is removed, including `administrator`.
- **Root cause:** Lifecycle operations were built around generic role keys and do not share the protected-target guard used by matrix/role/rule paths.
- **Trigger conditions:** Admin creates a time-limited assignment for the `administrator` role (or any protected role); assignment expires or is cancelled.
- **Expected vs actual:** Expected: protected roles (at minimum `administrator`) cannot be assigned or removed through lifecycle flows; actor capability/ownership checks apply. Actual: any existing role, including `administrator`, can be granted and later removed.
- **Impact:** Administrator role can be removed from a user by expiration/cancel, risking lockout; lifecycle bypasses protected-role policy.
- **Reproduction/evidence:** Direct reading of cited lines; compare with `ProtectedTargets` usage in `MatrixController`/`RolesController`.
- **Confidence:** High.
- **Remediation direction:** Reject protected roles in `assign()`, `cancel()`/`apply_expiration()` removal paths, and `remove_role()`; enforce actor authorization (`promote_users` / target capability checks) at controller/service boundary; document allowed lifecycle role set.
- **Regression test:** Lifecycle tests: assigning `administrator` rejected; cancel/expiry of an assignment that granted `administrator` never removes it; protected role cannot be removed; actor without required capability rejected.

### SRM-1115-010 — Lifecycle state-machine/atomicity defects: orphan rows, races, false success, 20-user limit

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Role lifecycle / data integrity
- **Files/lines:**
  - `src/Lifecycle/RoleLifecycleService.php:158-176` (lifecycle row created before `add_role()`; on add failure returns error without deleting orphan active row)
  - `src/Lifecycle/RoleLifecycleService.php:212-258` (renew non-atomic read/check/update)
  - `src/Lifecycle/RoleLifecycleService.php:267-319` (cancel updates status then removes role; returns success even if remove fails; non-atomic)
  - `src/Lifecycle/RoleLifecycleService.php:353-376` (`process_expired()` claims after `due()` without re-checking expiry; claim only `status='active'`; release on failure)
  - `src/Lifecycle/RoleLifecycleService.php:478-493` (remove-role failure still records `expired` and returns `expired`, consuming claim)
  - `src/Lifecycle/RoleLifecycleService.php:368-376` / `apply_expiration` restore failure path
  - `src/Lifecycle/RoleLifecycleService.php:654-663` (`search_users()` hard limit 20)
  - `src/Lifecycle/RoleLifecycleRepository.php` (`claim` / `update` / `due`)
- **Technical explanation:**
  1. `assign()` inserts the lifecycle row before granting the role; if `add_role()` fails, it returns `user_update_failed` but leaves the active lifecycle row in place, creating an orphan assignment that may later expire/remove a role or block re-assignment (`already_assigned`).
  2. `renew()` and `cancel()` perform read-check-update without row locking/conditional transitions; concurrent renew/cancel/expire requests can interleave.
  3. `cancel()` returns `success: true` with `role_removed` possibly false/null even when role removal failed, and records a cancelled event; expiration removal failure at lines 478-493 still records `expired` and returns `expired`, so the claim is permanently consumed and the role remains granted with no retry. The restore failure path returns `failed` and releases the claim, but remove-role failure is not treated as failed.
  4. `process_expired()` selects due rows (`status='active' AND expires_at <= now`), then claims each row; `claim()` only checks `status='active'` (per code path) and does not re-check expiry or lock atomically with the due selection, so a renewal between `due()` and `claim()` can still be expired. The sweep also processes at most `SWEEP_BATCH` per run and ignores failures/locks in UI.
  5. `search_users()` caps results at 20, which the frontend treats as the full user list.
- **Root cause:** Multi-step state transitions are not wrapped in transactions/conditional SQL, failure branches are not propagated consistently, and the user search API is hard-limited without pagination.
- **Trigger conditions:** `add_role()`/`remove_role()` failure or race, concurrent lifecycle operations, renewal during sweep window, sites with >20 users.
- **Expected vs actual:** Expected: atomic state transitions, rollback/cleanup on failure, accurate status/counters, retryable failures, and complete user search. Actual: orphan rows, lost claims/roles, false success, race outcomes, and inaccessible users beyond 20.
- **Impact:** Role assignments/removals can be lost or left inconsistent; orphan rows block operations; failures are hidden; large sites cannot manage most users.
- **Reproduction/evidence:** Direct reading of cited service/repository lines; `RoleLifecycleTest` (28 tests), `LifecycleSchedulingTest` (8), `LifecycleReconciliationTest` (16) do not cover these failure/race paths (coverage gap).
- **Confidence:** High (static); concurrency not executed.
- **Remediation direction:** Wrap create+add_role in a compensating transaction/cleanup (delete row on grant failure); use conditional updates (`WHERE id=? AND status='active'` and expiry predicate) and row locks/transactions; treat role-removal failure as `failed` and release claim/retry; re-check expiry in `claim()`; add paginated user search endpoint/UI; report failed/locked counts in sweep UI.
- **Regression test:** Failure-injection tests for `add_role`/`remove_role` (orphan cleanup, claim release, failed status), race simulation for renew-vs-claim, expiry re-check at claim, and paginated user search >20.

### SRM-1115-011 — Lifecycle settings endpoint writes before full validation and ignores option write results

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** REST / lifecycle settings
- **Files/lines:** `src/Rest/LifecycleController.php:278-305`
- **Technical explanation:** `update_settings()` validates and immediately persists `behavior` via `update_option()` at line 288, then validates `expiring_days` at lines 292-301. If `expiring_days` is invalid, the endpoint returns HTTP 400 after the behavior option has already changed. Both `update_option()` return values are ignored, so storage failures are not reported.
- **Root cause:** Validation and persistence are interleaved per field instead of validate-all-then-write, and write results are discarded.
- **Trigger conditions:** `PUT` lifecycle settings with valid `behavior` and invalid `expiring_days`; or DB/option write failure.
- **Expected vs actual:** Expected: invalid payload changes nothing and returns 400; write failures return an error. Actual: partial setting change despite 400; silent failure ignored.
- **Impact:** Client sees validation error but stored behavior changed; UI/state divergence and hidden persistence failure.
- **Reproduction/evidence:** Direct reading of `LifecycleController.php:278-305`.
- **Confidence:** High.
- **Remediation direction:** Validate both fields first, then write both; check `update_option()` results and return error on failure (or perform writes atomically as possible); return the full updated settings only after successful persistence.
- **Regression test:** Controller test with valid behavior + invalid days asserts 400 and unchanged option; simulated `update_option` false asserts error response.

### SRM-1115-012 — Failed settings fetch is hidden and defaults can overwrite stored settings

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Frontend / settings
- **Files/lines:**
  - `assets/src/store/settingsModel.js:23-34` (stores `error` on fetch failure)
  - `assets/src/pages/SettingsPage.js:28-30` (does not read `settings.error`)
  - `assets/src/pages/SettingsPage.js:50-55` (Formik defaults `30/90/true`)
  - `assets/src/pages/SettingsPage.js:74-95` (only syncs when `settings` truthy; no error UI)
- **Technical explanation:** When `GET /settings` fails, the model records `error` but `SettingsPage` never renders it. `loading` returns false and the form renders editable defaults (`backtrace_log_retention_days: 30`, `snapshot_retention_days: 90`, `enable_backtrace_tracking: true`). An administrator can submit these defaults, overwriting the actual stored settings with defaults.
- **Root cause:** Missing error state handling in the page and use of permissive defaults as a fallback editable form.
- **Trigger conditions:** Settings fetch fails (network, 403, server error) and user edits/saves the form.
- **Expected vs actual:** Expected: fetch failure shows an error/retry state and prevents editing/saving until data loads. Actual: defaults are presented as real data and can be saved over stored settings.
- **Impact:** Silent loss/overwrite of configured retention and tracking settings.
- **Reproduction/evidence:** Direct reading of `settingsModel.js` and `SettingsPage.js`; component test does not cover failed-fetch-then-save.
- **Confidence:** High.
- **Remediation direction:** Render error state with retry when `settings.error` is set and no data; disable save until loaded; avoid using defaults as editable state on failure.
- **Regression test:** Component test mocking `settingsApi.get` rejection: error shown, save disabled/absent, stored data not overwritten.

### SRM-1115-013 — Capability mutation and rollback paths do not verify persistence or roll back

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Data integrity / REST / audit rollback
- **Files/lines:**
  - `src/Rest/MatrixController.php:250-345` (`bulk_update()` calls `$role->add_cap()` at ~318-321 without verifying/rollback; docstring claims atomic; duplicate role/cap entries distort `before_state`; errors reported alongside applied counts)
  - `src/Rest/RolesController.php:446-472` (applies rename/caps without rollback if later cap persistence fails)
  - `src/Audit/RollbackService.php:432-442, 550-556, 595-604` (restore `add_cap`/`remove_cap` without read-back verification; returns success)
  - `src/Audit/RollbackService.php:95-108` (marks rollback failure after state already applied; entry left unmarked/retryable so retry re-applies restore)
- **Technical explanation:** Capability writes rely on `WP_Role`/`WP_User` mutators whose effects are not verified against read-back state. `MatrixController::bulk_update()` claims atomic behavior but applies entries sequentially and does not restore prior values when a write fails; duplicate entries for the same role/cap can also make `before_state` inaccurate. `RolesController::update_role()` can rename a role or change capabilities and then fail later without reverting earlier changes. Rollback restore paths call mutators and assume success; if the state was partially applied but the rollback log entry is marked failed afterward, the entry remains retryable and retry re-applies the restore.
- **Root cause:** No transactional/compensating rollback or read-back verification around multi-step mutations; audit status updated in a separate step after mutation.
- **Trigger conditions:** Underlying role/user option write failure, DB error, concurrent modification, duplicate bulk rows, or partial rollback failure.
- **Expected vs actual:** Expected: atomic or clearly reported partial application with accurate audit state and safe retry. Actual: partial state can be reported as success or left without rollback; retries can re-apply.
- **Impact:** Role/capability state can diverge from admin intent and audit records; rollback may not actually restore state while reporting success.
- **Reproduction/evidence:** Direct reading of cited controller/service lines; failure paths not covered by existing tests.
- **Confidence:** High (static).
- **Remediation direction:** Snapshot previous state, apply writes with read-back verification, roll back on any failure, and only mark rollback success after verification; deduplicate/aggregate bulk entries and return accurate per-item results; update audit status in the same guarded step or make retries idempotent.
- **Regression test:** Failure-injection tests for matrix bulk (write fails mid-batch -> previous state restored, error reported), role update partial failure, rollback verification failure, and retry idempotency.

### SRM-1115-014 — Condition editor re-serializes IDs per keystroke, breaking multi-ID entry

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Frontend / rule condition editor
- **Files/lines:** `assets/src/components/rules/ConditionEditor.js:37-43` (`parseList`/`parseIds`), `299-300`, `336-337`, `356-357` (controlled inputs re-serialize via `.join(', ')` on every change)
- **Technical explanation:** ID-list inputs parse the raw value on every keystroke into positive integers and write back `.join(', ')`. Typing `1,` yields `1` immediately, so the comma is erased before the next ID can be typed; typing non-numeric separators or spaces is likewise lost. This makes incremental entry of multiple user IDs, content item IDs, or taxonomy term IDs impossible through normal typing (paste works).
- **Root cause:** Controlled input value derived by parsing/serializing on each change instead of preserving raw draft text and parsing on blur/submit.
- **Trigger conditions:** Typing multiple IDs one character at a time in `user_identity`, `content_item`, or `taxonomy` condition fields.
- **Expected vs actual:** Expected: user can type `12, 34` incrementally. Actual: trailing comma/separator is erased, blocking multi-ID typing.
- **Impact:** Rule authoring for multi-ID conditions is effectively broken/single-ID-only via keyboard; may cause admins to store incomplete conditions.
- **Reproduction/evidence:** Direct reading of cited lines; component tests likely paste/initial values rather than incremental typing.
- **Confidence:** High.
- **Remediation direction:** Keep a local string draft per field, allow free typing, parse/validate on blur or change without rewriting the displayed text; normalize on submit.
- **Regression test:** Component test simulating keystrokes `1`, `,`, ` `, `2` and asserting input shows `1, 2` and parsed IDs `[1,2]` for all three ID-list fields.

### SRM-1115-015 — Filtered reorder swaps hidden rules; priority swap is non-atomic and unguarded

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Frontend / rules page
- **Files/lines:**
  - `assets/src/pages/RulesPage.js:74-75` (unconditional `fetchAll()` on mount even when license inactive)
  - `assets/src/pages/RulesPage.js:162-175` (`handleMove(index, offset)` operates on full `rules` list)
  - `assets/src/pages/RulesPage.js:255-263` (`filtered.map` uses `rules.indexOf(rule)` as index)
  - `assets/src/pages/RulesPage.js:316` (only toggle control disabled while saving; move/duplicate/edit/delete not guarded)
- **Technical explanation:** In filtered view, each visible card's index is its index in the full `rules` array. `handleMove` swaps that rule with `rules[index ± 1]`, which may be a hidden rule not visible in the filtered list, so the user sees an unexpected/ineffective move and hidden rules change priority. The swap is two sequential `updateRule` calls; if the first succeeds and the second fails, priorities are half-applied (potentially duplicate). Other row controls remain active during saving.
- **Root cause:** Index derived from the filtered rendering used against the unfiltered list; no transactional priority update; saving state only applied to toggle.
- **Trigger conditions:** Apply a target-type filter and move a rule; concurrent clicks or partial API failure during move.
- **Expected vs actual:** Expected: moving a visible rule swaps with its visible neighbor, atomically. Actual: can swap with a hidden rule; partial failure can corrupt order; concurrent actions can race.
- **Impact:** Rule evaluation order can change unexpectedly or become inconsistent, altering access decisions; UI state diverges from server.
- **Reproduction/evidence:** Direct reading of cited lines; component tests do not cover reorder under filter or second-update failure.
- **Confidence:** High.
- **Remediation direction:** Pass the visible-list neighbor and compute priorities on the filtered order, or use a single server-side reorder endpoint; disable all mutating controls while saving; surface partial failures and refetch.
- **Regression test:** Component test filtering rules then moving a card asserts only visible neighbors change; API test simulating second update failure asserts no half-applied priorities (or reported/rolled back).

### SRM-1115-016 — Toggles made during save are cleared/overwritten; discard active during save

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Frontend / permission matrix
- **Files/lines:**
  - `assets/src/store/matrixModel.js:73-90` (`saveBulkChanges` reads pending, awaits bulk update, clears pending, then `fetchMatrix()`)
  - `assets/src/pages/MatrixPage.js:156-176` (checkboxes not disabled while saving)
  - `assets/src/pages/MatrixPage.js:274-289` (discard button not disabled while saving)
- **Technical explanation:** `saveBulkChanges` captures pending changes at start, awaits the bulk request, then calls `clearPendingChanges()` and `fetchMatrix()`. Any toggles made while the request is in flight are wiped by `clearPendingChanges()` and then overwritten by the fetched server state. The discard button also remains active during save, allowing a concurrent discard/refetch race.
- **Root cause:** No disabling of edits during save and no reconciliation between in-flight save snapshot and newer local edits; unconditional clear after response.
- **Trigger conditions:** Administrator toggles another cell or discards while a bulk save is in flight.
- **Expected vs actual:** Expected: toggles during save are preserved as pending or edits are blocked until save completes. Actual: new toggles are silently lost.
- **Impact:** Silent loss of permission changes; admin may believe a capability was changed when it was not.
- **Reproduction/evidence:** Direct reading of cited lines; existing `matrixModel` component tests do not cover in-flight edits.
- **Confidence:** High.
- **Remediation direction:** Disable checkboxes/discard while saving, or only clear the exact submitted change set and retain newer pending changes; avoid refetch overwriting local pending edits; guard discard during save.
- **Regression test:** Component test: start save with change A, toggle B during pending request, resolve request, assert B remains pending/visible and not lost.

### SRM-1115-017 — Unprotected JSON.parse in render crashes audit detail on malformed JSON

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Frontend / audit page
- **Files/lines:** `assets/src/pages/AuditPage.js:229, 238`
- **Technical explanation:** The audit detail dialog calls `JSON.parse(detailEntry.before_state || 'null')` and `JSON.parse(detailEntry.after_state || 'null')` directly during render with no try/catch. Any malformed/legacy/truncated JSON value throws during render and crashes the component tree (blank page/error boundary).
- **Root cause:** Assumption that all stored state columns contain valid JSON.
- **Trigger conditions:** Opening detail for an audit row whose `before_state` or `after_state` is invalid JSON (legacy data, corruption, unexpected scalar).
- **Expected vs actual:** Expected: render raw text or a graceful "invalid JSON" message. Actual: uncaught exception during render.
- **Impact:** Audit page becomes unusable (white screen) for affected entries; could block access to audit UI.
- **Reproduction/evidence:** Direct reading of `AuditPage.js:229, 238`; no test covers malformed state JSON.
- **Confidence:** High.
- **Remediation direction:** Use a safe parse helper returning `{ok, value}` or fallback raw string; render error/raw value; optionally normalize server-side.
- **Regression test:** Component test rendering detail with malformed `before_state`/`after_state` asserts no crash and readable fallback.

### SRM-1115-018 — Lifecycle UI user picker capped/error-swallowing, dialog state not reset, save/sweep feedback incomplete

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Frontend / lifecycle UI
- **Files/lines:**
  - `assets/src/pages/LifecyclePage.js:402-535` (`CreateDialog`: users fetched once at open via `lifecycleApi.users('')` lines 419-421; error swallowed to `[]` lines 426-429; no search/load-more; local state `users`, `user`, `roleKey`, `mode`, `days`, `date` never reset on close/reopen)
  - `assets/src/pages/LifecyclePage.js:116-126` (`saveSettings` no local saving flag/error handling)
  - `assets/src/pages/LifecyclePage.js:235-243` (Save button `disabled={saving}` tied to global saving, not settings save)
  - `assets/src/store/lifecycleModel.js:92-97` (`updateSettings` never sets `saving`, no catch)
  - `assets/src/pages/LifecyclePage.js:135-148` (sweep notification omits `failed` and `locked` counts)
  - `assets/src/pages/LifecyclePage.js:275-276` (list error shown only when visible list empty)
  - Backend `RoleLifecycleService.php:654-663` (`search_users()` limit 20)
- **Technical explanation:** The user autocomplete loads only the first 20 users once when the dialog opens, has no search/load-more, and converts load errors into an empty list with no error message. Because dialog state is never reset on close, previous selections/drafts persist on reopen. `updateSettings` does not toggle the shared `saving` flag and has no error handling, so the Save button is never disabled during settings save and failures are only caught in the page callback. Sweep results hide `failed` and `locked`, and refetch errors are invisible when stale rows exist.
- **Root cause:** Minimal one-shot fetch UI, error swallowing, state living in a dialog that stays mounted, and incomplete wiring of shared saving state/notifications.
- **Trigger conditions:** Site with >20 users; user API failure; closing/reopening dialog; slow/failed settings save; sweep with failures or lock contention.
- **Expected vs actual:** Expected: searchable/paginated user selection, visible load error/retry, clean dialog state per open, disabled save with error feedback, complete sweep results. Actual: most users inaccessible, silent empty picker, stale form state, ineffective save guard, misleading success summary.
- **Impact:** Admins cannot assign roles to users beyond the first 20; may accidentally reuse stale form values; failures hidden and sweep problems unnoticed.
- **Reproduction/evidence:** Direct reading of cited frontend/backend lines; `LifecycleAndInspector.cy.js` does not cover >20 users or error paths.
- **Confidence:** High.
- **Remediation direction:** Implement server-side paginated/searchable user endpoint and async Autocomplete; show error/retry on load failure; reset form state on dialog close/open; add dedicated settings saving/error state; include `failed`/`locked` in sweep notification; show refetch error banner even when list nonempty.
- **Regression test:** Component tests with 25+ users (search finds user 21+), rejected users call shows error, close/reopen resets fields, settings save disables button and handles rejection, sweep with failed/locked shows counts.

### SRM-1115-019 — Access inspector returns inaccurate page-access and role-scope findings

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Inspector
- **Files/lines:**
  - `src/Inspector/AccessInspector.php:56-67` (`PAGE_CAPABILITIES` lacks `edit_others_pages`, `edit_published_pages`)
  - `src/Inspector/AccessInspector.php:417-420` (draft/pending/future check only considers `edit_posts`, `edit_pages`, `manage_options`)
  - `src/Inspector/AccessInspector.php:443-451` (private check uses `read_private_posts`/`read_private_pages`; message/capability field always `read_private_posts`; omits other post-type variants)
  - `src/Inspector/AccessInspector.php:493-568` (`content_access_check()` invokes evaluator directly and does not apply admin `manage_options` exemption used by enforcement)
  - `src/Inspector/AccessInspector.php:611-628` (`rule_check()` line 616 compares `rule['role_key']` to literal `'role'`, so `role_scope`/`$applies` is always empty for normal role keys)
- **Technical explanation:** The inspector's page-capability filter omits page-editing capabilities (`edit_others_pages`, `edit_published_pages`) and its draft/private visibility checks cover only a subset of post-type capabilities. Its content-access check calls the evaluator directly without the admin exemption that `ContentAccessService` applies, so findings can disagree with actual enforcement for administrators. The role-scope calculation compares the rule's role key to the literal string `'role'`; since normal role keys are names like `editor`, `$applies` is always `''`, misreporting scoped rules.
- **Root cause:** Duplicated capability lists/logic drift from enforcement code and a wrong comparison in rule-scope display.
- **Trigger conditions:** Inspecting URLs whose access depends on page-editing/private-page capabilities, for an administrator subject, or with role-scoped rules.
- **Expected vs actual:** Expected: inspector results match WordPress/enforcement behavior and correctly show role scope. Actual: false "no rule applies"/allow/deny explanations and missing role scope.
- **Impact:** Administrators receive incorrect access diagnostics, undermining the inspector's purpose and potentially leading to wrong security decisions.
- **Reproduction/evidence:** Direct reading of cited lines; `AccessInspectorTest` does not cover these cases.
- **Confidence:** High.
- **Remediation direction:** Reuse shared capability/exemption helpers from enforcement code; include full page capability set; evaluate per post type; fix role-scope comparison (`$rule['role_key']` non-empty and in subject roles); add admin exemption parity.
- **Regression test:** Inspector tests for page capabilities, private/draft pages across post types, administrator with content rule (matches enforcement), and role-scoped rule showing correct `role_scope`.

### SRM-1115-020 — Evidence integrity gaps on failed writes and snapshot/state transitions

- **Severity:** Medium
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Tracking / attribution / snapshots / registry
- **Files/lines:**
  - `src/Tracking/BacktraceTracker.php:74-116, 174-221` (hooks `pre_update_option_{role_option}` and records backtrace/attribution before DB persistence)
  - `src/Tracking/SnapshotManager.php:195-227` (`diff_states()` detects added/removed caps by key absence only; absent→false counted as added; misses true↔false transitions)
  - `src/Core/OwnedRoleRegistry.php:98, 274` (`register()`/`unregister()` ignore `update_option()` return)
  - `src/Tracking/AttributionResolver.php:267-300, 1078-1105` (`upsert_attribution()` and `apply_layer3_classification()` ignore `$wpdb->update()` results)
  - `src/Core/Activator.php:82-92` (calls `reconcile_all()` even when `$schema_ok` is false; comment says guarded)
- **Technical explanation:** Backtrace tracking records attribution evidence in the `pre_update_option_*` hook before the option write occurs; if the subsequent write fails, attribution/backtrace evidence claims a change that never persisted. `SnapshotManager::diff_states()` treats any capability key absent in the before-state as "added" (including absent→false) and does not compare boolean values, so true↔false grants/revocations are missed and false additions are reported. Registry and attribution writes discard failure results, so callers cannot detect persistence failure. `Activator::activate()` calls `reconcile_all()` regardless of `$schema_ok`, despite the comment claiming it is guarded (reconcile itself may re-check tables, but activation proceeds without respecting the failed schema state).
- **Root cause:** Evidence recorded before confirming persistence; diff logic based on key presence instead of value transition; ignored write results; guard comment/code mismatch.
- **Trigger conditions:** Failed role-option/attribution/registry writes; capability value toggling between true/false; failed schema activation.
- **Expected vs actual:** Expected: evidence only for persisted changes, accurate added/removed diffs, write failures surfaced, and reconciliation skipped when schema is unhealthy. Actual: false attribution on failed writes, inaccurate diffs, silent write failures, and unguarded reconcile call.
- **Impact:** Audit/attribution/baseline data can be misleading or incomplete; administrators may trust false provenance; failed registry writes leave inconsistent state.
- **Reproduction/evidence:** Direct reading of cited lines; unit tests do not simulate failed option/DB writes or true↔false diffs.
- **Confidence:** High (static).
- **Remediation direction:** Record attribution/backtrace after confirmed persistence (or reconcile pending evidence on failure); compare capability values in `diff_states()`; check and propagate write results in registry/attribution; gate `reconcile_all()` on `$schema_ok` as documented.
- **Regression test:** Tests with mocked failed `update_option`/`$wpdb->update` asserting no false evidence and surfaced failure; `diff_states()` tests for absent→false, false→true, true→false; activation test with schema failure asserting no reconcile.

### SRM-1115-021 — Metadata/order inconsistencies: unused attribution lookup, 4-of-10 condition types, tie order

- **Severity:** Low
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** REST / rules metadata
- **Files/lines:**
  - `src/Rest/CapabilitiesController.php:79-100` (builds `$attribution_lookup` from capability attributions but never uses it; response omits attribution fields)
  - `src/Rest/RulesController.php:128-149` (`get_meta()` lists only `time`, `ip`, `ownership`, `user_meta`; `RuleRepository::SUPPORTED_CONDITION_TYPES` has 10 and frontend supports all 10)
  - `src/Rules/RuleRepository.php:93` (`get_all()` orders `priority ASC, id DESC`; evaluator/docs expect `priority ASC, id ASC`)
- **Technical explanation:** Three consistency defects: the capabilities endpoint performs an attribution query and builds a lookup that is never included in the response (extra query, missing attribution data for clients); the rules metadata endpoint advertises only four legacy condition types while validation/frontend support ten, causing clients relying on metadata to miss newer condition types; rule retrieval breaks priority ties in descending ID order while the evaluator documents ascending ID order, making equal-priority rule selection dependent on retrieval ordering and inconsistent with documented semantics.
- **Root cause:** Partial implementation/metadata drift after newer condition types and attribution fields were added; ordering mismatch.
- **Trigger conditions:** Client building condition pickers from `get_meta()`; capability UI expecting attribution info; rules sharing the same priority.
- **Expected vs actual:** Expected: metadata matches supported types, capability response uses or omits lookup cleanly, and ordering matches evaluator contract. Actual: stale/extra metadata, wasted query, descending tie order.
- **Impact:** Clients may not offer newer condition types; attribution data missing from capabilities view; non-deterministic/contract-mismatched evaluation order for tied priorities.
- **Reproduction/evidence:** Direct reading of cited files; compare `RuleRepository::SUPPORTED_CONDITION_TYPES` with `RulesController::get_meta()` and frontend condition definitions.
- **Confidence:** High.
- **Remediation direction:** Derive metadata from a single source of truth; either expose attribution fields in capability response or remove unused lookup; align `get_all()` ordering with evaluator (`id ASC`) or document/implement deterministic tie semantics consistently.
- **Regression test:** REST tests asserting all supported condition types appear in meta; capability response attribution fields (or query count); tie-order test with equal priorities.

### SRM-1115-022 — Redirect validator accepts protocol-relative URLs as relative (mitigated)

- **Severity:** Low
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Rules validation
- **Files/lines:** `src/Rules/RuleRepository.php:487-501`; `src/Access/ContentAccessService.php:509-514`
- **Technical explanation:** `validate_action()` treats any URL with no scheme starting with `/` as relative, which includes protocol-relative URLs such as `//evil.example/path`. The value is accepted and stored as a relative redirect. The actual redirect path uses `wp_safe_redirect()`, which mitigates open-redirect exploitation by restricting to allowed hosts, so this is a validation/storage defect rather than a confirmed open redirect.
- **Root cause:** Relative-URL check only tests leading `/` without excluding `//`.
- **Trigger conditions:** Admin saves a redirect rule with a protocol-relative URL.
- **Expected vs actual:** Expected: relative redirects start with a single `/` (or safe absolute http/https). Actual: `//host` is stored as relative.
- **Impact:** Invalid/misleading redirect configuration stored; relies on downstream `wp_safe_redirect` for safety.
- **Reproduction/evidence:** Direct reading of cited lines.
- **Confidence:** High.
- **Remediation direction:** Reject protocol-relative URLs (`strpos($url, '//') === 0`); validate relative URLs via `wp_parse_url`/home_url constraints; keep `wp_safe_redirect` as defense in depth.
- **Regression test:** Validation test rejecting `//evil.example` and accepting `/local-path` and safe `https://` URLs.

### SRM-1115-023 — Uninstall leaves lifecycle options on single-site; multisite limited to 100 sites

- **Severity:** Low
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Uninstall
- **Files/lines:** `uninstall.php:40-88` (single-site deletes only `arm_db_version`, `arm_settings`, `arm_baseline_captured`, `arm_schema_error`; `arm_lifecycle_expiration_behavior`/`arm_lifecycle_expiring_days` only at lines 83-84 inside multisite loop; `get_sites(['fields'=>'ids'])` at line 62 uses default limit 100)
- **Technical explanation:** On single-site uninstall the two lifecycle option keys remain in `wp_options`. On multisite, `get_sites()` without `number` defaults to 100, so sites beyond the first 100 are not cleaned. Ownership ledger preservation is intentional/documented.
- **Root cause:** Option cleanup list drift between single-site and multisite paths; unbounded site iteration omitted.
- **Trigger conditions:** Plugin deletion on single-site; multisite network with >100 sites.
- **Expected vs actual:** Expected: all plugin-created options deleted (except intentionally preserved ownership ledger) on all sites. Actual: lifecycle options remain on single-site; >100 sites may be skipped.
- **Impact:** Residual plugin options after uninstall; incomplete cleanup on large networks. Low functional impact.
- **Reproduction/evidence:** Direct reading of `uninstall.php`.
- **Confidence:** High.
- **Remediation direction:** Centralize per-site cleanup function used by single and multisite paths; include lifecycle options in single-site cleanup; paginate `get_sites()` (`number => -1` or batches).
- **Regression test:** Uninstall contract tests for single-site option deletion and multisite >100 sites (shimmed `get_sites`).

### SRM-1115-024 — Activation invokes reconciliation even when schema check failed

- **Severity:** Low
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Activation
- **Files/lines:** `src/Core/Activator.php:82-92`
- **Technical explanation:** The comment says reconciliation is guarded on `$schema_ok`, but line 92 calls `AttributionResolver::reconcile_all()` unconditionally. `reconcile_all()` performs its own table checks, so this may not corrupt data, but activation proceeds to call it after a failed schema state rather than skipping as documented.
- **Root cause:** Missing conditional around the reconcile call.
- **Trigger conditions:** Activation where table creation/schema verification failed.
- **Expected vs actual:** Expected: skip reconciliation when `$schema_ok` is false. Actual: still invoked (may log/no-op depending on internal guards).
- **Impact:** Low: unnecessary work/log noise on broken schema; contract mismatch.
- **Reproduction/evidence:** Direct reading of `Activator.php:82-92`.
- **Confidence:** High.
- **Remediation direction:** Wrap call in `if ($schema_ok) { ... }` or remove misleading comment; ensure activation error path is explicit.
- **Regression test:** Activation test with failing schema asserts `reconcile_all()` not called.

### SRM-1115-025 — Index keys with per-card local draft state risk misattached condition inputs

- **Severity:** Low
- **Status:** Confirmed defect (static inspection; UI impact medium confidence)
- **Subsystem:** Frontend / rule form dialog
- **Files/lines:** `assets/src/components/rules/RuleFormDialog.js:60-85, 430-465`
- **Technical explanation:** Condition cards are keyed by array index, and individual condition editors keep local draft state (e.g., `ipDraft`) inside the card. Reordering or removing a card can cause React to reuse a card instance for a different condition, leaving local draft text attached to the wrong condition.
- **Root cause:** Index-based keys for reorderable/removable list items with local state.
- **Trigger conditions:** Edit a condition with local draft state, then reorder or remove another condition before commit.
- **Expected vs actual:** Expected: each condition's local draft follows its identity. Actual: draft may follow the index to a different condition.
- **Impact:** Potential wrong condition values saved; low frequency/edge case.
- **Reproduction/evidence:** Direct reading of cited lines; no test covers reorder with active local draft.
- **Confidence:** Medium.
- **Remediation direction:** Give each condition a stable ID/key and lift draft state or key local components by that ID.
- **Regression test:** Component test: edit IP draft in card A, reorder/remove another card, assert draft remains with condition A.

### SRM-1115-026 — Protected endpoints are fetched on mount even when license is inactive

- **Severity:** Low
- **Status:** Confirmed defect (static inspection)
- **Subsystem:** Frontend / licensing UX
- **Files/lines:**
  - `assets/src/pages/RulesPage.js:72-75` (unconditional `fetchAll()` on mount)
  - `assets/src/pages/AttributionPage.js:348-390` (both GETs called on mount while inactive; shows generic ErrorState + LicenseNotice)
  - `assets/src/pages/AuditPage.js:52, 100` (license notice; fetch behavior)
- **Technical explanation:** Even when `readLicenseState().active` is false, pages mount and issue GET requests to license-protected endpoints, receive `403 arm_license_required`, and may render generic error states alongside the license notice. This contradicts the "locked screen must not offer a control that cannot succeed" presentation contract and produces avoidable 403 noise.
- **Root cause:** License gating applied to controls but not to mount-time data fetching.
- **Trigger conditions:** Open Rules/Attribution/Audit pages with inactive/unverified license.
- **Expected vs actual:** Expected: locked screen skips protected fetches and shows only the license notice. Actual: requests fire and errors may surface.
- **Impact:** Low: console/network noise and confusing dual error/notice states; no data leak.
- **Reproduction/evidence:** Direct reading of cited lines; `LicenseLockedStates.cy.js` checks controls, not request suppression.
- **Confidence:** High.
- **Remediation direction:** Gate mount-time fetches on `licenseActive` (or server-provided capability), show only the license notice when inactive.
- **Regression test:** Component test with inactive license asserting protected APIs are not called and only license notice renders.

### SRM-1115-027 — External CDN font import in global stylesheet

- **Severity:** Low
- **Status:** Confirmed defect / risk (static inspection)
- **Subsystem:** Frontend / privacy, CSP, offline
- **Files/lines:** `assets/src/styles/global.scss:1` (`@import url('https://cdn.jsdelivr.net/gh/rastikerdar/vazirmatn@v33.003/Vazirmatn-font-face.css')`)
- **Technical explanation:** The stylesheet imports Vazirmatn from jsDelivr at runtime. This creates a third-party request on every admin page load (privacy/IP disclosure), fails under strict CSP or offline environments, and introduces a supply-chain dependency on a mutable external CDN path.
- **Root cause:** Font loaded from external CDN instead of bundled/local asset.
- **Trigger conditions:** Any plugin admin page load with browser network access.
- **Expected vs actual:** Expected (for WordPress.org/enterprise privacy): self-hosted font or no external request. Actual: external CDN request.
- **Impact:** Low/Medium depending on privacy/CSP requirements; degrades offline/strict-CSP environments.
- **Reproduction/evidence:** Direct reading of `global.scss:1`; built CSS carries the import.
- **Confidence:** High.
- **Remediation direction:** Bundle the font files locally (with license) or register them conditionally; avoid external requests by default.
- **Regression test:** Build/static check asserting no external `@import`/font URLs in built CSS; CSP smoke test.

### SRM-1115-028 — Leftover RTL backup file in `assets/src`

- **Severity:** Informational
- **Status:** Confirmed observation
- **Subsystem:** Repository hygiene
- **Files/lines:** `assets/src/...bak-rtl-20261028-004229` (backup file present; not imported by webpack entry; `assets/src` excluded from publish package)
- **Technical explanation:** A dated backup of an RTL source file remains in the source tree. It is not imported by `webpack.config.js` entry and `assets/src` is excluded from the publish package, so it has no production runtime effect, but it is dead repository clutter and could confuse maintenance or future glob-based tooling.
- **Root cause:** Backup file not removed after remediation.
- **Trigger conditions:** Repository browsing/globbing tools.
- **Expected vs actual:** Expected: only active source files in `assets/src`. Actual: stale backup present.
- **Impact:** Informational; maintenance noise only.
- **Reproduction/evidence:** File listing in `coverage-inventory.md`; `publish.ps1` exclusion of `assets/src`.
- **Confidence:** High.
- **Remediation direction:** Remove the backup after confirming no references (subject to owner approval).
- **Regression test:** CI check for `*.bak*` under `assets/src`.

### SRM-1115-029 — User guide uses content text as React keys

- **Severity:** Informational
- **Status:** Confirmed observation (potential risk)
- **Subsystem:** Frontend / user guide
- **Files/lines:** `assets/src/pages/UserGuidePage.js:516, 531`
- **Technical explanation:** Guide controls/steps lists are keyed by their text content. If two items in a locale share identical text, React duplicate-key warnings and reconciliation ambiguity occur. Current locale content appears unique, so no active failure is confirmed.
- **Root cause:** Text used as key for translatable content.
- **Trigger conditions:** Future translation/editing produces duplicate text in a list.
- **Expected vs actual:** Expected: stable unique keys independent of content. Actual: content-dependent keys.
- **Impact:** Informational; potential rendering glitch/warning only if duplicates introduced.
- **Reproduction/evidence:** Direct reading of `UserGuidePage.js`; locale files checked for parity (514 keys each) but duplicate text within arrays not exhaustively analyzed.
- **Confidence:** Medium.
- **Remediation direction:** Use index or explicit stable IDs (e.g., `${sectionKey}-controls-${index}`) as keys.
- **Regression test:** Component test/render with duplicate item text asserting no duplicate-key warning.

### SRM-1115-030 — Dashboard partial source failures only summarized globally; four-source count assumption

- **Severity:** Informational
- **Status:** Confirmed observation
- **Subsystem:** Frontend / dashboard
- **Files/lines:** `assets/src/pages/DashboardPage.js` (handles all-sources-failed and partial warning; only counts 4 sources; no per-card error state when some sources fail)
- **Technical explanation:** Dashboard fetches multiple data sources and distinguishes all-failed vs partial failure with a warning, but does not expose per-card error states, and its summary assumes four sources. A failed source leaves its card empty/zero without local explanation, which can be mistaken for real zero data.
- **Root cause:** Partial error handling limited to global warning; hardcoded source count.
- **Trigger conditions:** One of the dashboard API calls fails while others succeed.
- **Expected vs actual:** Expected: each affected card shows an error/retry state. Actual: global warning only; card may show zero/empty.
- **Impact:** Informational/Low: operator may misinterpret missing data as zero.
- **Reproduction/evidence:** Direct reading of `DashboardPage.js`.
- **Confidence:** High.
- **Remediation direction:** Derive source list dynamically and render per-card error/retry states.
- **Regression test:** Component test where one source rejects asserts that card shows error/retry while others render.

---

## Potential risks / unverified hypotheses (not confirmed defects)

| ID | Area | Description | Why unverified |
|---|---|---|---|
| PR-01 | WordPress/PHP compatibility | Minimum supported WordPress/PHP versions and behavior on PHP 8.3/8.4 or older WP versions were not tested. | Only PHP 8.2.27 CLI lint executed; no live WordPress runtime matrix. |
| PR-02 | Content enforcement runtime | REST/archive/listing hook ordering and query-cache interactions under a real WordPress install were not executed; SRM-1115-006 is static. | No live WP requests or mutating integration tests allowed. |
| PR-03 | Obfuscated license artifact | `RTL_License_255c7cbb4a805598.php` is ionCube-encrypted and was not loaded/executed; its `isActive()` behavior and the SHA-1 pin maintenance process are unverified. | Mission prohibits inspecting/executing obfuscated artifact; ionCube loader v15.5.1 is present. |
| PR-04 | Admin lockout runtime | Unscoped rule on admin-critical capability is statically allowed (SRM-1115-008), but actual lockout depends on WordPress map_meta_cap usage and rule configuration. | Not exercised on a live site. |
| PR-05 | DB engine variance | Schema migration/index-width behavior differs across MySQL/MariaDB versions and SQL modes; failure paths not executed. | No DB mutations allowed; static reading only. |
| PR-06 | RTL visual regression | RTL/LTR layout, bidi, and component styling were reviewed statically; no browser screenshots/Cypress runs were executed. | Read-only audit; F-22-R2 protected baseline preserved. |
| PR-07 | Accessibility/browser compatibility | Keyboard focus order, ARIA details, and cross-browser behavior not dynamically tested. | No browser/E2E execution. |
| PR-08 | Settings failure path nuance | SRM-1115-012 is confirmed statically; exact rendering depends on store/provider behavior in real browser. | Component tests not executed. |
| PR-09 | Documented fail-open storage policy | Storage-read failures in content access fail open by design (documented); whether this matches the site's threat model needs product/security owner decision. | Policy distinction, not confirmed implementation defect. |
| PR-10 | Documented exemptions | REST writes, `manage_options` admin exemption, and preview/admin contexts are intentionally exempt from content rules; residual risk depends on threat model. | Documented policy, not a code defect per se. |
| PR-11 | Test claims in docs | `docs/CURRENT_STATE.md` historical counts (e.g., 678 PHPUnit tests, 122 component tests) were not executed or verified in this audit. | Dynamic suites intentionally skipped. |

## Rejected candidates (documented to avoid re-reporting)

- **Matrix discard never refreshes grid** — rejected: `MatrixPage.js:277-280` calls `discardChanges()` followed by `fetchMatrix()`; only the saving-time race/discard-during-save issue (SRM-1115-016) remains.
- **RuleFormDialog stale string `action_config` shape** — rejected: `RulesController::list_rules/get_rule` decodes `action_config` JSON to array/object before returning.
- **ContentAccessService confirmed open redirect** — not confirmed: protocol-relative validation defect exists (SRM-1115-022), but redirect rendering uses `wp_safe_redirect()` which mitigates.
- **ResponsiveTable whitespace at line 48** — not a defect.
- **License loader absent / ionCube loader missing** — rejected: ionCube loader v15.5.1 is installed; artifact exists untracked; the actual defect is the disabled loader/override (SRM-1115-001).
- **Historical RTL licensing architecture docs** — distinct historical context; not reopened; current override is the confirmed finding.
