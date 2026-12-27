# Findings Disposition — Synergy Role Manager v1.1.15

Baseline: `docs/audits/full-stack-audit-1.1.15/findings-register.md` (`SRM-1115-001`–`SRM-1115-030`). Final dispositions use only the approved labels. **27 findings are `FIXED AND VERIFIED`**; **3 licensing findings are `DEFERRED — LICENSING OUT OF SCOPE`**.

| ID | Severity | Title | Final disposition |
|---|---|---|---|
| SRM-1115-001 | Critical | License gate disabled by unconditional override; artifact not packaged | **DEFERRED — LICENSING OUT OF SCOPE** |
| SRM-1115-002 | High | Test suite codifies the bypass and masks entry-file license logic | **DEFERRED — LICENSING OUT OF SCOPE** |
| SRM-1115-003 | High | Migration ordering and failure paths can block upgrades or damage schema/index | **FIXED AND VERIFIED** |
| SRM-1115-004 | High | Evaluator fails open on unknown conditions and mishandles OR with unknown | **FIXED AND VERIFIED** |
| SRM-1115-005 | High | IP condition evaluation ignores rule-action polarity inversion | **FIXED AND VERIFIED** |
| SRM-1115-006 | High | Enforcement gaps in REST routes, archives/search/feeds, and listing queries | **FIXED AND VERIFIED** |
| SRM-1115-007 | Medium | Settings write endpoint has no license gate; inactive-license tests cover only reads | **DEFERRED — LICENSING OUT OF SCOPE** |
| SRM-1115-008 | Medium | Protected-capability list is incomplete; unscoped rules can apply to administrators | **FIXED AND VERIFIED** |
| SRM-1115-009 | Medium | Lifecycle assignment/removal lacks protected-role and ownership checks | **FIXED AND VERIFIED** |
| SRM-1115-010 | Medium | Lifecycle state-machine/atomicity defects: orphan rows, races, false success, 20-user limit | **FIXED AND VERIFIED** |
| SRM-1115-011 | Medium | Lifecycle settings endpoint writes before full validation and ignores option write results | **FIXED AND VERIFIED** |
| SRM-1115-012 | Medium | Failed settings fetch is hidden and defaults can overwrite stored settings | **FIXED AND VERIFIED** |
| SRM-1115-013 | Medium | Capability mutation and rollback paths do not verify persistence or roll back | **FIXED AND VERIFIED** |
| SRM-1115-014 | Medium | Condition editor re-serializes IDs per keystroke, breaking multi-ID entry | **FIXED AND VERIFIED** |
| SRM-1115-015 | Medium | Filtered reorder swaps hidden rules; priority swap is non-atomic and unguarded | **FIXED AND VERIFIED** |
| SRM-1115-016 | Medium | Toggles made during save are cleared/overwritten; discard active during save | **FIXED AND VERIFIED** |
| SRM-1115-017 | Medium | Unprotected `JSON.parse` in render crashes audit detail on malformed JSON | **FIXED AND VERIFIED** |
| SRM-1115-018 | Medium | Lifecycle UI user picker capped/error-swallowing, dialog state not reset, save/sweep feedback incomplete | **FIXED AND VERIFIED** |
| SRM-1115-019 | Medium | Access inspector returns inaccurate page-access and role-scope findings | **FIXED AND VERIFIED** |
| SRM-1115-020 | Medium | Evidence integrity gaps on failed writes and snapshot/state transitions | **FIXED AND VERIFIED** |
| SRM-1115-021 | Low | Metadata/order inconsistencies: unused attribution lookup, 4-of-10 condition types, tie order | **FIXED AND VERIFIED** |
| SRM-1115-022 | Low | Redirect validator accepts protocol-relative URLs as relative (mitigated) | **FIXED AND VERIFIED** |
| SRM-1115-023 | Low | Uninstall leaves lifecycle options on single-site; multisite limited to 100 sites | **FIXED AND VERIFIED** |
| SRM-1115-024 | Low | Activation invokes reconciliation even when schema check failed | **FIXED AND VERIFIED** |
| SRM-1115-025 | Low | Index keys with per-card local draft state risk misattached condition inputs | **FIXED AND VERIFIED** |
| SRM-1115-026 | Low | Protected endpoints are fetched on mount even when license is inactive | **FIXED AND VERIFIED** |
| SRM-1115-027 | Low | External CDN font import in global stylesheet | **FIXED AND VERIFIED** |
| SRM-1115-028 | Informational | Leftover RTL backup file in `assets/src` | **FIXED AND VERIFIED** |
| SRM-1115-029 | Informational | User guide uses content text as React keys | **FIXED AND VERIFIED** |
| SRM-1115-030 | Informational | Dashboard partial source failures only summarized globally; four-source count assumption | **FIXED AND VERIFIED** |

