# Known Issues & Deferred Improvements
**Project:** Synergy Role Manager  
**Version at registration:** 1.1.13  
**Origin:** Phase 4 — Final QA, Permission Matrix & Release Readiness  
**Status:** Open — Documented / Deferred  
**Classification:** Non-blocking Known Issues & Technical Debt

## 1. Purpose and Policy

This document records known limitations, minor inconsistencies, deferred improvements, and verification gaps identified during the Phase 4 review.

These items are acknowledged and intentionally deferred. They are not considered release blockers for the current version and do not require immediate corrective work.

The project should continue progressing toward stable releases rather than repeatedly reopening completed phases to address every minor issue or theoretical edge case.

Each item should be reconsidered when a future update touches the relevant functionality, documentation, build process, or infrastructure.

No item in this document independently authorizes a code change, architectural modification, or expansion of an approved development scope.

## 2. Known Issues and Deferred Improvements

### KI-01 — AUD-24: Interactive Role Deletion and Generation Verification
**Priority:** Medium  
**Area:** Role ownership and deletion integrity  
**Status:** Deferred

The current interactive `delete_role()` path verifies role ownership through the ownership lease but does not compare the role's current generation token with its recorded generation.

If an externally managed actor deletes an ARM-owned role and later recreates another role with the exact same key, the existing lease may still permit ARM to delete the replacement role.

A minimal backward-compatible correction has been identified: compare generation tokens when a recorded token exists, and return HTTP 409 on mismatch. Roles created before the generation-token mechanism, which have no recorded token, should retain their existing behavior.

**Future action:** Revisit this check when the role deletion and ownership lifecycle code is next modified.

### KI-02 — AUD-24: Role Creation Generation-Stamping Window
**Priority:** Low  
**Area:** Role creation and generation integrity  
**Status:** Documented limitation

There is a narrow execution window between `add_role()` and `establish_generation()`.

If an external actor removes and identically recreates the role during this interval, the subsequent generation-stamping operation may stamp the externally recreated entry.

WordPress role storage does not provide an independent generation counter capable of distinguishing two identical role entries in this situation.

**Future action:** Retain this limitation in the technical risk documentation. Reassess only if WordPress introduces a suitable generation mechanism or the underlying role lifecycle architecture changes.

### KI-03 — Changelog Description of Duplicate Identity Handling
**Priority:** Low  
**Area:** Documentation / `readme.txt`  
**Status:** Documentation inconsistency

The current changelog wording suggests that duplicate identities are merged or unified.

The approved and implemented behavior is different: if historical duplicate identities are detected, the entire migration stops before making any changes. Duplicate records are never merged, deleted, or resolved by selecting a winner.

**Future action:** Correct the changelog wording during a future documentation maintenance update.

The intended description is:

"Duplicate identities stop the entire migration before any changes are made. They are never merged or deleted (Stop-All)."

### KI-04 — Outdated Test Counts in the Changelog
**Priority:** Low  
**Area:** Documentation / `readme.txt`  
**Status:** Documentation inconsistency

The test count displayed in the changelog does not reflect the latest verified suite.

At the time of the Phase 4 review, the full PHPUnit suite contained 507 tests and 2,841 assertions.

**Future action:** Update the published test figures when the changelog or release notes are next revised. Always use the actual results of the relevant release candidate rather than treating historical counts as permanent values.

### KI-05 — WordPress.org Metadata Consistency
**Priority:** Low  
**Area:** Plugin metadata and presentation  
**Status:** Deferred

Some public-facing metadata is not fully aligned with the plugin's current identity:

- The `readme.txt` title still uses `Advanced Role Manager`.
- The plugin header identifies the product as `Synergy Role Manager`.
- The contributors field still contains a placeholder value.

These inconsistencies do not affect plugin functionality.

**Future action:** Review and align the public-facing metadata before or during a future WordPress.org publication or metadata maintenance task.

### KI-06 — Translation Template Maintenance
**Priority:** Low  
**Area:** Localization / `languages/advanced-role-manager.pot`  
**Status:** Deferred

The existing POT file contains outdated metadata and source references:

- Its creation date is outdated.
- Some source references point to the old `includes/` structure instead of the current `src/` structure.
- Its project identifier still uses the former product name.

Only the POT template is currently included; no PO or MO translation files are shipped.

**Future action:** Regenerate and review the POT file when localization or translation support is next maintained.

### KI-07 — External Font Dependency
**Priority:** Low  
**Area:** Frontend assets / CSS  
**Status:** Documented

