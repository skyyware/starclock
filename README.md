# Starclock

Starclock schedules recurring newsletters and submits them directly to the configured SMTP server. MailPoet supplies the draft, eligible contacts, personalization and unsubscribe links.

Version 0.3.0. New schedules are disabled. Installation does not enable sending or create a server cron job.

Open source under the [MIT license](LICENSE). No license fees, license keys, or license activation. Retain the copyright and license notice when redistributing the plugin. WordPress and MailPoet retain their own licenses and are not bundled.

## Before switching from an older version

Pause existing plans and reconcile every outstanding MailPoet copy, manual send and uncertain receipt before switching. Keep the old plugin guard in place while checking that no worker is still processing a batch. Back up the code and database first. Retain the run history and the new attempts table through rollback. Never restore an active schedule by reverting code or by restoring an old database.

Direct SMTP requires a production site with HTTPS, authenticated SMTP with TLS or SMTPS in MailPoet, a verified sender, a working reply address and a separate operator decision to set `STARCLOCK_SMTP_ENABLED` to boolean true. The nonproduction override cannot open SMTP. A previous approval cannot enable the new transport. Check the shared provider allowance, sender authentication and bounce handling separately.

## Set up a schedule

The current Starclock admin uses German labels. The steps below retain those labels so you can find each control.

1. Install and activate `starclock-0.3.0.zip` through WordPress **Plugins → Add New Plugin → Upload Plugin**.
2. Create a standard newsletter draft in MailPoet. Set its subject, lists, sender, reply-to address, and unsubscribe link. Keep this draft as the template.
3. Under **Starclock → Neuer Zeitplan** (new schedule), select the template and weekly time. Check the time zone, start date, and sending window. Select **Pausiert speichern** (save paused).
4. Select **Vorlage und Zeitplan prüfen** (check template and schedule). Check the displayed lists and sender. Starclock checks the eligible addresses and renders a personalized sample internally. No message leaves the site during review. Review the content in MailPoet.
5. Verify that your hosting provider runs WordPress-Cron regularly, independently of page visits. Then select **Automatik aktivieren** (enable automatic sending).

Automatic sending starts at the next scheduled occurrence. Starclock reads the selected standard draft without creating a campaign. It snapshots confirmed members of the selected static lists and checks consent again before each submission. New members join at the next occurrence. The original draft stays in MailPoet.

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
- Weekly schedules use an IANA time zone such as `Europe/Berlin`. A time skipped by a daylight-saving transition is omitted. A repeated time runs once, at its first occurrence.
- The sending window limits late handoffs and pending recipients. It ends no later than midnight. Missed days are not retried.
- Without an external trigger, WordPress-Cron depends on page visits. The operator must configure and verify the hosting provider's trigger. The internal options `starclock_last_tick` and `starclock_tick_error` retain diagnostic evidence. Blocked plans and missing or overdue ticks appear in persistent admin notices and **Tools → Site Health**. See the [WordPress cron documentation](https://developer.wordpress.org/plugins/cron/).
- A changed website host or a non-production environment blocks execution. Before cloning a site, also isolate MailPoet and the mail transport.
- Changes require site-management and MailPoet email-management permissions, a valid WordPress nonce, and the current edit revision.
- Starclock stores schedules, draft metadata, remaining subscriber IDs and keyed address digests in the site database. Its attempt records use pseudonymous keys. The plugin stores no copy of the SMTP password or delivered bodies. It sends no telemetry.
- Each tick processes up to 30 recipients, with a rolling site limit of 30 submissions per minute and a 20-second processing budget between recipients. Other applications may share the SMTP account. Size the window accordingly.
- An accepted submission means the SMTP server acknowledged DATA. MailPoet campaign reports and tracking do not cover direct submissions. Verify delivery, bounces and complaints independently. Never resend on the strength of an empty MailPoet report.

## Maintenance

Install updates manually from a verified ZIP. There is no remote control or automatic GitHub updater. Deactivation first pauses pending MailPoet campaigns owned by Starclock. If that fails, Starclock blocks deactivation to preserve the protection against late sending.

Test MailPoet updates with the [compatibility matrix](tests/matrix.json). An offered update produces an advisory. WordPress security updates remain available. After a blocked run, inspect the receipts, correct the cause and explicitly review and activate the plan. The scheduler never catches up a missed occurrence.

Schedules and run receipts survive plugin deactivation and removal. They prevent duplicate handoffs after reinstallation. Archived and deleted plans keep their state during deactivation. Do not downgrade below 0.2.0 after archiving or deleting plans: earlier versions do not understand those states. A code rollback alone does not restore data.

[Development and testing](docs/development.md) · [Verification results](docs/verification.md) · [Adapter contract](docs/adapters.md) · [Changelog](CHANGELOG.md)
