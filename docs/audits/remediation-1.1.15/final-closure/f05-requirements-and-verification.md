# F-05 Requirements and Verification — SRM-FINAL-CLOSURE-01

- **Verification date:** 2026-12-27
- **Workstream:** B — F-05 guide E2E repair and real-WordPress verification
- **Repository HEAD:** `5d9334ee0d9ea5d73cfb93756f6d15dec054ed36` (`main`)
- **Authoritative requirement status:** No canonical F-05 requirement/acceptance-criteria document exists in tracked repository evidence. The criteria below are **reconstructed from labeled tests and implementation** and are explicitly **proposed for Product Owner confirmation**; they are not represented as an authoritative recovered definition.
- **Overall disposition:** Implementation and real-WordPress E2E verification against the reconstructed criteria: **FIXED AND VERIFIED**. Final requirement authority/acceptance: **BLOCKED — PRODUCT OWNER DECISION REQUIRED** (confirm the reconstructed criteria or supply the canonical F-05 definition).

## 1. Repository evidence search result

A repository-wide search of tracked documentation and tests (excluding dependencies and prior generated evidence) found **no standalone original F-05 definition, acceptance-criteria clause, or owner-approved specification**. F-05 appears only as:

1. An outstanding item in `docs/audits/full-stack-audit-1.1.15/audit-report.md` (line 20 and line 352) and `docs/audits/full-stack-audit-1.1.15/verification-notes.md` (line 24) without acceptance details.
2. A labeled test contract in `tests/phpunit/TranslationContractsTest.php` (around lines 375–430): docblock label **"Group F (F-05): the User Guide covers every implemented page, including Role Lifecycle, Access Inspector and Permission Simulator, in both locales and in navigation order."**
3. A labeled component test block in `cypress/component/UserGuidePage.cy.js` (around lines 637–701): `describe('<UserGuidePage /> - complete page coverage (F-05)', ...)`.
4. Implementation/locale/asset facts in `assets/src/pages/UserGuidePage.js`, `assets/src/i18n/locales/{fa,en}/translation.json`, `assets/src/components/guide/GuideScreenshot.js`, and `assets/guide/{fa,en}/`.

No tracked file was found that defines F-05 beyond those labeled test expectations. This documentation gap is carried forward as a Product Owner decision item.

## 2. Recovered evidence vs proposed acceptance criteria

### 2.1 Recovered evidence (facts present in repository artifacts)

These are **recovered facts**, not an authoritative requirements statement:

- `GUIDE_SECTIONS` in `assets/src/pages/UserGuidePage.js` has 11 sections in this order: `getting-started`, `dashboard`, `matrix`, `roles`, `lifecycle`, `attribution`, `audit`, `inspector`, `simulator`, `rules`, `settings`.
- The guide section order matches plugin navigation order with `getting-started` first (non-guide pages in navigation order: dashboard, matrix, roles, lifecycle, attribution, audit, inspector, simulator, rules, settings).
- Both locale files (`fa` and `en`) contain `guide.sections` entries for all 11 sections. Across sections, controls range 4–9 (minimum 4), steps range 3–7 (minimum 3), and every section has non-empty title, purpose, and note copy.
- `lifecycle`, `inspector`, and `simulator` deliberately have zero screenshots; the other sections contribute 12 screenshots, matching the 12 PNG files in each of `assets/guide/en/` and `assets/guide/fa/`.
- `TranslationContractsTest` (labeled F-05 docblock) asserts exact section order in both locales, non-empty copy/note, controls/steps minimums, zero screenshots for the three new sections, localized titles, and matching source section IDs.
- `cypress/component/UserGuidePage.cy.js` (labeled F-05 describe block) asserts all 11 headings/order/TOC entries, headings/controls/steps/notes/no figures for the three new sections, and localized English copy without placeholders.
- Existing guide E2E spec `cypress/e2e/guide/user-guide.cy.js` was stale before this mission: its `SECTIONS` list contained 8 sections (missing `lifecycle`, `inspector`, `simulator`) and expected 8 rendered sections and 8 options; it had not been run in retained browser evidence.

### 2.2 Proposed F-05 acceptance criteria (pending Product Owner approval)

