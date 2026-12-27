# Evidence Index — SRM-FINAL-CLOSURE-01

Verification date: 2026-12-27. All paths are under `docs/audits/remediation-1.1.15/final-closure/evidence/` unless otherwise noted. Prior remediation evidence under `docs/audits/remediation-1.1.15/evidence/` was retained read-only and not overwritten.

## Recursion (Workstream A)

- `harness/recursion-closure.php` — real-WordPress harness (priority-1 `map_meta_cap` probe, real capability/KSES/rule checks, disposable fixtures cleanup), invoked with PHP CLI against each isolated clone.
- `recursion-single.log`, `recursion-single.json` — isolated single-site real WP 7.2 / PHP 8.2.27 / DB `srm_closure_1115_single`; **24/24 passed, 0 failed**.
- `recursion-multisite.log`, `recursion-multisite.json` — genuine Multisite real WP 7.2 / PHP 8.2.27 / DB `srm_closure_1115_multi`; **26/26 passed, 0 failed**.

## F-05 guide E2E (Workstream B)

- `guide/guide-e2e-run.log` — final repaired `cypress/e2e/guide/user-guide.cy.js` real-WP run: **8/8 passed, 0 failed, 0 retries, 52s**, exit 0.
- `guide/screenshots/user-guide.cy.js/guide-en-ltr.png` — English LTR screenshot (1280x720, 148179 bytes).
- `guide/screenshots/user-guide.cy.js/guide-fa-rtl.png` — Persian RTL screenshot (1280x720, 125819 bytes).
- `guide/guide-e2e-run-attempt1-router-bom.log` and `guide/attempt1-router-bom-screenshots/` — diagnostic failed attempt (0/1; clone `router.php` BOM caused HTTP/0.9 assets / `wp is not defined`), environment issue, not implementation failure.
- `guide/guide-e2e-run-attempt2-missing-languages.log` and `guide/attempt2-missing-languages-screenshots/` — diagnostic failed attempt (7/8; clone lacked Persian language files so `dir` stayed `ltr`), environment issue; resolved by copying 432 language files to the isolated clone only.

## Stateful Compatibility (Workstream C)

- `stateful/stateful-e2e-run.log` — first run of new `cypress/e2e/stateful/stateful-compatibility.cy.js`: **7/7 passed, 0 failed, 0 retries, 1m16s**, exit 0.
- `stateful/stateful-e2e-run-final.log` — consecutive final run: **7/7 passed, 0 failed, 0 retries, 1m25s**, exit 0; run again to recreate screenshots after an intervening Cypress run cleared the shared `screenshotsFolder`.
- `e2e-screenshots/stateful-compatibility.cy.js/stateful-ltr-roles-dialog.png` — English LTR Roles dialog draft screenshot (1280x720, 92952 bytes).
- `e2e-screenshots/stateful-compatibility.cy.js/stateful-rtl-guide.png` — Persian RTL Guide screenshot (1280x720, 126637 bytes).

## Regression suites (current mission)

- `regression/cypress-component-closure.log` — component suite: **193/193 passed across 25 specs**, 0 retries, 02:02, exit 0; includes `UserGuidePage.cy.js` 28/28 (F-04/F-05), `AuditStateIsolation.cy.js` 4/4 (N-01 2 tests, F-10 2 tests), `ModalLayoutShift.cy.js` 3/3, `StaleResultGuards.cy.js` 7/7, `matrixModel.cy.js` 8/8, `DashboardPartialFailures.cy.js` 4/4.
- `regression/roles-e2e-run.log` — real-WP `roles-crud.cy.js`: **6/6 passed**, 31s, 0 retries, exit 0.
- `regression/matrix-e2e-run.log` — real-WP `matrix-grid.cy.js`: **6/6 passed**, 51s, 0 retries, exit 0.
- `regression/lifecycle-e2e-run.log` — real-WP `lifecycle.cy.js`: **4/4 passed**, 22s, 0 retries, exit 0.
- `regression/f22r2-modal-e2e-run-adapted2.log` — adapted isolated F-22-R2 modal layout run: **2/2 passed**, 23s, 0 retries, exit 0 (temporary host-remapped copy + isolated-only out-of-flow 2600px spacer, both removed after).
- `regression/f22r2-modal-e2e-run.log` — protected spec unmodified on isolated origin: 0/2 (diagnostic harness-origin failures; hardcoded `http://projects.test` and no scrollbar).
- `regression/f22r2-modal-e2e-run-adapted.log` — adapted copy attempt 1: 0/2 (diagnostic; isolated admin page lacked vertical scrollbar until spacer added).
- `regression/phpunit-main-closure.log` — `--testsuite main`: 774 tests, 4968 assertions, **773 passed, 1 failure** (`LicenseEntryContractTest::testTheShippedArtifactIsUntouched`, gitignored license artifact absent), 1.006s, exit 1.
- `regression/phpunit-all-suites-default-invocation.log` — diagnostic default invocation combining all license scenario suites: 803 tests, 5010 assertions, 1 error, 16 failures, 2.992s, exit 2; expected multi-scenario isolation/missing-artifact diagnostic, not a production-code regression.

## Prior retained evidence referenced (not generated or overwritten in this mission)

Paths under `docs/audits/remediation-1.1.15/evidence/`:

- `phpunit-main-final.log` — prior main PHPUnit 774/774 pass, 4971 assertions (artifact present).
- `http-results.json`, `http-run-final1.log`, `http-integration.log`, `http-requests.log` — real-WP HTTP integration 193/193.
- `mig-*.json` — migration matrix 7/7 scenarios, 88/88 checks.
- `uninstall-verification.json`, `uninstall-verification.log` — real-WP uninstall 25/25.
- `browser/admin-shell.log`, `browser/README.md`, `browser/transient-retry-screenshots/` — admin shell 18/18 with disclosed retries.
- `browser/modal-sidebar-layout-shift.log` — protected F-22-R2 real-WP 2/2 pass, 31s.
- `build-production.log`, `php-lint-final.log`, `licensing-package-recheck.txt`, `package-recheck.txt`, `git-status-final.txt`.

## Notes

- No prior evidence under `docs/audits/remediation-1.1.15/evidence/` was modified.
- Cypress clears its configured `screenshotsFolder` at run start; the final stateful rerun recreated the two stateful screenshots. Failed F-22-R2 attempt screenshots from earlier harness attempts were cleared by that later run; their logs remain above.
- Temporary repo harness files (`cypress.closure-isolated.config.js`, `cypress/.closure-tmp/`) and the isolated-only spacer mu-plugin were removed after evidence capture.
