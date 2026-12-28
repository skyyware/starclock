# Starclock

Starclock schedules recurring newsletters. For each due week it gives MailPoet a fresh copy of the approved draft. MailPoet owns rendering, its native sending queue, the configured transport and reporting.

Version 0.3.3. New schedules are paused. Installation does not approve a mailing, change a weekly time or create a server cron job.

Open source under the [MIT license](LICENSE). No license fees, license keys, or license activation. Retain the copyright and license notice when redistributing the plugin. WordPress and MailPoet retain their own licenses and are not bundled.

## Before switching from an older version

Pause existing plans and reconcile every outstanding MailPoet copy, manual send and uncertain receipt before switching. Keep the old plugin guard in place while checking that no worker is still processing a batch. Back up the code and database first. Retain the run history and the new attempts table through rollback. Never restore an active schedule by reverting code or by restoring an old database.

An approval for direct SMTP or an earlier queue policy cannot authorize this transport. Reconcile all pending sends and obtain a fresh review and activation for the correct site. Do not enable `STARCLOCK_SMTP_ENABLED` for this version. The native weekly adapter requires a production environment, a verified sender and an eligible draft. Check provider limits and bounce handling independently.

## Set up a schedule

The current Starclock admin uses German labels. The steps below retain those labels so you can find each control.

1. Install and activate the verified Starclock ZIP through WordPress **Plugins → Add New Plugin → Upload Plugin**.
2. Select an unsent standard MailPoet draft with exactly one fixed list. Set its subject, sender, reply-to address, and unsubscribe link. Do not substitute a completed campaign.
3. Under **Starclock → Neuer Zeitplan** (new schedule), select the template and weekly time. Check the time zone, start date, and sending window. Select **Pausiert speichern** (save paused).
4. Select **Vorlage und Zeitplan prüfen** (check template and schedule). Verify the list, sender and content. MailPoet validates the draft; Starclock checks confirmation, active membership and suppressions. Review does not send anything.
5. Verify that your hosting provider runs WordPress-Cron regularly, independently of page visits. Then select **Automatik aktivieren** (enable automatic sending).

An enabled schedule starts at its next occurrence. Each week gets a new campaign and queue receipt; the original draft stays unchanged. Contacts require active membership and a recorded confirmation date. Starclock checks membership, consent, address identity and suppression again for each owned worker item. New contacts can enter the next week's snapshot, never an existing queue.

**Pausieren** (pause) stops future runs and pauses pending MailPoet campaigns owned by Starclock. A send already in progress may still reach recipients. Sent emails cannot be recalled. **Nächsten Lauf auslassen** (skip next run) skips exactly one occurrence.

Changes to the template, sender, or lists require a new check. Starclock does not automatically retry a failed handoff. Compare the SMTP log with the Starclock receipt and check any older MailPoet copies before closing an interrupted run. The reserved occurrence remains blocked. You can enable the following occurrence.

## Archive or delete a schedule

Open **Starclock → Zeitpläne**. Select **Archivieren** to stop future runs and move a plan to **Archiv**. Pending owned campaigns must be paused before archival completes. If MailPoet is already processing a batch, the plan stays paused and reports that the operation is incomplete. Wait for that batch to finish, then try again. Emails already handed to the transport cannot be recalled.

Under **Archiv**, select **Pausiert wiederherstellen** to return a plan to the working list. Restoration never enables sending. Check the template and explicitly enable the plan again when ready.

To remove an unnecessary plan, pause or archive it, select **Löschen…**, and confirm **Zeitplan löschen**. **Abbrechen** leaves the plan unchanged. Active plans and unresolved handoffs cannot be deleted. Resolve ambiguous handoffs in MailPoet and Starclock first.

Deleted plans disappear from the admin and cannot be opened through old links or restored. Deletion removes schedule settings, not MailPoet templates, campaigns, lists, or contacts. Minimal internal records and run receipts remain outside the visible admin to preserve campaign ownership and the recipient guard. Histories for existing and archived plans remain available.

## Operation

