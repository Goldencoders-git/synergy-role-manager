# Role Lifecycle: expiration semantics

This note records exactly what the plugin promises about time-limited role
assignments, and what it does not promise.

## When a role is removed

An assignment stores its end time in UTC. The assignment is **due** at that
stored time.

Removal happens during the next sweep after the end time:

- the hourly WP-Cron event `arm_role_lifecycle_sweep`, or
- the administrator action "Process expired now".

WP-Cron is not a real clock. It runs when the site receives a request, so the
sweep can be late. On a site with little or no traffic it can be late by more
than an hour. During that gap the user still holds the role.

There is no exact-time removal guarantee. The decision is exact (due or not
due); the execution time is not.

A late sweep is still correct: it removes the role because the stored end time
has passed, not because someone opened a page.

## What the sweep is allowed to change

The sweep removes **only** the role of the assignment, and only when this
assignment is the reason the user holds it:

1. If the user already held the role before the assignment, the role is kept.
   The expiry records `role_kept: preexisting_role`.
2. If another live assignment for the same user and role exists, the role is
   kept. The expiry records `role_kept: overlapping_active_assignment`.
3. Otherwise the role is removed and every other role is left as it is,
   including roles granted by an administrator or another plugin after the
   assignment.

The second case should only appear after a race or imported data: the form
refuses a second live assignment for the same user and role.

## Restore behavior (opt-in)

When the option `arm_lifecycle_expiration_behavior` is `restore_previous`, the
sweep restores the role set captured at grant time, but only when the user's
current role set is exactly that set plus the managed role. If anyone changed
the roles after the grant, the restore is skipped, the managed role is removed
(as in rule 1 above, or left in place by rules 1–2), and the event records
`restore_skipped: roles_changed_since_assignment`.

## Repeated runs

Each expiry is claimed with a conditional database update
(`status = 'active'` to `status = 'expired'`). Only one worker can win that
update. A second run, a manual run after a cron run, or two overlapping runs
therefore add no second event and change no role twice.

## Cancellation

Cancellation removes the role under the same two guards as expiration. A role
the user already held is kept, and the event states why.

## Time zones and daylight saving

- Input dates are read in the site time zone (Settings → General) and stored
  in UTC.
- A date without a time means the end of that local day (23:59:59).
- A local time that does not exist because of a daylight-saving jump is
  rejected, not silently shifted.
- A stored UTC time is shown in the site time zone, so display and evaluation
  use the same rules.
