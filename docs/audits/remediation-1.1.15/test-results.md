# Test Results — Synergy Role Manager v1.1.15 Remediation

Verification date: 2026-12-27 (UTC). Environment: PHP 8.2.27, Node v26.13.1, npm 12.2.2, Cypress 15.17.0 (Electron 138), MySQL via WAMP, WordPress real clone at `http://127.0.0.1:18099` (disposable database `srm_remediation_1115`). Snapshot in `evidence/environment-remediation.txt`.

All summary logs/JSON cited below are stored under `docs/audits/remediation-1.1.15/evidence/`.

## 1. Summary table

| Verification | Result | Runtime | Evidence |
|---|---|---|---|
| Main PHPUnit suite | **OK — 774 tests, 4971 assertions, 0 failures/errors** | 1.93s | `evidence/phpunit-main-final.log` |
| PHP syntax lint (`php -l`) | **124 PHP files linted, 0 failures** | — | `evidence/php-lint-final.log` |
| Real WordPress HTTP integration | **193/193 checks passed, 0 failed** | — | `evidence/http-results.json`, `evidence/http-run-final1.log`, `evidence/http-integration.log`, `evidence/http-requests.log` |
| Isolated MySQL migration matrix | **7/7 scenarios passed, 88/88 checks passed, 0 failed** | — | `evidence/mig-*.json` (7 files) |
| Real WordPress uninstall cleanup (disposable DB) | **PASS — 25/25 checks passed** | — | `evidence/uninstall-verification.json`, `evidence/uninstall-verification.log` |
| Cypress component suite | **193/193 tests passing across 25 specs** | 02:05 | `evidence/cypress-component.log` |
| Cypress real-browser F-22-R2 modal layout spec | **2/2 passing** (Persian RTL + in-memory English LTR) | 31s | `evidence/browser/modal-sidebar-layout-shift.log` |
| Cypress real-browser admin-shell RTL/LTR spec | **18/18 passing** (with Cypress retries; see §7) | 9m52s | `evidence/browser/admin-shell.log`, `evidence/browser/README.md` |
| Production build (`npm run build`) | **exit 0**, webpack 5.107.2 compiled with 3 size-only warnings; hashes identical before/after rerun | 74s | `evidence/build-production.log` |
| Package / licensing / protected read-only recheck | Package matches baseline (hashes unchanged); deferred licensing defects still present | — | `evidence/licensing-package-recheck.txt` |

## 2. PHPUnit (main suite)

- Command: project PHPUnit config (`phpunit.xml`, untouched) executed with PHP 8.2.27, Xdebug disabled for speed.
- Result: `OK (774 tests, 4971 assertions)` in 1.927s, memory 24.00 MB.
- Includes regression tests for findings `003–006`, `008–030`, and the untouched licensing contract tests for deferred findings `002`/`007` context.
- Full output in `evidence/phpunit-main-final.log`.

## 3. PHP lint

- All 124 plugin PHP files (production and tests) linted with `php -l`; result `Linted 124 PHP files; failures=0`.
- Log in `evidence/php-lint-final.log`.

## 4. Real WordPress HTTP integration harness

- Executed against the isolated WordPress clone at `http://127.0.0.1:18099`, database `srm_remediation_1115` (never the main site/database).
- Harness scripts are preserved under `evidence/harness/` (`http-integration.php`, etc.). Authenticated sessions used temporarily created users (`admin` clone + subscriber/editor/manager).
- `evidence/http-results.json`: `summary = { total: 193, passed: 193, failed: 0 }`, generated `2026-12-27T00:57:34+00:00`; individual check names/results are in `results`.
- Phase coverage (from `evidence/http-integration.log`):
  - Phase 0: isolated WordPress bootstrap and authentication
  - Phase 1: rule metadata/validation/CRUD/ordering/settings/capabilities/attribution/audit (rules, attribution, capabilities, audit, settings groups)
  - Phase 2: content access enforcement (frontend, REST, listings, comments, feeds, media, inspector) — 92 `content.*` checks plus 3 `inspector.*`
  - Phase 3: role lifecycle actor/protected guards, CAS renew/cancel, sweep, settings, pagination — 28 `lifecycle.*` checks
- Group counts in `http-results.json`: `rules` 51, `content` 92, `lifecycle` 28, `settings` 7, `auth` 4, `attribution` 3, `inspector` 3, `bootstrap` 2, `capabilities` 2, `audit` 1 (total 193).
- `evidence/http-requests.log` records the HTTP requests issued to the isolated site.

