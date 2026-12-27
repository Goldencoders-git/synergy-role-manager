# Changed Files — SRM-FINAL-CLOSURE-01

- **Verification date:** 2026-12-27
- **Repository HEAD:** `5d9334ee0d9ea5d73cfb93756f6d15dec054ed36` (`main`)
- **Baseline state at mission start:** clean working tree (per mission record).
- **Git operations:** no commit, push, reset, clean, stash, checkout, or other destructive Git operation was performed. All changes below remain uncommitted/untracked in the working tree.

## 1. Modified repository file

| Path | Change | SHA-256 |
|---|---|---|
| `cypress/e2e/guide/user-guide.cy.js` | F-05 guide E2E repair: 11-section order, F-05 section assertions, TOC/section counts, locale headings/copy, `guide-en-ltr`/`guide-fa-rtl` screenshots. 48 inserted lines; no deletions. | `8eee3ff7d3fcd1cc66825e67c5abaf37ce2baba20f44cd6f23ef8c6ec5b9929b` |

## 2. Added test file

| Path | Purpose | SHA-256 |
|---|---|---|
| `cypress/e2e/stateful/stateful-compatibility.cy.js` | New real-WordPress stateful compatibility browser E2E spec (7 tests: navigation/remount reset, late Inspector/Simulator responses, guarded repeated Roles submit + reload persistence, Dashboard scoped failure/recovery, Matrix unsaved-vs-saved reload boundary, RTL/LTR reload/navigation state). | `b324e4f26bc1b0162cf07d31ad0fb2ea08ff02a58a97eaa6bff6cfb272c9154a` |

## 3. Added closure reports

All under `docs/audits/remediation-1.1.15/final-closure/`:

- `closure-report.md`
- `recursion-seven-scenario-matrix.md`
- `f05-requirements-and-verification.md`
- `stateful-compatibility-verification.md`
- `test-results.md`
- `changed-files.md`
- `evidence/README.md`

## 4. Added evidence files

All under `docs/audits/remediation-1.1.15/final-closure/evidence/`:

- `harness/recursion-closure.php`
- `recursion-single.json`, `recursion-single.log`
- `recursion-multisite.json`, `recursion-multisite.log`
- `guide/guide-e2e-run.log`
- `guide/guide-e2e-run-attempt1-router-bom.log`
- `guide/guide-e2e-run-attempt2-missing-languages.log`
- `guide/screenshots/user-guide.cy.js/guide-en-ltr.png`
- `guide/screenshots/user-guide.cy.js/guide-fa-rtl.png`
- `guide/attempt1-router-bom-screenshots/user-guide.cy.js/User Guide -- is reachable from the main admin navigation -- before all hook (failed).png`
- `guide/attempt2-missing-languages-screenshots/user-guide.cy.js/guide-en-ltr.png`
- `guide/attempt2-missing-languages-screenshots/user-guide.cy.js/guide-en-ltr (attempt 2).png`
- `guide/attempt2-missing-languages-screenshots/user-guide.cy.js/guide-en-ltr (attempt 3).png`
- `guide/attempt2-missing-languages-screenshots/user-guide.cy.js/User Guide -- follows the WordPress admin language English LTR, then Persian RTL (failed).png`
- `guide/attempt2-missing-languages-screenshots/user-guide.cy.js/User Guide -- follows the WordPress admin language English LTR, then Persian RTL (failed) (attempt 2).png`
- `guide/attempt2-missing-languages-screenshots/user-guide.cy.js/User Guide -- follows the WordPress admin language English LTR, then Persian RTL (failed) (attempt 3).png`
- `stateful/stateful-e2e-run.log`
- `stateful/stateful-e2e-run-final.log`
- `e2e-screenshots/stateful-compatibility.cy.js/stateful-ltr-roles-dialog.png`
- `e2e-screenshots/stateful-compatibility.cy.js/stateful-rtl-guide.png`
- `regression/cypress-component-closure.log`
- `regression/phpunit-main-closure.log`
- `regression/phpunit-all-suites-default-invocation.log`
- `regression/roles-e2e-run.log`
- `regression/matrix-e2e-run.log`
- `regression/lifecycle-e2e-run.log`
- `regression/f22r2-modal-e2e-run.log`
- `regression/f22r2-modal-e2e-run-adapted.log`
- `regression/f22r2-modal-e2e-run-adapted2.log`

