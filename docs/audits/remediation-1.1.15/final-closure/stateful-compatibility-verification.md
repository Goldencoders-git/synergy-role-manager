# Stateful Compatibility Verification — SRM-FINAL-CLOSURE-01

- **Verification date:** 2026-12-27
- **Workstream:** C — Stateful Compatibility criteria and focused real-browser E2E coverage
- **Repository HEAD:** `5d9334ee0d9ea5d73cfb93756f6d15dec054ed36` (`main`)
- **Canonical definition status:** No standalone canonical Stateful Compatibility definition or acceptance-criteria document exists in tracked repository evidence. The criteria below are **proposed from existing remediation contracts** and require Product Owner approval; they are not presented as an authoritative recovered definition.
- **Overall disposition:** Proposed criteria + unlicensed real-WordPress browser coverage: **FIXED AND VERIFIED** within the scope listed below. License-gated UI browser paths: **NOT VERIFIED** because the licensing freeze prohibits modifying licensing gates/artifacts to enable them. Overall closure/acceptance: **BLOCKED — PRODUCT OWNER DECISION REQUIRED** (approve proposed criteria and decide whether existing component + retained server evidence is acceptable for license-gated UI paths, or authorize a follow-up verification path).

## 1. Definition search result

A repository-wide search of tracked docs (excluding dependencies and prior generated evidence) found **no standalone Stateful Compatibility definition or acceptance criteria**. It is referenced only as an outstanding item in:

- `docs/audits/full-stack-audit-1.1.15/audit-report.md` (line 20 and line 352)
- `docs/audits/full-stack-audit-1.1.15/verification-notes.md` (line 24)

No tracked `KNOWN-ISSUES`, handoff, changelog, or audit document defines its scope or pass criteria. In the absence of a canonical definition, the proposed criteria below are derived from existing remediation regression contracts and the mission's requested risk categories. This absence is itself a Product Owner decision item.

## 2. Proposed Stateful Compatibility acceptance criteria (pending PO approval)

**PROPOSED — not PO-approved.** Derived from F-18, F-10, SRM-1115-030, SRM-1115-016, SRM-1115-015, SRM-1115-018, SRM-1115-012/026, and related existing tests.

| ID | Proposed criterion (pending PO approval) | Source contracts |
|---|---|---|
| SC-P1 | **Navigation / remount state isolation:** in-app route changes unmount/remount page components without reloading the document; transient page-local state (open dialogs, unsaved form drafts, page-local active section) does not leak across routes, and remounting starts clean. | Mission risk list; existing SPA/page behavior; `UserGuidePage` state; `RolesPage` dialog state. |
| SC-P2 | **Stale asynchronous response guards:** when inputs change while a request is in flight, the invalidated request is ignored and cannot overwrite the newer result; the newer response remains displayed after the stale response arrives. | F-18 (`StaleResultGuards.cy.js`), F-10 (`AuditStateIsolation.cy.js`). |
| SC-P3 | **Repeated / concurrent user actions:** repeated submit attempts during an in-flight request issue exactly one mutating request where the UI guards submission; in-flight edits are not lost or overwritten by a refetch; server-side conflict/atomicity guards remain authoritative. | SRM-1115-016 (`matrixModel.cy.js`), SRM-1115-015 (`RulesPage`), SRM-1115-018 (lifecycle guards), HTTP integration. |
| SC-P4 | **Partial failure isolation and recovery:** a failure in one data source does not discard already-loaded cards/sections; the failed source is retryable on its own without re-fetching unrelated loaded sources; successful retry replaces the error state with real server data. | SRM-1115-030 (`DashboardPartialFailures.cy.js`), SRM-1115-012 (`SettingsPage`), SRM-1115-018 (`LifecycleHardening`). |
| SC-P5 | **Reload persistence boundaries:** state that is only local/pending is discarded on full reload; state that has been saved through real server endpoints is persisted server-side and read back after reload. | SRM-1115-016 Matrix, Roles CRUD, lifecycle/server persistence, HTTP integration. |
| SC-P6 | **RTL/LTR state and navigation:** switching WordPress admin language/direction across reload keeps the route stable, drops transient state from the previous locale session, applies RTL/LTR direction and drawer side, and preserves in-app navigation markers and localized labels. | `AppLayout`, `MatrixLocale`, N-01, admin-shell/modal retained evidence, repaired guide E2E. |
| SC-P7 | **UI/server state consistency:** UI actions use real WordPress REST endpoints; after mutation the server state matches the UI and survives reload; server failure responses surface in the page's error/retry state without corrupting unrelated data. | Server consistency risk; real-WP HTTP integration and new real-WP browser spec. |