## 5. Isolated MySQL migration matrix

Disposable database `srm_mig_1115` (separate from main `wordpress_projects` and from `srm_remediation_1115`). Harness source: `evidence/harness/migration-scenarios.php`.

| Evidence file | Scenario | Checks | Failed |
|---|---|---:|---:|
| `mig-fresh_activation.json` | `fresh_activation` | 12 | 0 |
| `mig-upgrade_missing_columns.json` | `upgrade_missing_columns` | 13 | 0 |
| `mig-current_version_missing_tables.json` | `current_version_missing_tables` | 5 | 0 |
| `mig-interrupted_partial.json` | `interrupted_partial` | 11 | 0 |
| `mig-populated_legacy_batch.json` | `populated_legacy_batch` | 21 | 0 |
| `mig-duplicate_stop_recovery.json` | `duplicate_stop_recovery` | 13 | 0 |
| `mig-audit_widen_failure_recovery.json` | `audit_widen_failure_recovery` | 13 | 0 |
| **Total** | **7 scenarios** | **88** | **0** |

All scenarios ended with `passed: true` and empty `failed_checks`. Schema target version: `1.1.6`. See `migration-verification.md` for per-scenario detail.

**Excluded preliminary log:** an earlier preliminary `mig-fresh.json` (in the temporary harness directory) was truncated/invalid JSON due to an interrupted early invocation. It was superseded by the complete `mig-fresh_activation.json` and was not copied into the delivered evidence package.

## 6. Real uninstall cleanup verification

- Disposable database `srm_uninstall_1115`, real WordPress bootstrap via `uninstall.php` of the working-tree plugin.
- `evidence/uninstall-verification.json`: `verdict: PASS`, `total_checks: 25`, `passed_checks: 25`, `failed_checks: []`.
- Confirmed: all 8 plugin tables dropped (`wp_arm_audit_log`, `wp_arm_backtrace_log`, `wp_arm_core_baseline`, `wp_arm_role_lifecycle_events`, `wp_arm_role_lifecycles`, `wp_arm_rules`, `wp_arm_snapshots`, `wp_arm_source_attribution`); all 6 plugin options removed (`arm_db_version`, `arm_settings`, `arm_baseline_captured`, `arm_schema_error`, `arm_lifecycle_expiration_behavior`, `arm_lifecycle_expiring_days`); preserved unchanged: `arm_owned_roles` ledger, unrelated option `srm_unrelated_marker`, `wp_user_roles`, `siteurl`, core tables (`users`, `usermeta`, `posts`, `options`, `term_taxonomy`), owned-role content marker, unrelated role marker.
- Harness preserved at `evidence/harness/uninstall-verification.php`; log `evidence/uninstall-verification.log`.

## 7. Cypress component suite

- Command: component suite run in the working-tree plugin project (Chrome/Electron 138 headless via Cypress 15.17.0).
- Result: **193 passing / 0 failing across 25 specs**, duration 02:05 (`All specs passed! 02:05 193 193`).
- Log: `evidence/cypress-component.log` (contains all 25 spec summaries).
- Specs include new/updated coverage: `DashboardPartialFailures.cy.js` (4 tests), `UserGuidePage.cy.js` (SRM-1115-029 duplicate-text key test), `ConditionEditor.cy.js` (014), `RulesPage.cy.js` (015, 026), `matrixModel.cy.js` (016), `SettingsPage.cy.js` (012), `AuditPageHardening.cy.js` (017, 026), `LifecycleHardening.cy.js` (018), `LicenseLockedStates.cy.js` (026), `RuleFormDialog.cy.js` (025).

## 8. Real-browser Cypress verification (isolated clone only)

All browser runs targeted `http://127.0.0.1:18099` via temporary isolated config/spec copies under `cypress/.remediation-tmp/` (deleted after evidence capture) and an isolated-only mu-plugin spacer inside the disposable clone. Tracked protected specs/support were not edited; protected baseline hashes re-verified afterward (`evidence/licensing-package-recheck.txt`).

| Spec | Result | Duration | Notes |
|---|---|---:|---|
| F-22-R2 `modal-sidebar-layout-shift` | **2/2 passing** | 31s | First attempt transiently failed due to temporary harness copy still referencing `projects\.test` and isolated page lacking a vertical scrollbar; harness-only fixes applied, rerun passed. Final log: `evidence/browser/modal-sidebar-layout-shift.log`. |
| Admin shell RTL/LTR | **18/18 passing** | 9m52s | Final log `evidence/browser/admin-shell.log` records Cypress auto-retry attempts on three assertions (viewport 390x844 x2 attempts, 360x800, mobile drawer). Retry screenshots retained in `evidence/browser/transient-retry-screenshots/`; all passed on retry and summary is `All specs passed!`. |

