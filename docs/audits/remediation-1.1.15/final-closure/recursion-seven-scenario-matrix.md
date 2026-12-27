# Recursion Seven-Scenario Matrix — SRM-FINAL-CLOSURE-01

- **Verification date:** 2026-12-27
- **Workstream:** A — recursion closure (`unfiltered_html`, `delete_users`, genuine Multisite Super Admin)
- **Repository HEAD:** `5d9334ee0d9ea5d73cfb93756f6d15dec054ed36` (`main`)
- **Root-cause fix location:** `src/Rules/RuleEngine.php` (`is_administrator()` / `filter_map_meta_cap()`), already present before this mission; **no production source change was made in this mission**.
- **Overall recursion disposition:** Root cause **FIXED AND VERIFIED**; seven-scenario closure **FIXED AND VERIFIED** in real WordPress single-site and genuine Multisite runtimes, within the isolated harness described below.

## 1. Scenario summary

Legend: **PASS** = executed in a real WordPress runtime with the plugin active and the `map_meta_cap` filter registered. No unit mocks or simulated super-admin shortcuts are counted as PASS.

| # | Scenario | Status | Real-WordPress execution evidence (this mission unless marked retained) |
|---|---|---|---|
| 1 | Administrator login and plugin admin page loading without recursion | **PASS** | Current real-WP harness bootstrap confirms plugin loaded, `map_meta_cap` filter registered, active real WP 7.2/PHP 8.2.27 on both isolated sites (`bootstrap.single_real_wordpress_runtime`, `bootstrap.multisite_real_wordpress_runtime`). Retained real-WP HTTP login/admin checks (`auth.login_admin`) and real-browser admin shell page loads (`18/18` passing) remain valid for the unchanged protected source and are retained in `docs/audits/remediation-1.1.15/evidence/`. |
| 2 | `unfiltered_html` capability checks without recursion | **PASS** | Single-site: 6 real `user_can`/`current_user_can` checks plus 3 real `wp_insert_post`/KSES checks (24/24 total). Multisite: 5 real capability checks plus 2 real KSES checks (26/26 total). Every capability check completed with one `map_meta_cap` filter call and no error. |
| 3 | Explicit `delete_users` capability checks without recursion | **PASS** | Single-site: 5 real `user_can` checks plus 3 real core `is_super_admin()` checks. Multisite: 4 real `user_can` checks plus 4 real core `is_super_admin()` checks. Expected allowances/denials observed for administrator, editor, author, plain subscriber, raw `delete_users` subscriber (single-site), network super admin, and site-only administrator; all completed with bounded filter calls and no error. |
| 4 | Genuine Multisite Super Admin recognition and capability behavior | **PASS** | Dedicated genuine Multisite installation (DB `srm_closure_1115_multi`, `is_multisite=true`, WordPress 7.2, real `wp_sitemeta` `site_admins = ["admin","netsuper"]`). `netsuper` has role `subscriber` (allcaps only `read, level_0, subscriber`) and is still recognized as a network super admin (`is_super_admin=true`); `siteadmin` has role `administrator` but `is_super_admin=false`. Real rule exemption/denial and KSES behavior verified below. |
| 5 | Ordinary-user restrictions remain enforced | **PASS** | Current harness creates a real `edit_posts` deny rule through `RuleRepository`: editor/author/plain subscriber are denied on single-site; site editor and site subscriber (with `edit_posts`) are denied on Multisite. Administrator, raw single-site `delete_users` user, and Multisite network super admin remain exempt as designed. Retained real-WP HTTP content checks (`92/92` content group) remain valid. |
| 6 | Conditional Access behavior remains consistent with pre-incident behavior | **PASS (with historical-snapshot limitation)** | Current harness verifies real rule evaluation and KSES through the real WordPress capability pipeline on both runtimes; retained HTTP integration verifies OR/unknown/IP/admin-exempt/inspector conditional-access behavior (`content` 92 checks, `inspector` 3 checks) against the unchanged evaluator. No pre-incident runtime differential capture exists; the fix is limited to `RuleEngine::is_administrator()`. |
| 7 | Dashboard loading completes without fatal errors | **PASS** | Retained real-browser admin-shell run loads the plugin Dashboard (`#/`) and completes all assertions (`18/18`, with disclosed retries). Current real-WP stateful E2E exercises the live Dashboard REST load with a forced per-source failure and real card recovery (`7/7`) without a fatal error. |

**Matrix result: 7 PASS / 0 FAIL / 0 NOT VERIFIED.**

## 2. Real-WordPress runtime evidence

### 2.1 Disposable environments

| Environment | Clone root | Database | URL | Runtime facts |
|---|---|---|---|---|
| Isolated single-site | `C:\Users\Synergy\AppData\Local\Temp\opencode\srm-closure-single` | `srm_closure_1115_single` | `http://127.0.0.1:18099` | WordPress 7.2, PHP 8.2.27, plugin 1.1.15 active, `is_multisite=false`, `map_meta_cap` filter registered. |
| Genuine Multisite | `C:\Users\Synergy\AppData\Local\Temp\opencode\srm-closure-multisite` | `srm_closure_1115_multi` | `http://127.0.0.1:18100` | WordPress 7.2, PHP 8.2.27, plugin 1.1.15 network-active on real Multisite, `is_multisite=true`, network ID 1, `site_admins = ["admin","netsuper"]`. |