## 3. New focused real-WordPress browser E2E coverage

New spec: `cypress/e2e/stateful/stateful-compatibility.cy.js` (7 tests). It runs against the isolated real WordPress single-site clone (`http://127.0.0.1:18099`, DB `srm_closure_1115_single`, WordPress 7.2, PHP 8.2.27, plugin active), uses the real WordPress admin, real REST endpoints, real MUI pages, and only shared Cypress support commands. Stale-response cases delay the **real** response with `req.continue(res => { res.setDelay(...); res.send(); })` rather than supplying mocked JSON. Fixture pages/roles are created and cleaned up; the original admin locale is restored after the spec.

### 3.1 Coverage matrix

| # | Browser test (actual passing test name) | Proposed criteria covered | Real-WP behavior asserted | Result |
|---|---|---|---|---|
| 1 | `resets transient page state across in-app navigation without reloading the document` | SC-P1, SC-P6 (in-app nav part) | Roles → Guide via hash navigation without document reload (window sentinel preserved); open Create Role dialog and typed draft disappear on navigation; Guide active TOC entry resets to `getting-started` on remount after selecting `lifecycle`; in-app sidebar navigation Roles → Guide works; reopened dialog is empty; sidebar selected marker follows route. | PASS |
| 2 | `ignores a late Inspector response after the URL changed` | SC-P2, SC-P7 | Real Access Inspector POST for page A is delayed 3.5s; URL changed to page B before it returns; newer result for page B displays; after stale response arrives, result still contains page B key and not page A key; exactly two real requests issued. | PASS |
| 3 | `ignores a late Simulator response after the subject role changed` | SC-P2, SC-P7 | Real Simulator POST for `subscriber` delayed 3.5s; subject changed to `administrator` and re-run; newer `administrator` result displays and remains after the stale `subscriber` response arrives; exactly two real requests issued. | PASS |
| 4 | `submits one Roles create request during an in-flight submit and persists across reload` | SC-P3, SC-P5, SC-P7 | Real POST `/roles` delayed 2s; submit button disabled; two programmatic click attempts while in flight produce exactly one POST; new role row appears with display name; `GET /roles` returns exactly one matching stored role; full reload reads the role back from server. | PASS |
| 5 | `keeps loaded Dashboard cards on a scoped failure and recovers through the card retry` | SC-P4, SC-P7 | First real `GET /roles` forced to 500; Dashboard shows partial-load warning and roles error/retry while capabilities card remains loaded with real data; clicking roles retry issues only a second `/roles` request (capabilities still requested once) and restores a numeric roles count matching `GET /roles`. | PASS |
| 6 | `drops unsaved Matrix edits on reload while a saved cell persists` | SC-P5, SC-P3 (server state), SC-P7 | Owned fixture role + unique capability materialized through real `/matrix/bulk`; unsaved toggle shows pending count 1 but real `GET /matrix` remains false; full reload drops pending state and checkbox is unchecked; after save through confirmation dialog real `GET /matrix` is true; full reload shows checked and server true. | PASS |
| 7 | `switches RTL/LTR across reload without leaking state and keeps navigation markers in-app` | SC-P1, SC-P5 (transient across reload), SC-P6 | `en_US` LTR Roles page shows LTR direction/left drawer; open create dialog with draft; switch WordPress admin locale to `fa_IR` and reload same route: RTL direction/right drawer, Persian selected nav label, no language toggle, reload dropped dialog/draft, reopened dialog empty; in-app RTL nav to Persian Guide shows RTL preserved and `getting-started` active; selecting `lifecycle` updates marker; in-app nav back to Roles shows Persian marker and no stale dialog. | PASS |