The generated CSS imports the Vazirmatn font from `cdn.jsdelivr.net`.

This introduces an external runtime dependency and may affect offline availability, privacy considerations, and environments that restrict external requests.

**Future action:** Reconsider whether the font should remain externally hosted or be bundled locally when frontend assets or typography are next revised.

No immediate change is required.

### KI-08 — Historical Audit Report Reference
**Priority:** Low  
**Area:** Internal QA documentation  
**Status:** Documentation inconsistency

The AUD-17 evidence references in `FINAL-REMEDIATION-REPORT-1.1.13.md` do not point to the most directly relevant test coverage.

The actual role-count aggregation coverage is provided by `RoleCountAggregationTest`.

**Future action:** Correct the historical evidence reference when the remediation report is next consolidated or updated. This does not invalidate the verified test results.

### KI-09 — Build Output and Git Ignore Alignment
**Priority:** Low  
**Area:** Build configuration / repository hygiene  
**Status:** Deferred

The `.gitignore` configuration ignores `/assets/dist/`, while the actual build output directory is `dist/`.

The repository also contains tracked development source-map files in the build output. The Phase 4 production Release Candidate was independently built without source maps, so those files were not included in that package.

**Future action:** Review the ignore rules, tracked build artifacts, and development-versus-production asset policy during a future build-system maintenance task.

Do not remove or untrack existing files without a separately reviewed change.

### KI-10 — Full WordPress Lifecycle Smoke Test
**Priority:** Low  
**Area:** Integration verification  
**Status:** Not yet performed

The Phase 4 review verified installation, upgrade, migration, and uninstall behavior through PHPUnit contracts and previous real-engine database tests.

However, a complete install → upgrade → uninstall smoke test on a disposable, fully running WordPress instance was not performed.

**Future action:** Run this test when a suitable disposable WordPress environment is available.

This verification gap should not be represented as a failed test; it remains unverified.

### KI-11 — Cypress Component and E2E Verification
**Priority:** Low  
**Area:** Frontend testing  
**Status:** Not executed

Cypress component and E2E tests were not executed during Phase 4 because the required Cypress binary was unavailable and the E2E configuration requires a running WordPress test site.

The previous Cypress installation attempt failed its checksum/size validation.

**Future action:** Execute the existing Cypress test layers when the required environment is available and installation prerequisites can be satisfied under the project's tooling and authorization rules.

Do not substitute unapproved browser frameworks or independently install browser infrastructure.

### KI-12 — Database Concurrency Evidence Scope
**Priority:** Low  
**Area:** Database reliability / concurrency testing  
**Status:** Documented limitation

The existing MySQL and MariaDB concurrency evidence was obtained using separate processes on the same host.

The evidence includes 36/36 concurrency checks per engine and additional corrective checks, but it was not barrier-synchronized and does not establish a multi-host locking guarantee.

**Future action:** Extend concurrency verification if a dedicated multi-host or appropriately synchronized database test environment becomes available, particularly when relevant database or settlement behavior is changed.

### KI-13 — Role Count Query Plan Evidence
**Priority:** Low  
**Area:** Performance verification  
**Status:** Documented limitation

The role-count implementation uses the WordPress `count_users()` aggregate and avoids the previous per-role query pattern in normal operation.

The Phase 4 review did not produce a separate EXPLAIN capture for the underlying `count_users()` query.

**Future action:** Revisit only if role-count performance becomes a demonstrated concern or the aggregation implementation changes.

## 3. Future Review Policy

These items should be managed according to the following principles:

1. **No immediate remediation requirement:** The presence of an item in this document does not prevent work on subsequent releases.
2. **Change-driven review:** Revisit an item when a future task touches the relevant code, documentation, or infrastructure.
3. **Risk-based prioritization:** Security, data integrity, permission correctness, and actual user-facing failures take precedence over cosmetic or theoretical improvements.
4. **No unnecessary redesign:** Prefer the smallest compatible correction over broad architectural changes.
5. **Backward compatibility:** Any future correction must preserve existing approved behavior unless a separate product decision authorizes a change.
6. **Evidence-based closure:** Mark an item resolved only after the relevant implementation and verification have been completed.
7. **Scope control:** This register is a record of known issues, not standing authorization to modify the codebase.

## 4. Current Assessment

The Phase 4 review identified no release blockers.

The 24 original audit findings were verified, with AUD-24 remaining partially verified due to the documented residual cases.

The current version can proceed through its planned release process without treating the deferred items in this register as mandatory pre-release work.

**Register status:** Accepted for tracking in future maintenance and release cycles.