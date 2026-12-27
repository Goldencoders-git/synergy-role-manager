# Test Results — SRM-FINAL-CLOSURE-01

- **Verification date:** 2026-12-27
- **Repository HEAD:** `5d9334ee0d9ea5d73cfb93756f6d15dec054ed36` (`main`)
- **Environment:** Windows/WAMP; PHP 8.2.27 (`xdebug.mode=off` for CLI suites); Node v26.13.1; Cypress 15.17.0 / Electron 138 headless; WordPress 7.2 x2 isolated clones; disposable databases `srm_closure_1115_single` and `srm_closure_1115_multi`; isolated URLs `http://127.0.0.1:18099` and `http://127.0.0.1:18100`.
- **Evidence root:** `docs/audits/remediation-1.1.15/final-closure/evidence/`
- **Main-site mutation:** none. The main `projects.test` site and `wordpress_projects` database were not modified. No production build was run.

## 1. Summary of executions in this mission

| Suite / check | Environment | Result | Failures / errors | Duration | Exit | Evidence |
|---|---|---|---:|---:|---:|---|
| Recursion closure harness — single-site | Real isolated WP 7.2, DB `srm_closure_1115_single` | **24/24 checks passed** | 0 | — | 0 | `evidence/recursion-single.log`, `.json` |
| Recursion closure harness — genuine Multisite | Real isolated WP 7.2 Multisite, DB `srm_closure_1115_multi` | **26/26 checks passed** | 0 | — | 0 | `evidence/recursion-multisite.log`, `.json` |
| Guide E2E (`cypress/e2e/guide/user-guide.cy.js`) | Real isolated WP browser | **8/8 passed**, 0 retries | 0 | 52s | 0 | `evidence/guide/guide-e2e-run.log` |
| Stateful E2E (`cypress/e2e/stateful/stateful-compatibility.cy.js`) — run 1 | Real isolated WP browser | **7/7 passed**, 0 retries | 0 | 1m16s | 0 | `evidence/stateful/stateful-e2e-run.log` |
| Stateful E2E — run 2 (final, recreates screenshots) | Real isolated WP browser | **7/7 passed**, 0 retries | 0 | 1m25s | 0 | `evidence/stateful/stateful-e2e-run-final.log` |
| Roles CRUD E2E (`roles-crud.cy.js`) | Real isolated WP browser | **6/6 passed**, 0 retries | 0 | 31s | 0 | `evidence/regression/roles-e2e-run.log` |
| Matrix grid E2E (`matrix-grid.cy.js`) | Real isolated WP browser | **6/6 passed**, 0 retries | 0 | 51s | 0 | `evidence/regression/matrix-e2e-run.log` |
| Lifecycle E2E (`lifecycle.cy.js`) | Real isolated WP browser | **4/4 passed**, 0 retries | 0 | 22s | 0 | `evidence/regression/lifecycle-e2e-run.log` |
| F-22-R2 modal layout E2E — adapted isolated run | Real isolated WP browser; host-remapped temp copy + isolated spacer | **2/2 passed**, 0 retries | 0 | 23s | 0 | `evidence/regression/f22r2-modal-e2e-run-adapted2.log` |
| Cypress component suite | Cypress component harness (mocked API), 25 specs | **193/193 passed**, 0 retries | 0 | 02:02 | 0 | `evidence/regression/cypress-component-closure.log` |
| PHPUnit main suite (`--testsuite main`) | PHP 8.2.27, PHPUnit 9.6.38 | **773 passed / 774 run** | **1 failure** (missing gitignored license artifact; see §1.2) | 1.006s | 1 | `evidence/regression/phpunit-main-closure.log` |
| PHPUnit default all-suites invocation (diagnostic) | Same config, includes all license scenario suites | 786 passed / 803 run | **1 error + 16 failures** (expected multi-scenario isolation/missing-artifact diagnostic; see §1.2) | 2.992s | 2 | `evidence/regression/phpunit-all-suites-default-invocation.log` |

### 1.1 Exact counted totals