The following consolidated criteria are **PROPOSED — derived from the recovered labeled test contracts and implementation intent; not yet approved by the Product Owner**. They introduce no requirements beyond what the labeled tests and implementation already encode.

| ID | Proposed criterion (pending PO approval) | Repository basis |
|---|---|---|
| F05-P1 | The User Guide is reachable from the main plugin navigation and by direct `#/guide` navigation; visiting it does not break navigation to other admin pages. | Existing guide E2E navigation tests; `AppLayout` nav. |
| F05-P2 | The guide renders exactly 11 sections in navigation order (`getting-started`, `dashboard`, `matrix`, `roles`, `lifecycle`, `attribution`, `audit`, `inspector`, `simulator`, `rules`, `settings`) in both Persian and English. | `GUIDE_SECTIONS`, `TranslationContractsTest`, `UserGuidePage.cy.js`, repaired guide E2E. |
| F05-P3 | The TOC lists all 11 entries with order-derived numbering in both locales; selecting an entry highlights/scrolls without changing the `#/guide` route; back-to-top works on desktop and small screens; the small-screen jump menu offers all 11 sections and stays synchronized. | Component `UserGuidePage` tests, repaired guide E2E. |
| F05-P4 | Every section has a visible localized heading, purpose, controls list with at least 4 items, steps list with at least 3 items, and a non-empty "good to know" note. The three F-05 sections (`lifecycle`, `inspector`, `simulator`) have localized non-placeholder Persian and English copy. | Locale data, `TranslationContractsTest`, component F-05 tests, repaired guide E2E. |
| F05-P5 | The 12 existing screenshots render with captions and alt text, resolve from the language-specific folder (`assets/guide/en/` for English, `assets/guide/fa/` for Persian), and have no placeholders/missing images. The three sections added by F-05 (`lifecycle`, `inspector`, `simulator`) render no figures/screenshots. | `GuideScreenshot`, component/E2E screenshot and F-05 assertions. |
| F05-P6 | The guide follows the WordPress admin language with no separate in-app language toggle: `en_US` yields LTR direction and English copy/assets; `fa_IR` yields RTL direction and Persian copy/assets. TOC numbering is language-independent. | Repaired guide E2E locale test; component localisation tests. |
| F05-P7 | F-04 sticky app-bar/notices geometry and screenshot aspect-ratio behavior remain intact while the guide content and navigation work. | Preserved F-04 component tests (`UserGuidePage.cy.js`), guide E2E scroll/back-to-top/small-screen tests. |

## 3. Implementation and E2E repair performed

- **No implementation source change:** `assets/src/pages/UserGuidePage.js` and guide assets/locales were not modified in this mission. Its SHA-256 remains `b26bcf89cb5a63a553742a35eb89a4b8843bbbf16e61496a746589454cdfd7b9`.
- **Stale E2E spec repaired:** `cypress/e2e/guide/user-guide.cy.js` was updated (48 inserted lines, no implementation change) to:
  - use the full 11-section order including `lifecycle`, `inspector`, and `simulator`;
  - assert TOC count equals the section count;
  - assert the three F-05 sections have localized Persian headings, at least 4 controls, at least 3 steps, non-empty notes, no figures, and correct TOC numbering;
  - assert English headings/copy and TOC numbering for the new sections (5. Role Lifecycle, 8. Access Inspector, 9. Permission Simulator) and section count 11;
  - assert Persian headings and section count 11;
  - capture `guide-en-ltr` and `guide-fa-rtl` viewport screenshots during the real WordPress locale test.
- The repair targets the test spec only, not `UserGuidePage.js`, as required.

## 4. Real-WordPress browser verification