Common evidence references: full PHPUnit `evidence/phpunit-main-final.log` (774 tests, 4971 assertions), real WordPress HTTP integration `evidence/http-results.json` / `evidence/http-run-final1.log` (193/193), component suite `evidence/cypress-component.log` (193/193), browser `evidence/browser/*.log`, build `evidence/build-production.log`, package/licensing recheck `evidence/licensing-package-recheck.txt`.

---

## Deferred licensing findings (excluded — not modified)

### SRM-1115-001 — DEFERRED — LICENSING OUT OF SCOPE
- **Severity:** Critical. **Changed files:** none. `synergy-role-manager.php`, `publish.ps1`, `publishPackages/v1.1.15/*`, `RTL_License_255c7cbb4a805598.php` untouched.
- **Root cause / remaining defect:** `require_once $rtlLicenseFilePath` remains commented at line 91; the loader tests `class_exists(..., false)` and then unconditionally sets `$rtlLicenseActive = true; $rtlLicenseState = 'active';`; `publish.ps1` still excludes the license artifact.
- **Evidence:** `evidence/licensing-package-recheck.txt` (package zip SHA256 `A2CB4164...B04F0` and manifest SHA256 `226AFACC...92BB8B` unchanged from baseline; zip has 58 entries and no license artifact; workspace and packaged entry file share SHA256 `C6D2E00B...83B9C` and line 91 commented require).
- **Release impact:** Critical release blocker; release readiness is NOT READY.

### SRM-1115-002 — DEFERRED — LICENSING OUT OF SCOPE
- **Severity:** High. **Changed files:** none. `tests/phpunit/LicenseEntryContractTest.php`, `tests/phpunit/bootstrap.php` license predefinition region, `phpunit.xml`, and `tests/fixtures/licenses/*` untouched.
- **Root cause / remaining defect:** `LicenseEntryContractTest::testTheTemporaryManualActivationIsPreserved()` still codifies the override; bootstrap still predefines license constants; edge fixture scenarios are not wired through the entry contract.
- **Evidence:** `evidence/licensing-package-recheck.txt`; main PHPUnit suite still passes with that contract test present (`evidence/phpunit-main-final.log`).
- **Release impact:** High release blocker; tests institutionalize the fail-open licensing behavior.

### SRM-1115-007 — DEFERRED — LICENSING OUT OF SCOPE
- **Severity:** Medium. **Changed files:** none. `src/Rest/SettingsController.php` and `tests/phpunit-unlicensed/LicenseInactiveEnforcementTest.php` untouched.
- **Root cause / remaining defect:** `update_settings()` still has no `LicenseManager::is_active()` check; unlicensed tests still exercise read endpoints only.
- **Evidence:** `evidence/licensing-package-recheck.txt`; no changes to `src/Rest/SettingsController.php`.
- **Release impact:** Medium licensing/policy debt; does not reduce the Critical/High blockers above.

---

## Fixed and verified findings

### SRM-1115-003 — FIXED AND VERIFIED
- **Changed files:** `src/Core/Database.php`; `tests/phpunit/SchemaRecoveryTest.php`.
- **Root cause:** Upgrades ran identity/audit migrations before `dbDelta()` assuming `role_key`/`object_key`/`item_hash` existed; identity migration loaded full rows with `SELECT *`; audit widening dropped the lookup index before a fallible ALTER; `schema_health()` queried missing columns.
- **Fix summary:** Additive missing-column guards before base table creation, keyset-paginated selective identity migration, widen-before-index handling with index restore on failure, and column-existence-aware `schema_health()`.
- **Regression tests:** `SchemaRecoveryTest::test_identity_migration_handles_missing_role_key`, `test_audit_migration_handles_missing_object_key`, `test_failed_object_key_widening_restores_lookup_index`, `test_schema_health_is_missing_hash_column_safe`, `test_identity_migration_batches_large_populated_tables`; all pass in PHPUnit 774/4971.
- **Evidence:** PHPUnit log; isolated MySQL migration matrix `evidence/mig-*.json` (7 scenarios, 88 checks, 0 failed) including interrupted/partial, populated legacy, missing-column upgrade, audit widen failure recovery, duplicate-stop recovery, current-version missing-tables, fresh activation.

### SRM-1115-004 — FIXED AND VERIFIED
- **Changed files:** `src/Access/ContentAccessEvaluator.php`; `tests/phpunit/ContentAccessEvaluatorTest.php`.
- **Root cause:** `conditions_result()` collapsed any null condition to unknown even when an OR branch was definitively true; `decide()` returned immediately on unknown and suppressed later rules, contradicting documented inconclusive-rule semantics.
- **Fix summary:** Three-valued AND/OR logic (`true/false/unknown`) and continue evaluation after inconclusive rules while retaining diagnostic details.
- **Regression tests:** `ContentAccessEvaluatorTest::testInconclusiveRuleDoesNotSuppressLaterDeny`, `testOrTrueAndUnknownMatches`, `testOrFalseAndUnknownIsInconclusive`, `testAndUnknownAndTrueIsUnknown`, `testAndFalseAndUnknownIsNoMatch`, `testMalformedConditionDoesNotSuppressLaterDeny`, `testMalformedConditionsNeverDecide`; pass in PHPUnit 774/4971.
- **Evidence:** PHPUnit log; real WordPress HTTP integration content-access phase 193/193.