- **Unique automated test cases in counted suites this mission:** **1,000** = PHPUnit main 774 + Cypress component 193 + real-WP Cypress unique specs 33 (guide 8 + stateful 7 + roles 6 + matrix 6 + lifecycle 4 + adapted F-22-R2 2). Result: **999 passed, 1 failed**.
- **Including the second stateful rerun:** **1,006 passing test instances** (999 + 7) plus the one PHPUnit failure above. The rerun was required to recreate the two screenshots after Cypress cleared its shared `screenshotsFolder`; it is a genuine second consecutive 7/7 pass, not a retry of a failed test.
- **Recursion harness real-WP checks:** **50/50 passed** (24 single + 26 Multisite), 0 failed.
- **No retries** occurred in any passing E2E run or the component suite; no `Attempt N of` markers are present in the passing logs.
- **Diagnostic/failed harness attempts (not counted as production-code failures):**
  - F-22-R2 protected spec original on isolated origin: **0/2** (44s; failures: Persian RTL body padding assertion, English LTR baseline sidebar flush assertion caused by hardcoded `http://projects.test` stylesheet rewrite). Log: `evidence/regression/f22r2-modal-e2e-run.log`.
  - F-22-R2 adapted copy attempt 1: **0/2** (1m18s; both failures on body padding because isolated page had no real vertical scrollbar). Log: `evidence/regression/f22r2-modal-e2e-run-adapted.log`.
  - F-22-R2 adapted copy attempt 2 after adding an out-of-flow 2600px isolated-only spacer: **2/2 passed** (23s). Log: `evidence/regression/f22r2-modal-e2e-run-adapted2.log`.
  - Guide E2E attempt 1: **0/1 passed, 1 failed** ("wp is not defined"; clone `router.php` UTF-8 BOM causing HTTP/0.9 asset delivery). Log: `evidence/guide/guide-e2e-run-attempt1-router-bom.log`.
  - Guide E2E attempt 2: **7/8 passed, 1 failed** (Persian RTL `dir` stayed `ltr` because clone lacked language files). Log: `evidence/guide/guide-e2e-run-attempt2-missing-languages.log`.
  - Guide E2E final attempt after environment repairs: **8/8 passed** (52s). Log: `evidence/guide/guide-e2e-run.log`.
  - The prior failed-attempt guide screenshots remain under `evidence/guide/attempt1-router-bom-screenshots/` and `evidence/guide/attempt2-missing-languages-screenshots/`. The adapted F-22-R2 failed-attempt screenshots were cleared by the subsequent Cypress run; their failure logs remain.

### 1.2 PHPUnit status (including missing licensing artifact)

- **Command:** `D:\wamp64\bin\php\php8.2.27\php.exe -d xdebug.mode=off vendor\phpunit\phpunit\phpunit --configuration phpunit.xml --testsuite main --do-not-cache-result`
- **Result:** `Tests: 774, Assertions: 4968, Failures: 1` (exit 1, 1.006s).
- **Only failure:** `ARMTests\LicenseEntryContractTest::testTheShippedArtifactIsUntouched` — `Failed asserting that file "...\RTL_License_255c7cbb4a805598.php" exists.` The artifact is gitignored (`.gitignore:5`) and is absent from the current workspace. It was **not** created, restored, replaced, or modified because the licensing freeze prohibits modifying licensing files/fixtures/artifacts. All 773 other main-suite tests passed, including `TranslationContractsTest` (F-05 contracts) and the recursion regression test.
- **Prior retained main-suite result:** `774 tests, 4971 assertions`, all passing, captured in `docs/audits/remediation-1.1.15/evidence/phpunit-main-final.log` when the gitignored artifact was present and prior remediation state was verified. The current failure is an environment/licensing-precondition discrepancy, not a code regression; it does not relax release readiness.
- **Default all-suites diagnostic:** Running PHPUnit with the default config without `--testsuite main` selects `main`, `unlicensed`, `unverified`, and `invalid` directories in one process. `phpunit.xml` itself notes that license scenarios must be selected one scenario per invocation via `ARM_LICENSE_SCENARIO`; combining them plus the absent artifact produced `Tests: 803, Assertions: 5010, Errors: 1, Failures: 16` (2.992s, exit 2), including `LicenseInactiveEnforcementTest`, `LicenseUiInactiveTest`, `LicenseUnverifiedTest`, `LicenseUiUnverifiedTest`, and `LicenseEntryContractTest` expectations. This log is retained only as a diagnostic; the authoritative main-suite command is `--testsuite main` above.