- **Environment:** disposable isolated single-site WordPress clone (`srm-closure-single`), WordPress 7.2, PHP 8.2.27, database `srm_closure_1115_single`, URL `http://127.0.0.1:18099`, plugin active; Cypress 15.17.0 / Electron 138 headless at 1440x900 viewport. The clone's `router.php` UTF-8 BOM was removed and the main site's `wp-content/languages` files were copied into the clone (432 files) so `fa_IR` is genuinely RTL (`is_rtl()` true). The main site and database were not modified.
- **Automation:** `node cypress/run-e2e-with-proxy-bypass.js --config-file cypress.closure-isolated.config.js --spec "cypress/e2e/guide/user-guide.cy.js"` using temporary isolated config/support copies (removed after verification; tracked support/spec configuration untouched except the repaired guide spec).
- **Result:** **8/8 tests passed, 0 failed, 0 retries, 52 seconds**, exit code 0. The locale test switched `en_US` (LTR, English copy/assets, 12 English figures) and `fa_IR` (RTL, Persian copy/assets, 12 Persian figures) in the real WordPress admin.
- **Evidence:**
  - Log: `evidence/guide/guide-e2e-run.log`
  - Screenshots: `evidence/guide/screenshots/user-guide.cy.js/guide-en-ltr.png`, `evidence/guide/screenshots/user-guide.cy.js/guide-fa-rtl.png`
  - Diagnostic attempts before the passing run (harness/environment, not implementation failures): `evidence/guide/guide-e2e-run-attempt1-router-bom.log` (0 pass/1 fail; clone `router.php` BOM caused HTTP/0.9 asset loading; `wp is not defined`) and `evidence/guide/guide-e2e-run-attempt2-missing-languages.log` (7 pass/1 fail; clone lacked Persian language files so `dir` stayed `ltr`; 432 language files copied); failed-attempt screenshots under `evidence/guide/attempt1-router-bom-screenshots/` and `evidence/guide/attempt2-missing-languages-screenshots/`.
- **Test mapping:** all eight guide E2E tests passed, including the repaired "renders every documented section, in navigation order, on direct navigation" test and the "follows the WordPress admin language: English LTR, then Persian RTL" test. The F-05 section assertions and both screenshot captures executed in that passing run.

## 5. Regression evidence

| Suite | Result | Notes / evidence |
|---|---|---|
| Cypress component `UserGuidePage.cy.js` | **28/28 passed** | Includes F-05 describe block (2 tests) and F-04 sticky geometry block (4 tests). Part of the current component suite `193/193` in `evidence/regression/cypress-component-closure.log`. |
| Cypress component full suite | **193/193 passed, 0 failed** | 25 specs, 02:02, no retries; current log above. |
| Main PHPUnit suite (`TranslationContractsTest` F-05 contract) | **773/774 passed; 1 unrelated failure** | The F-05 translation contract tests passed. The single failure is `LicenseEntryContractTest::testTheShippedArtifactIsUntouched` because the gitignored licensing artifact is absent from the current workspace; see `test-results.md`. Prior retained main-suite evidence was 774/774 with the artifact present. |
| F-04 preservation | **FIXED AND VERIFIED; no regression** | `assets/src/pages/UserGuidePage.js` and F-04 tests unchanged; F-04 component tests passed; real-WP guide E2E small-screen/contents/back-to-top/locale tests passed. |
| Protected F-22-R2 files | **Unchanged hashes** | Hash verification in `changed-files.md`; guide spec change does not touch protected layout files/spec. |

## 6. Disposition and Product Owner decision required

- **Technical implementation:** No implementation defect was found; `UserGuidePage.js` already implements the 11-section guide. Implementation status: **FIXED AND VERIFIED** (retained prior remediation + current real-WP verification).
- **E2E verification:** Stale spec repaired and real-WordPress browser verification passed in both `fa_IR` RTL and `en_US` LTR, with logs and screenshots. Verification completeness for the reconstructed criteria: **FIXED AND VERIFIED**.
- **Requirement authority / final acceptance:** **BLOCKED — PRODUCT OWNER DECISION REQUIRED**. The Product Owner must confirm that the proposed criteria in section 2.2 are the intended F-05 acceptance criteria (or supply the canonical definition). If approved as written, there are no known open technical or browser-verification gaps for F-05; if different criteria exist, additional verification may be required.

---

## 7. Product Owner decision — 2026-12-27

**Decision: APPROVED.** The Product Owner formally approves the reconstructed F05-P1 through F05-P7 criteria in Section 2.2 as the authoritative acceptance criteria for F-05 in Synergy Role Manager v1.1.15.

The absence of an earlier canonical F-05 specification is recorded as historical context; it is no longer an open Product Owner approval blocker. The implementation and real-WordPress browser verification remain **FIXED AND VERIFIED** against the approved criteria, based on the evidence documented above.

This approval does not alter the separate licensing freeze or the overall release-readiness decision.