### SRM-1115-005 — FIXED AND VERIFIED
- **Changed files:** `src/Access/ContentAccessEvaluator.php`; `tests/phpunit/ContentAccessEvaluatorTest.php`.
- **Root cause:** `evaluate_ip()` omitted the action-polarity inversion used by `RuleEngine` for deny/redirect/message rules.
- **Fix summary:** Mirror `RuleEngine` IP gate polarity for restricting actions while preserving raw semantics for allow rules.
- **Regression tests:** `ContentAccessEvaluatorTest::testIpPolarityMatchesRuleEngineForEveryActionAndMode`; passes in PHPUnit 774/4971.
- **Evidence:** PHPUnit log; HTTP integration 193/193.

### SRM-1115-006 — FIXED AND VERIFIED
- **Changed files:** `src/Access/ContentAccessService.php` (including uncommitted oEmbed resolution guard and taxonomy post-type target fix); `tests/phpunit/ContentVisibilityTest.php`; `tests/phpunit/bootstrap.php` (oEmbed/URL resolution shims).
- **Root cause:** REST handling missed block-renderer/oEmbed/search/comments routes or mapped them to non-post-type targets; archive/search/feed targets lacked post types; listing clauses only excluded item-rule IDs; `denied_post_ids()` used current-user capability checks instead of the supplied user; `url_to_postid()` could be filtered by the listing guard itself.
- **Fix summary:** Explicit REST read-route mapping, taxonomy archive post types, listing and comment clause exclusions for item/post-type/taxonomy rules, supplied-user `subject_can_edit_post()`, and `resolve_url_post_id()` toggling `loading_candidates` while resolving URLs for oEmbed enforcement.
- **Regression tests:** `ContentVisibilityTest::test_rest_block_renderer_checks_its_post_id`, `test_rest_oembed_checks_the_resolved_post`, `test_oembed_url_resolution_bypasses_listing_filter_guard`, `test_rest_search_checks_requested_subtypes`, `test_rest_comments_for_restricted_posts_are_refused`, `test_comments_clause_excludes_restricted_posts`, `test_post_type_rule_filters_listings_by_type`, `test_taxonomy_rule_filters_listings_by_term`, `test_taxonomy_rule_with_content_type_condition_filters_listings`, `test_taxonomy_rule_content_type_condition_mismatch_does_not_filter`, `test_whole_media_rule_filters_listings_by_post_type`, `test_target_for_request_populates_archive_post_types`, `test_edit_capability_check_uses_supplied_user_not_current_user`; all pass in PHPUnit 774/4971.
- **Evidence:** PHPUnit log; real WordPress HTTP integration 193/193 (content access frontend/REST/listings/comments/feeds/media phases).

### SRM-1115-008 — FIXED AND VERIFIED
- **Changed files:** `src/Core/ProtectedTargets.php`, `src/Rules/RuleRepository.php`, `src/Rules/RuleEngine.php`, `src/Access/ContentAccessEvaluator.php`; tests `RuleRepositoryTest.php`, `RuleEngineTest.php`, `ContentAccessEvaluatorTest.php`.
- **Root cause:** Protected capability denylist covered only nine capabilities; unscoped rules could restrict administrators; the exemption guard could recurse via `is_super_admin()`/`map_meta_cap()`.
- **Fix summary:** Expanded admin-critical protected capability policy (and protected role/cap validation), administrator exemption in both capability and content evaluators, and non-recursive administrator/super-admin detection using role/allcaps/generation checks.
- **Regression tests:** `RuleRepositoryTest::testProtectedCapabilityListContainsCriticalAdminCaps`, `testProtectedCapabilityListCoversAdministrativeSubsystems`; `RuleEngineTest::testUnscopedRuleNeverRestrictsAdministrator`, `testAdministratorExemptionDoesNotRecurseThroughMapMetaCap`; `ContentAccessEvaluatorTest::testUnscopedContentRuleNeverRestrictsAdministrator`; PHPUnit 774/4971 + HTTP integration administrator/exemption checks.
- **Evidence:** PHPUnit log; HTTP integration 193/193.

