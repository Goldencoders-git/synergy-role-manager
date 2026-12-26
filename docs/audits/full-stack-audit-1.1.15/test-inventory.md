# Test Inventory (read-only static count; tests not executed by this audit)

## tests/phpunit — 60 test classes

| Test class | test* methods |
|---|---:|
| `AccessInspectorTest.php` | 20 |
| `AttributionCoverageContractTest.php` | 6 |
| `AttributionEvidenceTest.php` | 12 |
| `AttributionRestContractTest.php` | 18 |
| `AttributionSeedTest.php` | 6 |
| `AuditEntriesContractTest.php` | 11 |
| `AuditRestEndpointsContractTest.php` | 8 |
| `BacktraceAttributionTest.php` | 6 |
| `BaselineCaptureSemanticsTest.php` | 8 |
| `BaselineHelperCompatibilityTest.php` | 4 |
| `BaselineRecoveryTest.php` | 6 |
| `BaselineValueContractTest.php` | 4 |
| `CanonicalCoreTemplateTest.php` | 6 |
| `CleanupRetentionContractTest.php` | 6 |
| `ContentAccessEnforcementTest.php` | 17 |
| `ContentAccessEvaluatorTest.php` | 20 |
| `ContentAccessRuleContractTest.php` | 17 |
| `ContentVisibilityTest.php` | 26 |
| `DeleteRuleAuditTest.php` | 7 |
| `IdentityHashContractTest.php` | 11 |
| `InputValidationContractTest.php` | 13 |
| `IpHelperTest.php` | 19 |
| `LegacyBaselineOverrideContractTest.php` | 2 |
| `LicensedProAccessTest.php` | 7 |
| `LicenseEntryContractTest.php` | 8 |
| `LicenseUiStateTest.php` | 6 |
| `LifecycleReconciliationTest.php` | 16 |
| `LifecycleSchedulingTest.php` | 8 |
| `LifecycleSettingsTest.php` | 4 |
| `MatrixBulkUpdateContractTest.php` | 9 |
| `MatrixResponseContractTest.php` | 4 |
| `MetadataConsistencyTest.php` | 4 |
| `NoticeLayoutContractTest.php` | 8 |
| `OriginDisplayContractTest.php` | 9 |
| `OwnedRoleRegistryTest.php` | 13 |
| `OwnershipGateTest.php` | 8 |
| `PermissionMatrixContractTest.php` | 13 |
| `PermissionSimulatorTest.php` | 10 |
| `RestAuthorizationContractTest.php` | 5 |
| `RoleCountAggregationTest.php` | 5 |
| `RoleCreateAttributionContractTest.php` | 4 |
| `RoleCreateOwnershipContractTest.php` | 7 |
| `RoleDiscoveryContractTest.php` | 7 |
| `RoleLifecycleTest.php` | 28 |
| `RolesUpdateContractTest.php` | 12 |
| `RollbackIntegrityTest.php` | 29 |
| `RollbackOwnershipTest.php` | 11 |
| `RollbackProtectionTest.php` | 6 |
| `RollbackRestStatusContractTest.php` | 8 |
| `RuleEngineStorageFailureTest.php` | 7 |
| `RuleEngineTest.php` | 58 |
| `RuleRepositoryGetAllContractTest.php` | 3 |
| `RuleRepositoryTest.php` | 31 |
| `RulesControllerContractTest.php` | 14 |
| `SchemaColumnGuardTest.php` | 7 |
| `SchemaIndexLimitTest.php` | 17 |
| `SchemaRecoveryTest.php` | 21 |
| `SnapshotManagerTest.php` | 6 |
| `TranslationContractsTest.php` | 16 |
| `UninstallContractTest.php` | 8 |
| **Total** | **690** |

Support files in tests/phpunit (not test classes): ARMTestRole.php, ARMTestWPDB.php, bootstrap.php, WpShim.php, wp-admin/includes/upgrade.php.

## tests/phpunit-unlicensed — 2 test files

- `LicenseInactiveEnforcementTest.php` — 17 test methods
- `LicenseUiInactiveTest.php` — 4 test methods

## tests/phpunit-unverified — 2 test files

- `LicenseUiUnverifiedTest.php` — 3 test methods
- `LicenseUnverifiedTest.php` — 5 test methods

## License fixtures (tests/fixtures/licenses)

- `active.php`
- `inactive.php`
- `no-method.php`
- `production-name-active.php`
- `throws.php`
- `truthy.php`

## Cypress specs

Component specs: 21; E2E specs: 21.

Component: App.cy, AppLayout.cy, AttributionPage.cy, AuditStateIsolation.cy, ConditionEditor.cy, GroupEResponsive.cy, LicenseLockedStates.cy, LifecycleAndInspector.cy, MatrixLocale.cy, matrixModel.cy, ModalLayoutShift.cy, OverlayStacking.cy, PageHeader.cy, ResponsiveLayouts.cy, ResponsiveTable.cy, RuleFormDialog.cy, SettingsPage.cy, SourceChip.cy, StaleResultGuards.cy, StateViews.cy, UserGuidePage.cy

E2E: admin-shell.cy, attribution.cy, audit-rollback.cy, content-access.cy, content-visibility.cy, dashboard.cy, expiry.cy, inspector.cy, lifecycle.cy, matrix-grid.cy, media-library.cy, message-action.cy, modal-sidebar-layout-shift.cy, redirect-action.cy, responsive-tables.cy, roles-crud.cy, rule-builder.cy, rule-cards-responsive.cy, settings.cy, simulator.cy, user-guide.cy

Total PHP files under tests/: 80
