# Backlog

Ordered by value, after v1.1.6.

## Next

1. **Nested condition groups.** The stored model is flat today. Adding groups
   needs a versioned conditions schema plus an engine change; do not add a
   visual nesting UI until the model supports it.
2. **Bulk media access.** A rule that hides a whole media category or author
   is not expressible yet; only media targets and item rules exist.
3. **Server-level file protection.** Documented as a limitation. If the owner
   wants it, it needs a web-server rule (or private storage) per site, not
   plugin code.
4. **Simulator: multi-target comparison.** Compare one subject across several
   posts in a single run.
5. **Rule export/import.** Useful before a large rule migration.
6. **Time-based capability grants with notifications** (existing TODO):
   notify a user before a time-limited role expires.

## Known limitations that are not bugs

- Direct upload URLs are not protected.
- Only this plugin's rules are visible to the inspector and simulator.
- WP-Cron execution is request-triggered, so expirations are not exact-time.
