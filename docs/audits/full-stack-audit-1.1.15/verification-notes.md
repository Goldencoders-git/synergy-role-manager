# Verification Notes

## 1. Read-only compliance

- Pre-audit baseline snapshot saved outside the repository at `C:\Users\Synergy\AppData\Local\Temp\opencode\srm-audit-1.1.15-baseline\` (`git-status-before.txt`, `git-diff-before.txt`, `git-index-before.txt`, `hashes-before.txt`).
- All new files created by this audit are under `docs/audits/full-stack-audit-1.1.15/` only.
- Final comparison results are recorded in `changed-files.md` and `baseline-comparison.txt`.
- No source, build, config, translation, test, dependency, database, or WordPress setting was modified.

## 2. Protected baseline regression check

Prior F-22-R2 PASS report: `C:\Users\Synergy\AppData\Local\Temp\opencode\srm-f22-r2\f22-r2-remediation-report.md` (preserved untouched).

| Protected surface | Prior PASS SHA-256 | Current SHA-256 | Status |
|---|---|---|---|
| `assets/src/components/layout/AppLayout.js` | `d7919f09026cd42f164d98b5810adafe6496be0bea68d3bd9e9914da5b0165bc` | `d7919f09026cd42f164d98b5810adafe6496be0bea68d3bd9e9914da5b0165bc` | Match |
| `assets/src/components/layout/wpAdminChrome.js` | `3b108d688e0c355b7981fdec56d361518797223e1f972ccc2f75f99f1de480ee` | `3b108d688e0c355b7981fdec56d361518797223e1f972ccc2f75f99f1de480ee` | Match |
| `dist/app.js` | `7d19d58a785d2ec8e53e883b5e9d48ef109b44cd013faa0e708b93926513da58` | `7d19d58a785d2ec8e53e883b5e9d48ef109b44cd013faa0e708b93926513da58` | Match |
| `dist/app.asset.php` | `177753ab8947ad0847c7e294362a5597cc6844c32b062bbf640220513b835b1b` | `177753ab8947ad0847c7e294362a5597cc6844c32b062bbf640220513b835b1b` | Match |
| `cypress/e2e/modal-sidebar-layout-shift.cy.js` | `d31a67a013a0904e9b0511304d2e472f98fd978a88985be8b5f7319deda4ca95` | `d31a67a013a0904e9b0511304d2e472f98fd978a88985be8b5f7319deda4ca95` | Match |

- F-22-R2 protected decisions remain intact: `anchor={drawerSide}` on permanent Drawer and `syncDrawerInset()` + body/html MutationObserver in `wpAdminChrome.js`.
- F-04 and N-01 baselines were not reopened or altered; no regression observed in reviewed files.
- F-05 and Stateful Compatibility remain separate outstanding items and are not claimed resolved or regressed by this audit.

## 3. Licensing evidence cross-check

- Working-tree artifact `RTL_License_255c7cbb4a805598.php`: untracked, 111,115 bytes, ionCube-encrypted, SHA-1 `134014e533f02db93d96cf014695fc12ecc7ae28`.
- Entry-file pin at `synergy-role-manager.php:123`: `134014e533f02db93d96cf014695fc12ecc7ae28` (matches artifact).
- Entry file: `require_once` commented at line 91; `class_exists(..., false)` at line 111; unconditional active override at lines 142-143.
- Package `publishPackages/v1.1.15/synergy-role-manager/synergy-role-manager.php`: same override at lines 142-143; license file absent; `assets/src` absent; `tests` absent.
- `publish.ps1`: required/root files are `synergy-role-manager.php`, `readme.txt`, `uninstall.php`; exclusions include `assets/src`, `node_modules`, `vendor`, `tests`, `cypress`, `.git`, composer/package/webpack files. License artifact is not in either list.
- ionCube Loader v15.5.1 is present in PHP CLI; the artifact was never loaded/executed.

## 4. Test-suite evidence cross-check

- `tests/phpunit/LicenseEntryContractTest.php:67-91` asserts temporary manual activation is preserved; lines 120-141 assert `src/Licensing/LicenseGate.php` must not exist.
- `tests/phpunit/bootstrap.php:16-100` predefines license constants from fixture doubles and documents only active/inactive mapping despite fixtures `truthy`, `no-method`, `throws`, `production-name-active` (plus `active`, `inactive`).
- `phpunit.xml` references non-existent `LicenseGate.php`/`LicenseGateTest.php`; `tests/phpunit-unverified` directory appears twice in testsuite configuration.
- `tests/phpunit-unlicensed/LicenseInactiveEnforcementTest.php` covers `SettingsController::get_settings()` only, not `update_settings()`.

## 5. Verification gaps

See `findings-register.md` PR-01..PR-11 and `safe-test-results.md`. Key gaps: no live WordPress/PHP-version matrix, no dynamic content-enforcement requests, no DB migration/uninstall execution, no browser/Cypress/RTL visual run, obfuscated artifact uninspected, historical doc test counts unverified.

## 6. Rejected candidates

Documented in `findings-register.md` (matrix discard refresh, RuleFormDialog action_config shape, confirmed open redirect, ResponsiveTable whitespace, missing ionCube loader, historical RTL licensing docs).
