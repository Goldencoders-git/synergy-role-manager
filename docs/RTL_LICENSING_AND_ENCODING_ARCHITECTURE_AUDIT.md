# Synergy Role Manager Pro — RTL Licensing Architecture, Feature Classification and Selective Encoding Audit

| Field | Value |
| --- | --- |
| Plugin | Synergy Role Manager (`synergy-role-manager.php`) |
| Audited version | `1.1.14` (`ARM_VERSION`) |
| Audit type | Read-only architecture and implementation audit |
| Date | 2026-12-07 |
| Files modified by this audit | **This report only** |
| Implementation performed | **None.** No PHP, JS, CSS, test, config, composer, npm, schema or documentation file was changed. |

> **Read-only attestation.** Every finding below was produced by reading the repository at
> `wp-content/plugins/synergy-role-manager`, plus three read-only shell probes (`sha1sum` of the
> license file, an `od -c` byte dump of `src/License/LicenseManager.php`, and grep over
> `vendor/composer/*`). No test suite was executed, no build was produced, no git command was run,
> and nothing was encoded. Where a statement is an inference rather than a directly observed fact it
> is labelled **[Inference]**.

---

## 1. Executive Summary

**The licensing infrastructure that exists today is a validation gate, not an enforcement system.**
The RTL Gate in `synergy-role-manager.php` (lines 85–119) correctly performs class existence,
`isActive()` existence, reflection-based file identification, SHA1 comparison and activation
checking, and exposes the result through `SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE`. But **no
application code reads that constant**. A repository-wide search for `LicenseManager`, `Licensing`,
`RTL_LICENSE_ACTIVE` and `License` outside vendor/dist/build artefacts returns exactly two files:
the main plugin file (the Gate) and `src/License/LicenseManager.php`. Nothing else. Every Pro
capability in the plugin — attribution, tracking, audit, rollback and conditional access rules — is
currently fully functional with **no** license.

**The prepared `LicenseManager` class cannot be loaded as delivered.** Three independent, verified
defects block it:

1. **Path/namespace mismatch (blocking).** The file is `src/License/LicenseManager.php` but declares
   `namespace SynergyRoleManager\Licensing;`. Composer maps `SynergyRoleManager\` → `src/`
   (`composer.json`, `vendor/composer/autoload_psr4.php:9`), so PSR-4 resolves
   `SynergyRoleManager\Licensing\LicenseManager` to `src/Licensing/LicenseManager.php`, which
   **does not exist** (`ls -d src/Licensing` → *No such file or directory*).
2. **Absent from the generated classmap (blocking).** `composer.json` sets
   `"optimize-autoloader": true`, and the installed autoloader is classmap-backed
   (`vendor/composer/autoload_classmap.php`). A grep for `LicenseManager`/`Licensing` across that
   classmap and `autoload_static.php` returns **no entry**. So the class is unreachable through
   either the PSR-4 map or the classmap until `composer dump-autoload` is re-run *after* the path is
   corrected.
3. **Leading newline before the opening tag (latent, high).** A byte dump of the file begins
   `\n < ? p h p` — the file's first byte is `0x0A`. On `require`/autoload this emits one newline to
   the output stream before any plugin code runs, which breaks `headers already sent` assumptions
   for any codepath that subsequently sets headers, redirects or cookies after autoloading the class.

Because nothing references the class yet, defect 3 is currently harmless — but it becomes a
production bug the first time the class is autoloaded during a redirect or REST header write.

**The Gate has two operational properties the Product Owner must know before relying on it.**

- **The plugin hard-depends on the ionCube Loader.** `RTL_License_255c7cbb4a805598.php` is an
  ionCube-encoded file. Its stub echoes a "loader needs to be installed" message and calls
  `exit(199)` when the extension is absent. The file is `require_once`d unconditionally at plugin
  load (line 89–91), before any hook registration. On a host without ionCube, **the entire
  WordPress site — front end included — terminates at plugin load**, not just the plugin.
- **The SHA1 in the Gate pins the exact bytes of the shipped license file.** The recorded hash
  `9b5c172602cdfffdeb270fd71d265f5f19376eac` **does match** the file on disk (verified with
  `sha1sum`). Consequently, any future re-issue, re-encode or re-key of the license file by the
  vendor silently turns every Pro feature off until the constant in `synergy-role-manager.php` is
  updated in a plugin release. That is a support-burden and lock-out risk that belongs in the
  release checklist.

**Classification outcome.** Five capabilities are demonstrably Pro: **conditional access rules**,
**rollback**, **attribution/provenance (read + override surface)**, **advanced tracking**, and
**audit reporting**. Seven Core capabilities are confirmed: **role CRUD**, **capability discovery**,
**role/capability matrix**, **settings**, **schema lifecycle**, **ownership registry** and
**protected-target policy**. Six files are genuinely **Mixed** and must not be disabled wholesale —
most importantly `src/Audit/AuditLogger.php`, whose write path is called from Core role and matrix
mutations, and `src/Tracking/AttributionResolver.php`, whose `record_arm_created_role()` is called
inside `RolesController::create_role()`.

**Encoding outcome.** Selective encoding of **one to two files is technically viable** and the
smallest defensible set is:

1. `src/Audit/RollbackService.php` (643 lines, one public entry point `rollback(int): array`)
2. `src/Rules/RuleEngine.php` (575 lines, one public entry `init()` plus the `map_meta_cap` filter
   callback)

Both are exclusively Pro, both sit behind a narrow server-side boundary, and both are invoked from
readable callers (`AuditController::rollback()`, `Plugin::init()`), which is exactly the arrangement
that keeps enforcement readable and implementation opaque. The license check must stay in the
**readable caller**, never inside the encoded file. No architectural refactoring is required to reach
this outcome; only autoloader sequencing rules apply (Section 11.6).

**Highest-priority risks.**

| # | Risk | Severity |
| --- | --- | --- |
| R1 | ionCube-absent host kills the whole site at plugin load (`exit(199)`) | Critical |
| R2 | `LicenseManager` unreachable (namespace/path + classmap) — any enforcement written against it fatals | Critical |
| R3 | Pro features are entirely unenforced today: direct REST calls reach every Pro controller | Critical |
| R4 | Disabling the Rule Engine on license loss **fails open** — deny rules stop applying and the site becomes more permissive | Critical (security) |
| R5 | `AuditLogger::log()` is called from Core writes: gating it destroys Core integrity records | High |
| R6 | `AttributionResolver::record_arm_created_role()` is called from `create_role()`: gating it breaks Core role creation or corrupts provenance | High |
| R7 | Frontend-only restriction would be trivially bypassed by direct REST/PHP calls | High |
| R8 | SHA1 pin means a vendor license refresh silently disables Pro | High (operational) |
| R9 | `optimize-autoloader` + encoded files: dumping the autoloader *after* encoding may fail to parse the blob | Medium |
| R10 | Gate cost: reflection + `sha1_file()` + instantiation on every request | Low |

---

## 2. Verified Current Licensing Infrastructure

### 2.1 The Gate (verified, `synergy-role-manager.php`)

| Step | Location | Verified behaviour |
| --- | --- | --- |
| Composer autoload | lines 63–83 | `require_once vendor/autoload.php`; on absence, an inline `spl_autoload_register` maps `SynergyRoleManager\` → `src/` and `require`s the resolved path. |
| License file load | lines 85–91 | `$rtlLicenseFilePath = __DIR__ . DIRECTORY_SEPARATOR . 'RTL_License_255c7cbb4a805598.php';` then `if (is_file(...)) require_once ...`. |
| Class presence | line 98 | `class_exists($rtlLicenseClassName, false)` — second argument `false` means "do not autoload", so the Gate only accepts a class that the `require_once` above actually defined. |
| Method presence | line 99 | `method_exists($class, 'isActive')`. |
| File identity | lines 102–103 | `new \ReflectionClass($class)` then `getFileName()` — the path is taken from the loaded class, not from a hardcoded string. |
| File existence | line 105 | `is_string($path) && is_file($path)`. |
| Integrity | line 106–110 | `@sha1_file($path)` compared with `hash_equals('9b5c172602cdfffdeb270fd71d265f5f19376eac', $hash)`. |
| Activation | lines 111–115 | `(new $class())->{'isActive'}() === true` — strict `true`, so a truthy return does not count. |
| Failure containment | lines 116–118 | `catch (\ReflectionException $e)` → `$rtlLicenseActive = false`. |
| Result publication | line 121 | `define('SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE', $rtlLicenseActive);` — defined **once**, unconditionally, on every request. |

**Ordering (verified).** The constant is defined at line 121, *before*
`register_activation_hook`/`register_deactivation_hook` (lines 127–128), before
`add_action('plugins_loaded', …Plugin::instance…)` (line 134) and before
`\SynergyRoleManager\Tracking\SnapshotManager::boot_early_hooks()` (line 140). Therefore any Consumer
running from `plugins_loaded` onward can read the constant. This satisfies the "Gate must execute
before any license-dependent application initialization" rule **as written**.

**Two ordering caveats.**

- The Gate runs *after* the Composer autoloader but *before* the plugin's own classes are used.
  Since `LicenseManager` is a Consumer (not a Validator), this ordering is correct.
- The plugin file is loaded by WordPress on **every** request type (front end, admin, REST, WP-Cron,
  WP-CLI, AJAX), so the constant's availability is not admin-only. Verified by reading the file: the
  `define()` is at file scope, not inside `is_admin()` or a hook.

### 2.2 The license file (verified)

- Encoded with ionCube: header `<?php //ICB0 74:0 81:986a 82:124be` and vendor comment
  `// Encrypted by : www.Rtl-Theme.com`.
- Stub behaviour when the extension is missing: echoes an instructional message and `exit(199)`.
- On-disk SHA1: `9b5c172602cdfffdeb270fd71d265f5f19376eac` — **matches the Gate constant**.
- Encoded at `2026-12-07 14:47:50`, so the pin and the file are from the same build.
- **Never to be modified, moved or re-encoded** (standing product rule). This audit does not propose
  touching it.

### 2.3 `LicenseManager` (verified, with defects)

```
src/License/LicenseManager.php        ← path
namespace SynergyRoleManager\Licensing;  ← namespace
final class LicenseManager { public static function is_active(): bool }
```

Verified defects (all three reproduced by direct inspection):

| ID | Defect | Effect | Severity |
| --- | --- | --- | --- |
| LM-1 | Directory `src/License/` ≠ namespace segment `Licensing` | PSR-4 lookup targets `src/Licensing/LicenseManager.php` → miss | Critical |
| LM-2 | Not present in `vendor/composer/autoload_classmap.php` or `autoload_static.php` (grep → no match) | With `optimize-autoloader`, a class not in the classmap still falls through to PSR-4 (which misses per LM-1) | Critical |
| LM-3 | File's first byte is `0x0A` (newline before `<?php`) | Stray output on include → header/redirect breakage risk | High (latent) |
| LM-4 | No caller anywhere in the codebase | Class is dead code; zero enforcement exists | Informational |

**Minimum correction (for a future implementation mission, not this one):** move the file to
`src/Licensing/LicenseManager.php` (keeping the namespace), strip the leading newline, run
`composer dump-autoload` so the classmap is regenerated, and rely on `optimize-autoloader` for
production. Nothing in this audit changes that file.

`is_active()`'s implementation is itself **correct and compliant** with the rules: it reads only the
constant, does not re-validate the class/file/hash/`isActive()`, uses a strict `=== true`, and is
guarded by `defined()`.

### 2.4 Rules compliance check

| Rule | Status | Evidence |
| --- | --- | --- |
| Gate is sole validation authority | Compliant | Only `synergy-role-manager.php` lines 95–121 touch the class/hash |
| No duplicated validation elsewhere | Compliant | Repo-wide grep finds no other hash/class check |
| All checks go through `LicenseManager::is_active()` | **Not yet applicable** — no checks exist | grep: zero call sites |
| No separate `FeatureGate` class | Compliant | No such class exists |
| RTL license file unmodified | Compliant | SHA1 matches the declared pin; not touched |
| Gate logic unchanged | Compliant | Read-only audit |
| Gate runs before license-dependent init | Compliant | constant defined line 121 < `plugins_loaded` line 134 |
| Bootstrap/lifecycle preserved | Compliant | Not modified |

---

## 3. Complete Feature Inventory

Six custom tables are declared in `Database::REQUIRED_COLUMNS` (`src/Core/Database.php:129–141`):
`core_baseline`, `snapshots`, `source_attribution`, `backtrace_log`, `audit_log`, `rules` — all
prefixed `{$wpdb->prefix}arm_` via `Database::table()` (`Database.php:160–163`) and `ARM_TABLE_PREFIX`
(`synergy-role-manager.php:40`).