### SRM-1115-009 — FIXED AND VERIFIED
- **Changed files:** `src/Lifecycle/RoleLifecycleService.php`, `src/Rest/LifecycleController.php`; tests `LifecycleHardeningTest.php`, `RoleLifecycleTest.php`.
- **Root cause:** Lifecycle assignment/removal did not consult protected-role policy or actor `promote_users`/target capability checks; legacy admin assignments could be removed or renewed.
- **Fix summary:** Reject protected roles in assign/renew/cancel/expiry/removal paths; enforce actor capability checks at controller/service boundary; preserve pre-existing/legacy administrator assignments.
- **Regression tests:** `LifecycleHardeningTest::testProtectedAdministratorRoleCannotBeAssigned`, `testAssignRenewCancelRequirePromoteUsersCapability`, `testLegacyAdministratorAssignmentIsNeverRemovedByCancel`, `testLegacyAdministratorAssignmentIsNeverRemovedByExpiration`, `testLegacyAdministratorAssignmentCannotBeRenewed`; PHPUnit 774/4971 + HTTP lifecycle actor/protected scenarios.
- **Evidence:** PHPUnit log; HTTP integration 193/193.

### SRM-1115-010 — FIXED AND VERIFIED
- **Changed files:** `src/Lifecycle/RoleLifecycleService.php`, `src/Lifecycle/RoleLifecycleRepository.php` (including uncommitted `update_where()` aligned format fix), `src/Rest/LifecycleController.php`; tests `LifecycleHardeningTest.php`, `RoleLifecycleTest.php`, `ARMTestWPDB.php`, `bootstrap.php`, `tests/support/WordPressTestWpUser.php`.
- **Root cause:** Lifecycle row created before failed `add_role()` left orphans; renew/cancel transitions were non-atomic; role-removal failure was reported as success/consumed claim; claim did not recheck expiry; user search capped at 20 without pagination. In real WordPress, CAS updates passed mismatched/blank `wpdb` formats (`%d` for status/expires_at strings) so renew/cancel conditions failed.
- **Fix summary:** Compensating delete on grant failure; conditional compare-and-set transitions with `value_format()`-aligned `%d/%s/%f` data and where formats; failed role removal reverts/releases claim and records failure; claim rechecks expiry against sweep clock; paginated/searchable users response with `total/page/per_page/pages/has_more`.
- **Regression tests:** `LifecycleHardeningTest::testFailedGrantCleansUpTheOrphanAssignmentRow`, `testCancelRoleRemovalFailureIsReportedAndRetryable`, `testExpirationRoleRemovalFailureReleasesClaimAndRetries`, `testRestoreFailureReleasesClaimAndRetries`, `testClaimRechecksExpiryAgainstTheSweepClock`, `testRenewalBetweenDueSelectionAndClaimBlocksTheStaleExpiration`, `testRenewConflictDoesNotOverwriteOrRecordAnEvent`, `testCompareAndSetUpdatesPassAlignedFormatsForEveryColumn`, `testRenewStorageFailureIsReported`, `testCancelConflictDoesNotRemoveTheRole`, `testClaimStorageFailureCountsAsFailedAndRetries`, `testUserSearchIsPaginatedWithHonestTotal`; PHPUnit 774/4971 + real WordPress HTTP lifecycle renew/cancel/sweep/pagination scenarios.
- **Evidence:** PHPUnit log; HTTP integration 193/193; `ARMTestWPDB::update()` now journals `format`/`where_format` so tests assert alignment.

### SRM-1115-011 — FIXED AND VERIFIED
- **Changed files:** `src/Rest/LifecycleController.php`; `tests/phpunit/LifecycleSettingsTest.php`.
- **Root cause:** `update_settings()` persisted `behavior` before validating `expiring_days` and ignored `update_option()` results.
- **Fix summary:** Validate both fields before any write, verify option write results, restore/rollback on failure, avoid spurious failure when unchanged.
- **Regression tests:** `LifecycleSettingsTest::testInvalidDaysLeavesBehaviorUnchanged`, `testOptionWriteFailureIsReportedAndRolledBack`, `testUnchangedSettingsDoNotTriggerSpuriousFailure`, `testValidSettingsArePersisted`, `testUnknownBehaviorIsRefusedAndNotCoerced`, `testOutOfRangeWarningWindowIsRefused`; PHPUnit 774/4971 + HTTP lifecycle settings invalid-days/behavior no-partial-write checks.
- **Evidence:** PHPUnit log; HTTP integration 193/193 (`lifecycle.settings_invalid_days_rejected_no_partial_write`, `lifecycle.settings_invalid_behavior_rejected_no_partial_write`).

### SRM-1115-012 — FIXED AND VERIFIED
- **Changed files:** `assets/src/pages/SettingsPage.js`, `assets/src/store/settingsModel.js`; `cypress/component/SettingsPage.cy.js`.
- **Root cause:** `settingsModel` stored error but `SettingsPage` never rendered it and exposed editable defaults; administrators could submit defaults over stored settings after a failed fetch.
- **Fix summary:** Track loaded server data separately from defaults; render ErrorState with retry and keep form disabled/non-savable until real data loads.
- **Regression tests:** `SettingsPage.cy.js` "failed fetch never exposes editable defaults (SRM-1115-012)" — shows error with retry, never renders/saves defaults, recovers with stored values; component suite 193/193. HTTP integration settings validation behavior verified (string `"false"` persisted as boolean false; `'maybe'` rejected `400 arm_invalid_settings`).
- **Evidence:** `evidence/cypress-component.log`; `evidence/http-run-final1.log`.

