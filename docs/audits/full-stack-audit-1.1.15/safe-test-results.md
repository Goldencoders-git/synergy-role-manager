# Safe Test Results and Limitations

This audit executed only non-mutating static checks. No dynamic test suite, database migration, uninstall, or live WordPress request was run.

## Executed checks

| # | Command / check | Scope | Result | Log |
|---|---|---|---|---|
| 1 | `php -l <file>` | 39 plain production PHP files (37 `src/` + `synergy-role-manager.php` + `uninstall.php`) | **PASS** — 39/39 no syntax errors; obfuscated `RTL_License_255c7cbb4a805598.php` excluded | `static-php-lint.txt` |
| 2 | `php -l <file>` | 80 test PHP files under `tests/` | **PASS** — 80/80 no syntax errors | `static-php-lint-tests.txt` |
| 3 | JSON parse (`ConvertFrom-Json`) | `assets/src/i18n/locales/en/translation.json`, `assets/src/i18n/locales/fa/translation.json`, `composer.json`, `package.json` | **PASS** — 4/4 valid JSON | `static-json-validation.txt` |
| 4 | `node --check <file>` | `webpack.config.js`, `cypress/webpack.cypress.config.js`, `cypress.config.js`, `cypress/run-e2e-with-proxy-bypass.js` | **PASS** — 4/4 parse cleanly | `static-js-config-check.txt` |
| 5 | Locale parity script (Node) | en/fa translation JSON flattened | **PASS** — 17 top-level / 514 flat keys each; 481 string + 33 array leaves; 0 only-en, 0 only-fa, 0 empty strings | `static-locale-parity.txt` |
| 6 | Package/artifact inspection (read-only) | `publishPackages/v1.1.15/`, `publish.ps1`, `RTL_License_255c7cbb4a805598.php` hash | Recorded — artifact SHA-1 matches entry pin; artifact absent from package; override present in packaged entry | `package-v1.1.15-evidence.txt` |
| 7 | Protected baseline hash comparison | `AppLayout.js`, `wpAdminChrome.js`, `dist/app.js`, `dist/app.asset.php`, modal layout-shift E2E spec | **PASS** — all 5 match prior F-22-R2 PASS report hashes | `verification-notes.md` |

## Intentionally skipped tests (and why)

| Test / suite | Reason skipped | Risk if run in audit |
|---|---|---|
| PHPUnit main suite (`tests/phpunit`, 60 classes / 690 test methods) | Read-only mission; suite may write caches/state; main `LicenseEntryContractTest` currently asserts the bypass (SRM-1115-002), so a pass would not validate production licensing. | Potential filesystem/DB shim side effects; false confidence. |
| PHPUnit unlicensed/unverified suites (4 files / 29 methods) | Same read-only constraint; gaps identified by inspection (e.g., `PUT /settings` not covered). | Side effects; incomplete coverage. |
| Cypress component specs (21) | Browser runs may write screenshots/videos/cache; audit is read-only. | Artifact/cache writes; not needed for static findings. |
| Cypress E2E specs (21) | Require live WordPress site and can mutate site/business data. | Business-data mutation; prohibited. |
| Live REST/archive/feed enforcement requests | Would require live site and potentially alter state/logs. | Environment mutation; prohibited. |
| DB migration / rollback / uninstall smoke tests | Destructive/mutating database operations. | Data loss/corruption; prohibited. |
| `npm run build` / `publish.ps1` packaging | Would overwrite `dist/` / create publish artifacts. | Modifies build/publish outputs; prohibited. |
| `git` clean/reset/checkout operations | Prohibited destructive Git actions; dirty tree must be preserved. | Loss of user work. |

## Notes on static-check limits

- `php -l` verifies syntax only; it does not validate runtime behavior, WordPress API contracts, SQL execution, or security semantics.
- `node --check` was limited to CommonJS config files; JSX/ESM frontend source is not parseable by `node --check` without the build toolchain and was not built (to avoid modifying `dist/`).
- Locale parity checks key presence/type/emptiness; it does not verify translation quality or array-element parity beyond top-level key parity.
- Package inspection confirms presence/absence and entry-file content; the zip was not extracted/modified.
- No claim is made that the historical test counts in `docs/CURRENT_STATE.md` were executed or are current.
