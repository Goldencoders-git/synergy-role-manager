# File Coverage Inventory (audit 1.1.15)

Generated read-only from the current working tree. Line counts are physical lines; SHA-256 is of the file bytes at audit time.

## Production PHP (39 plain files; obfuscated license artifact excluded from inspection/execution)

| File | Lines | SHA-256 (first 16) |
|---|---:|---|
| `src\Access\ContentAccessEvaluator.php` | 491 | `183B918AE6600B78` |
| `src\Access\ContentAccessService.php` | 1025 | `7C4D3DAA7EE29126` |
| `src\Access\PermissionSimulator.php` | 371 | `AB064B9FCD2D5675` |
| `src\Admin\AdminMenu.php` | 175 | `A328FB71FDC77059` |
| `src\Audit\AuditLogger.php` | 291 | `CAFED3851D802AE3` |
| `src\Audit\RollbackService.php` | 602 | `560A7ADE654DD00D` |
| `src\Core\Activator.php` | 98 | `D1D145B49C72AC84` |
| `src\Core\Cleanup.php` | 83 | `3154D0ED8310553D` |
| `src\Core\Database.php` | 1139 | `59943B1DDF9A4771` |
| `src\Core\Deactivator.php` | 42 | `E95F9DAD4380FF21` |
| `src\Core\Identity.php` | 134 | `A4C8E52039021FCE` |
| `src\Core\InputValidator.php` | 121 | `2296969BADF90DD1` |
| `src\Core\IpHelper.php` | 273 | `EAC78181FD42710B` |
| `src\Core\OwnedRoleRegistry.php` | 373 | `93F4B49E45D2B1E8` |
| `src\Core\Plugin.php` | 171 | `79FB48AE11BE3B2F` |
| `src\Core\ProtectedTargets.php` | 71 | `5AD1FD38DDFC6C19` |
| `src\Inspector\AccessInspector.php` | 786 | `FFE8F26A6D702A0D` |
| `src\Licensing\LicenseManager.php` | 69 | `DC98536DA76E814E` |
| `src\Lifecycle\RoleLifecycleRepository.php` | 267 | `03F1B489D4C582DB` |
| `src\Lifecycle\RoleLifecycleService.php` | 776 | `676176CE2380AA15` |
| `src\Rest\AttributionController.php` | 326 | `4D3E01767C1E9F5E` |
| `src\Rest\AuditController.php` | 190 | `166C65EF4EF9133B` |
| `src\Rest\CapabilitiesController.php` | 86 | `E10CD5431BCEC678` |
| `src\Rest\InspectorController.php` | 97 | `E27E96E726BB8E07` |
| `src\Rest\LifecycleController.php` | 338 | `22B202ECFC3B402A` |
| `src\Rest\MatrixController.php` | 307 | `80FE641CAF70946A` |
| `src\Rest\RestServer.php` | 33 | `BA0EE6C8B8C8760D` |
| `src\Rest\RolesController.php` | 547 | `AF2F62D7E13789D6` |
| `src\Rest\RulesController.php` | 456 | `6C7635C58237D0A4` |
| `src\Rest\SettingsController.php` | 132 | `AC79C3C40F99683D` |
| `src\Rest\SimulatorController.php` | 67 | `4E71D38AC4864B7F` |
| `src\Rules\RuleEngine.php` | 496 | `F62245BF7EB1B547` |
| `src\Rules\RuleRepository.php` | 757 | `F2A2D2BD53E60AB3` |
| `src\Tracking\AttributionResolver.php` | 1097 | `0B1ECA625ADEAD6A` |
| `src\Tracking\BacktraceTracker.php` | 287 | `80DE2EAB3A9C1769` |
| `src\Tracking\CoreBaselineReference.php` | 522 | `72C0C5669C2040C8` |
| `src\Tracking\SnapshotManager.php` | 239 | `CC37B1F5BA3F10F3` |
| `synergy-role-manager.php` | 148 | `C6D2E00B4983F887` |
| `uninstall.php` | 76 | `5675D7DA4C2BBD46` |

## Frontend source (assets/src, 46 files)