| # | Feature | Business responsibility | Classification | Primary files | Main classes / methods | Dependencies | Sync/async | Reads / writes persistence | Exposure |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| F1 | Role listing | Enumerate roles with capability counts, user counts, optional pagination | Core | `src/Rest/RolesController.php` | `list_roles()`, `user_counts_by_role()` | `wp_roles()`, `count_users()` | Sync | Read (`wp_user_roles`) | REST `GET /roles`, Roles UI |
| F2 | Single role detail | Return display name + capability map | Core | `RolesController` | `get_role()` | `get_role()`, `$wp_roles->role_names` | Sync | Read | REST `GET /roles/{role_key}`, Role dialog |
| F3 | Role creation | `add_role()` + ownership registration + generation token + audit + attribution | **Mixed** (Core write; Pro writers) | `RolesController`, `Core/OwnedRoleRegistry.php`, `Audit/AuditLogger.php`, `Tracking/AttributionResolver.php` | `create_role()`; `OwnedRoleRegistry::register()`, `establish_generation()`, `unregister()`; `AuditLogger::log()`; `AttributionResolver::record_arm_created_role()` | WordPress roles API; `arm_owned_roles` option; `arm_audit_log`; `arm_source_attribution` | Sync | Write (roles option, ledger option, 2 tables) | REST `POST /roles`, Roles UI |
| F4 | Role update (rename / replace caps) | Mutate role name and capability map with protection + ownership gates | **Mixed** | `RolesController`, `Core/ProtectedTargets.php`, `Core/OwnedRoleRegistry.php` | `update_role()`; `ProtectedTargets::is_protected_role()`, `owns()` | WordPress roles API, audit, attribution | Sync | Write | REST `PUT /roles/{role_key}`, Roles UI |
| F5 | Role deletion | Remove role with ownership/protection gate, audit | **Mixed** | `RolesController` | `delete_role()` | roles API, audit, `OwnedRoleRegistry::unregister()` | Sync | Write | REST `DELETE /roles/{role_key}`, Roles UI |
| F6 | Capability discovery | Aggregate distinct capability keys across roles | Core (with Pro read dependency) | `src/Rest/CapabilitiesController.php` | `list_capabilities()` | `wp_roles()`, `AttributionResolver::get_all_attributions()` | Sync | Read only | REST `GET /capabilities`, Capabilities/Matrix UI |
| F7 | Permission matrix read | Role × capability grid | Core | `src/Rest/MatrixController.php` | `get_matrix()` | `wp_roles()`, attribution read, `RuleRepository::PROTECTED_CAPABILITIES` | Sync | Read | REST `GET /matrix`, Matrix UI |
| F8 | Permission matrix bulk write | Apply many grant/revoke changes, audit the batch | **Mixed** (Core write; Pro audit) | `MatrixController` | `bulk_update()` | `ProtectedTargets`, `AuditLogger::log()`, attribution | Sync | Write | REST `POST /matrix/bulk`, Matrix UI |
| F9 | Source attribution (read) | Resolved origin of every role/capability (core/plugin/theme/manual/unknown) | **Pro** | `src/Rest/AttributionController.php`, `src/Tracking/AttributionResolver.php` | `list_attribution()`; `get_all_attributions()` | `arm_source_attribution` | Sync | Read | REST `GET /attribution`, Attribution UI |
| F10 | Attribution reconciliation | Recompute origins from baseline + snapshots + backtraces | **Pro** | `AttributionController`, `AttributionResolver` | `reconcile()`, `maybe_populate_empty_table()`, `ensure_coverage()`, `reconcile_all()` | `arm_core_baseline`, `arm_snapshots`, `arm_source_attribution` | Sync (REST) and async (cron/upgrade) | Write | REST `POST /attribution/reconcile`; `arm_daily_cleanup`; `arm_post_upgrade_reconcile`; activation |
| F11 | Baseline reference (read) | Raw baseline rows for the override panel | **Pro** (surface) | `AttributionController`, `src/Tracking/CoreBaselineReference.php` | `list_baseline()`, `get_all_baseline_entries()` | `arm_core_baseline` | Sync | Read | REST `GET /attribution/baseline`, Attribution UI |
| F12 | Manual baseline entry / override | Admin asserts provenance for one identity | **Pro** | `AttributionController`, `CoreBaselineReference` | `add_baseline_entry()`, `override_baseline_entry()`, `add_manual_entry()`, `override_entry()` | `arm_core_baseline` | Sync | Write | REST `POST /attribution/baseline`, `POST /attribution/baseline/{id}/override` |
| F13 | Core baseline capture | One-time Layer-3 reference snapshot at first activation | **Pro**, invoked from Core lifecycle | `src/Core/Activator.php`, `CoreBaselineReference` | `Activator::activate()`, `capture_initial_baseline()`, `is_baseline_complete()`, `baseline_plan()` | schema, `arm_baseline_captured` | Sync (activation) | Write | `register_activation_hook` |
| F14 | Layer-1 snapshot diffing (plugin activate/deactivate) | Compare roles/caps around plugin lifecycle events | **Pro** | `src/Tracking/SnapshotManager.php` | `boot_early_hooks()`, `before_plugin_activate()`, `after_plugin_activate()`, `before_plugin_deactivate()`, `after_plugin_deactivate()`, `capture_current_state()`, `diff_states()`, `store_pending_snapshot()`, `finalize_snapshot()` | `arm_snapshots`, transients | Mixed (hooks fire at `activate_plugin`/`deactivated_plugin`, writes deferred) | Write | `activate_plugin`, `activated_plugin` (prio 1/999), `deactivate_plugin`, `deactivated_plugin` — booted at plugin file load |
| F15 | Layer-2 backtrace tracking | Observe every roles-option write, record caller file/plugin | **Pro** | `src/Tracking/BacktraceTracker.php` | `init()`, `observe_roles_option_write()`, `diff_roles_arrays()`, `record_mutation()`, `resolve_plugin_from_file()`, `find_relevant_caller_file()` | `arm_backtrace_log`, `arm_settings.enable_backtrace_tracking` | Sync (filter) | Write | `pre_update_option_{wp_user_roles}` (priority 10) |
| F16 | Backtrace hint application | Feed Layer-2 evidence into attribution | **Pro** | `AttributionResolver` | `apply_backtrace_hint()` | `arm_source_attribution` | Sync | Write | Called by tracker/ap resolver |
| F17 | Snapshot application | Feed Layer-1 evidence into attribution | **Pro** | `AttributionResolver` | `apply_snapshot_diff()` | attribution table | Sync | Write | Internal |
| F18 | Attribution force override | Set source/confidence directly (admin assertion) | **Pro** | `AttributionResolver` | `force_override_attribution()`, `is_recognized_source_label()` | attribution table | Sync | Write | Internal/REST-adjacent |
| F19 | Audit log append | Record before/after state of every role/capability mutation | **Pro feature, Core dependency** | `src/Audit/AuditLogger.php` | `log()`, `init()`, `get_client_ip()` | `arm_audit_log`, `IpHelper` | Sync | Write | Called by `RolesController`, `MatrixController`, `RollbackService`; `RulesController::delete_rule()` |
| F20 | Audit log read | Paginated, filtered audit listing + single entry | **Pro** | `src/Rest/AuditController.php`, `AuditLogger` | `list_entries()`, `get_entry()`, `get_entries()`, `get_entry_status()`, `get_entry()`, `is_rollbackable_action()` | `arm_audit_log` | Sync | Read | REST `GET /audit`, `GET /audit/{id}`, Audit UI |
| F21 | Rollback | Revert a role/capability mutation from stored before-state | **Pro** | `src/Audit/RollbackService.php` | `rollback()`, `apply_state()`, `restore_capability_state()`, `expected_create_fingerprint()`, `expected_create_generation()`, `normalize_capability_grant()`, `mark_rolled_back()` | `AuditLogger`, `OwnedRoleRegistry`, `ProtectedTargets`, roles API | Sync | Write (roles + audit) | REST `POST /audit/{id}/rollback`, Audit UI |
| F22 | Rule metadata | Supported condition types, operators, protected caps | **Pro** | `src/Rest/RulesController.php` | `get_meta()` | `RuleRepository::PROTECTED_CAPABILITIES` | Sync | None | REST `GET /rules/meta`, Rule builder form |
| F23 | Rule CRUD | Create/read/update/delete conditional access rules | **Pro** | `RulesController`, `src/Rules/RuleRepository.php` | `list_rules()`, `get_rule()`, `create_rule()`, `update_rule()`, `delete_rule()`, `validated_is_active()`, `extract_payload()`; `get_all()`, `find()`, `create()`, `update()`, `delete()` | `arm_rules` | Sync | Write/Read | REST `GET|POST /rules`, `GET|PUT|DELETE /rules/{id}`, Rules UI |
| F24 | Rule enforcement | Deny/allow a capability at authorization time | **Pro (security critical)** | `src/Rules/RuleEngine.php` | `init()`, `filter_map_meta_cap()`, `evaluate_rule()`, `evaluate_condition()`, `get_rules_for()`, `is_rule_active()`, `user_has_role()` | `arm_rules`, `IpHelper`, `ARM_DISABLE_RULES` | Sync (every `current_user_can()`) | Read | `map_meta_cap` filter, priority 99 |
| F25 | Settings read/write | Retention days + backtrace toggle | **Core (with Pro-relevant knobs)** | `src/Rest/SettingsController.php` | `get_settings()`, `update_settings()`, `defaults()` | `arm_settings` option | Sync | Write | REST `GET|PUT /settings`, Settings UI |
| F26 | Retention cleanup | Prune `backtrace_log` and `snapshots` by age | **Pro data lifecycle** | `src/Core/Cleanup.php` | `run()` | `arm_settings`, 2 tables | Async (cron) | **Delete** | `arm_daily_cleanup` |
| F27 | Post-upgrade reconciliation | Reconcile attribution after plugin/theme updates | **Pro** | `src/Core/Plugin.php` | `after_upgrade()`, `post_upgrade_reconcile()` | `AttributionResolver`, schema guards | Async (one-shot cron) | Write | `upgrader_process_complete` → `arm_post_upgrade_reconcile` |
| F28 | Schema lifecycle | Create/verify/migrate the six tables | Core infrastructure | `src/Core/Database.php`, `src/Core/Activator.php` | `create_tables()`, `maybe_upgrade()`, `ensure_schema()`, `missing_tables()`, `missing_required_columns()`, `schema_ok()`, `schema_health()`, `reset_request_state()` | `$wpdb`, `dbDelta`, `arm_db_version`, `arm_schema_error` | Sync | Write (DDL) | Activation; admin load; cron; `POST /attribution/reconcile` |
| F29 | Ownership / adoption ledger | Prove which roles this plugin created (and their generation) | Core infrastructure | `src/Core/OwnedRoleRegistry.php` | `register()`, `establish_generation()`, `mint_generation()`, `stamp_generation()`, `current_generation()`, `recorded_generation()`, `unregister()`, `owns()`, `role_fingerprint()`, `current_role_fingerprint()`, `was_owned()`, `read()` | `arm_owned_roles` option, `arm_generation` role entry field | Sync | Write | Called by `RolesController`, `RollbackService`, `MatrixController` |
| F30 | Protected target policy | Never allow denying/locking admin caps or protected roles | Core infrastructure | `src/Core/ProtectedTargets.php` | `is_protected_role()`, `is_protected_capability()`, `denies_matrix_transition()`, `denies_rule_scope()` | none (pure) | Sync | None | Used by Roles/Matrix/Rules/Rollback |
| F31 | Input validation | Strict boolean/int/capability-map/identifier validation | Core infrastructure | `src/Core/InputValidator.php` | `boolean()`, `bounded_int()`, `capability_map()`, `is_identifier()` | none (pure) | Sync | None | All controllers/repositories |
| F32 | Identity hashing | Canonical length-prefixed SHA-256 identity for attribution/baseline rows | Core infrastructure | `src/Core/Identity.php` | `encode_part()`, `encode()`, `hash_parts()`, `item_hash()`, `is_canonical_hash()`, `fields()` | none (pure) | Sync | None | Database, resolvers, repositories |
| F33 | Client IP resolution | Trusted-proxy-aware IP extraction | Core infrastructure | `src/Core/IpHelper.php` | `get_client_ip()`, `get_trusted_proxies()`, `normalize_ip()`, `ip_in_list()`, `ip_matches()`, `reset_request_state()` | `ARM_TRUSTED_PROXIES` | Sync | None | Audit log, IP rules |
| F34 | Admin SPA shell | Menu page + bundle + localized config | Core | `src/Admin/AdminMenu.php` | `init()`, `register_menu()`, `enqueue_assets()`, `render_page()` | `dist/app.js`, `dist/app.css`, `dist/app.asset.php` | Sync | None | `admin_menu`, `admin_enqueue_scripts` |
| F35 | REST route registration | Central namespace + shared permission callback | Core | `src/Rest/RestServer.php` | `register_routes()`, `check_permission()` | all controllers | Sync | None | `rest_api_init` |
| F36 | Deactivation | Plugin deactivate hook | Core | `src/Core/Deactivator.php` | `deactivate()` | — | Sync | — | `register_deactivation_hook` |
| F37 | Uninstall | Drop all six tables + delete options (preserves `arm_owned_roles`) | Core | `uninstall.php` | file-scope procedure | `WP_UNINSTALL_PLUGIN` | Sync | **Delete** | WordPress uninstall |
| F38 | Localization / RTL | Persian/English, RTL/LTR scoping to `#arm-root` | Core | `assets/src/App.js`, `contexts/LanguageContext.js`, `contexts/wpLocale.js`, `utils/stylisRtlPlugin.js`, `i18n/index.js`, `AdminMenu::enqueue_assets()` | `resolveWpLocale()`, `createAppTheme()`, `createCache()` | `ARM_CONFIG.locale`, `ARM_CONFIG.isRtl` | Sync | None | Admin UI |

