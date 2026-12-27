# Changed Files — Remediation 1.1.15

Repository state: `HEAD a773104` ("Import Synergy Role Manager v1.1.15") with preserved uncommitted remediation changes. No commits, pushes, resets, checkouts, stashes, or clean operations were performed. The working tree was intentionally left dirty; generated `dist/` and the required remediation docs are included in the workspace changes.

## 1. Uncommitted working-tree changes (current `git status`)

### Modified (15 files)
| File | Purpose / related finding |
|---|---|
| `assets/src/pages/DashboardPage.js` | 030 — per-source dashboard error/retry and dynamic source count |
| `assets/src/pages/UserGuidePage.js` | 029 — content-independent control/step keys |
| `assets/src/styles/global.scss` | 027 — remove external jsDelivr font import |
| `cypress/component/UserGuidePage.cy.js` | 029 — duplicate-text key regression test |
| `dist/app.asset.php` | 012/014–018/025/026/029/030/027 production rebuild |
| `dist/app.css` | 027 production rebuild (external import removed) |
| `dist/app.js` | frontend remediation production rebuild |
| `src/Access/ContentAccessService.php` | 006 — taxonomy post_types target and oEmbed `resolve_url_post_id()` guard |
| `src/Lifecycle/RoleLifecycleRepository.php` | 010 — CAS `update_where()` aligned value/where formats via `value_format()` |
| `src/Rules/RuleEngine.php` | 008 — non-recursive administrator exemption |
| `tests/phpunit/ARMTestWPDB.php` | 010 — journal `format`/`where_format` for CAS assertions |
| `tests/phpunit/ContentVisibilityTest.php` | 006 — oEmbed resolution and taxonomy listing regression tests |
| `tests/phpunit/LifecycleHardeningTest.php` | 010 — aligned CAS formats regression test |
| `tests/phpunit/RuleEngineTest.php` | 008 — recursive `map_meta_cap` exemption regression test |
| `tests/phpunit/bootstrap.php` | 006/008 — URL-resolution probe and super-admin recursion test shims |

### Deleted (1 file)
| File | Purpose / related finding |
|---|---|
| `assets/src/utils/stylisRtlPlugin.js.bak-rtl-20261028-004229` | 028 — stale dated RTL backup removed |

### Untracked (3 files, all intentional deliverables)
| File | Purpose / related finding |
|---|---|
| `cypress/component/DashboardPartialFailures.cy.js` | 030 — new per-card partial-failure/retry component tests (4 tests) |
| `tests/phpunit/AssetPrivacyTest.php` | 027 — new source/built CSS external-URL regression test (2 tests) |
| `tests/phpunit/RepositoryHygieneTest.php` | 028 — new `assets/src` backup-file regression test (2 tests) |

### New remediation evidence directory
| Path | Purpose |
|---|---|
| `docs/audits/remediation-1.1.15/` | Required reports and supporting evidence package (this directory). Not part of the plugin release package; `publish.ps1` excludes `docs`. |

## 2. Additional remediation implementation and test files in the current tree

These files contain the remediation implementation/coverage for the remaining in-scope findings (present in `HEAD a773104` and verified by the current test/evidence runs).

### Production PHP
| File | Related finding(s) |
|---|---|
| `src/Core/Database.php` | 003 |
| `src/Access/ContentAccessEvaluator.php` | 004, 005, 008 |
| `src/Access/ContentAccessService.php` | 006 (also listed as uncommitted above) |
| `src/Core/ProtectedTargets.php` | 008 |
| `src/Rules/RuleRepository.php` | 008, 021, 022 |
| `src/Rules/RuleEngine.php` | 008 (also listed as uncommitted above) |
| `src/Lifecycle/RoleLifecycleService.php` | 009, 010, 018 |
| `src/Lifecycle/RoleLifecycleRepository.php` | 010 (also listed as uncommitted above) |
| `src/Rest/LifecycleController.php` | 009, 010, 011, 018 |
| `src/Rest/MatrixController.php` | 013 |
| `src/Rest/RolesController.php` | 013 |
| `src/Audit/RollbackService.php` | 013, 020 |
| `src/Inspector/AccessInspector.php` | 019 |
| `src/Tracking/BacktraceTracker.php` | 020 |
| `src/Tracking/SnapshotManager.php` | 020 |
| `src/Tracking/AttributionResolver.php` | 020 |
| `src/Core/OwnedRoleRegistry.php` | 020 |
| `src/Core/Activator.php` | 020, 024 |
| `src/Rest/CapabilitiesController.php` | 021 |
| `src/Rest/RulesController.php` | 021 |
| `src/Core/Uninstaller.php` | 023 (centralized cleanup; also listed in evidence/harness? no — production file) |
| `uninstall.php` | 023 (delegates to centralized cleaner) |

