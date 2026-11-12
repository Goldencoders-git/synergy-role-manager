# Advanced Role Manager — Stabilization Report v1.1.2

## 1. Project Baseline

- **Starting version:** 1.1.1 (read from `advanced-role-manager.php` header and
  readme.txt — not assumed). **Resulting version: 1.1.2.**
- **Backup / rollback:** the pre-existing backup `../arm-backup-phase3` was left
  untouched and used as the reference for the scope diff. No backup was
  overwritten or deleted, and no Git repository was initialized (per project
  rules).
- **Architecture inspected (unchanged):** PHP REST controllers
  (`RestServer`, Rules/Roles/Matrix/Audit/Attribution/Settings/Capabilities
  controllers), `RuleRepository`/`RuleEngine`, the three-layer Tracking system
  (`CoreBaselineReference`, `SnapshotManager`, `BacktraceTracker`,
  `AttributionResolver`), AuditLogger + RollbackService, Database/Activator/
  Deactivator/Uninstall; frontend: React 18 + MUI 7 + easy-peasy + i18next
  (fa/en), Formik, webpack production build, Cypress component+e2e suites,
  PHPUnit suite.

## 2. Full UI Audit

All seven pages and the shared layer were inventoried:
Dashboard, Permission Matrix, Roles, Role Origins (Attribution), Audit Log,
Rules (list + create/edit dialog + ConditionEditor), Settings; shared:
PageHeader, StateViews, SourceChip, AppLayout (incl. language toggle and WP
admin-bar handling — already fixed in the 1.1.1 pass), global.scss, stylis RTL
plugin, theme. Forms/controls covered: rule create/edit (name, description,
capability, role, logic, action, priority, active switch, 4 condition types
with their fields), role create/delete confirmation dialogs, rule delete
confirmation, matrix bulk-save/discard confirm, audit rollback confirm,
attribution reconcile button + baseline override dialog, settings form.

## 3. Confirmed Defects and Root Causes

1. **Role Origins page empty (fixed).**
   - Root cause: activation captured the Layer-3 baseline but nothing populated
     the resolved `arm_source_attribution` table until the daily cron or a
     manual reconcile; fresh installs therefore rendered the page empty
     forever. The frontend/backend flow itself (fetch → endpoint → resolver →
     table) was intact.
   - Fix: `Activator::activate()` seeds the resolved table right after baseline
     capture ([Activator.php](includes/Core/Activator.php)); a one-time,
     idempotent self-heal (`AttributionResolver::maybe_populate_empty_table()`)
     runs on `GET /attribution` for installs activated before this fix
     ([AttributionResolver.php](includes/Tracking/AttributionResolver.php),
     [AttributionController.php](includes/Rest/AttributionController.php)).
     Data-present → table; no roles at all → correct empty state; retrieval
     failure → `ErrorState` with Retry. Attribution is never invented:
     baseline misses stay `unknown` / low confidence.

2. **Rules form: silent blocked submission (fixed).** At least one condition is
   **required by design** (server-side REST args + `RuleRepository::validate`
   reject an empty conditions array with 400; that requirement stays). The
   defect was UI-only: the array-level validation error was never rendered, so
   Save looked like a no-op with no XHR. Now the requirement is displayed
   in-place before and after a failed submit, and per-condition errors mirror
   the server contract field-by-field
   ([RuleFormDialog.js](assets/src/components/rules/RuleFormDialog.js),
   [conditionValidation.js](assets/src/utils/conditionValidation.js)).

3. **Capability selector unsearchable (fixed)** with MUI `Autocomplete`
   (search, no-results message, protected caps still disabled, existing-rule
   pre-fill, exact stored values).

4. **Stuck / unguarded controls (fixed).** Role-create dialog left its submit
   button permanently disabled after a failed request (`isSubmitting` never
   reset on the error path); role/rule delete confirms allowed repeated
   destructive clicks; attribution reconcile had no error handling and could
   announce success unconditionally; baseline override dialog had no saving
   guard. All fixed with bounded busy states that recover on failure.

5. **Misleading empty states (fixed).** All data pages now distinguish load
   errors (shared `ErrorState` with Retry) from genuinely empty data
   (informative per-page messages).

## 4. Capability Search

- Location updated: Rules form target-capability selector; the new shared
  validator is in `assets/src/utils/conditionValidation.js`.
- Values: the stored value remains the raw capability string; protected
  capabilities remain server-enforced AND UI-disabled; no capability was
  renamed or removed. Covered by new Cypress specs (search filtering,
  no-results behavior, editing pre-fill) — see §10 for execution status.

## 5. RTL/LTR

Full sweep re-ran the direction audit (physical-property scan of all source +
styles: zero hits; condition cards use `border-inline-start`; admin-bar
offsets already logical from the 1.1.1 pass). All newly added UI (Autocomplete,
errors, dialogs, ErrorState) uses MUI/theme-driven direction or logical
properties only, so the same shared rules are direction-safe in Persian RTL and
English LTR. No scattered overrides were added. Verification was static
(source audit + production build); live browser rendering remains for the
manual round.