### 3.2 Execution results and evidence

- **Command:** `node cypress/run-e2e-with-proxy-bypass.js --config-file cypress.closure-isolated.config.js --spec "cypress/e2e/stateful/stateful-compatibility.cy.js"` against the isolated single-site clone. Temporary isolated config/support copies were removed after verification.
- **Run 1:** **7/7 passed, 0 failed, 0 retries**, 1m16s, exit code 0. Log: `evidence/stateful/stateful-e2e-run.log`.
- **Run 2 (final, consecutive pass):** **7/7 passed, 0 failed, 0 retries**, 1m25s, exit code 0. Log: `evidence/stateful/stateful-e2e-run-final.log`. This rerun was executed after an intervening Cypress run cleared the shared configured `screenshotsFolder`; it recreated the two stateful screenshots in the final evidence state.
- **Screenshots:** `evidence/e2e-screenshots/stateful-compatibility.cy.js/stateful-ltr-roles-dialog.png` and `evidence/e2e-screenshots/stateful-compatibility.cy.js/stateful-rtl-guide.png`.
- No retry markers appear in either log. Fixture cleanup asserts tolerated 200/404 statuses for deleted fixture roles/pages and restores the captured original locale.

### 3.3 Related real-WP browser regressions

Current real-WordPress E2E regression runs on the same isolated clone also passed:

- `cypress/e2e/roles/roles-crud.cy.js`: **6/6** (31s)
- `cypress/e2e/matrix/matrix-grid.cy.js`: **6/6** (51s)
- `cypress/e2e/lifecycle/lifecycle.cy.js`: **4/4** (22s)

Logs are in `evidence/regression/roles-e2e-run.log`, `matrix-e2e-run.log`, and `lifecycle-e2e-run.log`. These are real WordPress browser flows and supplement the focused stateful spec.

## 4. Component and server consistency coverage

### 4.1 Component suite (current run, mocked API harness)

Current component run: **193/193 passed across 25 specs**, 0 failed, 0 retries, 02:02, exit 0 (`evidence/regression/cypress-component-closure.log`). Stateful-related specs include:

- `StaleResultGuards.cy.js` 7/7 (F-18 stale response guards Inspector/Simulator)
- `AuditStateIsolation.cy.js` 4/4 (F-10 Dashboard preview vs Audit dataset; N-01 accessible names 2 tests)
- `DashboardPartialFailures.cy.js` 4/4 (SRM-1115-030 partial failure/per-card retry)
- `matrixModel.cy.js` 8/8 (SRM-1115-016 in-flight edits/pending)
- `RulesPage.cy.js` 6/6 (SRM-1115-015 filtered reorder/atomicity)
- `LifecycleHardening.cy.js` 5/5 (SRM-1115-018)
- `AuditPageHardening.cy.js` 3/3 (SRM-1115-017 malformed JSON; SRM-1115-026 locked no-fetch)
- `SettingsPage.cy.js` 4/4 (SRM-1115-012 failed fetch never exposes defaults)
- `LicenseLockedStates.cy.js` 19/19 (SRM-1115-026 license-presentation contracts)
- `UserGuidePage.cy.js` 28/28, `AppLayout.cy.js` 22/22, `ModalLayoutShift.cy.js` 3/3

### 4.2 Server consistency