---

## 4. Core / Pro / Mixed / Unclear Classification

Classification is per **operation**, not per directory or class name — as required. Each decision is
justified from the observed call graph.

### 4.1 Core (must work with no license)

| Capability | Justification |
| --- | --- |
| Role creation / editing / deletion (F3–F5) | This is the plugin's stated purpose. Removing it removes the product. Its *side effects* on audit/attribution are separated in §4.3. |
| Capability discovery (F6) | Pure read of WordPress state; required by the matrix. |
| Permission matrix read + bulk write (F7–F8) | Core capability management. |
| Settings (F25) | Essential configuration; also the only way to set retention for Pro tables (see §4.4). |
| Schema lifecycle + recovery (F28) | Without tables the plugin cannot boot; every request path touches `Database::maybe_upgrade()`. |
| Ownership ledger (F29) | Determines whether the plugin may touch a role at all; blocking it would break Core CRUD. |
| Protected targets (F30) | Safety policy; must never be license-gated (a licence expiry blocking the lockout guard would be a security regression). |
| Input validation, Identity, IpHelper (F31–F33) | Pure infrastructure. `IpHelper` is shared by Core audit writes and Pro IP rules. |
| Admin shell, route registration, deactivation, uninstall, i18n/RTL (F34–F38) | Delivery infrastructure. |

### 4.2 Pro (requires an active license)

| Capability | Justification |
| --- | --- |
| Conditional access rules — CRUD *and* enforcement (F23–F24) | Entirely additive authorization logic layered on `map_meta_cap`. Nothing in Core depends on `RuleEngine` or `arm_rules`. It is the plugin's headline commercial differentiator and is named explicitly in the product description. |
| Rollback (F21) | Only reachable from `POST /audit/{id}/rollback`; independent of Core CRUD; the service's own docblock limits it to role/capability state. |
| Attribution read + override surface (F9, F11, F12) | A reporting/forensics product on top of stored evidence; Core CRUD does not read it. `CapabilitiesController` and `MatrixController` *read* attribution but degrade to a roles-only view if the read returns `null` (they answer 503 rather than fake data — see §6). |
| Advanced tracking L1/L2 (F14–F18) | Snapshot diffing and backtrace capture are additive observability; no Core write depends on them. |
| Audit reporting (F20) | Read/report surface over `arm_audit_log`. |
| Attribution reconciliation + post-upgrade reconcile (F10, F27) | Derived-data maintenance for a Pro feature. |

### 4.3 Mixed (both Core and Pro responsibilities — do **not** disable wholesale)

| File | Core part | Pro part | Smallest reliable enforcement boundary |
| --- | --- | --- | --- |
| `src/Audit/AuditLogger.php` | `log()` is called by Core `create_role()`, `update_role()`, `delete_role()`, `bulk_update()` and by `delete_rule()`. Integrity records must keep being written. | `get_entries()`, `get_entry()`, `get_entry_status()`, `is_rollbackable_action()` are the reporting surface. | Gate **reads** (`AuditController`), never `log()`. The write path stays available so Core mutations remain auditable during a license lapse. |
| `src/Tracking/AttributionResolver.php` | `record_arm_created_role()` is invoked from `RolesController::create_role()`; `reconcile_all()` is invoked from `Activator::activate()`. | `get_all_attributions()`, `ensure_coverage()`, `maybe_populate_empty_table()`, `force_override_attribution()`, `apply_snapshot_diff()`, `apply_backtrace_hint()`. | Gate the REST read/reconcile surface and the scheduled reconciliation; leave the Core-called writer intact (see §10 for the data-integrity rationale). |
| `src/Rest/RolesController.php` | `list_roles()`, `get_role()`, `create_role()`, `update_role()`, `delete_role()`. | Emits audit + attribution side effects. | No route-level license gate. Only the *side-effect* callees are classified Pro. |
| `src/Rest/MatrixController.php` | `get_matrix()`, `bulk_update()`. | Audit + attribution reads/writes. | Same as above. |
| `src/Core/Database.php` | All six tables are created here; Core needs `audit_log` (writes) and schema recovery on every load. | Defines the Pro tables. | Never gate. |
| `src/Core/Cleanup.php` | Runs a daily cron; reads `arm_settings`. | Deletes Pro rows (`backtrace_log`, `snapshots`). | Do not gate: a lapsed license must still respect retention settings rather than let tables grow unbounded — and must never be repurposed into a "delete Pro data when unlicensed" path (§10). |
| `src/Core/Plugin.php` | Boots everything; schedules cleanup; handles upgrades. | Boots `RuleEngine`, `BacktraceTracker`, `AttributionResolver`. | The single read-write seam for conditional boot: guard `RuleEngine::init()` here, not inside the engine. |
| `src/Rest/SettingsController.php` | Essential settings endpoint. | `backtrace_log_retention_days`, `snapshot_retention_days`, `enable_backtrace_tracking` control Pro subsystems. | Keep the endpoint Core. See PO-4 (§18) about whether the Pro knobs display as read-only. |
| `src/Core/Activator.php` | Creates schema, sets defaults, flushes rewrites. | Captures baseline + runs `reconcile_all()`. | Activation must never be license-gated (it is how the plugin becomes usable). Prefer: capture regardless, since suppressing it during an unlicensed activation would silently degrade provenance. See PO-5. |

### 4.4 Unclear — requires an explicit Product Owner decision

| ID | Question | Why it cannot be decided from code |
| --- | --- | --- |
| U1 | Is `arm_audit_log` a **Core integrity record** or a **Pro reporting feature**? | The write path is Core-coupled; the read surface is a product feature. Both readings are defensible from the code. |
| U2 | Is `source_attribution` "essential internal integrity" (Core) or "attribution/provenance" (Pro)? | The product description lists attribution as a headline feature, yet `create_role()` writes to it and `CapabilitiesController` reads it. |
| U3 | Should `create_role()` keep writing attribution while unlicensed? | Depends on U2 and on whether provenance must be complete for a site that licenses later. |
| U4 | Are the retention/tracking settings usable while unlicensed? | They only affect Pro data. |
| U5 | Should a lapsed license **fail closed** or **fail open** for deny rules? | See R4 — this is a security/product trade-off, not a code fact. |
| U6 | Is "Essential internal integrity and operational records" meant to cover `arm_schema_error`, `arm_db_version`, `arm_owned_roles`? | These are already Core in this audit; confirm. |

---

## 5. File-by-File Licensing Impact Matrix

| File | Class/Method | Responsibility | Classification | License Enforcement Needed | Encoding Candidate | Dependencies | Risks |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `synergy-role-manager.php` | file scope (lines 17–140) | Constants, autoload, RTL Gate, hooks, early tracker boot | Core (gate authority) | No (it *is* the authority) | **Never** | `vendor/autoload.php`, license file | Gate cost per request; ionCube `exit(199)`; SHA1 pin |
| `RTL_License_255c7cbb4a805598.php` | `RTL_License_255c7cbb4a805598::isActive()` | Encoded activation check | Vendor artifact | No | **Never** | ionCube Loader | Whole-site death without loader; hash drift on re-encode |
| `src/License/LicenseManager.php` | `LicenseManager::is_active()` | Read the Gate constant | Core (licensing interface) | N/A (consumer) | **Never** | defined constant | LM-1..LM-4; must remain readable + maintainable |
| `src/Core/Plugin.php` | `instance()`, `init()`, `after_upgrade()`, `post_upgrade_reconcile()`, `load_textdomain()` | Orchestration + boot seam | Mixed | **Yes — boot seam for Pro subsystems** | No (must stay readable: it is where enforcement is wired) | all subsystems | Boot-order defects; gating here can silently disable enforcement |
| `src/Core/Database.php` | `table()`, `maybe_upgrade()`, `create_tables()`, `ensure_schema()`, `missing_tables()`, `missing_required_columns()`, `schema_ok()`, `schema_health()`, `item_hash()`, migrations | Schema lifecycle + recovery | Core | No | No | `$wpdb`, `dbDelta` | 1175 lines; touching it risks seven historical defects it documents |
| `src/Core/Activator.php` | `activate()` | Schema + baseline + attribution seed + defaults | Mixed | No (activation must always run) | No | Database, CoreBaselineReference, AttributionResolver | Seeding Pro tables during unlicensed activation (U3) |
| `src/Core/Deactivator.php` | `deactivate()` | Deactivate hook | Core | No | No | — | none |
| `src/Core/Cleanup.php` | `run()` | Retention pruning | Mixed (Pro data lifecycle) | No | No | `arm_settings`, 2 tables | Deleting Pro rows is *not* enforcement; must not become one |
| `src/Core/OwnedRoleRegistry.php` | `register()`, `owns()`, `establish_generation()`, `unregister()`, `was_owned()`, fingerprints | Ownership evidence | Core | No | No | `arm_owned_roles`, roles option | Gating would break Core CRUD and rollback |
| `src/Core/ProtectedTargets.php` | `is_protected_role()`, `is_protected_capability()`, `denies_matrix_transition()`, `denies_rule_scope()` | Safety policy | Core (never gated) | No | No | none | Gating would remove lockout protection on expiry |
| `src/Core/InputValidator.php` | `boolean()`, `bounded_int()`, `capability_map()`, `is_identifier()` | Validation | Core | No | No | none | — |
| `src/Core/Identity.php` | `item_hash()`, `encode()`, `hash_parts()`, `fields()` | Canonical identity | Core | No | No | none | — |
| `src/Core/IpHelper.php` | `get_client_ip()`, `ip_in_list()`, `ip_matches()`, `reset_request_state()` | Client IP | Core | No | No | `ARM_TRUSTED_PROXIES` | Shared by Pro rules; gating would corrupt Core audit IPs |
| `src/Tracking/BacktraceTracker.php` | `init()`, `observe_roles_option_write()`, `record_mutation()`, `resolve_plugin_from_file()` | L2 tracking | Pro | **Yes — gate at `init()` / in `Plugin::init()`** | Candidate (323 lines) but not preferred — see §12 | roles option filter, `arm_backtrace_log`, settings | Filter on the roles option runs for **every** role write site-wide; boot failure breaks Core writes |
| `src/Tracking/SnapshotManager.php` | `boot_early_hooks()`, four lifecycle callbacks, `capture_current_state()`, `diff_states()`, `persist_snapshot()` | L1 tracking | Pro | **Yes** — but the boot happens at plugin-file scope (line 140), *before* `plugins_loaded` | No | `arm_snapshots`, transients, `activate_plugin` hooks | Early boot means the Gate constant is available, but hooks register regardless of licence unless the Gate is consulted at line 140 or inside the callbacks |
| `src/Tracking/AttributionResolver.php` | 1184 lines: `reconcile_all()`, `get_all_attributions()`, `record_arm_created_role()`, `apply_snapshot_diff()`, `apply_backtrace_hint()`, `force_override_attribution()`, `is_recognized_source_label()`, `upsert_attribution()` | Attribution engine | Mixed | **Yes — granular, per method** | No (Core-called methods live here) | `arm_source_attribution`, `arm_core_baseline`, snapshots, backtrace | Gating the class breaks `create_role()`; gating `get_all_attributions()` alone is safe |
| `src/Tracking/CoreBaselineReference.php` | `baseline_plan()`, `capture_initial_baseline()`, `is_baseline_complete()`, `maybe_recover_baseline()`, `get_all_baseline_entries()`, `override_entry()`, `add_manual_entry()` | Baseline reference | Pro (surface) / Core (capture) | Yes on `get_all_baseline_entries()`, `override_entry()`, `add_manual_entry()` | Possible; not preferred | `arm_core_baseline` | Self-heal runs from `reconcile` (Pro) and activation (Core) |
| `src/Audit/AuditLogger.php` | `log()`, `get_entries()`, `get_entry()`, `get_entry_status()`, `mark_rolled_back()`, `is_rollbackable_action()`, `get_client_ip()` | Audit write + read | Mixed | **Yes — reads only** | No (write path is Core-called) | `arm_audit_log`, `IpHelper` | Gating `log()` destroys Core audit trail |
| `src/Audit/RollbackService.php` | `rollback()`, `apply_state()`, `restore_capability_state()`, `expected_create_fingerprint()`, `expected_create_generation()`, `normalize_capability_grant()` | Rollback engine | **Pro, exclusively** | **Yes — at `rollback()` and at the controller** | **Yes — primary candidate** | `AuditLogger`, `OwnedRoleRegistry`, `ProtectedTargets`, roles API | 643 lines of state restoration; opacity desirable; must be re-released to fix bugs |
| `src/Rules/RuleEngine.php` | `init()`, `filter_map_meta_cap()`, `evaluate_rule()`, `evaluate_condition()`, `get_rules_for()`, `is_rule_active()`, `user_has_role()` | Rule enforcement | **Pro, exclusively** (security-critical) | **Yes — in `Plugin::init()` (readable), not inside the class** | **Yes — second candidate** | `arm_rules`, `IpHelper`, `ARM_DISABLE_RULES` | Fail-open on lapse (R4); runs on every capability check → performance-sensitive |
| `src/Rules/RuleRepository.php` | `get_all()`, `find()`, `get()`, `create()`, `update()`, `delete()`, validation | Rule data access + validation | **Pro, exclusively** | **Yes — at each mutator and at the controller** | Possible (543 lines) but excluded to keep the encoding set at two files | `arm_rules`, `InputValidator`, `ProtectedTargets` | Holds the protected-capability policy used by Core paths via `PROTECTED_CAPABILITIES` |
| `src/Rest/RestServer.php` | `register_routes()`, `check_permission()` | Route registration + shared permission | Core | No (but see §7: do not put the licence check here — it would gate everything) | No | all controllers | Tempting single enforcement point — **wrong**, because it would gate Core routes too |
| `src/Rest/RolesController.php` | `list_roles()`, `get_role()`, `create_role()`, `update_role()`, `delete_role()`, `user_counts_by_role()` | Role CRUD | Mixed | No route gate; side-effect callees are Pro | No | roles API, audit, attribution, registry | 609 lines; deeply interlocked with ownership + audit |
| `src/Rest/CapabilitiesController.php` | `list_capabilities()` | Capability discovery | Core (Pro read dependency) | No | No | `wp_roles()`, attribution read | Returns 503 when attribution storage is unreadable — an unlicensed deployment would hit this if the table is gated at the DB level |
| `src/Rest/MatrixController.php` | `get_matrix()`, `bulk_update()` | Matrix read/bulk write | Mixed | No route gate | No | `wp_roles()`, audit, attribution, `ProtectedTargets`, `RuleRepository` | 347 lines; bulk write is the highest-risk Core mutation |
| `src/Rest/AttributionController.php` | `list_attribution()`, `reconcile()`, `list_baseline()`, `add_baseline_entry()`, `override_baseline_entry()` | Attribution REST | **Pro** | **Yes — all five callbacks** | No (readable REST layer; keep enforcement visible) | resolver, baseline ref, rules repo constants | AUD-18 already documents that GET must not write |
| `src/Rest/AuditController.php` | `list_entries()`, `get_entry()`, `rollback()`, `rollback_status()` | Audit REST + rollback entry | **Pro** | **Yes — all three callbacks** | No | `AuditLogger`, `RollbackService` | Status mapping (400/403/404/409/503) must be preserved |
| `src/Rest/RulesController.php` | `get_meta()`, `list_rules()`, `get_rule()`, `create_rule()`, `update_rule()`, `delete_rule()`, `validated_is_active()`, `extract_payload()` | Rule REST | **Pro** | **Yes — all six callbacks** | No | `RuleRepository`, `AuditLogger`, `InputValidator` | Note: `delete_rule()` writes an audit entry — keep working |
| `src/Rest/SettingsController.php` | `get_settings()`, `update_settings()`, `defaults()` | Settings | Mixed | No | No | `arm_settings` | Pro knobs writable while unlicensed (U4) |
| `src/Admin/AdminMenu.php` | `init()`, `register_menu()`, `enqueue_assets()`, `render_page()` | Admin shell + localisation | Core | No | No | `dist/*` | Carries no licence status today — the single place to add it (§9) |
| `uninstall.php` | file scope | Drop tables + options | Core | No | No | `WP_UNINSTALL_PLUGIN` | Deletes **all** Pro data on uninstall — correct and out of scope for licence logic |
| `assets/src/api/endpoints.js` | `rolesApi`, `capabilitiesApi`, `matrixApi`, `attributionApi`, `auditApi`, `rulesApi`, `settingsApi` | Client API surface | Mixed | No (UI only) | Never | `api/client.js` | Client cannot know licence state today |
| `assets/src/api/client.js` | axios instance + error normaliser | Transport | Core | No | Never | `ARM_CONFIG` | 403/402 messages must be translatable |
| `assets/src/App.js` | `App()`, locale/direction scoping | Shell + RTL | Core | No | Never | `resolveWpLocale()`, theme | Do **not** write `dir` on `<html>` (already correctly scoped to `#arm-root`) |
| `assets/src/i18n/index.js` + `contexts/*` | translation + locale resolution | i18n/RTL | Core | No | Never | `ARM_CONFIG.locale/isRtl` | Locked-state strings must be added in both locales |
| `tests/phpunit/bootstrap.php` | shims (`register_rest_route`, `current_user_can`, options, cron, dbDelta…) | Test harness | Core | No | Never | — | No `SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE` shim exists today |

