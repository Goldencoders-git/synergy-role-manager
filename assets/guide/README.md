# User Guide screenshots

The **User Guide** page (`assets/src/pages/UserGuidePage.js`) ships with all
twelve instructional screenshots, once per language. They are rendered by
`assets/src/components/guide/GuideScreenshot.js`, which picks the folder from
the **WordPress admin language**:

| WordPress admin language | Folder |
| --- | --- |
| English (`en_US`) | `assets/guide/en/` |
| Persian (`fa_IR`) | `assets/guide/fa/` |

The two folders contain the same twelve file names, so a screenshot name (as
declared in the guide content) maps to exactly one file per language. The
language is read from `ARM_CONFIG.locale`/`is_rtl()` (`get_user_locale()` and
`is_rtl()` in `src/Admin/AdminMenu.php`) - there is no plugin language switch
and no stored preference.

The two folders are **independent sources**. There is no shared,
language-neutral set and no fallback from one language's folder to the
other's: each language resolves its figures from its own directory only. A
figure whose file is missing for the active language renders the labelled
placeholder that names the exact expected path, rather than showing the other
language's picture. Identical file contents do not merge the two sources -
webpack only reuses the emitted bytes, while each language still resolves its
own file.

## Current files

All twelve files are present in **both** language folders and are part of the
production bundle:

| File (name) | Guide section | What it shows |
| --- | --- | --- |
| `overview.png` | Getting started | The whole panel with the side navigation |
| `dashboard.png` | Dashboard | Statistics cards, role distribution and recent activity |
| `matrix.png` | Permission Matrix | The grid with the role filter, capability search and grant checkboxes |
| `matrix-save.png` | Permission Matrix | The bulk-save confirmation dialog |
| `roles.png` | Roles | The roles table with capability and user counts |
| `roles-create.png` | Roles | The "Create new role" dialog |
| `attribution.png` | Source Attribution | The resolved attribution table (source, confidence, detection method) |
| `attribution-baseline.png` | Source Attribution | The baseline panel with the manual-correction dialog |
| `audit.png` | Audit Log | The audit table with action, item, user and rollback controls |
| `rules.png` | Rule Builder | The rule list with action/active chips |
| `rules-form.png` | Rule Builder | The rule form with capability, logic, priority and condition editors |
| `settings.png` | Settings | The settings form with the call-tracking switch and retention fields |

Each row exists as `assets/guide/en/<name>` and `assets/guide/fa/<name>`.
Those two paths are the only sources for their own language.

Captions and alt text are not stored here: they come from the guide content in
`assets/src/i18n/locales/en/translation.json` and
`assets/src/i18n/locales/fa/translation.json` under
`guide.sections.<section>.screenshots[]`, so both locales stay consistent with
the images above.

## Updating a screenshot

1. Capture the screen at a desktop width of roughly 1280–1440 px, in the
   WordPress admin language that picture documents.
2. Overwrite the file in `en/` or `fa/` using the same file name, or add a new
   PNG/`.jpg`/`.jpeg`/`.webp`/`.gif` to both folders if the guide content is
   extended. The extension is ignored by the lookup, which is keyed on the
   file name. Do not rename or move an existing file.
3. Run `npm run build` (the files are bundled as assets) and reload the guide
   in both languages.

Nothing else is required: `GuideScreenshot.js` has one webpack context per
language folder (`assets/guide/en`, `assets/guide/fa`), so replacing a file is
the only step, and a new `screenshots[]` entry with a matching `file` value
renders with no JSX change. Files added directly to `assets/guide/` are ignored
by the lookup: they are not a shared source.

## Bundle behaviour

Webpack emits every file the two contexts find, named by content hash. Because
the `en/` and `fa/` sets currently hold **byte-identical** images, the
production bundle contains one emitted asset per picture (12) rather than 24:
identical content is deduplicated to the same file name. That deduplication is
a build detail only - the two folders remain separate sources, and swapping the
files in one folder changes only that language once the bundle is rebuilt. As
soon as the folders hold distinct captures, each language's set is emitted
separately. The app always resolves the language's own folder - see
`data-screenshot-path` on each figure, which names the localized file.

## Missing-file fallback

If a file listed in the guide content is ever removed, that figure falls back
to a labelled placeholder naming the exact expected path. With all twelve files
above present, no placeholder is rendered.