## 6. Forms and Interactive Controls

- Required fields marked with the asterisk convention *before* submission
  (rule name, target capability; role key/display name; settings numeric
  inputs), with errors surfacing after a submit attempt even if the field was
  never individually focussed.
- Client-side validation now mirrors the server exactly (condition shapes,
  HH:MM, IP/CIDR, weekday range, meta key).
- Submission/loading/failure states: bounded, recoverable, no duplicate
  destructive operations, disabled controls always justified.
- Nothing was made optional/mandatory beyond the documented server contract,
  and no server-side validation was weakened.

## 7. Role Origins

- Root cause and fix: see §3.1. Frontend changes: error/empty states per panel,
  reconcile feedback, override-dialog guard
  ([AttributionPage.js](assets/src/pages/AttributionPage.js),
  [attributionModel.js](assets/src/store/attributionModel.js)).
- Backend: activation seeding + idempotent self-heal; covered by 6 new
  PHPUnit tests ([AttributionSeedTest.php](tests/phpunit/AttributionSeedTest.php))
  including baseline-hit → core/medium, baseline-miss → unknown/low, manual
  override untouched, reactivation idempotency, and legacy-install migration.

## 8. Ownership Condition

**Not a defect.** The server supports exactly one object type (`post`, no
dependent field — `RuleRepository::validate_condition`). The UI previously hid
that design, so it now shows a helper text documenting the semantics
([ConditionEditor.js](assets/src/components/rules/ConditionEditor.js)). No
semantic change was made and no test was needed beyond the UI clarification.

## 9. Security and Regression

- Permission callbacks unchanged (`manage_options` incl. self-heal path);
  no new unauthenticated surface; no user input reaches SQL except via the
  existing prepared paths.
- New UI renders all values as React text (no `dangerouslySetInnerHTML`); no
  XSS introduction.
- Rule Engine, audit logging, rollback, valuation and Allow/Deny semantics
  untouched; server-side validation only mirrored client-side, never relaxed.
- Remaining risk noted: the unknown-IP fail-open/fail-closed product decision
  and audit-on-create/update are still open product questions (documented, not
  deferred defects).

## 10. Test Results

- **PHPUnit: OK — 114 tests, 256 assertions, exit 0** (previous baseline 108;
  +6 = `AttributionSeedTest`). Run after the last code edit.
- **PHP lint:** no syntax errors in every changed/touched PHP file
  (+ full-plugin lint passed in the earlier session).
- **Production build:** `npm run build` exit 0; `dist/app.js` (1.12 MiB)
  regenerated *after* every bundled source edit (verified by mtime); only
  pre-existing size warnings.
- **Translations:** both locale JSON files parse cleanly; all new keys present
  in fa and en.
- **(⭐ honest gap) Cypress component/e2e: NOT executed.** The Cypress 15.17.0
  binary is not installed in this environment; the download was attempted
  (background job) and stalled with no progress, so it was stopped. The
  component specs for the changed dialog were **updated and extended**
  (RuleFormDialog.cy.js: searchable selector, no-results, pre-fill, silent-
  submission regression, per-condition error) but never run in a browser. Do
  NOT consider the new Cypress specs as passing until executed.

## 11. Version and Changelog

- Version bumped to **1.1.2** in `advanced-role-manager.php` (header +
  `ARM_VERSION`) and readme.txt (Stable tag + Persian changelog section).
- `CHANGELOG.md` gained a full 1.1.2 entry describing every fix above.
- Changed files, 20 total (each verified against the backup): Activator.php,
  AttributionResolver.php, AttributionController.php, StateViews.js,
  attributionModel.js, AttributionPage.js, RuleFormDialog.js,
  ConditionEditor.js, RulesPage.js, RolesPage.js, SettingsPage.js,
  fa/en translation.json, RuleFormDialog.cy.js, bootstrap.php,
  AttributionSeedTest.php (new), tests/wp-admin shim (new), plugin header,
  readme.txt, CHANGELOG.md.

## 12. Manual Verification Checklist (live WordPress)

1. Deactivate/reactivate the plugin → Role Origins populates immediately.
2. On the existing (pre-1.1.2) install **without** reactivation: open Role
   Origins → tables self-heal on first load; verify Unknown items are not
   misattributed.
3. Create a rule without conditions → red conditions alert explains the
   requirement; add an IP condition (127.0.0.1) → saves with success toast.
4. Exercise the searchable capability selector: search, no-results message,
   protected caps disabled, edit existing rule shows saved capability.
5. Create/delete roles and rules: confirm locks+recovery after failures
   (e.g. temporary REST outage), no duplicate deletes.
6. Re-run reconciliation with network tools: failure → error toast, no success
   toast; baseline override dialog saves and recovers after failure.
7. Check RTL (Persian) and LTR (English) on every page after the changes,
   including the new Autocomplete and error states.
8. Verify rule conditions still evaluate correctly in production traffic
   (time/IP/ownership/user-meta) — regression guard for unchanged engine.
9. Run `npx cypress run --component` once a browser/binary is available to
   actually execute the updated component specs.