- Requires PHP 8.1 or later and WordPress 6.5 or later. Individual sites in a multisite installation are supported. Network activation is blocked.
- Starclock checks the MailPoet methods, list bindings, consent records, rendered links and transport profile. A missing capability or conflicting campaign stops the run. An unfamiliar version number alone does not stop the clock.
- A different standard newsletter may share the fixed list and MailPoet’s rate limit. Its other lists never supply recipients to the weekly copy. A matching message, matching subject or unclear task stops the run for review.
- Weekly schedules use an IANA time zone such as `Europe/Berlin`. A time skipped by a daylight-saving transition is omitted. A repeated time runs once, at its first occurrence.
- The sending window limits late handoffs and pending recipients. It ends no later than midnight. Missed days are not retried.
- Without an external trigger, WordPress-Cron depends on page visits. The operator must configure and verify the hosting provider's trigger. The internal options `starclock_last_tick` and `starclock_tick_error` retain diagnostic evidence. Blocked plans and missing or overdue ticks appear in persistent admin notices and **Tools → Site Health**. See the [WordPress cron documentation](https://developer.wordpress.org/plugins/cron/).
- A changed website host or a non-production environment blocks execution. Before cloning a site, also isolate MailPoet and the mail transport.
- Changes require site-management and MailPoet email-management permissions, a valid WordPress nonce, and the current edit revision.
- Starclock stores schedules, draft metadata, remaining subscriber IDs and keyed address digests in the site database. Its attempt records use pseudonymous keys. The plugin stores no copy of the SMTP password or delivered bodies. It sends no telemetry.
- MailPoet controls the rate and execution budget. Only Starclock's own queues use one recipient per worker item. A regular worker stop does not reserve the remaining batch. An ambiguous attempt blocks that run until manual reconciliation.
- A queue receipt identifies a MailPoet task, not a delivered email. Use the actual sending service to check delivery, bounces and complaints. Never resend solely because a report is empty.

## One technical SMTP test

The optional WP-CLI command uses MailPoet's configured authenticated SMTP transport. It never uses a newsletter, saved draft, list, plan or a fallback mailer. Its fixed subject is “Starclock SMTP-Test – kein Kundenversand”. Its plain-text body is “Interner Zustelltest für Starclock. Keine Aktion nötig.” No recipient is built into the plugin.

With an authorized WordPress administrator, `wp starclock preview --user=<operator>` inspects the route and prints the fixed text and fingerprint without submitting anything. A separately approved test requires the private, short-lived constant `STARCLOCK_MAILPOET_TEST`: an array with `site` (exact home URL without a trailing slash), `fingerprint` (from inspection), `recipient` (one approved address), `approval` (unique 12–80 character alphanumeric token, hyphens and underscores allowed), and `expires_at` (Unix time, at most one hour ahead). Do not put this grant in the plugin, a public file, or source control. No global SMTP or nonproduction flag is needed.

Only `wp starclock preview --user=<operator> --confirm=<approval>` submits the test. It checks the final To, Cc, Bcc, envelope, content and Message-ID. An `accepted` receipt means the configured SMTP server accepted DATA; it does not prove inbox delivery. Remove the temporary grant after use. The site-bound reservation remains. If the result is uncertain, check the retained receipt and server logs; never retry the grant or replace it to bypass the stop.

## Maintenance

Install updates manually from a verified ZIP. There is no remote control or automatic GitHub updater. Deactivation first pauses pending MailPoet campaigns owned by Starclock. If that fails, Starclock blocks deactivation to preserve the protection against late sending.

Test MailPoet updates with the [compatibility matrix](tests/matrix.json). An offered update produces an advisory. WordPress security updates remain available. After a blocked run, inspect the receipts, correct the cause and explicitly review and activate the plan. The scheduler never catches up a missed occurrence.

Schedules and run receipts survive plugin deactivation and removal. They prevent duplicate handoffs after reinstallation. Archived and deleted plans keep their state during deactivation. Do not downgrade below 0.2.0 after archiving or deleting plans: earlier versions do not understand those states. A code rollback alone does not restore data.

[Development and testing](docs/development.md) · [Verification results](docs/verification.md) · [Adapter contract](docs/adapters.md) · [Changelog](CHANGELOG.md)