### SRM-1115-013 — FIXED AND VERIFIED
- **Changed files:** `src/Rest/MatrixController.php`, `src/Rest/RolesController.php`, `src/Audit/RollbackService.php`; tests `MatrixBulkUpdateContractTest.php`, `MutationVerificationTest.php`, `RollbackIntegrityTest.php`, `ARMTestRole.php`.
- **Root cause:** Multi-step capability/role writes assumed mutator success without read-back/rollback; duplicate bulk entries distorted before-state; rollback retries after audit-mark failure could re-apply mutations; audit status was updated after mutation.
- **Fix summary:** Aggregate duplicate `(role, capability)` entries, verify every write by read-back, compensate prior writes on failure, restrict audit to persisted changes, and make retry-after-mark-failure idempotent using ownership/release evidence.
- **Regression tests:** `MatrixBulkUpdateContractTest::test_mixed_batch_is_rejected_atomically`, `test_skipped_rows_are_reported_as_named_items`, `test_failed_audit_write_is_surfaced_in_response`; `MutationVerificationTest::test_matrix_write_failure_rolls_back_prior_changes`, `test_matrix_partial_rollback_reports_remaining_and_audits_only_remaining`, `test_matrix_duplicate_rows_are_aggregated_and_before_state_uses_original_value`, `test_matrix_conflicting_duplicates_apply_last_request_from_original_state`, `test_role_update_cap_failure_rolls_back_rename_and_caps`, `test_role_update_partial_rollback_reports_partial_and_audits_residual`, `test_update_role_caps_rollback_verifies_write`, `test_single_cap_rollback_verifies_write`, `test_bulk_rollback_verifies_writes_and_reports_failed_capability`, `test_capability_rollback_retry_after_mark_failure_is_idempotent`, `test_delete_role_rollback_retry_after_mark_failure_completes_idempotently`; PHPUnit 774/4971.
- **Evidence:** `evidence/phpunit-main-final.log`; HTTP integration 193/193.

### SRM-1115-014 — FIXED AND VERIFIED
- **Changed files:** `assets/src/components/rules/ConditionEditor.js`; `cypress/component/ConditionEditor.cy.js`.
- **Root cause:** Controlled ID-list inputs re-parsed and re-serialized with `.join(', ')` on every keystroke, erasing separators while typing.
- **Fix summary:** Keep local raw draft strings per list field (`user_identity`, `content_item`, `taxonomy`) while typing, commit parsed values without rewriting on-screen text, normalize on blur/submit.
- **Regression tests:** `ConditionEditor.cy.js` "incremental multi-value typing (SRM-1115-014)" keeps separators key-by-key for each field and commits normalized values; component suite 193/193.
- **Evidence:** `evidence/cypress-component.log`.

### SRM-1115-015 — FIXED AND VERIFIED
- **Changed files:** `assets/src/pages/RulesPage.js`; `cypress/component/RulesPage.cy.js`.
- **Root cause:** Filtered card index was applied against the unfiltered rule list, swapping hidden rules; sequential priority updates had no rollback/busy guard; mount fetched protected data without license check.
- **Fix summary:** Reorder uses filtered visible neighbor indices; applies two priority writes with compensation/rollback of first on failure, reports failure, refetches server state; shared busy gate disables all mutating controls during save; unlicensed mount skips protected fetches.
- **Regression tests:** `RulesPage.cy.js` "filtered reorder and atomicity (SRM-1115-015)" — visible neighbor moves (including last visible up), rollback on second failure, failed-compensation reporting, all mutating controls disabled in flight, and unlicensed mount skips rules/roles/capabilities requests; component suite 193/193.
- **Evidence:** `evidence/cypress-component.log`; HTTP integration rule CRUD/order checks 193/193.

### SRM-1115-016 — FIXED AND VERIFIED
- **Changed files:** `assets/src/store/matrixModel.js`, `assets/src/pages/MatrixPage.js`; `cypress/component/matrixModel.cy.js`.
- **Root cause:** `saveBulkChanges()` cleared all pending changes after response and refetched, losing toggles made during in-flight save; discard remained active during save.
- **Fix summary:** Snapshot submitted changes, `resolvePendingChanges()` clears only unchanged submitted entries, preserves newer in-flight toggles and overlays them after refetch; ignore discard while saving and disable controls during save.
- **Regression tests:** `matrixModel.cy.js` "in-flight edits during bulk save (SRM-1115-016)" — preserves toggle made during save, ignores discard while saving, keeps same-cell re-toggle pending; component suite 193/193.
- **Evidence:** `evidence/cypress-component.log`.