### Frontend source
| File | Related finding(s) |
|---|---|
| `assets/src/components/rules/ConditionEditor.js` | 014 |
| `assets/src/components/rules/RuleFormDialog.js` | 025 |
| `assets/src/pages/AttributionPage.js` | 026 |
| `assets/src/pages/AuditPage.js` | 017, 026 |
| `assets/src/pages/LifecyclePage.js` | 018 |
| `assets/src/pages/MatrixPage.js` | 016 |
| `assets/src/pages/RulesPage.js` | 015, 026 |
| `assets/src/pages/SettingsPage.js` | 012 |
| `assets/src/pages/UserGuidePage.js` | 029 (also listed as uncommitted above) |
| `assets/src/pages/DashboardPage.js` | 030 (also listed as uncommitted above) |
| `assets/src/store/lifecycleModel.js` | 018 |
| `assets/src/store/matrixModel.js` | 016 |
| `assets/src/store/settingsModel.js` | 012 |
| `assets/src/styles/global.scss` | 027 (also listed as uncommitted above) |

### Built assets
| File | Related finding(s) |
|---|---|
| `dist/app.js` | Rebuilt production bundle (frontend fixes incl. 029/030 etc.) |
| `dist/app.css` | Rebuilt CSS — external font import removed (027) |
| `dist/app.asset.php` | Rebuilt dependency/version manifest, version `e1ca7d79acb7d694a0ed` |

Production build hashes after rebuild:
- `dist/app.js` — 1,394,594 bytes, SHA256 `25C00C83C9DAA164FD1BDC9D3FD8FB6CB0A689BB98CA09EB9C508320F5BFADE4`
- `dist/app.css` — 489 bytes, SHA256 `F9DCA27FBAB0EF2D0B04E44BDCDF79A89B3D684B77746475037FB5D152BEBAA1`
- `dist/app.asset.php` — 125 bytes, SHA256 `6A2782552950E11F2F720F74C81E510E7223CE3D6889A8C4B363F5D909639925`

### PHPUnit regression/support tests
| File | Related finding(s) |
|---|---|
| `tests/phpunit/SchemaRecoveryTest.php` | 003, 024 |
| `tests/phpunit/ContentAccessEvaluatorTest.php` | 004, 005, 008 |
| `tests/phpunit/ContentAccessEnforcementTest.php` | Content-access enforcement coverage (004/005/006/008 supporting) |
| `tests/phpunit/ContentVisibilityTest.php` | 006 (also listed as uncommitted above) |
| `tests/phpunit/ContentAccessRuleContractTest.php` | 022 |
| `tests/phpunit/RuleEngineTest.php` | 008 (also listed as uncommitted above) |
| `tests/phpunit/RuleRepositoryTest.php` | 008 |
| `tests/phpunit/AccessInspectorTest.php` | 019 |
| `tests/phpunit/LifecycleHardeningTest.php` | 009, 010, 018 (also listed as uncommitted above) |
| `tests/phpunit/LifecycleSettingsTest.php` | 011 |
| `tests/phpunit/RoleLifecycleTest.php` | 009/010 regression coverage |
| `tests/phpunit/MatrixBulkUpdateContractTest.php` | 013 |
| `tests/phpunit/MutationVerificationTest.php` | 013 |
| `tests/phpunit/RollbackIntegrityTest.php` | 013/020 supporting |
| `tests/phpunit/AttributionEvidenceTest.php` | 020 |
| `tests/phpunit/AttributionSeedTest.php` | 024 (and activation/reconciliation) |
| `tests/phpunit/BacktraceAttributionTest.php` | 020 |
| `tests/phpunit/OwnedRoleRegistryTest.php` | 020 |
| `tests/phpunit/SnapshotManagerTest.php` | 020 |
| `tests/phpunit/UninstallContractTest.php` | 023 |
| `tests/phpunit/RuleRepositoryGetAllContractTest.php` | 021 |
| `tests/phpunit/LicensedProAccessTest.php` | 021 |
| `tests/phpunit/RoleDiscoveryContractTest.php` | 021 |
| `tests/phpunit/AssetPrivacyTest.php` | 027 (new untracked) |
| `tests/phpunit/RepositoryHygieneTest.php` | 028 (new untracked) |
| `tests/phpunit/ARMTestWPDB.php` | 003/010/013/020 test harness support (also modified uncommitted) |
| `tests/phpunit/ARMTestRole.php` | 009/010/013 test harness support |
| `tests/phpunit/bootstrap.php` | test harness shims (also modified uncommitted) |
| `tests/support/WordPressTestWpUser.php` | 010 test user double support |

