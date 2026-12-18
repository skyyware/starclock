# Adapter contract

## MailPoet as a source

The reserved `mailpoet` registration implements `Source`. It can inspect a draft and stop or read old campaigns. The production source has no duplicate or enqueue method. The filter rejects owned legacy campaigns even if a worker resumes after the upgrade. Unknown campaigns pass through.

`Audience` compares the provider selection with current subscriber and membership records. A recipient must have a personal link token and a unique address. The standard suppression filter can remove that contact. A new contact, replacement or ambiguous lookup fails closed. The next check reads the membership immediately before reservation. The transport constructs one MIME message with one destination and checks the actual headers and envelope after personalization. A local capture never opens a network connection.

A unique plan occurrence, an exclusive connection lock and the per-recipient reservation precede SMTP submission. Accepted, skipped and unresolved attempts remain distinguishable. A clean batch boundary allows the next worker to continue. An interruption during handoff requires manual reconciliation. No automatic retry can resolve an unknown server response.

The guard checks that the current connection owns the plan lock with autocommit enabled. It sets only the next transaction to read-only immediately before reading the plan. Both MySQL and MariaDB reject that statement inside an open transaction. The guard checks the run and connection again. The insert also checks lock ownership; a reconnect or an unknown result cannot authorize SMTP. The guard never commits or rolls back another caller's transaction.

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