---

## 6. PHP Execution and Enforcement Map

### 6.1 Bootstrap and lifecycle order (verified)

```
WordPress loads active plugins
 └─ synergy-role-manager.php
     ├─ ABSPATH guard                                    (line 25)
     ├─ define ARM_VERSION / DIR / URL / BASENAME / TABLE_PREFIX / REQUIRED_CAPABILITY   (32–45)
     ├─ define ARM_DISABLE_RULES / ARM_TRUSTED_PROXIES   (50–60)
     ├─ require vendor/autoload.php  |  fallback spl_autoload_register   (63–83)
     ├─ require_once RTL_License_*.php                   (89–91)   → ionCube exit(199) if loader absent
     ├─ Gate: class/method/reflection/hash/activation     (95–119)
     ├─ define SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE    (121)      ← licence state exists from here
     ├─ register_activation_hook   → Core\Activator::activate            (127)
     ├─ register_deactivation_hook → Core\Deactivator::deactivate        (128)
     ├─ add_action('plugins_loaded', Core\Plugin::instance)              (134)
     └─ Tracking\SnapshotManager::boot_early_hooks()                     (140)
plugins_loaded
 └─ Plugin::init()
     ├─ add_action('init', load_textdomain)                              (41)
     ├─ Database::maybe_upgrade()                                        (44)
     ├─ BacktraceTracker::init()          → pre_update_option_{roles}    (47)
     ├─ AttributionResolver::init()       → arm_daily_cleanup            (48)
     ├─ RuleEngine::init()                → map_meta_cap @99             (51)
     ├─ AuditLogger::init()                                              (54)
     ├─ add_action('rest_api_init', RestServer::register_routes)         (57)
     ├─ if (is_admin()) AdminMenu::init()                                (59–61)
     ├─ add_action('arm_daily_cleanup', Cleanup::run)                    (65)
     ├─ wp_schedule_event(daily, 'arm_daily_cleanup')                    (66–68)
     ├─ add_action('upgrader_process_complete', Plugin::after_upgrade)   (82)
     └─ add_action('arm_post_upgrade_reconcile', post_upgrade_reconcile) (83)
```

**Consequence for enforcement.** `Plugin::init()` is the single readable seam where every Pro
subsystem is *registered*. It runs after the constant exists. It is therefore the correct place for
boot-level gating of `RuleEngine` and `BacktraceTracker`. It is **not** sufficient on its own: REST
callbacks are invoked long after boot and must be guarded individually (§7), and scheduled callbacks
must be guarded at their own entry point (§8).

### 6.2 Server-side execution boundaries per Pro operation

| Pro operation | True server-side boundary | Recommended gate location | Why not elsewhere |
| --- | --- | --- | --- |
| Rule enforcement | `RuleEngine::filter_map_meta_cap()` (the `map_meta_cap` filter, priority 99) | `Plugin::init()` before `RuleEngine::init()` — readable caller; optionally a second guard inside `filter_map_meta_cap()` if the class is encoded | React cannot influence `current_user_can()`; gating only the REST CRUD would leave stored rules still enforcing (or, worse, still denying) |
| Rule CRUD | Each `RulesController` callback | Top of each callback (returns `WP_Error`) **and** top of `RuleRepository::create/update/delete` (defence in depth; repository is also the validation contract holder) | Gating `register_routes()` would delete the routes and produce 404s instead of a clear lockout error |
| Rollback | `RollbackService::rollback()` | Top of `RollbackService::rollback()` **and** `AuditController::rollback()` | `audit/{id}/rollback` is directly callable by any `manage_options` holder |
| Audit reporting | `AuditLogger::get_entries()`, `get_entry_status()`, `get_entry()` | `AuditController::list_entries()` / `get_entry()` | Do **not** gate `AuditLogger::log()` (Core writes) |
| Attribution read | `AttributionResolver::get_all_attributions()` | `AttributionController::list_attribution()`; **not** the resolver (Core callers) | Gating the resolver breaks `CapabilitiesController` and `MatrixController` |
| Attribution reconcile | `AttributionResolver::reconcile_all()` | `AttributionController::reconcile()`; scheduled path in `Plugin::post_upgrade_reconcile()`; `AttributionResolver::reconcile_all_scheduled()` | `Activator::activate()` also calls `reconcile_all()` — activation must keep working |
| Baseline override | `CoreBaselineReference::override_entry()`, `add_manual_entry()` | `AttributionController::override_baseline_entry()` / `add_baseline_entry()` | Repository-level gate would block `maybe_recover_baseline()` if it ever writes |
| L1 tracking | `SnapshotManager::before/after_plugin_activate|deactivate` | Inside each callback (they are registered at file scope, before `plugins_loaded`) | Boot-time gating at line 140 would need the constant, which *is* available; either is acceptable, but callback-level gating also covers late-registered hooks |
| L2 tracking | `BacktraceTracker::observe_roles_option_write()` | `Plugin::init()` before `BacktraceTracker::init()` | The filter runs during **any** role write, including `RolesController` and third-party plugins |

### 6.3 Direct PHP invocation paths

| Path | Reaches | Guarded today? |
| --- | --- | --- |
| `RolesController::create_role()` → `AuditLogger::log()`, `AttributionResolver::record_arm_created_role()`, `OwnedRoleRegistry::register()` | Core + Pro writers | No licence check (and none recommended at `log()`) |
| `MatrixController::bulk_update()` → `AuditLogger::log()`, attribution | Core + Pro writers | Same |
| `AuditController::rollback()` → `RollbackService::rollback()` | Pro state restoration | **No** |
| `RulesController::create/update/delete()` → `RuleRepository` | Pro writes | **No** |
| `Plugin::post_upgrade_reconcile()` → `AttributionResolver::reconcile_all()` | Pro derived data | **No** (only `wp_doing_cron()` + schema guards) |
| `AttributionResolver::reconcile_all_scheduled()` via `arm_daily_cleanup` | Pro derived data | **No** |
| `Cleanup::run()` via `arm_daily_cleanup` | Deletes Pro rows | **No** (correctly: retention ≠ enforcement) |
| `Activator::activate()` | Schema + Pro seed | **No** (must stay that way) |
| Any third-party plugin calling `update_option('wp_user_roles', …)` | `BacktraceTracker::observe_roles_option_write()` | **No** |

---

## 7. REST API Enforcement Map

Namespace: `synergy-role-manager/v1` (`RestServer::NAMESPACE_V1`, `src/Rest/RestServer.php:19`).
**All 24 method/route entries** use the same permission callback
`array( RestServer::class, 'check_permission' )`, which returns
`current_user_can( ARM_REQUIRED_CAPABILITY )` i.e. `current_user_can('manage_options')`
(`RestServer.php:33–35`). No route has any other authorization, and **no route has any licence
check**.

> **Direct-call bypass is confirmed.** Nothing in the stack inspects the licence. A `manage_options`
> holder (or anything with that capability) can `POST wp-json/synergy-role-manager/v1/audit/1/rollback`
> or create a deny rule with a plain HTTP client, bypassing the React app entirely.

