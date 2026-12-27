# Build and Package Verification — Synergy Role Manager v1.1.15 Remediation

Verification date: 2026-12-27 (UTC). Working tree `HEAD a773104` plus preserved uncommitted remediation changes, including rebuilt `dist/`.

## 1. Production build

| Item | Result |
|---|---|
| Command | `npm run build` → `webpack --mode production` |
| Exit code | **0** |
| Bundler | webpack 5.107.2 |
| Compile time | 74060 ms |
| Warnings | 3 — performance/size recommendations only (no errors): `app.js` 1.33 MiB exceeds 244 KiB asset-size guideline; `0cfcc94074553e293125.png` 416 KiB; entrypoint `app` (1.33 MiB) exceeds entrypoint-size guideline. Browserslist stale-data notice only. |
| Emitted entry assets | `dist/app.js` 1.33 MiB (minimized), `dist/app.css` 489 bytes, `dist/app.asset.php` 125 bytes; 12 auxiliary assets (10 PNGs + `app.js.LICENSE.txt` + `app.asset.php`/manifest accounting) |
| Non-fatal notice | `caniuse-lite` is 6 months old (suggested `npx update-browserslist-db@latest`) — unrelated to remediation, not run |

Log: `evidence/build-production.log`.

### Hashes and determinism (identical before and after final rebuild)

| File | Bytes | SHA256 |
|---|---:|---|
| `dist/app.js` | 1394594 | `25C00C83C9DAA164FD1BDC9D3FD8FB6CB0A689BB98CA09EB9C508320F5BFADE4` |
| `dist/app.css` | 489 | `F9DCA27FBAB0EF2D0B04E44BDCDF79A89B3D684B77746475037FB5D152BEBAA1` |
| `dist/app.asset.php` | 125 | `6A2782552950E11F2F720F74C81E510E7223CE3D6889A8C4B363F5D909639925` |

`dist/app.asset.php` content: `<?php return array('dependencies' => array('react', 'react-dom', 'react-jsx-runtime'), 'version' => 'e1ca7d79acb7d694a0ed');`

### CSS privacy verification (finding `027`)

- Removed the external jsDelivr Vazirmatn `@import` from `assets/src/styles/global.scss`; relies on local/system font stack.
- Rebuilt `dist/app.css` (489 bytes) contains no external URL/CDN import.
- Static regression: `tests/phpunit/AssetPrivacyTest.php` (`test_no_external_import_or_url_in_source_or_built_css`, `test_global_stylesheet_has_no_external_urls_at_all`) — in PHPUnit 774/4971.

## 2. Package verification (read-only recheck, no packaging/publishing run)

No packaging or publishing files were modified; no package was regenerated. Baseline evidence: `docs/audits/full-stack-audit-1.1.15/package-v1.1.15-evidence.txt`. Current recheck: `evidence/licensing-package-recheck.txt` (and earlier capture `evidence/package-recheck.txt`).

### Package hashes vs baseline

| File | Current SHA256 | Baseline SHA256 | Match |
|---|---|---|---|
| `publishPackages/v1.1.15/manifest.json` | `226AFACC2CA75E7489628F886B2E9C0B3FE1224168DBCE718BD188AC1992BB8B` | `226AFACC2CA75E7489628F886B2E9C0B3FE1224168DBCE718BD188AC1992BB8B` | YES |
| `publishPackages/v1.1.15/synergy-role-manager-1.1.15.zip` | `A2CB4164217D7EC6F2185E72969E3838D3587E0B89DA5B4C52582693400B04F0` | `A2CB4164217D7EC6F2185E72969E3838D3587E0B89DA5B4C52582693400B04F0` | YES |