### Cypress component specs
| File | Related finding(s) |
|---|---|
| `cypress/component/ConditionEditor.cy.js` | 014 |
| `cypress/component/RulesPage.cy.js` | 015, 026 |
| `cypress/component/matrixModel.cy.js` | 016 |
| `cypress/component/SettingsPage.cy.js` | 012 |
| `cypress/component/AuditPageHardening.cy.js` | 017, 026 |
| `cypress/component/LifecycleHardening.cy.js` | 018 |
| `cypress/component/LicenseLockedStates.cy.js` | 026 (and license UI contracts) |
| `cypress/component/RuleFormDialog.cy.js` | 025 |
| `cypress/component/UserGuidePage.cy.js` | 029 (also modified uncommitted) |
| `cypress/component/DashboardPartialFailures.cy.js` | 030 (new untracked) |

## 3. Explicitly untouched / protected paths

No changes were made to any licensing, publishing, packaging, or protected-baseline path:

| Path | Verification |
|---|---|
| `synergy-role-manager.php` | SHA256 `C6D2E00B4983F887C7C9D9EDACCBB3ECCB363AA9479E2708C3B79551FAD83B9C`; git status clean |
| `RTL_License_255c7cbb4a805598.php` | SHA1 `134014E533F02DB93D96CF014695FC12ECC7AE28`; git status clean; not packaged |
| `publish.ps1` | SHA256 `3AA3B396DFFB98B6AD43A0B84E19104AEDB433BD6D1A1AC94BC4BE53586E24EA`; git status clean |
| `TestReleasePackage.ps1` | SHA256 `DBBBEC366DB792C08BCB0B112285E2C19D8C332597667117EB49F5E012526676`; git status clean |
| `publishPackages/v1.1.15/manifest.json` | SHA256 `226AFACC2CA75E7489628F886B2E9C0B3FE1224168DBCE718BD188AC1992BB8B` (baseline match) |
| `publishPackages/v1.1.15/synergy-role-manager-1.1.15.zip` | SHA256 `A2CB4164217D7EC6F2185E72969E3838D3587E0B89DA5B4C52582693400B04F0` (baseline match) |
| `phpunit.xml` | SHA256 `AFA701DBF3821390FD8B6E245E9424DC898023DCF0520CA957CD384C6C06C8DA`; git status clean |
| `src/Rest/SettingsController.php` | Licensing write-gate finding 007 excluded; untouched |
| `tests/phpunit/LicenseEntryContractTest.php` | Licensing test finding 002 excluded; untouched |
| `tests/phpunit-unlicensed/LicenseInactiveEnforcementTest.php` | Licensing test finding 007 excluded; untouched |
| `assets/src/components/layout/AppLayout.js` | Protected baseline SHA256 `D7919F09026CD42F164D98B5810ADAFE6496BE0BEA68D3BD9E9914DA5B0165BC` |
| `assets/src/components/layout/wpAdminChrome.js` | Protected baseline SHA256 `3B108D688E0C355B7981FDEC56D361518797223E1F972CCC2F75F99F1DE480EE` |
| `cypress/e2e/modal-sidebar-layout-shift.cy.js` | Protected baseline SHA256 `D31A67A013A0904E9B0511304D2E472F98FD978A88985BE8B5F7319DEDA4CA95` |
