# Browser verification notes (isolated WordPress only)

All browser/E2E checks were executed against the isolated WordPress clone at
`http://127.0.0.1:18099` (database `srm_remediation_1115`) — never against the
main `projects.test` site or its `wordpress_projects` database.

## Temporary isolated-only adaptations (removed after evidence capture)

- A temporary Cypress config and copied specs/support under
  `cypress/.remediation-tmp/` replaced `http://projects.test` with
  `http://127.0.0.1:18099` in the copies only (including the escaped regex in
  the modal spec copy). The tracked protected specs and support files were not
  edited. Both temporary paths were deleted before final workspace checks.
- An isolated-only mu-plugin (`srm-iso-admin-scroll.php`) was added inside the
  disposable clone's `wp-content/mu-plugins/` to provide an invisible 2600px
  out-of-flow spacer so the clean, short isolated admin page has a real classic
  vertical scrollbar. The F-22-R2 scroll-lock test asserts scrollbar
  compensation, which requires a real scrollbar; the main tall site has one
  naturally and the isolated clone does not. This file is not part of the
  plugin or release package and is removed with the isolated clone cleanup.

## Transient failures and retries (disclosed)

- The first modal-spec attempt against the isolated clone failed because the
  temporary spec copy had not yet rewritten the escaped `projects\.test`
  regex and the isolated page had no vertical scrollbar. After fixing those
  two isolated-harness issues (above), the complete F-22-R2 run passed 2/2
  in 31 seconds. The final passing log is `modal-sidebar-layout-shift.log`.
- The final admin-shell run passed 18/18 in 9m52s. Cypress retried three
  assertions that failed transiently on their first (or second) attempt and
  passed on retry; the final log records all attempts and `All specs passed!`.
  The transient failure screenshots produced during retries are retained in
  `transient-retry-screenshots/` for transparency; they are not current
  failures.

## Evidence files

- `modal-sidebar-layout-shift.log` — F-22-R2: 2/2 passing (Persian RTL + in-memory English LTR comparison), 31s.
- `admin-shell.log` — admin shell RTL/LTR matrix: 18/18 passing (5 viewports x fa/en, language switch, mobile drawers), 9m52s, with retry attempts recorded.
- `transient-retry-screenshots/` — failed-attempt screenshots from the retried admin-shell assertions.
