# Deferred Items — Synergy Role Manager v1.1.15 Remediation

Verification date: 2026-12-27 (UTC). This document lists findings intentionally not remediated in this cycle, plus known limitations recorded during verification. Deferred licensing items remain visible release blockers.

## 1. Deferred licensing findings (out of scope — not modified)

All three are marked **DEFERRED — LICENSING OUT OF SCOPE** in `findings-disposition.md`. No licensing source, tests, fixtures, build, packaging, or publishing paths were modified.

| ID | Severity | Subsystem | Current disposition | Why deferred | Present state (verified read-only) | Release impact |
|---|---|---|---|---|---|---|
| `SRM-1115-001` | **Critical** | Licensing / bootstrap / packaging | **DEFERRED — LICENSING OUT OF SCOPE** | Licensing activation/validation behavior and package contents are excluded from this remediation cycle and require a licensing/policy decision. | `synergy-role-manager.php` line 91 still `//require_once $rtlLicenseFilePath;`; loader checks `class_exists($rtlLicenseClassName, false)`; unconditional `$rtlLicenseActive = true; $rtlLicenseState = 'active';` still present; `RTL_License_255c7cbb4a805598.php` exists in workspace only and is absent from `publishPackages/v1.1.15/synergy-role-manager-1.1.15.zip` (58 entries; no license artifact). Entry SHA256 `C6D2E00B...FAD83B9C`; zip SHA256 `A2CB4164...B04F0`; manifest SHA256 `226AFACC...92BB8B` (unchanged from baseline). Evidence: `evidence/licensing-package-recheck.txt`. | **Release blocker.** License gate is disabled and artifact is not packaged; release readiness is NOT READY. |
| `SRM-1115-002` | **High** | Tests / licensing | **DEFERRED — LICENSING OUT OF SCOPE** | Test-suite licensing contracts mirror the excluded override behavior; updating them requires licensing decision/implementation. | `tests/phpunit/LicenseEntryContractTest.php` still asserts the temporary manual activation is preserved; `tests/phpunit/bootstrap.php` still predefines license constants; `tests/fixtures/licenses/*` edge scenarios not wired; `phpunit.xml` untouched (SHA256 `AFA701DB...6C06C8DA`). Evidence: `evidence/licensing-package-recheck.txt`; PHPUnit 774/4971 passes with these tests in place. | **Release blocker.** Tests institutionalize fail-open licensing behavior. |
| `SRM-1115-007` | Medium | Licensing / REST | **DEFERRED — LICENSING OUT OF SCOPE** | Backend license gating policy for settings writes is excluded from scope (frontend license-state presentation `026` is in scope and fixed). | `src/Rest/SettingsController.php::update_settings()` has no `LicenseManager::is_active()` gate; `tests/phpunit-unlicensed/LicenseInactiveEnforcementTest.php` still covers reads only; both files untouched. | Medium licensing/policy debt; does not reduce the Critical/High blockers above. |

### Recommended next steps for deferred licensing (for a separate policy/implementation cycle)
1. Decide the intended license-loading architecture (bundled vs external artifact, activation check placement, fail-closed behavior on missing/invalid license).
2. Update `synergy-role-manager.php` loader/override and `publish.ps1`/package contents accordingly (with baseline package hash refresh), and update licensing tests/contracts (`LicenseEntryContractTest`, bootstrap constants, unlicensed enforcement tests incl. settings writes).
3. Re-run full PHPUnit (main + unlicensed/unverified suites), build/package verification, and refresh protected/package evidence.

Until then, release readiness remains **NOT READY**.

## 2. Known limitations and decisions recorded during verification (in-scope, not defects requiring further changes)

These were verified and documented, not deferred remediation work:

1. **`RuleEngine` condition support limitation (`021` context):** `RuleEngine::evaluate_condition()` supports legacy `time`, `ip`, `ownership`, and `user_meta` condition types. `login_state` is accepted by `RuleRepository::validate_action()` validation but is not evaluated by `RuleEngine` (pre-existing behavior outside finding 021's metadata/order scope). The real-WordPress HTTP integration harness therefore uses an all-days `time` condition where rule evaluation paths are tested. The `RulesController` metadata fix exposes supported condition types consistently and deterministically; `login_state` remains accepted by validation per existing contract.
2. **Schemeless redirect hosts (`022`):** `RuleRepository::validate_action()` rejects protocol-relative `//evil.example/path` and unsafe schemes (e.g., `javascript:`), accepts local paths (`/local-path`) and `https://...` URLs. Schemeless input like `evil.example/x` is coerced to `http://evil.example/x` and accepted — not a requirement of finding 022; runtime redirects remain protected by `wp_safe_redirect()` as defense in depth.
3. **Settings API `"false"` contract (`012`/`007` context):** `SettingsController::update_settings()` intentionally accepts the string `"false"` for a boolean setting and persists boolean `false`; invalid values (e.g., `'maybe'`, out-of-range retention) return HTTP 400 `arm_invalid_settings` and leave stored settings unchanged. Verified in HTTP integration (`settings.string_false_persists_false`, `settings.invalid_boolean_rejected_unchanged`, etc.).
4. **Browser verification harness disclosures:**
   - Browser tests ran only against the isolated clone (`http://127.0.0.1:18099`), using temporary spec/config copies under `cypress/.remediation-tmp/` (deleted after capture) and an isolated-only mu-plugin spacer inside the disposable clone. No tracked protected specs/support/layout files were modified.
   - The first modal F-22-R2 attempt failed transiently because the temporary spec copy still referenced `projects\.test` and the isolated admin page had no real vertical scrollbar; harness-only fixes were applied and the rerun passed 2/2. Final log: `evidence/browser/modal-sidebar-layout-shift.log`.
   - The final admin-shell run passed 18/18 after Cypress auto-retries on three viewport/drawer assertions; retry attempts are recorded in `evidence/browser/admin-shell.log`, with transient failure screenshots retained in `evidence/browser/transient-retry-screenshots/` and explained in `evidence/browser/README.md`.
5. **Preliminary invalid migration log excluded:** An interrupted early run produced truncated `mig-fresh.json`; it was excluded from the evidence package and superseded by the complete `evidence/mig-fresh_activation.json` (all 7 delivered scenarios parse cleanly, 88/88 checks pass).
6. **Production build warnings:** Three webpack performance/size warnings only (large `app.js`/image asset); no build errors; exit 0 and deterministic hashes.
7. **Dirty working tree preserved intentionally:** No commits, pushes, resets, checkouts, stashes, or cleans were performed. Remediation changes and required docs/evidence remain in the working tree (`git status --porcelain=v1` captured in `evidence/git-status-final.txt`).

## 3. Final disposition summary

- **27 findings `FIXED AND VERIFIED`:** `SRM-1115-003`–`006`, `SRM-1115-008`–`030` (including all Low findings `021`–`027` and Informational `028`–`030`).
- **3 findings `DEFERRED — LICENSING OUT OF SCOPE`:** `SRM-1115-001`, `SRM-1115-002`, `SRM-1115-007`.
- No other disposition labels were used.
- Technical remediation: complete for accepted in-scope findings. Verification: complete within the declared isolated harness. Release readiness: **NOT READY** due to unresolved Critical `001` and High `002` (plus Medium `007`).
