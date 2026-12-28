# Adapter contract

## Native MailPoet adapter

The reserved `mailpoet` registration uses `QueueAdapter`. It duplicates a verified draft and restores the approved subject on the copy. Within a shared database transaction it creates MailPoet's queue, removes nonconfirmed subscribers, verifies the stored IDs and records the native task ID. A changed transport or an old approval cannot enable the new path. Unknown campaigns pass through.

`Audience` intersects MailPoet's selection with active subscribers on one fixed list. A recipient needs a valid confirmation timestamp, personal link token and unique address. Before each owned worker item, Starclock checks the master and copy, the task, other sends, current membership, confirmation and address identity. A changed identity or indeterminate lookup stops the run. A later opt-out is suppressed.

For the native weekly path, an overlapping standard campaign can continue only with an independent master, distinct subject and distinct message text. The comparison ignores layout, link targets, header and footer metadata. Unknown block structures, missing content and matching or contained text stop the run. The other campaign must have one coherent sending or completed task. Every queued identity must map to at least one of its fixed lists. Multiple memberships count once; none grant weekly consent. The worker checks the shared MailPoet limit before reserving an owned attempt. It does not edit the other task or reset its counters.

MailPoet's batch-size hooks have no task argument. The adapter only narrows the iterator for a recognized owned task in the native worker. It leaves other callers, campaigns and the shared throttle settings alone. The final recipient filter refuses an owned batch larger than one. The native worker can therefore stop after any individual attempt without pre-reserving untouched subscribers. Retained reservations prevent a second attempt after an uncertain submission. Reconciliation never claims inbox delivery.

The current connection must own the plan lock with autocommit enabled. On MariaDB the guard reads the session's `in_transaction` flag and requires an exact zero. It does not change the next transaction: a cached read may not consume a one-shot read-only setting. MySQL 8.4 lacks this flag. Its existing guard sets only the next transaction to read-only before the plan or receipt read. MySQL rejects that statement in an open transaction. Both paths check the connection again and require lock ownership at insertion. An unknown result stops the operation. Neither path commits or rolls back a caller's transaction.

## Other providers

An extension implements `Starclock\Adapter` and registers it through the `starclock_adapters` WordPress filter. The registry key must match `id()`. Do not overwrite an existing registration.

| Method | Contract |
| --- | --- |
| `id()` | Stable key containing lowercase letters, digits, underscores, or hyphens. Maximum 40 characters. |
| `label()` | Name displayed in the template selector. |
| `available()` | Checks required provider capabilities. Throws an exception when the configuration is unsupported. |
| `choices()` | List of positive integer `id` values and readable `label` values. Offers unpublished templates only. |
| `inspect()` | Returns `fingerprint`, `subject`, `sender`, `reply_to`, and `lists`. The fingerprint covers content, recipient selection, and sender, but not changing list membership. With `requireDraft=false`, it also checks a copy that has already been handed off. |
| `duplicate()` | Creates an unsent draft. Does not queue or send mail. |
| `enqueue()` | Hands off only the copy and returns a durable receipt. An ambiguous response is an error, not permission to retry. |
| `pause()` | Pauses the pending copy at the provider. Returns only when no batch that could already have passed the recipient guard is in progress. Read fresh provider state; cached idle state is insufficient. May return without changes after completed sending. Throw while stopping is incomplete. |
| `deliveryState()` | Returns `draft`, `queued`, `completed`, `paused`, or `cancelled`. Completion at the provider does not prove actual delivery. |

The extension must call `Engine::permits(adapter, externalId, now)` immediately before each recipient batch. If that check throws, sending must remain blocked. The engine leaves unknown campaigns unchanged. An adapter must not register as capable of sending without this final check.

The engine atomically reserves each schedule occurrence. It stores the external copy ID before calling `enqueue()`. A unique database key prevents a second handoff, including concurrent attempts. An interrupted process leaves a reserved or uncertain run that requires manual review.

Plan mutations and ticks share the database lock. Archive first pauses the plan and clears approval, then stops owned queues. It completes only after pending handoffs are resolved. Restore returns to paused. Delete retains a minimal plan record and every run receipt; the ownership check must continue to deny those campaigns. No adapter method deletes provider content.

The MailPoet worker persists `in_progress` before selecting a recipient batch. The adapter refreshes the native scheduled task before and after pausing it. A batch that already passed the guard therefore prevents a successful archive until the worker releases it. The release matrix tests both stale cached state and archive attempts inside the actual worker. Transport acceptance that happened earlier is not reversible.

MailPoet integrations depend on provider capabilities. Test the actual update against a fresh isolated database before releasing. Keep old handoff behavior in the isolated test fixture only.