| # | Route | Method | Callback | Permission callback | R/W | Underlying service | Bypassable without UI | Required licence enforcement point | Expected behaviour when unlicensed |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 1 | `/roles` | GET | `RolesController::list_roles` | `check_permission` | R | `wp_roles()`, `count_users()` | Yes | None (Core) | 200 |
| 2 | `/roles` | POST | `create_role` | `check_permission` | W | `add_role`, registry, audit, attribution | Yes | None (Core) | 200/201; side-effect writers unchanged |
| 3 | `/roles/{role_key}` | GET | `get_role` | `check_permission` | R | `get_role()` | Yes | None | 200 |
| 4 | `/roles/{role_key}` | PUT | `update_role` | `check_permission` | W | roles API, audit, attribution | Yes | None | 200 |
| 5 | `/roles/{role_key}` | DELETE | `delete_role` | `check_permission` | W | roles API, audit | Yes | None | 200 |
| 6 | `/capabilities` | GET | `CapabilitiesController::list_capabilities` | `check_permission` | R | `wp_roles()`, attribution read | Yes | None (Core) | 200, or 503 only if attribution storage is genuinely unreadable |
| 7 | `/matrix` | GET | `MatrixController::get_matrix` | `check_permission` | R | `wp_roles()`, attribution read | Yes | None | 200 |
| 8 | `/matrix/bulk` | POST | `bulk_update` | `check_permission` | W | roles API, audit, attribution | Yes | None | 200 |
| 9 | `/attribution` | GET | `AttributionController::list_attribution` | `check_permission` | R | `get_all_attributions()` | Yes | Callback | `WP_Error` `arm_license_required` (403 per PO-1) |
| 10 | `/attribution/reconcile` | POST | `reconcile` | `check_permission` | W | `ensure_schema`, `maybe_recover_baseline`, populate/coverage/reconcile | Yes | Callback | `WP_Error` 403 |
| 11 | `/attribution/baseline` | GET | `list_baseline` | `check_permission` | R | `get_all_baseline_entries()` | Yes | Callback | `WP_Error` 403 |
| 12 | `/attribution/baseline` | POST | `add_baseline_entry` | `check_permission` | W | `add_manual_entry()` | Yes | Callback | `WP_Error` 403 |
| 13 | `/attribution/baseline/{id}/override` | POST | `override_baseline_entry` | `check_permission` | W | `override_entry()` | Yes | Callback | `WP_Error` 403 |
| 14 | `/audit` | GET | `AuditController::list_entries` | `check_permission` | R | `AuditLogger::get_entries()` | Yes | Callback | `WP_Error` 403 |
| 15 | `/audit/{id}` | GET | `get_entry` | `check_permission` | R | `get_entry_status()` | Yes | Callback | `WP_Error` 403 |
| 16 | `/audit/{id}/rollback` | POST | `rollback` | `check_permission` | W | `RollbackService::rollback()` | Yes | Callback **and** service | `WP_Error` 403 (never 400 — that would claim invalid input) |
| 17 | `/rules/meta` | GET | `RulesController::get_meta` | `check_permission` | R | constants | Yes | Callback | `WP_Error` 403 |
| 18 | `/rules` | GET | `list_rules` | `check_permission` | R | `RuleRepository::get_all()` | Yes | Callback | `WP_Error` 403 |
| 19 | `/rules` | POST | `create_rule` | `check_permission` | W | `RuleRepository::create()` + audit | Yes | Callback **and** repository | `WP_Error` 403 |
| 20 | `/rules/{id}` | GET | `get_rule` | `check_permission` | R | `RuleRepository::find()` | Yes | Callback | `WP_Error` 403 |
| 21 | `/rules/{id}` | PUT | `update_rule` | `check_permission` | W | `RuleRepository::update()` | Yes | Callback **and** repository | `WP_Error` 403 |
| 22 | `/rules/{id}` | DELETE | `delete_rule` | `check_permission` | W | `RuleRepository::delete()` + audit | Yes | Callback **and** repository | `WP_Error` 403 |
| 23 | `/settings` | GET | `SettingsController::get_settings` | `check_permission` | R | `arm_settings` | Yes | None | 200 |
| 24 | `/settings` | PUT | `update_settings` | `check_permission` | W | `update_option` + read-back verify | Yes | None (see U4) | 200 |

**HTTP status guidance (recommendation).** `402 Payment Required` is semantically precise for
"licence required" but is unusual in the WP REST ecosystem and some proxies rewrite it. `403` with a
dedicated error code (`arm_license_required`) preserves the existing security contract
(`check_permission` still returns 401/403 for missing capability) and is distinguishable from
`arm_rollback_failed` / `arm_rule_invalid`. Existing status semantics — 400 validation, 403
forbidden, 404 missing, 409 conflict, 500 write failure, 503 storage failure — must not be collapsed
by the licence check. **PO decision PO-1.**

**Do not** add the licence check to `RestServer::check_permission()`. That single callback serves all
24 entries, including the Core ones; gating it would take role management offline, violating §3 of
the mission.

---

## 8. Background Execution and Hook Map

| Hook / event | Registrant | Callback | Classification | Licence enforcement |
| --- | --- | --- | --- | --- |
| `activate_plugin` (prio 1) | `SnapshotManager::boot_early_hooks()` (plugin file, line 140) | `before_plugin_activate()` | Pro | Guard inside the callback |
| `activated_plugin` (prio 999) | same | `after_plugin_activate()` | Pro | Guard inside the callback |
| `deactivate_plugin` (prio 1) | same | `before_plugin_deactivate()` | Pro | Guard inside the callback |
| `deactivated_plugin` (prio 999) | same | `after_plugin_deactivate()` | Pro | Guard inside the callback |
| `plugins_loaded` | `synergy-role-manager.php:134` | `Plugin::instance()` | Core (boot seam) | Consult licence here for Pro registrations |
| `init` | `Plugin::init()` | `load_textdomain()` | Core | None |
| `rest_api_init` | `Plugin::init()` | `RestServer::register_routes()` | Mixed | No — per-callback instead |
| `admin_menu`, `admin_enqueue_scripts` | `AdminMenu::init()` | `register_menu()`, `enqueue_assets()` | Core | None |
| `pre_update_option_{wp_user_roles}` (prio 10) | `BacktraceTracker::init()` | `observe_roles_option_write()` | Pro | Gate the registration in `Plugin::init()` |
| `map_meta_cap` (prio 99) | `RuleEngine::init()` | `filter_map_meta_cap()` | Pro | Gate the registration in `Plugin::init()` |
| `arm_daily_cleanup` (daily cron) | `Plugin::init()` (registers), `wp_schedule_event` | `Cleanup::run()` | Mixed | **No** — retention must keep working |
| `arm_daily_cleanup` (daily cron) | `AttributionResolver::init()` | `reconcile_all_scheduled()` | Pro | Guard at the callback (it is cron-reachable without any user) |
| `upgrader_process_complete` (10, 2) | `Plugin::init()` | `Plugin::after_upgrade()` | Pro-adjacent | May stay: it only schedules |
| `arm_post_upgrade_reconcile` (one-shot) | `Plugin::init()` | `Plugin::post_upgrade_reconcile()` | Pro | Guard at the callback, after the existing `wp_doing_cron()` and schema checks |
| `register_activation_hook` | plugin file | `Activator::activate()` | Core (seeds Pro data) | **No** — see U3/PO-5 |
| `register_deactivation_hook` | plugin file | `Deactivator::deactivate()` | Core | None |

**Background bypass risks (verified).**

1. `arm_daily_cleanup` is scheduled unconditionally at `plugins_loaded`, on the **front end too**, so
   the attribution reconciliation runs on unlicensed sites unless the callback is guarded.
2. `arm_post_upgrade_reconcile` is guarded only by `wp_doing_cron()`; a licence check is needed in
   addition, otherwise a plugin update re-seeds Pro derived data on an unlicensed install.
3. `SnapshotManager` hooks are registered at **plugin file scope**, before `plugins_loaded` — a
   licence decision cannot be deferred to `Plugin::init()` for these four hooks; they must consult
   `LicenseManager::is_active()` inside the callbacks (the constant is defined by then).
4. `Cleanup::run()` deletes Pro rows. This is a data-lifecycle operation, **not** enforcement. A
   lapsed licence must not be allowed to turn retention into "erase Pro data" (§10).

---

## 9. Frontend Licensing Impact

### 9.1 Current state

- The SPA is mounted on `#arm-root` (`AdminMenu::render_page()`), built from `dist/app.js`, and
  receives `ARM_CONFIG` through `wp_localize_script` with exactly: `restUrl`, `nonce`, `locale`,
  `isRtl`, `adminUrl`, `currentUser{id,name}` (`AdminMenu.php:60–77`).
- **There is no licence signal in `ARM_CONFIG`.** The frontend cannot know licence state through any
  channel today. Any locked/unlocked UI therefore requires a server-provided flag — the only existing
  localisation point is `ARM_CONFIG`.
- Routes (`assets/src/App.js` → `HashRouter` → `AppLayout`) render pages from
  `assets/src/pages/`: `DashboardPage`, `RolesPage`, `MatrixPage`, `AttributionPage`, `AuditPage`,
  `RulesPage`, `SettingsPage`, `UserGuidePage`.
- Client API surface is centralised in `assets/src/api/endpoints.js` (`rolesApi`, `capabilitiesApi`,
  `matrixApi`, `attributionApi`, `auditApi`, `rulesApi`, `settingsApi`); transport and error
  normalisation in `assets/src/api/client.js`, which rejects with `{ status, message }`.

### 9.2 What must display a locked state when unlicensed

| Surface | Page / component | Recommended presentation |
| --- | --- | --- |
| Rules builder (create/edit/delete, condition editor) | `pages/RulesPage.js`, `components/rules/RuleFormDialog.js`, `components/rules/ConditionEditor.js` | Replace the builder with an inline "requires an active licence" panel; keep read-only listing **only if** PO-2 says so; disable save/delete |
| Audit log + rollback action | `pages/AuditPage.js` | Locked panel; the rollback action must never be offered (server returns 403 anyway) |
| Attribution + baseline override | `pages/AttributionPage.js` | Locked panel |
| Dashboard cards that surface Pro metrics | `pages/DashboardPage.js` | Hide Pro cards; leave Core counts |
| Settings — retention/tracking knobs | `pages/SettingsPage.js` | Read-only or locked (PO-4) |
| Navigation entries | `components/layout/AppLayout.js` | Keep the menu visible but add a lock affordance; hiding entries entirely loses discoverability |

### 9.3 Rules for the frontend

- **Locked UI is usability only.** Every Pro action must still be refused server-side. A locked
  button is not enforcement.
- Error handling must stay honest: `client.js` already normalises `{ status, message }`; a 403 with
  `message` = the translated licence text renders correctly with no transport changes.
- **i18n/RTL:** new strings must go through `assets/src/i18n/index.js` with keys in **both** locales
  (the repo already enforces translation parity through
  `tests/phpunit/TranslationContractsTest.php` and the Cypress guide/settings specs). Because RTL is
  scoped to `#arm-root` (`App.js` sets `dir`/`lang` there, deliberately **not** on `<html>`), a
  licence panel needs no direction-specific CSS; it inherits `direction` from `LanguageContext`.
- Sending licence state must be a **boolean derived on the server** from
  `LicenseManager::is_active()` — never a client-computed or cached value, and never the hash or
  licence file path.

---

## 10. Data Preservation Analysis

### 10.1 Persistent data inventory

| Store | Type | Owner | Contains |
| --- | --- | --- | --- |
| `{prefix}arm_core_baseline` | table | Pro (with Core activation capture) | Baseline reference rows: `item_type`, `item_key`, `role_key`, `item_hash`, `is_core`, `source`, `confidence`, manual overrides |
| `{prefix}arm_snapshots` | table | Pro (L1 tracking) | Plugin activate/deactivate before/after role states |
| `{prefix}arm_source_attribution` | table | Pro (attribution) | Resolved provenance per identity, confidence, layer, manual override flag |
| `{prefix}arm_backtrace_log` | table | Pro (L2 tracking) | Caller file/plugin per role/capability mutation |
| `{prefix}arm_audit_log` | table | Pro reporting / Core integrity | Before/after state, actor, IP, rollback status |
| `{prefix}arm_rules` | table | Pro | Conditional rules + conditions JSON |
| `arm_settings` | option | Core/Mixed | `backtrace_log_retention_days`, `snapshot_retention_days`, `enable_backtrace_tracking` |
| `arm_db_version` | option | Core | Schema version (`1.1.4`) |
| `arm_baseline_captured` | option | Core/Pro | One-time baseline flag |
| `arm_owned_roles` | option | Core | Ownership/adoption ledger + generation evidence |
| `arm_schema_error` | option | Core | Last schema-repair diagnostic |
| `wp_user_roles` (core) | option | WordPress | **Roles and capabilities** — the actual product data |
| `arm_*` transients | transient | Pro | Pending snapshot state between before/after hooks |

### 10.2 Mandatory behaviour when inactive — mapped to code

| Requirement | Mechanism that already satisfies it | Residual risk |
| --- | --- | --- |
| Do not delete Pro data | No code path deletes tables/rows on licence loss. `uninstall.php` is the only dropper, `Cleanup::run()` is retention-driven | A future "enforcement" that calls `Cleanup` or a new purge would break this — explicitly forbidden |
| Do not modify Pro records merely because inactive | Nothing writes on licence state today | Gate must **deny execution**, never "mark inactive" columns (e.g. flipping `arm_rules.is_active` would alter data) |
| Do not delete roles/capabilities | Roles live in `wp_user_roles`; no licence-linked deletion exists | Rule-engine shutdown must not cascade into cap removal (it never does — `RuleEngine` only filters at check time) |
| Do not modify user-role assignments | No licence-linked path | — |
| Do not destroy conditional rules | `arm_rules` untouched by any lapse path | `RuleEngine` must be **skipped**, not `RuleRepository`-cleaned |
| Do not erase attribution/tracking history | `arm_source_attribution`, `arm_backtrace_log`, `arm_snapshots` untouched | `Cleanup` may prune by retention — correct and unrelated to licence |
| Do not erase audit/rollback history | `arm_audit_log` untouched; `Cleanup` deliberately never prunes it (documented in `Cleanup.php` header) | Keep that exception under all licence states |
| Prevent unauthorized Pro operations | **Missing today** (§6, §7) | This is the entire implementation gap |
| Keep Core operational | Core controllers have no licence dependency | Careful: `capabilities`/`matrix` return 503 if attribution storage is unreadable — do **not** implement licence gating by revoking DB access |

