# Changelog

## 0.3.3 - Unreleased

- Allow a distinct standard campaign to overlap the approved list through one or more fixed lists, even after completion. Keep duplicates and ambiguous jobs blocked.
- Check MailPoet’s shared rate limit before reserving an owned attempt when another campaign uses the last slot.

## 0.3.2 - 2026-12-28

- Fix a MariaDB query cache failure that could block the technical test and weekly MailPoet queue. Starclock now checks the MariaDB transaction state without making the next transaction read-only.
- Keep the MySQL transaction guard and require evidence of cache hits for both reservation paths. No change to consent, activation, scheduling or retries.

## 0.3.1 - 2026-12-21

- Hand recurring standard campaigns to the native MailPoet queue. Preserve the master, existing schedule and manual activation boundary.
- Require active fixed-list membership and a valid confirmation date; recheck both before each owned worker item. Resume cleanly across time and rate limits without repeating uncertain attempts.
- Add a separately authorized, one-address technical SMTP test through MailPoet. The command needs no template or list, checks the envelope, and records the accepted Message-ID.

## 0.3.0 - 2026-12-18

- Use MailPoet for content, personalization, consent and suppression checks. Submit directly through authenticated SMTP after a new review and separate transport opt-in.
- Check capabilities instead of matching version numbers. Keep the guard for existing MailPoet queues.
- Persist each attempted recipient before SMTP submission. Resume between batches and stop on uncertain outcomes.
- Verify the owning database connection and autocommit on both MySQL and MariaDB. Refuse an open transaction or an indeterminate reservation.
- Preserve older receipts and show accepted and excluded counts in the existing schedule history.

## 0.2.7 - 2026-12-10

- Support MailPoet 5.48.0 for recurring standard campaigns on WordPress 7.2.
- Blocked plans still require review and explicit activation. The update never replays a missed mailing.

## 0.2.6 - 2026-12-01

- Support MailPoet 5.47.0 for standard campaigns. Each Starclock occurrence still uses the plan's time zone, not each subscriber's local time.
- Updating the plugin does not change MailPoet, approve a draft, or reactivate a plan.

## 0.2.5 - 2026-11-24

- Added exact MailPoet 5.46.0 support for recurring standard campaigns. Other untested versions still block sending.
- Updating Starclock does not change MailPoet, enable a schedule, or replay a missed mailing.

## 0.2.4 - 2026-11-17

- Added exact MailPoet 5.45.2 compatibility and retained all four existing matrix combinations.
- Added explicit checks for the supported patch and rejected prerelease and untested patch versions.
- Kept scheduling, receipts, update policy, and explicit review and activation unchanged. Updating the plugin does not resume a paused plan or replay missed mail.

## 0.2.3 · 2026-11-10

- Added exact MailPoet 5.45.1 compatibility coverage alongside all previously tested versions.
- Kept the existing diagnostic tick for blocked plans and repaired missing legacy ticks without reactivating schedules.
- Retained plan errors after a completed tick. Added persistent admin and native Site Health diagnostics, including warnings for offered untested MailPoet updates. Security-update policy is unchanged.
- Added native consecutive-week completion, newly confirmed subscribers, dependency-drift recovery, sent-template preservation, no-catch-up, and duplicate-prevention checks.

## 0.2.2 · 2026-10-31

- Removed deleted plans and their evidence view from the admin, including old detail and confirmation links.
- Kept Zeitpläne and Archiv, paused restoration, and histories for existing plans. Internal records and sending guards are unchanged.
- Simplified delete confirmation and return to the working list after deletion. Adapted narrow-screen navigation to two equal-width links.

## 0.2.1 · 2026-10-31

- Refined the three admin views with quieter navigation, a clear current-page indicator, and contrasting keyboard focus.
- Kept all views in one row on narrow screens with larger touch targets. Labels, URLs, permissions, and scheduling behavior are unchanged.

## 0.2.0 · 2026-10-31

- Added archive, paused restoration, and confirmed deletion with separate admin views.
- Retained run receipts and campaign ownership after deletion. MailPoet templates, campaigns, lists, and contacts remain untouched.
- Blocked archive and delete completion while MailPoet processes an owned batch or a handoff remains unresolved.
- Added fresh worker-state checks, lifecycle and admin tests, and concurrent archive/tick coverage.
- Preserved archived and deleted states during deactivation. Older plugin versions cannot safely read these new states.

## 0.1.2 · 2026-10-30

- Removed the WordPress-Takt admin section. Internal tick, error, and run records remain unchanged.
- Added MailPoet 5.35.1 to the tested adapter versions.
- Added package-bound compatibility checks, admin regression tests, and explicit test closeout checks.
- Defined a manual release workflow that keeps the maintained demo on the verified package.

## 0.1.1 · 2026-10-30

- Licensed the plugin's own code under MIT. No license keys or license fees.
- Scheduler and MailPoet adapter unchanged from 0.1.0.

## 0.1.0 · 2026-10-29

- Weekly schedules with a time zone, start date, bounded sending window, and individual skipped occurrences.
- Separate save, check, and enable steps. Overview with the next occurrence and run history.
- MailPoet adapter with draft duplication, confirmed queue handoff, and a check before each recipient batch.
- Atomic reservations, stale-form protection, a pause after template changes, and visible handling of interrupted runs.
- Extensions through `Starclock\Adapter`, manual release packages, and retained run receipts.
