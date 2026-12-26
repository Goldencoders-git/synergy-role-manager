# Current state

Last updated: 2026-12-11 (v1.1.15 final verification pass).

## What works today

| Area | State |
| --- | --- |
| Role management, permission matrix, attribution, audit log, rollback | Implemented (unchanged in 1.1.6) |
| Rule Builder (capability rules) | Implemented, extended |
| Role Lifecycle (time-limited roles) | Implemented and stabilized |
| Access Inspector | Implemented; now also reports content-access rules |
| Content access control (post type, item, taxonomy, media) | Implemented in 1.1.6 |
| Visual rule builder redesign | Implemented in 1.1.6 |
| Permission Simulator | Implemented in 1.1.6 (read-only) |
| Media Library restrictions | Implemented in 1.1.6 (listings + REST); file URLs NOT protected |
| REST API (`synergy-role-manager/v1`) | All routes require `manage_options` |

## Schema

- `Database::DB_VERSION` = `1.1.6`.
- `arm_rules` columns added in 1.1.6: `target_type`, `target_value`,
  `action_config` (+ `target_lookup` index). Additive, `dbDelta` only; the
  verified recovery pass advances the stored version after the physical
  schema is confirmed.

## Verification status (2026-12-11)

- PHPUnit main suite: 678 tests, 4064 assertions — passing.
- Cypress component suite (Electron): 122/122 — passing. (`--browser chrome`
  crashes at spec boot on this machine with `Error: * is not a valid URL`;
  that is a fault of the local component runner, not of the plugin.)
- PHP lint: 122 project PHP files, 0 failures.
- Production webpack build: compiles (3 pre-existing bundle-size warnings).
- Real browser, this site (`http://projects.test`, admin locale `fa_IR`):
  full suite `node cypress/run-e2e-with-proxy-bypass.js` (17 specs) — result
  table in `docs/HANDOFF.md`, section "Final verification pass (2026-12-11)".
- New specs added in this pass, each green on its own run:
  - `inspector/inspector.cy.js` — 5 of 5 passing (including the
    `synergy-content-access` check row for a page covered by a rule).
  - `simulator/simulator.cy.js` — 5 of 5 passing (read-only contract,
    hypothetical rule changes the decision, nothing stored, unknown id
    refused, `POST /simulator` reports `read_only: true`).
  - `rules/redirect-action.cy.js` — 3 of 3 passing (real `302` + `Location`,
    administrator not redirected, capability redirect).
  - `rules/message-action.cy.js` — 2 of 2 passing (custom message stored and
    shown on a real `403`, administrator keeps the item, REST refused with
    the same message).
  - `rules/media-library.cy.js` — 2 of 2 passing (`upload.php?mode=list`
    hides a restricted attachment from an author, shows it to an
    administrator).
  - `lifecycle/lifecycle.cy.js` — 4 of 4 passing (assign, renew, cancel,
    scheduled sweep).
  - `lifecycle/expiry.cy.js` — 1 of 1 passing (real due time set through
    `POST /lifecycles`; after it passes, the sweep removes the managed role,
    keeps the original role and the row reads `expired`).
- Release ZIP tested from its own extracted contents with the project's
  PHPUnit suite: 678 tests, 4061 assertions, 1 failure —
  `LicenseEntryContractTest::testTheShippedArtifactIsUntouched`, because
  `RTL_License_255c7cbb4a805598.php` is not in the package.

## Known limitations (accurate, not aspirational)

1. Uploaded files stay reachable at their direct URL. The Media Library
   feature hides listings and refuses REST reads only.
2. Only this plugin's rules are evaluated. Other plugins' restrictions are
   invisible to the inspector and simulator.
3. `time` and `ip` conditions depend on the request that is served.
4. WP-Cron runs when a request triggers it; expirations are not exact-time.
5. Licensing cannot be observed in this build: `synergy-role-manager.php`
   sets `$rtlLicenseActive = true; $rtlLicenseState = 'active';` after the
   real validation block, and the release ZIP does not contain
   `RTL_License_255c7cbb4a805598.php`. Activation, validation and
   enforcement of the license are therefore unverified.
6. `publish.ps1` stages only `src/`, `languages/` and three root files, so it
   leaves out `assets/css/admin-notices.css` (enqueued at runtime) and the
   license artifact. The v1.1.15 ZIP was repaired by hand; the script itself
   is unchanged.
7. A clean install on a second WordPress site, and the
   activation/deactivation/uninstall smoke test, were not done.
