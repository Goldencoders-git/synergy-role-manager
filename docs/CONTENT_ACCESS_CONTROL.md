# Content Access Control, Visual Rule Builder, Permission Simulator and Media Access (v1.1.6)

This document describes what the content-access expansion does, what it does
**not** do, and how to configure it.

## 1. One rule model, one evaluator

The expansion does not add a second rule format. `arm_rules` gained three
nullable columns and every existing rule keeps its exact meaning:

| Column | Purpose |
| --- | --- |
| `target_type` | `capability` (default), `post_type`, `post`, `taxonomy`, `media` |
| `target_value` | post-type slug, post ID, `taxonomy` or `taxonomy:term_id`, or an attachment ID (`''` = every media item) |
| `action_config` | JSON `{ "redirect_url": "...", "message": "..." }` for the `redirect` / `message` actions |

`rule_action` now accepts `allow`, `deny`, `redirect` and `message`.
`redirect` and `message` are **restricting** actions: they withhold the
content exactly like `deny`, and they additionally describe what the visitor
sees.

The decision comes from one class, `SynergyRoleManager\Access\ContentAccessEvaluator`.
Enforcement, the Access Inspector and the Permission Simulator all call it, so
three screens cannot disagree about the same rule.

### Decision order (deterministic)

1. Rules are evaluated by `priority ASC, id ASC` (lower number first).
2. A rule whose target does not describe the request is skipped.
3. A rule with a `role_key` applies only to subjects that hold that role.
4. The **first** rule whose conditions match decides:
   - `deny` / `redirect` / `message` → restrict;
   - `allow` → permit, and evaluation stops.
5. An `allow` rule whose conditions do **not** match restricts (narrowing).
   This is the same semantics the capability engine has always had.
6. A rule that cannot be decided from the request (for example a user-meta
   condition for an anonymous visitor) decides nothing and evaluation
   continues with the next rule.
7. If no rule decides, WordPress' own behavior is unchanged. This engine
   never denies by default.

### Conditions

Existing: `time`, `ip`, `ownership`, `user_meta`.

Added: `role` (any/all), `user_identity` (user IDs), `login_state`
(authenticated/anonymous), `content_type` (post types), `content_item`
(post IDs), `taxonomy` (taxonomy, optional term IDs). `match_logic` stays
`AND` / `OR` between the flat condition list. Nesting is **not** introduced:
the stored model is flat, and a nested visual builder would misrepresent it.

## 2. Server-side enforcement

`SynergyRoleManager\Access\ContentAccessService` enforces the decisions:

- **Front end**: singular content, term archives, post-type archives, search
  results and feeds. Restriction → `403` with the configured message, or a
  safe `302` redirect for the `redirect` action.
- **Listings (item-level rules)**: a rule that names ONE post (`target_type`
  `post`, or `media` with an ID) removes that item from every WordPress post
  query through a single `posts_clauses` exclusion: the blog index, category,
  tag and custom-taxonomy archives, search results, post-type archives, feeds
  and REST collections. The clause is `wp_posts.ID NOT IN (...)` computed once
  per request (batch look-up of the candidate IDs, one term query per
  taxonomy - never one query per listed row), so pagination and result counts
  (`found_posts`, `X-WP-Total`) stay correct and no unrestricted item is
  touched.
  - Skipped in wp-admin, for previews, for customizer previews, and for a
    user who can `edit_post` the specific item - editor/author workflows keep
    seeing what they manage.
  - Administrators (`manage_options`) are never filtered.
  - An item rule does **not** refuse the collection (that stays `200`); only
    a `post_type` / whole-`media` rule refuses the whole collection.
  - **The singular main query is not filtered.** Removing the row there would
    make WordPress answer `404` before the rule could act. The item's own
    permalink is instead stopped by the front-end path above: `403` with the
    configured message, or the configured `302` redirect. A secondary
    singular query (for example a related-posts widget) is still filtered.
- **REST**: `/wp/v2/{type}/{id}` single reads and `/wp/v2/{type}` collections
  (read requests only) answer `403` with the restriction message.
- **Media Library**: the AJAX grid (`ajax_query_attachments_args`) and the
  admin list (`pre_get_posts`) hide restricted attachments.
- **Attachment pages** are covered by the singular front-end path.

### Safety guards

- Never applies in wp-admin (editing, previews and the plugin's own screens
  keep working), never to `is_preview()` / customizer previews.
- Users who can `manage_options` are exempt. `ARM_DISABLE_RULES` in
  `wp-config.php` disables every rule at once.
- Re-entry is guarded: an evaluation that triggers another evaluation decides
  nothing instead of recursing.
- A rules-storage read failure is logged and treated as "no rule applies".
  Availability first: a transient database error must not lock visitors out.