### 10.3 Shared infrastructure where careless enforcement is destructive

1. **`AuditLogger::log()`** — called from `RolesController::create_role/update_role/delete_role`,
   `MatrixController::bulk_update` and `RulesController::delete_rule`. Gating it would silently stop
   Core mutations being auditable, and (worse) would leave role changes unrecorded *precisely when a
   customer might need them*. **Never gate the write path.**
2. **`AttributionResolver::record_arm_created_role()`** — called from `RolesController::create_role()`.
   Gating it means role creation either fails or silently loses provenance. Since `create_role()`
   already rolls the role back when ownership evidence cannot be persisted, a *thrown* exception from
   a gated resolver would **delete a freshly created role**. This is the single most dangerous
   placement in the codebase.
3. **`Core\ProtectedTargets` / `RuleRepository::PROTECTED_CAPABILITIES`** — the lockout guard.
   `RuleRepository::PROTECTED_CAPABILITIES = ProtectedTargets::PROTECTED_CAPABILITIES` (AUD-23
   unification). Gating either class would remove a safety policy used by **Core** matrix writes.
4. **`Core\OwnedRoleRegistry`** — required by `create_role()`, `bulk_update()` and
   `RollbackService`. Must stay available in all licence states.
5. **`Core\Database`** — schema for both Core and Pro. Gating it would break the whole plugin.
6. **`wp_user_roles` filter (`BacktraceTracker`)** — runs during *third-party* role writes. Gating it
   by removing the filter is safe (it only observes); gating it by throwing is not.

**No schema change is required** for licensing, and none is proposed. If a future requirement needs
one (e.g. per-feature entitlements), it must be recorded as a Product Owner decision (PO-3) rather
than implemented speculatively.

---

## 11. Selective Encoding Compatibility Analysis

### 11.1 Encoding objectives vs. the observed architecture

| Objective | Feasibility | Evidence |
| --- | --- | --- |
| Encode only one or two PHP files | **Yes** | 28 classes; several are single-entry Pro services (§12) |
| Keep `synergy-role-manager.php` readable | **Yes** | Already the Gate host; no encoding needed |
| Keep `LicenseManager.php` readable | **Yes** | It is a 3-line constant reader; encoding it would hide the interface the mission requires to stay maintainable |
| Keep the RTL licence file unmodified/unencoded | **Yes** | Vendor artifact, already encoded; hash-pinned |
| Keep Core infrastructure readable | **Yes** | Core classes are never encoding candidates |
| No whole-directory encoding | **Yes** | PSR-4 is per-class; nothing requires directory-level packaging |
| No unreliable dependencies | **Conditional** — see 11.6 (autoloader regeneration) | `optimize-autoloader: true` |
| Support upgrades/future development | **Yes**, with the release rule that encoded files are re-released, not hot-patched | — |

### 11.2 Composer PSR-4 and class resolution

- `composer.json`: `"autoload": { "psr-4": { "SynergyRoleManager\\": "src/" } }`, `"optimize-autoloader": true`, PHP `>=8.2`.
- `vendor/composer/autoload_psr4.php:9`: `'SynergyRoleManager\\' => array($baseDir . '/src')`.
- `vendor/composer/autoload_classmap.php`: one entry per class with an absolute path
  (`'SynergyRoleManager\\Admin\\AdminMenu' => $baseDir . '/src/Admin/AdminMenu.php'`, etc.).
- Fallback autoloader in `synergy-role-manager.php:63–83` resolves `SynergyRoleManager\X\Y` →
  `src/X/Y.php` and `require`s it if present.

**Implication.** Encoding preserves the file path and the class name (ionCube encodes the *body*, not
the class identity). Therefore:
- the PSR-4 map still resolves,
- an existing classmap entry still points at a valid path,
- the fallback autoloader still works.

### 11.3 PHP version, namespaces, strict types

- Plugin requires PHP 8.2; ionCube Loader for 8.2 is available from the vendor. **[Inference — the
  loader version must be confirmed with the encoder before release.]**
- No `declare(strict_types=1)` anywhere, so encoded files will not change coercion behaviour.
- Namespaces are file-local and unaffected.

### 11.4 File loading order

- Encoded candidates are autoloaded lazily on first use, exactly like today. `Plugin::init()` is the
  first touch point for `RuleEngine` and `BacktraceTracker`; `AuditController::rollback()` for
  `RollbackService`. No file is `require_once`d manually except the licence file. **Nothing in the
  bootstrap changes.**

### 11.5 Reflection, serialization, DI, hooks

- `ReflectionClass` is used **only** in the Gate, on the licence class — not on any candidate.
- No serialization of plugin objects (only arrays/JSON in DB columns).
- No DI container; all static call sites, resolved by name at runtime → encoding-safe.
- Hook callbacks are `array( __CLASS__, 'method' )` / `array( '\SynergyRoleManager\X', 'method' )`
  — string class names, resolved through the autoloader. Encoding-safe.
- `AuditLogger::log()` stores JSON, not objects. Encoding-safe.
- Error handling relies on `error_log()` and exceptions (`Database` throws in places). Encoding does
  not change exception class names.

### 11.6 Autoloader sequencing — the one real encoding constraint

`composer dump-autoload -o` (which `optimize-autoloader` implies at release time) **parses** source
files with PHP's tokenizer to build the classmap. An ionCube-encoded file contains a binary blob after
the `?>` marker; tokenising it is not guaranteed to succeed.

**Required release order (recommendation, no change made now):**

1. `composer install --no-dev --optimize-autoloader` (or `composer dump-autoload -o`) on the
   **readable** sources.
2. **Then** encode the two selected files in place.
3. Verify `vendor/composer/autoload_classmap.php` still contains both classes pointing at the encoded
   paths (the map is a path table, not code).
4. Package without re-dumping.

If a future build must re-dump after encoding, fall back to PSR-4 resolution for those two classes
(standard autoloader, not classmap-authoritative). This is a packaging rule, not an architectural one.

### 11.7 Encoder behaviour to verify before release

| Question | Why it matters |
| --- | --- |
| Does the encoder preserve `final`/visibility? | `RollbackService` is a plain class; `RuleEngine` is instantiated statically — either would survive, but confirm |
| Does it preserve default parameter values and type hints? | `rollback( int $audit_id ): array` is called by `AuditController` |
| Does it emit output on include? | The current failure mode of `LicenseManager` (LM-3) — an encoded file must not echo |
| Does it require a loader version bound to PHP 8.2? | Hosting compatibility |
| Does it allow later obfuscation of *new* files without re-keying existing ones? | Future Pro features |

---

## 12. Recommended Minimal Encoding Set

### 12.1 Primary recommendation — two files

| # | File | Class | Size | Why it is exclusively Pro | Self-contained? | Direct dependencies | Indirect dependencies | Public surface | Autoload | Independently encodable? |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 1 | `src/Audit/RollbackService.php` | `SynergyRoleManager\Audit\RollbackService` | 643 lines | Only reachable from `POST /audit/{id}/rollback`; no Core caller; docblock limits scope to role/capability state | **Yes** — one public static entry `rollback(int): array`; all helpers private | `AuditLogger`, `OwnedRoleRegistry`, WordPress roles API, `__()` | `arm_audit_log`, `wp_user_roles`, `arm_owned_roles` | `rollback()` only | PSR-4 (`src/Audit/`) | **Yes** |
| 2 | `src/Rules/RuleEngine.php` | `SynergyRoleManager\Rules\RuleEngine` | 575 lines | Pure Pro enforcement; nothing in Core calls it; its removal only stops rules applying | **Yes** — `init()` registers one filter; `filter_map_meta_cap()` is the public callback | `Database`, `IpHelper` (both read-only helpers), WordPress user/cap APIs | `arm_rules`, `ARM_DISABLE_RULES` | `init()`, `filter_map_meta_cap()` | PSR-4 (`src/Rules/`) | **Yes** |

**Justification.** Both are the *implementation* of a Pro capability, not its *orchestration*. Their
callers (`AuditController::rollback()`, `Plugin::init()`) are readable and stay readable, so the
licence check is visible and auditable. Together they are the two files a competitor would most want
to read (state-restoration logic and the authorization decision), which is exactly the commercial
value selective encoding is meant to protect.

### 12.2 Alternative single-file option

If the Product Owner insists on **one** file, encode **`src/Audit/RollbackService.php` only**.
Rationale: `RuleEngine` is the more security-sensitive of the two — if an encoded `RuleEngine` ever
misbehaves, diagnosis requires re-encoding, whereas rollback failures are contained behind one
endpoint. Conversely, `RuleEngine` is the more commercially sensitive. **PO-6.**

### 12.3 Explicitly excluded from encoding

| File | Why not |
| --- | --- |
| `synergy-role-manager.php` | Must remain readable: Gate, constants, hook wiring. Standing rule. |
| `src/License/LicenseManager.php` | The readable licensing interface must stay independently maintainable. Standing rule. |
| `RTL_License_255c7cbb4a805598.php` | Vendor artifact, hash-pinned, unmodified. Standing rule. |
| `src/Core/Plugin.php` | It is where enforcement is wired. Encoding it hides the enforcement decision. |
| `src/Rest/*` controllers | Enforcement lives here and must be reviewable. |
| `src/Audit/AuditLogger.php` | Core-called write path must stay readable/debuggable. |
| `src/Tracking/AttributionResolver.php` | Contains Core-called methods (`record_arm_created_role`). Encoding would opaque a Core dependency. |
| `src/Core/*` (Database, OwnedRoleRegistry, ProtectedTargets, InputValidator, Identity, IpHelper, Activator, Cleanup, Deactivator) | Core infrastructure. |
| `src/Rules/RuleRepository.php` | Contains validation + `PROTECTED_CAPABILITIES`, which Core paths consume; keep readable. It is a viable *third* candidate only if the set is ever expanded. |
| `uninstall.php`, tests, assets, dist | Out of scope / must stay readable. |

### 12.4 Minimum refactoring needed

**None is strictly required** for the two-file plan. Two optional hardening moves, both deferred:

1. If `RuleEngine` is encoded, consider making the *guard* explicit in `Plugin::init()`:
   `if ( \SynergyRoleManager\Licensing\LicenseManager::is_active() ) { RuleEngine::init(); }`. This
   keeps the decision readable while the implementation is opaque. (Not implemented in this audit.)
2. If `AttributionResolver` is ever a candidate, first split the Core-called writer
   (`record_arm_created_role`) into a readable class. **Not recommended now** — it is refactoring
   without a demonstrated need.

### 12.5 Blockers

| Blocker | Impact | Resolution |
| --- | --- | --- |
| ionCube Loader availability on customer hosts | Encoded files (and the existing licence file) will not run; the current stub `exit(199)`s the entire site | Hosting requirement + a pre-release check that `extension_loaded('ionCube Loader')` |
| Autoloader must be dumped before encoding (§11.6) | Packaging-step constraint | Release checklist |
| Encoded files cannot be patched in the field | Every bug fix in those two files = re-encode + release | Accepted trade-off; keep the set at two |
| No licence enforcement exists to gate the encoded files | Encoding now would protect unenforced code | Implement enforcement **before** encoding |

---

## 13. Files That Must Remain Readable

| File | Reason |
| --- | --- |
| `synergy-role-manager.php` | Gate authority, constants, autoload decision, hook registration, early tracker boot |
| `src/License/LicenseManager.php` | The single readable licensing interface (after LM-1..LM-3 are fixed) |
| `RTL_License_255c7cbb4a805598.php` | Vendor file; unmodified by rule (already encoded by vendor) |
| `src/Core/Plugin.php` | Boot seam; future enforcement wiring |
| `src/Rest/RestServer.php` + all seven controllers | Server-side enforcement points must be reviewable |
| `src/Audit/AuditLogger.php` | Core-called write path |
| `src/Tracking/AttributionResolver.php` | Core-called writer present |
| `src/Core/ProtectedTargets.php` | Lockout safety policy |
| `src/Core/OwnedRoleRegistry.php` | Ownership evidence used by Core CRUD |
| `src/Core/Database.php` | Schema lifecycle + recovery diagnostics |
| `src/Core/InputValidator.php`, `Identity.php`, `IpHelper.php` | Shared pure helpers |
| `src/Core/Activator.php`, `Cleanup.php`, `Deactivator.php` | Lifecycle |
| `src/Rules/RuleRepository.php` | Validation contract + shared protected-capability constant |
| `uninstall.php` | Data-removal contract |
| `tests/**`, `assets/**`, `dist/**` | Not PHP implementation; must stay debuggable |

---

## 14. Future Extensibility and Development Convention