## 2. Guide E2E details (F-05)

- **Spec:** `cypress/e2e/guide/user-guide.cy.js` (repaired; 11 sections including `lifecycle`, `inspector`, `simulator`; F-05 assertions; two locale screenshots).
- **Run command form:** `node cypress/run-e2e-with-proxy-bypass.js --config-file cypress.closure-isolated.config.js --spec "cypress/e2e/guide/user-guide.cy.js"` (temporary isolated config/support; removed after runs).
- **Passing tests (8/8):**
  1. is reachable from the main admin navigation
  2. renders every documented section, in navigation order, on direct navigation
  3. navigates to a section from the contents list and highlights it
  4. renders the twelve bundled screenshots, with captions and alt text
  5. returns to the top of the guide from the desktop contents panel
  6. keeps the contents usable on a small screen
  7. follows the WordPress admin language: English LTR, then Persian RTL
  8. does not disturb navigation to the other admin pages
- **Screenshots:** `evidence/guide/screenshots/user-guide.cy.js/guide-en-ltr.png` (1280x720, 148179 bytes), `guide-fa-rtl.png` (1280x720, 125819 bytes).

## 3. Stateful E2E details

- **Spec:** `cypress/e2e/stateful/stateful-compatibility.cy.js` (new, 7 tests). Full test names and coverage matrix are in `stateful-compatibility-verification.md`.
- **Run command form:** `node cypress/run-e2e-with-proxy-bypass.js --config-file cypress.closure-isolated.config.js --spec "cypress/e2e/stateful/stateful-compatibility.cy.js"`.
- **Results:** Run 1 7/7 passed (1m16s); Run 2 7/7 passed (1m25s). Both exit 0, 0 retries, 0 failures. Two final screenshots under `evidence/e2e-screenshots/stateful-compatibility.cy.js/`.

## 4. Component suite details (current run)

- **Command:** `node node_modules\cypress\bin\cypress run --component`
- **Result:** **193 passing / 0 failing across 25 specs**, `All specs passed! 02:02 193 193`, exit 0.
- **Spec breakdown:** `App.cy.js` 5, `AppLayout.cy.js` 22, `AttributionPage.cy.js` 7, `AuditPageHardening.cy.js` 3, `AuditStateIsolation.cy.js` 4, `ConditionEditor.cy.js` 12, `DashboardPartialFailures.cy.js` 4, `GroupEResponsive.cy.js` 5, `LicenseLockedStates.cy.js` 19, `LifecycleAndInspector.cy.js` 6, `LifecycleHardening.cy.js` 5, `MatrixLocale.cy.js` 2, `ModalLayoutShift.cy.js` 3, `OverlayStacking.cy.js` 1, `PageHeader.cy.js` 4, `ResponsiveLayouts.cy.js` 2, `ResponsiveTable.cy.js` 5, `RuleFormDialog.cy.js` 22, `RulesPage.cy.js` 6, `SettingsPage.cy.js` 4, `SourceChip.cy.js` 6, `StaleResultGuards.cy.js` 7, `StateViews.cy.js` 3, `UserGuidePage.cy.js` 28, `matrixModel.cy.js` 8.
- **Protected/F-04/N-01 highlights:** `UserGuidePage.cy.js` 28/28 includes F-05 2 tests and F-04 sticky geometry 4 tests; `AuditStateIsolation.cy.js` 4/4 includes N-01 accessible names 2 tests; `ModalLayoutShift.cy.js` 3/3; `DashboardPartialFailures.cy.js` 4/4; `StaleResultGuards.cy.js` 7/7; `matrixModel.cy.js` 8/8; `AppLayout.cy.js` 22/22.