| File | Lines | SHA-256 (first 16) |
|---|---:|---|
| `assets\src\api\client.js` | 27 | `0B6141A098E2DCC0` |
| `assets\src\api\endpoints.js` | 89 | `D8F4CB78B5E5C1DD` |
| `assets\src\App.js` | 71 | `DD592799AB677BB4` |
| `assets\src\components\common\LicenseNotice.js` | 33 | `A197C97A534FDDFD` |
| `assets\src\components\common\PageHeader.js` | 25 | `185120260F04AAB7` |
| `assets\src\components\common\ResponsiveTable.js` | 79 | `34E4B5856EF1C827` |
| `assets\src\components\common\SourceChip.js` | 84 | `E59CF323F74A2FB0` |
| `assets\src\components\common\StateViews.js` | 77 | `A663F20A2C753659` |
| `assets\src\components\guide\GuideScreenshot.js` | 185 | `6BD24716C8B8621A` |
| `assets\src\components\layout\AppLayout.js` | 384 | `D7919F09026CD42F` |
| `assets\src\components\layout\wpAdminChrome.js` | 529 | `3B108D688E0C355B` |
| `assets\src\components\rules\ConditionEditor.js` | 346 | `413868E5DDBB4072` |
| `assets\src\components\rules\RuleFormDialog.js` | 576 | `113A65B543D60D4B` |
| `assets\src\contexts\LanguageContext.js` | 9 | `6A2B978CF762ABA7` |
| `assets\src\contexts\wpLocale.js` | 55 | `50E4936E8125AFD3` |
| `assets\src\i18n\index.js` | 28 | `8479C90FC7588AD8` |
| `assets\src\i18n\locales\en\translation.json` | 775 | `FC7BA4A3873FF352` |
| `assets\src\i18n\locales\fa\translation.json` | 775 | `169456958B91244D` |
| `assets\src\index.js` | 13 | `E32744EC15BB8E06` |
| `assets\src\licensing.js` | 36 | `D6E781974E842DA4` |
| `assets\src\pages\AttributionPage.js` | 694 | `1AD87673044B8590` |
| `assets\src\pages\AuditPage.js` | 255 | `C20A2FFCAA72C617` |
| `assets\src\pages\DashboardPage.js` | 483 | `05C84AFEBCB0D65A` |
| `assets\src\pages\InspectorPage.js` | 394 | `9B55BF824E225DE5` |
| `assets\src\pages\LifecyclePage.js` | 632 | `153D90DB362DA5F1` |
| `assets\src\pages\MatrixPage.js` | 337 | `6087E160A26FF1F1` |
| `assets\src\pages\RolesPage.js` | 247 | `9A49C63B18D85B86` |
| `assets\src\pages\RulesPage.js` | 421 | `F4F16430F976CCB9` |
| `assets\src\pages\SettingsPage.js` | 167 | `27154843339E8557` |
| `assets\src\pages\SimulatorPage.js` | 488 | `53F62BD9054BF992` |
| `assets\src\pages\UserGuidePage.js` | 532 | `01C748ED63CBAF54` |
| `assets\src\store\attributionModel.js` | 75 | `3FEA6D670AF2F45E` |
| `assets\src\store\auditModel.js` | 115 | `19BC0F5137F67F49` |
| `assets\src\store\capabilitiesModel.js` | 29 | `A7D46BD92C19C593` |
| `assets\src\store\index.js` | 21 | `9AF5833BC60A62FB` |
| `assets\src\store\lifecycleModel.js` | 91 | `215274DB94AA0414` |
| `assets\src\store\matrixModel.js` | 81 | `B6FBBDAD34E19D1F` |
| `assets\src\store\rolesModel.js` | 44 | `0D568B46BA2D2DA0` |
| `assets\src\store\rulesModel.js` | 66 | `0C80BFD3E0C611A5` |
| `assets\src\store\settingsModel.js` | 43 | `70E44E69FAC93FE5` |
| `assets\src\styles\global.scss` | 49 | `8635A7FE952593CD` |
| `assets\src\theme\theme.js` | 167 | `CBA6510D10C9D2D2` |
| `assets\src\utils\conditionValidation.js` | 132 | `EE359C37E9053B21` |
| `assets\src\utils\ruleSummary.js` | 105 | `CFCD041EF94FFCE4` |
| `assets\src\utils\stylisRtlPlugin.js` | 65 | `1109A70C52902976` |
| `assets\src\utils\stylisRtlPlugin.js.bak-rtl-20261028-004229` | 65 | `5EA9811525B7FA20` |

## Excluded from inspection/execution

- `RTL_License_255c7cbb4a805598.php` — untracked ionCube-encrypted artifact (111,115 bytes, SHA-1 `134014e533f02db93d96cf014695fc12ecc7ae28`). Never loaded or executed during audit; not packaged by `publish.ps1`.

## Other inspected configuration/docs (not production runtime)

- `publish.ps1` (380 lines)
- `webpack.config.js` (70 lines)
- `package.json` (113 lines)
- `composer.json` (29 lines)
- `phpunit.xml` (32 lines)
- `.gitignore` (21 lines)