- The new real-WP browser spec verifies UI↔server consistency against live WordPress REST for Roles (single POST + `GET /roles` persistence), Matrix (real `GET /matrix` before/after save), Dashboard (real live endpoints with forced failure and recovery), Inspector/Simulator (real delayed responses), Guide locale behavior, and reload persistence.
- Main PHPUnit suite (`--testsuite main`): **774 tests, 773 passed, 1 failed** in current run. The only failure is `LicenseEntryContractTest::testTheShippedArtifactIsUntouched` because the gitignored licensing artifact is missing from the current workspace; it is not a stateful regression. All other main-suite tests, including the stateful/server unit contracts, passed. Full output: `evidence/regression/phpunit-main-closure.log`; details in `test-results.md`.
- Retained server-side suites from prior remediation evidence were **not rerun** in this mission (their clone/DB `srm_remediation_1115` was removed): real-WP HTTP integration **193/193** (rules 51, content 92, lifecycle 28, settings 7, auth 4, attribution 3, inspector 3, bootstrap 2, capabilities 2, audit 1), MySQL migration matrix **7/7 scenarios / 88/88 checks**, and real-WP uninstall **25/25 checks**. They remain referenced in `docs/audits/remediation-1.1.15/evidence/` and `test-results.md`; they are not counted as new executions.

## 5. Limitations and verification gaps

1. **Canonical definition absent:** SC-P1..SC-P7 are proposed from existing contracts and require Product Owner approval. Closure cannot be declared against an unknown original definition.
2. **License-gated UI browser paths remain unverified:** the isolated clones intentionally lack the license artifact and the mission forbids modifying licensing gates/artifacts/tests. Consequently E2E specs/workflows for License-gated surfaces (Rules management, Audit Log/Rollback, Attribution, Settings writes, and license-locked states) were not run in a real browser. They remain covered by component tests (mocked API) and prior retained real-WP HTTP integration, not by real-browser real-WP execution. This is a verification limitation, not a confirmed source defect.
3. **Component tests are mocked/component harness evidence**, not real WordPress; real-WP browser coverage is concentrated in the new 7-test spec plus the guide, roles, matrix, lifecycle, and adapted modal specs.
4. **Retained server suites not rerun:** HTTP integration/migration/uninstall evidence predates this mission and was read-only inspected/reconciled; the current clone does not match the hardcoded prior DB name/artifact setup, and restoring/changing licensing artifacts is prohibited.
5. **Cypress screenshotsFolder behavior:** Cypress clears its configured screenshots directory at run start. The final stateful rerun regenerated the two stateful screenshots; failed F-22-R2 attempt screenshots from earlier harness attempts were not retained in final state (their logs are retained). No prior remediation evidence under `docs/audits/remediation-1.1.15/evidence/` was overwritten.
6. **No production source change:** No source defect was confirmed for stateful compatibility. The mission added the browser E2E spec and evidence; no store/page/backend implementation was altered.

## 6. Disposition summary

| Subject | Allowed disposition |
|---|---|
| Proposed Stateful Compatibility criteria (SC-P1..SC-P7) and unlicensed real-WP browser coverage | **FIXED AND VERIFIED** within the stated scope, subject to criteria approval |
| License-gated UI stateful browser workflows | **NOT VERIFIED** (licensing freeze; component + retained server evidence only) |
| Overall Stateful Compatibility closure/acceptance | **BLOCKED — PRODUCT OWNER DECISION REQUIRED** |
| Production source regression | **FIXED AND VERIFIED** (no source defect found; component suite `193/193`; real-WP stateful `7/7` twice) |

---

## 7. Product Owner decision — 2026-12-27

**Decision: APPROVED WITH EXPLICIT VERIFICATION LIMITATION.**

1. The Product Owner formally approves SC-P1 through SC-P7 in Section 2 as the authoritative Stateful Compatibility acceptance criteria for Synergy Role Manager v1.1.15. The absence of an earlier canonical definition is historical context, not an outstanding approval blocker.
2. The current evidence is accepted for the unlicensed real-WordPress browser scope documented in Section 3, including the two consecutive 7/7 stateful E2E runs and the related regression evidence.
3. License-gated UI browser paths remain **NOT VERIFIED**. The accepted evidence does not convert those paths to verified status and does not authorize bypassing, changing, or restoring licensing gates or artifacts.
4. This approval closes the Product Owner criteria decision, but it does not claim complete browser verification of license-gated paths and does not change overall release readiness.

The Stateful Compatibility disposition is therefore **ACCEPTED WITH LIMITATION**: approved criteria and verified unlicensed browser scope; license-gated browser paths remain explicitly unverified.