The intended architecture stays at three layers and nothing more:

```
Official RTL Gate            (synergy-role-manager.php)  → validates
LicenseManager::is_active()  (src/Licensing/)            → exposes validated status
Pro services + boundaries    (controllers / services)    → enforce
```

**No `FeatureGate` class. No feature-permission registry** (the licence is all-or-nothing; a registry
would add a layer with no demonstrated requirement — see PO-3).

### 14.1 Developer checklist for a new feature

1. **Classify per operation, not per file.** If one class serves both, split enforcement by method.
   Ask: *does the plugin's core role/capability management depend on this?* If yes → Core (never
   gated). If it only adds analysis, automation, reporting or restored history → Pro.
2. **Write the plan for a licence lapse before writing code.** Exactly which calls stop, which keep
   running, and which data is preserved?
3. **Find the server-side boundary.** For REST, the callback. For hooks/cron, the callback. For
   services, the public method. Never the React layer, never `permission_callback` of a shared
   permission function.
4. **Enforce with one line, at the boundary:**
   `if ( ! \SynergyRoleManager\Licensing\LicenseManager::is_active() ) { … }` returning
   `new WP_Error('arm_license_required', __('…'), array('status' => 403))` from REST, or an early
   `return` from a hook/service.
5. **Never re-implement validation.** Do not check the class, file, hash or `isActive()` — only
   `LicenseManager::is_active()`.
6. **Never delete or mutate data on lapse.** Deny execution; leave rows untouched. Never flip
   `is_active`-style columns as an enforcement mechanism.
7. **Never gate a Core-called writer** (`AuditLogger::log`, `AttributionResolver::record_arm_created_role`,
   `OwnedRoleRegistry`, `ProtectedTargets`, `Database`, `InputValidator`, `Identity`, `IpHelper`).
8. **Frontend:** add a boolean `licenseActive` to `ARM_CONFIG` (from `LicenseManager::is_active()`)
   and render a locked state; treat it as usability only. Add strings to both locales.
9. **Keep the file encode-eligible:** one clear public entry point, no reflection on it, no
   Core callers, dependencies only on other readable classes/pure helpers.
10. **Test both states:** licensed path behaves exactly as today; unlicensed path refuses the Pro
    operation and leaves data + Core untouched.
11. **If enforcement changes stored state at all — stop.** It is not enforcement, it is a data
    migration, and it needs a PO decision.

### 14.2 Where to put the check (decision table)

| New capability is… | Put the check… |
| --- | --- |
| a REST feature | at the top of each new controller callback (Core routes untouched) |
| a service used only by Pro routes | at the top of the service method (defence in depth) |
| a WordPress/WooCommerce hook handler | inside the callback, before any side effect |
| a cron/background job | inside the callback, before any write |
| a boot-time subsystem | in `Plugin::init()`, and also inside callbacks registered earlier (e.g. `SnapshotManager`) |
| a Core-adjacent writer | **don't** — redesign the boundary first |

---

## 15. Existing Test Coverage

**Harness.** PHPUnit 9.6 (`composer.json` `require-dev`), bootstrap `tests/phpunit/bootstrap.php`,
suite `main` over `tests/phpunit` (`phpunit.xml`), with `failOnRisky` and `failOnWarning` enabled.
**51 PHPUnit test files.** The bootstrap provides doubles for `register_rest_route` (records every
route, enabling route/authorization audits), `current_user_can` (driven by
`$GLOBALS['arm_test_user_capabilities']`), `dbDelta`, options, cron, transients, `wp_roles()`,
`add_role`/`get_role`, `count_users`, `WP_User_Query`, `WP_REST_Request`/`Response`/`Error`/`User`.
**There is no shim for `SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE` and no test that defines it.**

### 15.1 Tests relevant to the licensing work (verified by filename + suite purpose)

| Area | Existing tests |
| --- | --- |
| Core role management | `RoleDiscoveryContractTest`, `RolesUpdateContractTest`, `RoleCountAggregationTest`, `RoleCreateOwnershipContractTest`, `MatrixBulkUpdateContractTest`, `MatrixResponseContractTest`, `PermissionMatrixContractTest` |
| Capability management | `InputValidationContractTest`, `MatrixBulkUpdateContractTest`, `CanonicalCoreTemplateTest` |
| Ownership / role creation safety | `OwnedRoleRegistryTest`, `OwnershipGateTest`, `RoleCreateOwnershipContractTest`, `LifecycleReconciliationTest` |
| Attribution | `AttributionCoverageContractTest`, `AttributionEvidenceTest`, `AttributionRestContractTest`, `AttributionSeedTest`, `BacktraceAttributionTest`, `BaselineCaptureSemanticsTest`, `BaselineHelperCompatibilityTest`, `BaselineRecoveryTest`, `BaselineValueContractTest`, `LegacyBaselineOverrideContractTest`, `MetadataConsistencyTest`, `OriginDisplayContractTest`, `RoleCreateAttributionContractTest` |
| Tracking | `SnapshotManagerTest`, `BacktraceAttributionTest`, `BaselineCaptureSemanticsTest` |
| Audit | `AuditEntriesContractTest`, `AuditRestEndpointsContractTest`, `DeleteRuleAuditTest` |
| Rollback | `RollbackIntegrityTest`, `RollbackOwnershipTest`, `RollbackProtectionTest`, `RollbackRestStatusContractTest` |
| Conditional rules | `RuleEngineTest`, `RuleEngineStorageFailureTest`, `RuleRepositoryTest`, `RuleRepositoryGetAllContractTest`, `RulesControllerContractTest`, `DeleteRuleAuditTest`, `RulesControllerContractTest` |
| REST API security | `RestAuthorizationContractTest` (drives the recorded route table), `RulesControllerContractTest`, `AttributionRestContractTest`, `AuditRestEndpointsContractTest`, `RollbackRestStatusContractTest` |
| Bootstrap / lifecycle | `LifecycleReconciliationTest`, `UninstallContractTest`, `SchemaRecoveryTest`, `SchemaColumnGuardTest`, `SchemaIndexLimitTest` |
| Schema / autoload adjacent | `SchemaColumnGuardTest`, `SchemaIndexLimitTest`, `IdentityHashContractTest`, `IpHelperTest` |
| i18n contracts | `TranslationContractsTest` |
| React UI states | Cypress component: `App.cy.js`, `AppLayout.cy.js`, `AttributionPage.cy.js`, `ConditionEditor.cy.js`, `PageHeader.cy.js`, `ResponsiveTable.cy.js`, `RuleFormDialog.cy.js`, `SettingsPage.cy.js`, `SourceChip.cy.js`, `StateViews.cy.js`, `UserGuidePage.cy.js`, `matrixModel.cy.js` (12 specs) |
| React end-to-end | Cypress e2e: `attribution`, `audit-rollback`, `dashboard`, `user-guide`, `admin-shell`, `responsive-tables`, `matrix-grid`, `roles-crud`, `rule-builder`, `settings` (10 specs) |

### 15.2 Actual licence coverage

| Scenario | Covered today |
| --- | --- |
| Any licence-active assertion | **No** |
| Any licence-inactive assertion | **No** |
| Gate behaviour (missing class/file/hash/false) | **No** PHPUnit coverage — the Gate is file-scope code in the entry file, not a class, so it is not unit-testable as written |
| `LicenseManager::is_active()` | **No** |
| REST behaviour when unlicensed | **No** |
| Data preservation on lapse | **No** |

**Conclusion:** existing coverage is strong for Core correctness and REST authorization
(`RestAuthorizationContractTest` already enumerates routes through the `register_rest_route` shim —
the natural home for a licence assertion), but **licence coverage is zero**.

---

## 16. Required Additional Tests

All are **proposed**; none was written (read-only mission). Follow the existing conventions: one file
per concern in `tests/phpunit/`, `test_reset()` between tests, `$GLOBALS['arm_test_*']` fixtures, no
new WP dependencies.

### 16.1 Licence-state matrix (`LicenseManagerContractTest`)

| Case | Setup | Expectation |
| --- | --- | --- |
| Constant undefined | do not define | `is_active() === false` (must not warn/notice) |
| Constant `true` | `define(..., true)` | `true` |
| Constant `false` | `define(..., false)` | `false` |
| Constant truthy-but-not-true (`1`, `'1'`, `'yes'`) | define accordingly | `false` — strict `=== true` |
| Constant defined twice | attempt redefinition | no fatal/notice in the Gate (documented behaviour) |

> The constant is defined once per process, so these cases need **separate processes** (`@runInSeparateProcess`)
> or a documented shim. This constraint must be recorded because it affects how the suite is structured.

### 16.2 Gate scenarios (`RtlGateContractTest` — requires extracting the Gate into a testable form, PO-7)

- Valid active licence → constant `true`.
- Valid-but-inactive (`isActive()` returns `false`/`'1'`) → `false`.
- Missing licence file → `false`, no fatal.
- Missing licence class → `false` (note `class_exists(..., false)`).
- Hash mismatch (tampered file) → `false`.
- `ReflectionException` path → `false`.
- ionCube-loader-absent behaviour → documented as a deployment check, not a unit test (`exit(199)`
  cannot be unit-tested meaningfully).

### 16.3 Enforcement scenarios

| Scenario | Test |
| --- | --- |
| Direct PHP service invocation without a licence | `RuleEngineTest` extension: `filter_map_meta_cap()` returns input caps unchanged / engine not initialised |
| `RollbackService::rollback()` without a licence | returns `success=false` with a licence failure kind; **no** role mutation; audit row **not** marked rolled back |
| Direct REST invocation without a licence (all Pro routes) | `RestAuthorizationContractTest` extension: every Pro callback returns `WP_Error` with `arm_license_required` and the agreed status; every Core callback still 200 |
| Unauthorized REST read/write | existing capability tests + new licence tests must both pass: unauthenticated ⇒ 401, no capability ⇒ 403, no licence ⇒ agreed status |
| Background execution | `arm_daily_cleanup` fires attribution reconcile callback ⇒ no write when unlicensed; `arm_post_upgrade_reconcile` ⇒ no write when unlicensed (both drive through the existing cron shims) |
| WP/WooCommerce hook execution | `pre_update_option_wp_user_roles` with tracker gated ⇒ no `arm_backtrace_log` row; L1 hooks ⇒ no `arm_snapshots` row |
| Scheduled tasks/cron | assert `Cleanup::run()` **still deletes** by retention when unlicensed (proves retention ≠ enforcement) |
| Rollback execution | licensed ⇒ unchanged existing behaviour (`RollbackIntegrityTest`, `RollbackProtectionTest`, `RollbackOwnershipTest` must all still pass) |
| Conditional rule create/modify/execute | `RulesControllerContractTest` + `RuleEngineTest` with licence off ⇒ 403 / no enforcement; with licence on ⇒ unchanged |
| Core operational without a licence | full existing Core suite (`RolesUpdateContractTest`, `MatrixBulkUpdateContractTest`, `PermissionMatrixContractTest`, `SettingsPage`/`SettingsController` paths) under `SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE = false` |

### 16.4 Data-preservation scenarios (`LicenseDeactivationPreservationTest`)

- Seed `arm_rules`, `arm_source_attribution`, `arm_backtrace_log`, `arm_snapshots`, `arm_audit_log`,
  `arm_core_baseline`; flip licence to inactive; execute a scan of all Pro entry points; assert row
  counts, row contents and `is_active`/`is_rolled_back` flags are **byte-identical**.
- Assert `wp_user_roles` and `arm_owned_roles` are unchanged.
- Reactivate ⇒ Pro reads return the original data without re-seeding (compare against the seeded
  fixture, not against a re-run of `reconcile_all()`).
- Assert no option is written by any licence check (guard against "enforcement writes a flag").

### 16.5 Encoding-compatibility scenarios (verification checklist, not unit tests)

Because encoding is a packaging step, verify on a staging install:

1. Autoloading — both classes resolve after encoding (`class_exists` with autoload on).
2. Class resolution — `new RollbackService` / `RuleEngine::init()` through the normal autoloader.
3. Runtime execution — a full rollback and a deny rule both behave identically to the readable build.
4. Hook registration — `map_meta_cap` still filtered; `remove_filter` still works.
5. REST behaviour — all 24 routes register and the Pro ones enforce.
6. Service integration — `AuditController::rollback()` → encoded service; `Plugin::init()` → encoded engine.
7. Activation/deactivation — `Activator::activate()` runs, schema verifies, no output emitted.
8. Upgrades — replacing the plugin with a new build keeps the encoded files executable and the
   classmap valid.
9. **No output on include** (regression test for LM-3 class of defect).
10. `php -l` cannot lint encoded files — document that as an expected limitation.

### 16.6 Regression guards worth adding regardless

- `LicenseManagerPathContractTest`: asserts `src/Licensing/LicenseManager.php` exists, declares
  `SynergyRoleManager\Licensing\LicenseManager`, is in the classmap, and its first byte is `<`
  (`0x3C`) — i.e. permanently blocks LM-1/LM-2/LM-3 regressions.