### SRM-1115-017 — FIXED AND VERIFIED
- **Changed files:** `assets/src/pages/AuditPage.js`; `cypress/component/AuditPageHardening.cy.js`.
- **Root cause:** Unguarded `JSON.parse()` during render of audit `before_state`/`after_state` crashed on malformed/legacy JSON.
- **Fix summary:** Safe parser returns `{text, invalid}` with raw-text fallback; invalid JSON renders readable raw text instead of throwing; valid JSON still pretty-printed.
- **Regression tests:** `AuditPageHardening.cy.js` "malformed detail JSON (SRM-1115-017)" — opens detail for invalid before/after JSON without crash, shows raw text, pretty-prints valid JSON; component suite 193/193.
- **Evidence:** `evidence/cypress-component.log`.

### SRM-1115-018 — FIXED AND VERIFIED
- **Changed files:** `assets/src/pages/LifecyclePage.js`, `assets/src/store/lifecycleModel.js`, `src/Rest/LifecycleController.php`, `src/Lifecycle/RoleLifecycleService.php`; tests `cypress/component/LifecycleHardening.cy.js`, `tests/phpunit/LifecycleHardeningTest.php`.
- **Root cause:** One-shot 20-user picker swallowed errors, dialog state persisted across open/close, settings save lacked local saving/error state, sweep summary omitted failed/locked counts, and refetch errors were hidden by stale rows.
- **Fix summary:** Server-side paginated/searchable user endpoint and picker, load-error + retry, reset dialog fields on close/reopen, dedicated settings saving/error state disabling Save, full sweep summary including failed/locked, and refetch error banner over stale rows.
- **Regression tests:** `LifecycleHardening.cy.js` paginated search finds user past first page, error/retry recovery, close/reopen reset, settings save disabled + failure surfaced, sweep failed/locked counts + refetch error over stale rows; `LifecycleHardeningTest::testUserSearchIsPaginatedWithHonestTotal`; PHPUnit 774/4971 + HTTP users picker scenarios; component suite 193/193.
- **Evidence:** `evidence/cypress-component.log`; `evidence/http-run-final1.log`.

### SRM-1115-019 — FIXED AND VERIFIED
- **Changed files:** `src/Inspector/AccessInspector.php`, `src/Access/ContentAccessEvaluator.php`; `tests/phpunit/AccessInspectorTest.php`.
- **Root cause:** Inspector capability sets missed page editing capabilities and per-post-type private/draft checks; it bypassed administrator exemption used by enforcement; role-scope compared `rule['role_key']` to the literal `'role'`.
- **Fix summary:** Full post/page capability families, per-post-type capability/private checks, admin exemption parity via shared evaluator, and actual `role_key` scope reporting.
- **Regression tests:** `AccessInspectorTest::testPageEditingCapabilitiesAreRecognizedForDraftsAndRules`, `testPrivatePostUsesThePostPrivateCapability`, `testRoleScopedRuleReportsTheActualRoleScope`, `testAdministratorIsExemptFromContentRulesInTheInspector`; PHPUnit 774/4971.
- **Evidence:** `evidence/phpunit-main-final.log`.

### SRM-1115-020 — FIXED AND VERIFIED
- **Changed files:** `src/Tracking/BacktraceTracker.php`, `src/Tracking/SnapshotManager.php`, `src/Tracking/AttributionResolver.php`, `src/Core/OwnedRoleRegistry.php`, `src/Core/Activator.php`, `src/Audit/RollbackService.php`; tests `BacktraceAttributionTest.php`, `SnapshotManagerTest.php`, `AttributionEvidenceTest.php`, `OwnedRoleRegistryTest.php`, `AttributionSeedTest.php`, `RollbackIntegrityTest.php`.
- **Root cause:** Backtrace evidence recorded before option writes persisted; capability diff used key presence only (missing true↔false and treating absent→false as added); registry/attribution discarded write results; reconciliation ran after failed schema check.
- **Fix summary:** Observe post-write option hooks for evidence, compare capability values in `diff_states()`, propagate/check registry and attribution write failures, and guard reconciliation on `$schema_ok` (also fixes 024).
- **Regression tests:** `BacktraceAttributionTest::test_failed_roles_option_write_records_no_evidence`, `test_add_roles_option_write_records_evidence`, `test_removal_is_logged_without_attribution`; `SnapshotManagerTest::test_diff_states_compares_capability_values`; `OwnedRoleRegistryTest::test_failed_registry_and_release_writes_are_reported`; `AttributionEvidenceTest::test_failed_upsert_update_is_surfaced_and_row_unchanged`, `test_failed_layer3_reclassification_update_is_surfaced`; `AttributionSeedTest::test_activator_skips_reconciliation_when_schema_fails`; PHPUnit 774/4971.
- **Evidence:** `evidence/phpunit-main-final.log`; migration matrix schema-failure scenarios `evidence/mig-*.json`.