## 5. Protected / unchanged file verification

| File | Current SHA-256 | Status |
|---|---|---|
| `assets/src/components/layout/AppLayout.js` | `d7919f09026cd42f164d98b5810adafe6496be0bea68d3bd9e9914da5b0165bc` | Protected baseline match; unchanged |
| `assets/src/components/layout/wpAdminChrome.js` | `3b108d688e0c355b7981fdec56d361518797223e1f972ccc2f75f99f1de480ee` | Protected baseline match; unchanged |
| `cypress/e2e/modal-sidebar-layout-shift.cy.js` | `d31a67a013a0904e9b0511304d2e472f98fd978a88985be8b5f7319deda4ca95` | Protected baseline match; unchanged |
| `assets/src/pages/UserGuidePage.js` | `b26bcf89cb5a63a553742a35eb89a4b8843bbbf16e61496a746589454cdfd7b9` | Unchanged (F-05 implementation not modified) |
| `dist/app.js` | `25c00c83c9daa164fd1bdc9d3fd8fb6cb0a689bb98ca09eb9c508320f5bfade4` | Unchanged; matches documented deterministic build |
| `dist/app.css` | `f9dca27fbab0ef2d0b04e44bdcdf79a89b3d684b77746475037fb5d152bebaa1` | Unchanged; matches documented deterministic build |
| `dist/app.asset.php` | `6a2782552950e11f2f720f74c81e510e7223ce3d6889a8c4b363f5d909639925` | Unchanged; matches documented deterministic build |

Also unchanged: production source under `src/` and `assets/src/`; F-04/N-01 tests (`cypress/component/UserGuidePage.cy.js`, `cypress/component/AuditStateIsolation.cy.js`); `phpunit.xml`; `package.json`; `cypress.config.js`; tracked Cypress support files; all licensing source/tests/fixtures/files/package/publishing behavior/config/overrides/gates.

## 6. Temporary harness files created and removed

- `cypress.closure-isolated.config.js` (temp isolated config) — removed.
- `cypress/.closure-tmp/` (temp isolated support copies and host-remapped modal spec copy) — removed.
- `C:\Users\Synergy\AppData\Local\Temp\opencode\srm-closure-single\wp-content\mu-plugins\closure-scrollbar-spacer.php` (disposable isolated-only mu-plugin spacer) — removed.
- No temporary closure harness files remain in the repository.

## 7. Build, database, and environment changes

- **Build:** no `npm run build`; no build input changed; dist hashes unchanged above.
- **Main site/DB:** no changes to `projects.test`, `wordpress_projects`, main WordPress settings, or Multisite configuration.
- **Isolated environments created:** single-site clone `C:\Users\Synergy\AppData\Local\Temp\opencode\srm-closure-single` with DB `srm_closure_1115_single` (`http://127.0.0.1:18099`); genuine Multisite clone `C:\Users\Synergy\AppData\Local\Temp\opencode\srm-closure-multisite` with DB `srm_closure_1115_multi` (`http://127.0.0.1:18100`). Clone-only environment repairs: removed UTF-8 BOM from each clone's `router.php`; copied 432 language files from main `wp-content/languages` into both clones for genuine `fa_IR` RTL. Isolated PHP servers were stopped; disposable databases remain local to the isolated test environment.
- **Licensing artifact observation:** gitignored `RTL_License_255c7cbb4a805598.php` is absent from the current workspace. It was not created, restored, or modified; no licensing file, test, fixture, package, publishing config, override, or gate was touched. This absence produces the single current main-PHPUnit failure documented in `test-results.md`.

## 8. Final working-tree status

`git status --porcelain=v1` at completion is limited to:

- `M cypress/e2e/guide/user-guide.cy.js`
- `?? cypress/e2e/stateful/`
- `?? docs/audits/remediation-1.1.15/final-closure/`