- `LicenseConstantContractTest`: asserts the main plugin file defines
  `SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE` exactly once.

---

## 17. Risk Register

**Verified** = observed in source today. **Theoretical** = follows from the architecture but does not
manifest until enforcement is implemented.

| ID | Risk | Sev | Verified / theoretical | Detail | Mitigation |
| --- | --- | --- | --- | --- | --- |
| R1 | ionCube-absent host terminates the whole site | **Critical** | Verified | `RTL_License_*.php` stub `exit(199)` on include at `synergy-role-manager.php:90`; the file is required unconditionally, before hooks | Document ionCube as a hard hosting requirement; add a release check for `extension_loaded('ionCube Loader')`; never wrap the require in a way that changes the vendor file |
| R2 | `LicenseManager` cannot be autoloaded | **Critical** | Verified | LM-1 (path/namespace) + LM-2 (absent from classmap) | Relocate to `src/Licensing/`, strip leading newline, `composer dump-autoload`; add the path contract test (§16.6) |
| R3 | Pro features are entirely unenforced | **Critical** | Verified | Zero call sites for the licence; 24 routes open to any `manage_options` holder | Implement per-callback + per-service enforcement (§6–§7) |
| R4 | Rule-engine shutdown **fails open** | **Critical (security)** | Theoretical | Skipping `RuleEngine::init()` stops *deny* rules applying → a rule that blocked access stops blocking. A lapsed licence silently widens access | PO decision PO-2: on lapse either (a) continue enforcing **existing** deny rules read-only while blocking rule CRUD, or (b) accept fail-open and document it loudly in the admin notice. Do **not** choose silently |
| R5 | Gating `AuditLogger::log()` destroys Core audit integrity | High | Verified call graph | `log()` is invoked by `RolesController` (3 places), `MatrixController::bulk_update`, `RulesController::delete_rule` | Gate reads only |
| R6 | Gating `AttributionResolver::record_arm_created_role()` breaks `create_role()` | High | Verified | `create_role()` rolls back the role if ownership/generation evidence fails; a gated resolver producing an error could delete a freshly created role | Never gate that method |
| R7 | Frontend-only restriction is bypassable | High | Verified | REST/PHP paths never consult the UI | Server-side enforcement mandatory; UI is usability only |
| R8 | SHA1 pin breaks on any vendor licence re-issue | High | Verified | Hash `9b5c…` is hardcoded at `synergy-role-manager.php:108`; any change to the file turns Pro off with no diagnostic beyond "inactive" | Add to the release checklist: "if the licence file changes, update the pin in the same release"; consider surfacing a distinct "integrity mismatch" admin notice (PO-8) |
| R9 | Autoloader dumped after encoding may fail to parse | Medium | Theoretical | `optimize-autoloader: true`; classmap generation tokenises sources | Dump before encoding (§11.6) |
| R10 | Gate runs in every request | Low | Verified | reflection + `sha1_file` + instantiation per request (file ≈ 40 KB) | Acceptable; cache the hash result in a static if it ever matters |
| R11 | `Plugin::init()` re-run / constant redefinition | Low | Verified | `define()` at file scope is safe because WP includes each plugin once; `instance()` is a singleton | No action |
| R12 | `SnapshotManager` hooks registered before `plugins_loaded` | Medium | Verified | Four hooks at file scope (line 140) — a licence decision in `Plugin::init()` cannot unregister them | Consult the licence inside each callback |
| R13 | Cron/background writes on unlicensed sites | High | Verified | `arm_daily_cleanup` → `reconcile_all_scheduled()`; `arm_post_upgrade_reconcile` → `reconcile_all()` | Guard both callbacks |
| R14 | Enforcement implemented as data mutation | High | Theoretical | e.g. "set `is_active = 0` on rules when unlicensed" would violate every preservation rule | PO-2 + review rule: enforcement denies execution, never writes |
| R15 | `capabilities`/`matrix` 503 during licence work | Medium | Verified | Both return 503 when attribution storage is unreadable; gating storage rather than code would break Core reads | Gate controllers, not DB access |
| R16 | Encoded files cannot be hot-fixed | Medium | Theoretical | Field bug ⇒ full re-encode + release | Keep the set at two; keep Core copy readable in the repo |
| R17 | Uninstall deletes all Pro data | Low | Verified | `uninstall.php` drops all six tables | Correct by design; do not add a licence condition to it |
| R18 | WP-Cron not running ⇒ background paths never execute | Low | Theoretical | `arm_daily_cleanup` requires traffic | Unrelated to licensing; note only |
| R19 | New string + RTL regression | Low | Verified risk surface | `TranslationContractsTest` enforces key parity | Add both locales with the licence strings |

---

## 18. Product Owner Decisions Required

| ID | Decision | Blocks | Recommended default |
| --- | --- | --- | --- |
| **PO-1** | Which HTTP status for a licence refusal — `403` with `arm_license_required`, or `402`? | All REST enforcement | **403 + `arm_license_required`**, preserving existing 400/403/404/409/500/503 semantics |
| **PO-2** | On lapse, do **deny rules keep enforcing** (fail closed) or stop (fail open)? | `RuleEngine` gating; entire rule subsystem design | **Fail closed for existing deny rules**, block rule CRUD — a lapsed licence must not widen access. Requires reading rules without exposing the builder |
| **PO-3** | Is the licence strictly all-or-nothing, or will per-feature entitlements ever be needed? | Whether any registry/abstraction is justified | **All-or-nothing** (no registry, no `FeatureGate`) |
| **PO-4** | Are the Pro settings knobs (retention, `enable_backtrace_tracking`) writable while unlicensed? | `SettingsController` | **Read-only display while unlicensed**, still persisted |
| **PO-5** | Should `Activator::activate()` still capture baseline + reconcile on an unlicensed activation? | `Activator` | **Yes, capture anyway** — provenance is cheaper to keep than to reconstruct |
| **PO-6** | Two-file encoding set (`RollbackService` + `RuleEngine`) or one (`RollbackService` only)? | §12 | **Two files**, as justified in §12.1 |
| **PO-7** | May the Gate be extracted into a testable class (`RtlGate`), or must it stay inline in the entry file? | §16.2 coverage | **Extract a thin readable wrapper** that keeps the identical logic; otherwise the Gate stays untested (the standing rules do not forbid a wrapper, but this is a product-owner call) |
| **PO-8** | Should an integrity/hash mismatch produce a **distinct admin notice** rather than a silent "inactive"? | Supportability (R8) | **Yes** — `arm_license_unverified` notice, without weakening validation |
| **PO-9** | Is `arm_audit_log` a Core integrity record or a Pro reporting feature? (U1) | Whether audit **writes** are gated (they must not be) and whether the log is readable without a licence | **Writes Core, reads Pro** |
| **PO-10** | Is `source_attribution` Core or Pro, and must `create_role()` keep writing it while unlicensed? (U2/U3) | `AttributionResolver` gating granularity | **Pro read surface, Core-continued writes** |

**No PO decision is required for the audit itself to be actionable** — each has a recommended default
above so implementation can proceed once approved.

---

## 19. Recommended Implementation Sequence

Each step is independently reviewable and reversible. **Nothing below was executed.**

| Step | Work | Files (future change) | Gate |
| --- | --- | --- | --- |
| 0 | Approve PO-1 … PO-10 | — | PO sign-off |
| 1 | **Repair the licensing interface**: move to `src/Licensing/LicenseManager.php`, strip leading newline, `composer dump-autoload`, add the path/constant contract tests | `src/Licensing/LicenseManager.php` (new path), `vendor/composer/*` (generated), 2 new tests | `LicenseManagerContractTest` + `LicenseManagerPathContractTest` green |
| 2 | **Expose status to the admin UI**: add `licenseActive` to `ARM_CONFIG` from `LicenseManager::is_active()` | `src/Admin/AdminMenu.php` | Manual: value flips with licence state |
| 3 | **Server-side enforcement, Pro REST**: 403 `arm_license_required` at the top of the 14 Pro callbacks (attribution ×5, audit ×3, rules ×6) | `src/Rest/AttributionController.php`, `AuditController.php`, `RulesController.php` (+ shared private helper in each, **not** in `RestServer`) | Route contract tests extended; Core routes still 200 |
| 4 | **Service-level defence in depth**: guards at `RollbackService::rollback()` and `RuleRepository::create/update/delete` | that service + repository | Service tests |
| 5 | **Boot-level gating**: conditionally register `RuleEngine::init()` per PO-2; gate `BacktraceTracker::init()`; guard the four `SnapshotManager` callbacks | `src/Core/Plugin.php`, `src/Tracking/SnapshotManager.php` | Hook tests: no `arm_backtrace_log`/`arm_snapshots` writes when unlicensed |
| 6 | **Background gating**: guard `reconcile_all_scheduled()` and `post_upgrade_reconcile()`; explicitly **leave** `Cleanup::run()` unguarded | `src/Tracking/AttributionResolver.php`, `src/Core/Plugin.php` | Cron tests |
| 7 | **Frontend locked states**: gate Attribution/Audit/Rules/Dashboard Pro cards, add bilingual strings | `assets/src/pages/*`, `assets/src/i18n/index.js`, `AppLayout.js` | Cypress component specs + translation contract |
| 8 | **Data-preservation suite**: `LicenseDeactivationPreservationTest` | new test | Green, with row-level equality assertions |
| 9 | **Full licence matrix**: run the entire existing PHPUnit + Cypress suites twice — licence on, licence off — to prove Core is unaffected | no source change | Both runs green |
| 10 | **Encoding** (only after 1–9 pass): dump autoloader → encode `RollbackService.php` + `RuleEngine.php` → verify classmap → staging verification per §16.5 | 2 files + build script | §16.5 checklist all green |
| 11 | **Release checklist additions**: ionCube present; hash pin unchanged; encoded files re-encoded rather than patched; `php -l` limitation noted | release docs | PO sign-off |

**Critical ordering constraints.**

- Step 1 **must** precede every other step — nothing can call `LicenseManager` until it loads.
- Steps 3–6 **must** precede step 10 — never encode a class whose enforcement is not yet wired, or the
  enforcement decision becomes invisible.
- Step 8 **must** precede step 10 — the data-preservation proof must exist while the sources are
  still readable and lintable.
- Step 10 **must not** touch `synergy-role-manager.php`, `LicenseManager.php` or the RTL licence file.

---

## Appendix A — Verified facts vs. assumptions

**Verified by direct inspection (file + line):**
Licence gate steps and line numbers; constant definition order; licence file ionCube encoding and
`exit(199)` stub; on-disk SHA1 equals the pin; `LicenseManager` namespace/path mismatch; leading
newline byte; absence from the composer classmap; zero callers of `LicenseManager`; PSR-4 map in
`autoload_psr4.php:9`; 28 classes in `src/`; six tables in `Database::REQUIRED_COLUMNS:129–141`;
24 REST method/route entries with a single shared `check_permission`; the hook inventory in §8;
`AuditLogger::log()` call sites; `AttributionResolver::record_arm_created_role()` call site in
`create_role()`; `Cleanup` never prunes `audit_log`; `uninstall.php` preserves `arm_owned_roles`;
`RollbackService` scope limitation; `RuleEngine` filter priority 99 and `ARM_DISABLE_RULES` kill
switch; `ARM_CONFIG` field list; 51 PHPUnit files and 12 component + 10 e2e Cypress specs; no licence
shim in the test bootstrap; `optimize-autoloader: true`.

**Assumptions / inferences (labelled where used):**
ionCube Loader availability on target hosts; ionCube preserving `final`/visibility/type hints;
PHP-tokeniser failure when dumping the classmap over encoded files (R9); the exact WordPress request
types on which the plugin file is included (stated from WordPress's documented plugin-loading
behaviour, consistent with the plugin's own use of `is_admin()`); that no third-party code calls the
Pro classes directly (not exhaustively provable from this repository alone).

**Not verified (deliberately, because the mission forbids it):**
that the plugin boots on this host; that the PHPUnit/Cypress suites pass; that the Gate returns
`true` on the current licence; anything about the live site's licence state; runtime behaviour of the
encoded licence file with the loader present.

---

## Appendix B — Report location note

The mission suggested `docs/reports/RTL_LICENSING_AND_ENCODING_ARCHITECTURE_AUDIT.md`. The repository
has **no** `docs/reports/` directory; its established convention is flat Markdown reports directly in
`docs/` (`AUDIT_BEFORE_FIXES.md`, `FINAL-REPORT-1.1.2.md`, `FINAL-REMEDIATION-REPORT-1.1.13.md`,
`KNOWN-ISSUES.md`, `PHASE3-ACCEPTANCE-EVIDENCE.md`, `PHASE4-RELEASE-READINESS.md`, `TODO.md`) plus
sibling artefact folders (`phase3-evidence/`, `phase4-evidence/`, `samples/`). In accordance with the
instruction to follow established conventions, this report was written to
`docs/RTL_LICENSING_AND_ENCODING_ARCHITECTURE_AUDIT.md`. It can be moved to `docs/reports/` later if
the Product Owner prefers that structure.