## 5. F-22-R2 protected modal regression details

- **Protected files unchanged:** `assets/src/components/layout/AppLayout.js`, `assets/src/components/layout/wpAdminChrome.js`, `cypress/e2e/modal-sidebar-layout-shift.cy.js` all match baseline SHA-256 hashes (see `changed-files.md`).
- **Adapted isolated run:** Because the protected spec hardcodes `http://projects.test` in its in-memory English LTR stylesheet rewrite and asserts body `padding-right` scroll-lock compensation, the protected spec was **not modified**. A temporary host-remapped copy (both escaped regex and replacement host rewritten to `127.0.0.1:18099`) was placed under temporary `cypress/.closure-tmp/`, and a disposable isolated-only out-of-flow 2600px spacer was added inside the isolated clone to give the clean admin page a real classic vertical scrollbar. Both temporary artifacts were removed after the passing run.
- **Passing result:** `evidence/regression/f22r2-modal-e2e-run-adapted2.log` — **2/2 passing** (Persian RTL + in-memory English LTR comparison), 23s, exit 0, 0 retries, screenshots 0.
- **Prior retained evidence:** `docs/audits/remediation-1.1.15/evidence/browser/modal-sidebar-layout-shift.log` — protected spec on prior isolated clone **2/2 passing** (31s); component `ModalLayoutShift.cy.js` 3/3 in current component suite.

## 6. Prior retained suites (read-only reconciled, not rerun in this mission)

| Suite | Retained result | Evidence |
|---|---|---|
| PHPUnit main suite (artifact present) | 774 tests, 4971 assertions, all pass | `docs/audits/remediation-1.1.15/evidence/phpunit-main-final.log` |
| PHP lint | 124 PHP files, 0 failures | `docs/audits/remediation-1.1.15/evidence/php-lint-final.log` |
| Real-WP HTTP integration | 193/193 checks | `docs/audits/remediation-1.1.15/evidence/http-results.json`, `http-run-final1.log` |
| MySQL migration matrix | 7/7 scenarios, 88/88 checks | `docs/audits/remediation-1.1.15/evidence/mig-*.json` |
| Real-WP uninstall cleanup | 25/25 checks | `docs/audits/remediation-1.1.15/evidence/uninstall-verification.json` |
| Real-browser admin shell | 18/18 passing in 9m52s (3 transient auto-retried assertions disclosed) | `docs/audits/remediation-1.1.15/evidence/browser/admin-shell.log`, `browser/README.md` |
| Real-browser F-22-R2 modal (prior) | 2/2 passing, 31s | `docs/audits/remediation-1.1.15/evidence/browser/modal-sidebar-layout-shift.log` |
| Production build | Exit 0, deterministic hashes (not rebuilt this mission) | `docs/audits/remediation-1.1.15/evidence/build-production.log` |

These prior suites are not counted in this mission's §1.1 current totals. No prior evidence file under `docs/audits/remediation-1.1.15/evidence/` was overwritten.

## 7. Environment and harness disclosures

- Isolated clone repairs (environment-only, outside repository): removed UTF-8 BOM from each clone's `router.php`; copied main site's `wp-content/languages` (432 files) into both clones so `fa_IR` is genuinely RTL. No main-site file/setting/database change was made.
- Temporary repo harness files used during runs (`cypress.closure-isolated.config.js`, `cypress/.closure-tmp/` including host-remapped modal spec and support copies) were deleted before final checks.
- Disposable isolated-only mu-plugin spacer `closure-scrollbar-spacer.php` inside `srm-closure-single` was removed after the adapted F-22-R2 run. Isolated PHP servers were stopped after verification.
- Cypress clears its configured `screenshotsFolder` on each run; the final stateful rerun recreated its two screenshots. The failed F-22-R2 attempt screenshots were cleared by that later run; their logs remain.