- Zip size 1,834,352 bytes; manifest content unchanged (`version 1.1.15`, `created_utc 2026-12-10T23:30:00Z`, archive `synergy-role-manager-1.1.15.zip`).
- Archive inspection (read-only `System.IO.Compression.ZipFile`): 58 entries; contains no `RTL_License_255c7cbb4a805598.php`/no license artifact, no `assets/src/`, no `tests/`, no `phpunit` files.
- Packaged entry `synergy-role-manager/synergy-role-manager.php`: 7,530 bytes, 180 lines, SHA256 `C6D2E00B4983F887C7C9D9EDACCBB3ECCB363AA9479E2708C3B79551FAD83B9C`; line 91 remains `//require_once $rtlLicenseFilePath;`; `class_exists($rtlLicenseClassName)` diagnostic and `$rtlLicenseState` diagnostics present; unconditional active override `$rtlLicenseActive = true; $rtlLicenseState = 'active';` still present (deferred findings `001`/`002`).
- Workspace entry `synergy-role-manager.php` has identical SHA256 `C6D2E00B...FAD83B9C` and identical lines 86–92; git status clean for entry.

### Untouched publishing/licensing files

| File | SHA256 | Git status |
|---|---|---|
| `publish.ps1` | `3AA3B396DFFB98B6AD43A0B84E19104AEDB433BD6D1A1AC94BC4BE53586E24EA` | clean |
| `TestReleasePackage.ps1` | `DBBBEC366DB792C08BCB0B112285E2C19D8C332597667117EB49F5E012526676` | clean |
| `synergy-role-manager.php` | `C6D2E00B4983F887C7C9D9EDACCBB3ECCB363AA9479E2708C3B79551FAD83B9C` | clean |
| `RTL_License_255c7cbb4a805598.php` | `8DBE7CA6F2AD1B06BF9C9133217ECB7D3DE8DB535628598E3836044370CE5F6F` (SHA1 `134014E533F02DB93D96CF014695FC12ECC7AE28`) | clean / not packaged |
| `phpunit.xml` | `AFA701DBF3821390FD8B6E245E9424DC898023DCF0520CA957CD384C6C06C8DA` | clean |
| `publishPackages/v1.1.15/*` | unchanged baseline hashes above | clean |

`git status --short -- publish.ps1 TestReleasePackage.ps1 publishPackages RTL_License_255c7cbb4a805598.php synergy-role-manager.php phpunit.xml` returned empty.

### Protected baseline files

| File | SHA256 | Status |
|---|---|---|
| `assets/src/components/layout/AppLayout.js` | `D7919F09026CD42F164D98B5810ADAFE6496BE0BEA68D3BD9E9914DA5B0165BC` | unchanged |
| `assets/src/components/layout/wpAdminChrome.js` | `3B108D688E0C355B7981FDEC56D361518797223E1F972CCC2F75F99F1DE480EE` | unchanged |
| `cypress/e2e/modal-sidebar-layout-shift.cy.js` | `D31A67A013A0904E9B0511304D2E472F98FD978A88985BE8B5F7319DEDA4CA95` | unchanged |

## 3. Build/package findings notes

- In-scope findings affecting the build/package were resolved: the rebuilt `dist/app.css` removes the external CDN font import (`027`), and the rebuilt JS/CSS/asset manifest reflect the frontend remediation (`012`, `014–019`, `025–030`). The production `dist/` bundle is deterministically reproducible from source (identical hashes across repeated production builds).
- Licensing-related package defects are **not** remediated: read-only recheck confirms the shipped v1.1.15 package is unchanged and still carries the disabled license gate and missing license artifact (deferred `001`, `002`, `007`). No packaging or publishing command was run.

## 4. Release readiness statement

**NOT READY.** Although all 27 accepted in-scope findings are fixed and verified and the production build is clean/deterministic, the shipped package remains unchanged with unresolved licensing defects: Critical `SRM-1115-001` (disabled license gate / missing license artifact) and High `SRM-1115-002` (tests codify bypass), plus Medium `SRM-1115-007` (settings write endpoint ungated). These require a licensing/policy decision and remain release blockers (see `deferred-items.md`).