### SRM-1115-021 — FIXED AND VERIFIED
- **Changed files:** `src/Rest/CapabilitiesController.php`, `src/Rest/RulesController.php`, `src/Rules/RuleRepository.php`; tests `LicensedProAccessTest.php`, `RoleDiscoveryContractTest.php`, `RuleRepositoryGetAllContractTest.php`.
- **Root cause:** Capabilities endpoint built and discarded attribution lookup; rules metadata listed only four condition types; `get_all()` broke priority ties by descending ID contrary to evaluator contract.
- **Fix summary:** Expose attribution map additively in capability response, return full supported condition metadata, and order rules `priority ASC, id ASC`.
- **Regression tests:** `LicensedProAccessTest::testRulesMetaAdvertisesEverySupportedConditionType`; `RoleDiscoveryContractTest::test_capability_discovery_exposes_attribution_by_role`; `RuleRepositoryGetAllContractTest::test_query_orders_ties_by_ascending_id`; HTTP integration metadata/capabilities/attribution checks 193/193.
- **Known limitation documented:** `RuleEngine::evaluate_condition()` supports legacy `time`, `ip`, `ownership`, `user_meta`; `login_state` is accepted by validation but not evaluated by `RuleEngine` (existing limitation outside finding 021; see `deferred-items.md`). Integration rule evaluation uses an all-days `time` condition.
- **Evidence:** `evidence/phpunit-main-final.log`; `evidence/http-run-final1.log`.

### SRM-1115-022 — FIXED AND VERIFIED
- **Changed files:** `src/Rules/RuleRepository.php`; `tests/phpunit/ContentAccessRuleContractTest.php`.
- **Root cause:** Relative redirect validation treated any string beginning `/` as local, accepting protocol-relative `//host/path`.
- **Fix summary:** Reject protocol-relative URLs and unsafe schemes (`javascript:`); accept `/local-path` and safe `https://`; retain `wp_safe_redirect()` as defense in depth. Schemeless host input is coerced to `http://...` and accepted (not a finding-022 requirement; documented in `remediation-report.md`).
- **Regression tests:** `ContentAccessRuleContractTest::testRedirectActionRejectsProtocolRelativeUrlAndAcceptsLocalPath`, `testRedirectActionRequiresSafeUrl`; PHPUnit 774/4971 + HTTP integration validation checks.
- **Evidence:** `evidence/phpunit-main-final.log`; `evidence/http-run-final1.log`.

### SRM-1115-023 — FIXED AND VERIFIED
- **Changed files:** `src/Core/Uninstaller.php` (centralized cleaner), `uninstall.php`; `tests/phpunit/UninstallContractTest.php`.
- **Root cause:** Single-site cleanup omitted lifecycle options; multisite `get_sites()` default limit 100 skipped later sites; option lists could drift between paths.
- **Fix summary:** Centralize per-site table/option cleanup (all 8 tables, all 6 options including lifecycle keys), preserve `arm_owned_roles`, walk multisite sites in bounded batches of 100 until exhausted.
- **Regression tests:** `UninstallContractTest` 12 tests including `test_single_site_uninstall_cleans_all_options_and_tables`, `test_multisite_uninstall_batches_all_sites_beyond_the_default_limit`, `test_multisite_exact_batch_boundary_terminates`, `test_ownership_ledger_is_never_deleted`, `test_ownership_evidence_survives_the_uninstall_reinstall_cycle`, `test_uninstall_never_mutates_roles_or_capabilities`; PHPUnit 774/4971 + real WordPress uninstall verification on disposable DB `srm_uninstall_1115` **PASS 25/25** (8 plugin tables dropped, 6 options removed; `arm_owned_roles`, unrelated option, `wp_user_roles`, `siteurl`, core tables, unrelated role preserved).
- **Evidence:** `evidence/uninstall-verification.json`, `evidence/uninstall-verification.log`, `evidence/phpunit-main-final.log`.

### SRM-1115-024 — FIXED AND VERIFIED
- **Changed files:** `src/Core/Activator.php`; tests `AttributionSeedTest.php`, `SchemaRecoveryTest.php`.
- **Root cause:** Reconciliation was called unconditionally even when `$schema_ok` was false, contradicting the guard comment.
- **Fix summary:** Call `AttributionResolver::reconcile_all()` only when `$schema_ok` is true.
- **Regression tests:** `AttributionSeedTest::test_activator_skips_reconciliation_when_schema_fails`, `test_activator_activate_seeds_baseline_and_attribution`, `test_activator_activate_on_reactivate_still_seeds_missing_rows`; `SchemaRecoveryTest::test_activator_does_not_claim_success_or_advance_version_on_failed_schema`; PHPUnit 774/4971.
- **Evidence:** `evidence/phpunit-main-final.log`; migration matrix schema-failure scenarios.