Both clones were created outside the repository for this mission. The main WordPress site `projects.test` and main database `wordpress_projects` were not modified. The disposable PHP servers were stopped after verification; the disposable databases remain local to the isolated test environment.

### 2.2 Harness and results

- Harness source: `docs/audits/remediation-1.1.15/final-closure/evidence/harness/recursion-closure.php`.
- Invocation form: PHP CLI `--wp-root=<isolated clone> --out=<evidence base>` using PHP 8.2.27 with Xdebug disabled.
- It registers a priority-1 `map_meta_cap` probe that counts filter invocations, creates temporary rules through the real `RuleRepository`, calls real WordPress capability APIs, performs real `wp_insert_post()`/KSES saves, records environment facts, and removes created rules/posts in its cleanup path.

| Run | Checks | Passed | Failed | Log | JSON |
|---|---:|---:|---:|---|---|
| Single-site | 24 | 24 | 0 | `evidence/recursion-single.log` | `evidence/recursion-single.json` |
| Genuine Multisite | 26 | 26 | 0 | `evidence/recursion-multisite.log` | `evidence/recursion-multisite.json` |
| **Total** | **50** | **50** | **0** | | |

### 2.3 Single-site observations (`24/24`)

- `unfiltered_html`: administrator `user_can` and `current_user_can` allowed; editor allowed; author, raw `delete_users` subscriber, and plain subscriber denied. Each check completed with `map_meta_cap_filter_calls=1`.
- `delete_users`: administrator allowed; editor/author/plain subscriber denied; raw `delete_users` subscriber allowed (core single-site super-admin semantics). Each check completed with one filter call.
- Core `is_super_admin()`: administrator true, editor false, raw `delete_users` subscriber true; each check completed with one filter call.
- Real KSES/content save: administrator and editor retain a `<script>` in saved post content; author content is stripped of `<script>`. All completed with one `map_meta_cap` filter call and bounded probe assertion (`1..49`).
- Real rule denial: after creating an `edit_posts` deny rule, administrator and raw `delete_users` subscriber remain allowed; editor, author, and plain subscriber are denied. Each check completed with one filter call.

### 2.4 Genuine Multisite observations (`26/26`)

- Real network super-admin list verified from `wp_sitemeta`: `["admin","netsuper"]`; `siteadmin`/`siteeditor` excluded.
- `netsuper` is deliberately a subscriber-role user (no administrator role) with `is_super_admin=true`, proving the Multisite branch of `RuleEngine::is_administrator()` recognizes network super admins.
- `siteadmin` is a real site-level administrator with `is_super_admin=false`, proving the network-super-admin branch does not simply treat every site administrator as a network super admin.
- `unfiltered_html`: `netsuper` and `admin` allowed; `siteadmin` and `siteeditor` denied (`do_not_allow` path preserved). Each check completed with one filter call.
- `delete_users`: `netsuper` and `admin` allowed; `siteadmin` and `siteeditor` denied. Each check completed with one filter call.
- Real rule denial: administrator (administrator role), `netsuper` (network super-admin branch; `current_user_can` also verified), and `siteadmin` (site administrator role) remain allowed; `siteeditor` and `sitesubscriber` (with `edit_posts`) are denied. Each check completed with one filter call.
- Real KSES/content save: `netsuper` retains `<script>`; `siteeditor` content is stripped of `<script>`. Both completed with one `map_meta_cap` filter call.

## 3. Root-cause and prevention confirmation

`RuleEngine::is_administrator()` does not call `is_super_admin()`, `has_cap()`, `user_can()`, or `current_user_can()`. It inspects the resolved user roles, the Multisite network super-admin login list, or the single-site resolved `allcaps['delete_users']` value directly. The priority-1 probe in this mission observed at most one `map_meta_cap` filter invocation per completed capability check (and bounded `1..49` for composite core operations), on both single-site and genuine Multisite installations. This is runtime confirmation that the old `is_super_admin()` -> `has_cap('delete_users')` -> `map_meta_cap` re-entry loop is absent.

The recursion regression unit test (`RuleEngineTest::testAdministratorExemptionDoesNotRecurseThroughMapMetaCap`) remains in the main PHPUnit suite and passed in the current main-suite run (the only current main-suite failure is the separate missing gitignored license artifact described in `test-results.md`).

## 4. Limitations and disclosures

1. The current recursion harness runs through WordPress bootstrap and real capability/content APIs, not through an HTTP login form or browser session. Scenario 1 uses the retained real-WP HTTP login and real-browser admin-shell evidence for the browser flow while the current harness verifies the plugin/filter bootstrap under real WordPress.
2. No historical pre-incident runtime snapshot exists; scenario 6 verifies consistency against the documented intended evaluator behavior and the existing HTTP integration evidence.
3. The Multisite verification used a dedicated disposable Multisite clone; the main site was not converted or altered. This satisfies the mission requirement for a genuine Multisite runtime without touching the main site.
4. No production source defect was found during this mission. No source fix or test fix was required for recursion; the workstream added only the real-WP closure harness and its evidence.