## 3. Permission Simulator

`POST /synergy-role-manager/v1/simulator` (requires `manage_options`).

Input: a role or user, a target (post ID or site URL), and optional
hypothetical changes (roles added/removed, capabilities added/removed, one
hypothetical rule).

Output: the **current** decision, the **hypothetical** decision, the
differences between them, the deciding rule and its priority, and the
limitations.

**Read-only contract**: the simulator performs no INSERT/UPDATE/DELETE, calls
no role/capability mutation, and never touches a rule row. A PHPUnit test
asserts that no write reaches `$wpdb` and that the stored rules are unchanged
after a simulation.

## 4. Media Library: what is protected, and what is not

### 4.1 Exact scope

Covered for a restricted subject (a user or visitor whose subject matches a
`media` or `post` rule that names the attachment):

| Workflow | Hook / route | Result |
| --- | --- | --- |
| Media Library grid and modal (AJAX `query-attachments`) | `ajax_query_attachments_args` | Restricted items removed from the query |
| Media Library list screen (`upload.php`) | `pre_get_posts` | Restricted items removed from the query |
| REST single read | `GET /wp/v2/media/{id}` | `403 arm_content_restricted` |
| REST collection read | `GET /wp/v2/media` | `403` when a whole-`media` rule restricts the subject; with an item rule the collection stays `200` and the item is removed (including `include`, `exclude`, `search`, `parent`, `offset` and paginated requests) |
| REST read sub-routes | `GET /wp/v2/{type}/{id}/revisions`, `/autosaves` | `403` for a restricted item (they expose its content) |
| Attachment permalink page | `template_redirect` | `403` with the message, or the configured redirect |
| Featured-image / editor selection | uses the same AJAX and REST paths | same result as above |

An item-level rule (`target_type = post`, value = attachment ID) removes
exactly that item from the two listing queries and refuses its REST single
read. A whole-library rule (`target_type = media`, empty value) refuses every
media collection and shows an empty library.

**Not covered:**

- The physical file URL (`/wp-content/uploads/...`), its `-scaled` / resized
  variants, and any direct HTTP request for the file. WordPress serves these
  without running PHP, so no plugin hook sees them.
- Media that another response embeds: `_embed` featured media, gallery
  markup, oEmbed and feeds built by other plugins keep whatever they fetched
  under their own permissions.
- REST **write** routes (`POST`/`PUT`/`PATCH`/`DELETE` on an item or its
  sub-routes) are deliberately left to WordPress' own capability checks
  (`edit_post`, `delete_post`). Blocking them here would break legitimate
  editor workflows, and they cannot be reached without a capability that
  already implies access. Wrong credentials still get WordPress' `401`.
- Term counts (`get_terms`, the category widget, the term list screen) still
  include hidden items: they are aggregated by WordPress in its own queries
  and are not rewritten by the listing clause.
- A template that caches rendered fragments (theme or page cache) can keep an
  old copy of a listing until that cache is purged; the SQL filter only
  applies when the query runs.
- A restricted single post or attachment still appears in archive and search
  results unless a rule covers the whole post type or the listing query. Item
  rules deny the item's own request, not its presence in every list.
- No server-side file protection is added or promised. Protecting uploads
  needs a web-server or storage rule (for example `X-Accel-Redirect`, a
  rewrite gate, signed CDN URLs, or private storage). That is server
  configuration and is outside this plugin.

**Not implemented, and never claimed:** the physical file URL
(`/wp-content/uploads/...`). WordPress serves uploads directly, usually
without passing through PHP. Hiding an attachment from the library does not
protect that URL. File-level protection requires web-server or storage rules
(for example an `X-Accel-Redirect`/`mod_rewrite` gate, a signed-URL CDN, or
offloading to private storage). Those are server configuration, not plugin
code, and this plugin does not add them.

## 5. Database migration

`Database::DB_VERSION` is `1.1.6`. The rules table gains `target_type`
(`VARCHAR(24) NOT NULL DEFAULT 'capability'`), `target_value`
(`VARCHAR(191) NULL`), `action_config` (`TEXT NULL`) and the
`target_lookup` index.

- `dbDelta` only **adds** the missing columns and index. No row is rewritten,
  no data is migrated, and existing capability rules keep `target_type =
  'capability'`.
- The upgrade runs through the existing verified recovery pass: the stored
  version advances only after the physical schema is verified.

## 6. Limitations

- Only rules stored by this plugin are enforced and simulated. Restrictions
  added by other plugins, the theme or the server are invisible here and are
  never claimed either way.
- `time` and `ip` conditions depend on the request that is being served (or,
  in the simulator, on the request that runs the simulation).
- A rule cannot protect content that WordPress serves without running PHP
  (direct upload URLs, static exports).