### SRM-1115-025 — FIXED AND VERIFIED
- **Changed files:** `assets/src/components/rules/RuleFormDialog.js`; `cypress/component/RuleFormDialog.cy.js`.
- **Root cause:** Condition cards used array-index keys while editors kept local draft state, risking draft attachment to a different condition after reorder/removal.
- **Fix summary:** Assign stable condition IDs used as keys, keep draft state attached to the condition card, strip internal stable IDs from submitted payloads.
- **Regression tests:** `RuleFormDialog.cy.js` "keeps a condition local draft attached to its card across reorder and removal (SRM-1115-025)" and "strips internal stable condition ids from the submitted payload (SRM-1115-025)"; component suite 193/193.
- **Evidence:** `evidence/cypress-component.log`.

### SRM-1115-026 — FIXED AND VERIFIED
- **Changed files:** `assets/src/pages/RulesPage.js`, `assets/src/pages/AttributionPage.js`, `assets/src/pages/AuditPage.js`; tests `RulesPage.cy.js`, `AuditPageHardening.cy.js`, `LicenseLockedStates.cy.js`.
- **Root cause:** Pages issued protected GET requests on mount regardless of `readLicenseState().active`, yielding avoidable 403 errors alongside the license notice.
- **Fix summary:** Gate mount-time protected fetches on active license state and show only the license notice/locked presentation while inactive. This finding is frontend license-state presentation behavior and is in scope; the backend write-gate licensing gap remains `SRM-1115-007` (deferred).
- **Regression tests:** `RulesPage.cy.js` unlicensed mount skips rules/roles/capabilities requests; `AuditPageHardening.cy.js` unlicensed mount does not call `GET /audit`; `LicenseLockedStates.cy.js` "does not issue license-protected fetches on mount while locked (SRM-1115-026)"; component suite 193/193.
- **Evidence:** `evidence/cypress-component.log`.

### SRM-1115-027 — FIXED AND VERIFIED
- **Changed files:** `assets/src/styles/global.scss`; rebuilt `dist/app.css` (and `dist/app.js`, `dist/app.asset.php`); new `tests/phpunit/AssetPrivacyTest.php`.
- **Root cause:** Global stylesheet imported Vazirmatn CSS from jsDelivr on every admin page load, causing third-party request/privacy/CSP/offline issues.
- **Fix summary:** Removed the external `@import`; rely on local/system font stack; rebuilt production assets; static regression checks forbid external imports/URLs in source and built CSS.
- **Regression tests:** `AssetPrivacyTest::test_no_external_import_or_url_in_source_or_built_css`, `test_global_stylesheet_has_no_external_urls_at_all`; PHPUnit 774/4971; build exit 0 and `dist/app.css` 489 bytes containing no CDN import.
- **Evidence:** `evidence/phpunit-main-final.log`; `evidence/build-production.log`; hashes in `changed-files.md`.

### SRM-1115-028 — FIXED AND VERIFIED
- **Changed files:** deleted `assets/src/utils/stylisRtlPlugin.js.bak-rtl-20261028-004229`; new `tests/phpunit/RepositoryHygieneTest.php`.
- **Root cause:** Dated source backup file remained under `assets/src`.
- **Fix summary:** Removed the stale backup; regression test prohibits backup/leftover patterns under `assets/src`.
- **Regression tests:** `RepositoryHygieneTest::test_no_backup_files_under_assets_src`, `test_known_leftover_backup_file_is_gone`; PHPUnit 774/4971; git status shows deletion preserved.
- **Evidence:** `evidence/phpunit-main-final.log`; `git-status-final.txt`.

### SRM-1115-029 — FIXED AND VERIFIED
- **Changed files:** `assets/src/pages/UserGuidePage.js`; `cypress/component/UserGuidePage.cy.js` (uncommitted test addition).
- **Root cause:** Guide control/step lists used translated text as React keys; duplicate text in a locale would collide.
- **Fix summary:** Use stable content-independent keys based on section id and item index.
- **Regression tests:** `UserGuidePage.cy.js` "uses content-independent keys when control/step text is duplicated (SRM-1115-029)" asserts no duplicate-key console warnings; component suite 193/193.
- **Evidence:** `evidence/cypress-component.log`.

### SRM-1115-030 — FIXED AND VERIFIED
- **Changed files:** `assets/src/pages/DashboardPage.js` (uncommitted); new `cypress/component/DashboardPartialFailures.cy.js`; rebuilt `dist` assets.
- **Root cause:** Dashboard only showed a global partial-failure warning, assumed exactly four sources, and left failed cards rendering as zero/empty without local explanation.
- **Fix summary:** Declare data sources in one list used for warning count/all-failed condition/retry-all; pass each source's error/retry to its affected stat, distribution, and activity cards; render per-card error + scoped retry, never a misleading zero for failed data.
- **Regression tests:** `DashboardPartialFailures.cy.js` four tests: roles failure with other cards rendering and scoped retry recovery; audit failure on stat + activity cards and recovery; capabilities/rules failures without disturbing loaded data; all-failed state driven by source list and retries every source; component suite 193/193.
- **Evidence:** `evidence/cypress-component.log`; `evidence/build-production.log`; built hashes in `changed-files.md`.