See `evidence/browser/README.md` for the full disclosure of harness-only adaptations and transient retries.

## 9. Production build and deterministic assets

- `npm run build` (`webpack --mode production`) exit code 0; webpack 5.107.2 completed in 74060 ms with 3 warnings, all bundle-size/performance recommendations (no errors): `assets by status` app.js 1.33 MiB / app.css 489 bytes / app.asset.php 125 bytes; `[big]` size warnings on `app.js`, `0cfcc94074553e293125.png`, and entrypoint `app`.
- Determinism: hashes of `dist/app.js`, `dist/app.css`, `dist/app.asset.php` identical before and after the final rebuild:
  - `dist/app.js` SHA256 `25C00C83C9DAA164FD1BDC9D3FD8FB6CB0A689BB98CA09EB9C508320F5BFADE4`
  - `dist/app.css` SHA256 `F9DCA27FBAB0EF2D0B04E44BDCDF79A89B3D684B77746475037FB5D152BEBAA1`
  - `dist/app.asset.php` SHA256 `6A2782552950E11F2F720F74C81E510E7223CE3D6889A8C4B363F5D909639925`
- `dist/app.asset.php` content: `expanded` dependencies `react`, `react-dom`, `react-jsx-runtime`; version `e1ca7d79acb7d694a0ed`.
- CSS privacy: built `dist/app.css` is 489 bytes and contains no external CDN/font import (finding 027).
- Log: `evidence/build-production.log`. See `build-and-package-verification.md`.

## 10. Package and licensing read-only recheck

- Read-only inspection (no packaging/publishing/licensing files modified): package `publishPackages/v1.1.15/manifest.json` SHA256 `226AFACC2CA75E7489628F886B2E9C0B3FE1224168DBCE718BD188AC1992BB8B` and `synergy-role-manager-1.1.15.zip` SHA256 `A2CB4164217D7EC6F2185E72969E3838D3587E0B89DA5B4C52582693400B04F0` match baseline hashes in `docs/audits/full-stack-audit-1.1.15/package-v1.1.15-evidence.txt`.
- Zip: 58 entries; no license artifact (`255c7cbb4a805598`), no `assets/src`, no `tests`, no `phpunit`. Entry file `synergy-role-manager/synergy-role-manager.php` SHA256 `C6D2E00B4983F887C7C9D9EDACCBB3ECCB363AA9479E2708C3B79551FAD83B9C`; line 91 remains `//require_once $rtlLicenseFilePath;`; unconditional active override still present (deferred findings 001/002).
- Protected baselines: `AppLayout.js` `D7919F...B0165BC`, `wpAdminChrome.js` `3B108D...1DE480EE`, `cypress/e2e/modal-sidebar-layout-shift.cy.js` `D31A67...EDA4CA95` — all unchanged.
- Evidence: `evidence/licensing-package-recheck.txt`, `evidence/package-recheck.txt`.

## 11. Scope notes and limitations

- Main site `projects.test` and MySQL database `wordpress_projects` were never mutated; mutable testing used the isolated clone `srm-wp-remediation-1115` and disposable databases `srm_remediation_1115`, `srm_mig_1115`, `srm_uninstall_1115`.
- `RuleEngine::evaluate_condition()` supports `time`, `ip`, `ownership`, `user_meta`; `login_state` is accepted by validation but not evaluated by `RuleEngine` (pre-existing limitation, not a 021 defect). The HTTP integration harness uses an all-days `time` condition where rule evaluation is needed.
- `RuleRepository::validate_action()` accepts schemeless host strings (coerced to `http://...`) while rejecting protocol-relative `//...` and unsafe schemes — documented in `remediation-report.md`; `wp_safe_redirect()` remains defense in depth.
- `SettingsController::update_settings()` intentionally persists string `"false"` as boolean `false`; invalid values such as `'maybe'` return `400 arm_invalid_settings`.
- Licensing findings `SRM-1115-001`, `002`, `007` are out of scope/deferred and remain unresolved release blockers.
- Browser verification used isolated temporary harness copies (deleted) and isolated-only mu-plugin spacer; retry attempts remain logged in evidence.
- The invalid/truncated preliminary `mig-fresh.json` was excluded; the complete `mig-fresh_activation.json` is the canonical evidence.
