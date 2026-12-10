# IMAP Bounce / Complaint / Reply Handling

This package can complement SES/SNS bounce tracking by reading the **reply-to inbox(es)** over IMAP and parsing RFC 3464 DSNs, RFC 5965 ARF reports, and genuine human replies.

The IMAP path fires the **same events** as the SNS path for bounces and complaints — host applications listening on `MessagePermanentBouncedEvent`, `MessageTransientBouncedEvent`, and `MessageComplaintEvent` get notified through either pipe without any code change. Genuine replies fire the new `MessageReplyReceivedEvent`.

## When you need it

Use IMAP processing when one or more of the following are true:

- Some bounces arrive at the **Reply-To** address (`info@…`) instead of via SES `Return-Path`/SNS. This happens when an accepting MTA returns `250 OK` and only later sends an asynchronous DSN to the `Reply-To` header.
- You send via a transport without SNS (e.g. SMTP through a third-party MTA) but still want bounce visibility.
- You want to capture customer replies and route them into downstream logic (lead conversations, support tickets, etc.).

SES/SNS remains authoritative for events it produces. The IMAP path is additive — it never **removes** state from a message, only **adds** failure / complaint records.

## SES Suppression

**The IMAP path intentionally does NOT write to the SES suppression list.** IMAP DSNs are parsed heuristically; a misinterpreted bounce must not globally block a real recipient. If you need to suppress an address after an IMAP-detected hard bounce, subscribe to `MessagePermanentBouncedEvent` in your host application and apply your own domain-specific blocklist. The bounce source is recorded as `tracking_meta.failures[].source = 'imap'` so you can distinguish it from SNS events.

## Setup

### 1. Install the optional dependency

```bash
composer require webklex/laravel-imap
```

Without it, the IMAP scheduler is dormant and `messenger:imap:fetch` raises a clear error.

### 2. Configure the inbox

In your application's `config/messenger.php` (or env vars feeding it):

```php
'imap' => [
    'enabled' => env('MESSENGER_IMAP_ENABLED', true),

    'inboxes' => [
        'topoffer_info' => [
            'host'          => env('MESSENGER_IMAP_INFO_HOST'),
            'port'          => 993,
            'encryption'    => 'ssl',
            'validate_cert' => true,
            'username'      => env('MESSENGER_IMAP_INFO_USERNAME'),  // info@top-offerten.ch
            'password'      => env('MESSENGER_IMAP_INFO_PASSWORD'),
            'folder'        => 'INBOX',

            'max_messages_per_run' => 200,
            'fetch_since_days'     => 14,

            // Optional heartbeat, called after every successful sweep.
            'ping_url'             => env('MESSENGER_IMAP_INFO_PING_URL'),

            // Optional: extra folders read in report mode (see «Report folders»).
            'report_folders'       => ['Spam'],
        ],
    ],
],
```

### 3. Link the inbox to one or more configuration sets

```php
'ses_sns' => [
    'configuration_sets' => [
        'outreach' => [
            // …
            'identity'   => 'outreach',
            'imap_inbox' => 'topoffer_info',   // ← inbox key from above
        ],
        'support' => [
            'identity'   => 'outreach',
            'imap_inbox' => 'topoffer_info',   // shared inbox is OK
        ],
        'transactional' => [
            'identity'   => 'default',
            'imap_inbox' => null,              // not IMAP-monitored
        ],
    ],
],
```

Multiple configuration sets can share an inbox. The scheduler iterates **inboxes**, not configuration sets, so a shared inbox is polled only once per cron tick.

### 4. Verify

```bash
php artisan messenger:imap:fetch                       # list configured inboxes
php artisan messenger:imap:fetch topoffer_info --dry-run
php artisan messenger:imap:fetch topoffer_info         # one full sweep
```

The scheduler entry runs automatically once `messenger.imap.enabled` is `true` (default cron: `*/10 * * * *`).

### 5. Report folders (optional)

Mail providers sometimes file bounces and complaints into a spam folder, where a single-folder sweep never sees them. List such folders in `report_folders`. `ProcessImapInboxJob` reads them after `folder`, over the same connection and **under the same inbox key**, so the duplicate protection spans all folders of the inbox.

A report folder is read in **report mode** (`ImapBounceProcessor::process(..., deliveryReportsOnly: true)`):

- Only bounces and complaints that match a sent message **by id** (correlation id or SES message id) are processed — same events, same move to `Bounces` / `Complaints` as in the main folder. The recipient fallback does not count: a spam that merely names a recipient must not disable an address.
- Everything else — replies, auto-replies, unknown mail, reports without an id match — is left alone: no fingerprint, no event (not even `ImapMessageProcessedEvent`), no auto-response, no forward. It is flagged seen and stays in the folder. Answering spam would create backscatter.
- A copy of mail already processed from another folder is flagged seen, so it does not fill the fetch limit.
- A report folder that is missing or fails is logged; the job fails after all folders were tried and the heartbeat is not pinged. The main folder is processed regardless.

Like the main folder, only **unseen** mail of the last `fetch_since_days` is read.

### 6. Heartbeat (optional)

Set `ping_url` on an inbox (e.g. an Oh Dear cron check URL) to get alerted when the inbox stops being read. `ProcessImapInboxJob` calls it with a GET request **after a successful sweep**, from inside the job — not from the scheduler. A failed IMAP login, a missing folder, a scheduler entry that is no longer registered (`imap.enabled` off, inbox config gone) or a stalled queue all stop the heartbeat. A failing ping is only logged as a warning and never fails the sweep. Manual runs via `messenger:imap:fetch` ping as well (dry runs do not, they never reach the job).

## How matching works

When a bounce or reply lands, we look up the originating `Message` row in this order:

1. **`tracking_correlation_id`** (UUID) — read from `X-Topoff-Message-Id` or our stamped RFC 5322 `Message-ID` in the returned-message part of the DSN. Highest confidence.
2. **`tracking_message_id`** (SES message ID) — if visible in the bounced message's headers.
3. **`tracking_recipient_contact` + recent send window** (last 240 hours) — best-effort fallback when neither ID is available.

`tracking_correlation_id` is stamped onto every outgoing email by `MailTracker::injectCorrelationId()`. The corresponding `messages.tracking_correlation_id` column is added by migration `0015_add_tracking_correlation_id_to_messages.php`.

If no match is found, the event is logged as an orphan with diagnostic context (correlation id seen, recipients, subject) and skipped — no event is fired.

## Bounce classification

Mapping from RFC 3464 status code → event:

| Status code | Classification | Event fired | Sub-type examples |
|---|---|---|---|
| `5.x.x` | Hard bounce | `MessagePermanentBouncedEvent` | `NoEmail` (5.1.1), `BadDomain` (5.1.2), `MailboxFull` (5.2.2), `MessageTooLarge` (5.3.4), `Suppressed` (5.7.1) |
| `4.x.x` | Soft bounce | `MessageTransientBouncedEvent` | `MailboxFull` (4.2.2), `ConnectionFailure` (4.4.1) |
| `2.x.x` | (success DSN) | none | logged only |
| missing / unparseable | Soft bounce (conservative) | `MessageTransientBouncedEvent` | `General` |

Diagnostic-code fallback: an SMTP code of `550`/`553`/`521`/`556` in the diagnostic line is treated as hard if no status is available; `421`/`450`/`451`/`452` as soft.

ARF feedback reports (`message/feedback-report`) fire `MessageComplaintEvent` with `complaint_type = feedback-type` (typically `abuse`).

A message without a DSN part counts as a bounce only by heuristic (bounce subject line, or a `mailer-daemon` / `postmaster` sender). The sender heuristic is checked **after** the auto-reply check: SES forwards recipients' out-of-office notices from `MAILER-DAEMON@…amazonses.com` with `Auto-Submitted: auto-replied` — those are auto-replies, not bounces.

## Idempotency

Every processed inbound message is recorded in the `messenger_imap_processed` table, keyed by `(inbox_key, sha256(raw_message[0..2048]))`. Re-fetching the same message — for any reason, including a worker that crashed before flagging — is a no-op.

## What lands in `tracking_meta`

The IMAP path mirrors the SNS bounce/complaint shape:

- `failures[]` — appended on every IMAP bounce; entries carry `source: 'imap'`, `status`, `diagnostic_code`, `recipient`, `sub_type`, `arrived_at`.
- `success` — flipped to `false` only if no prior success exists (mirrors the SES "accept-then-bounce" handling).
- `imap_message_bounce` — diagnostic record with subject, from, and parsed DSN fields.
- `complaint` / `complaint_type` / `imap_message_complaint` — for ARF complaints.

## Genuine replies

For inbound mail that is not a DSN or ARF, the processor fires `MessageReplyReceivedEvent` with:

| Field | Meaning |
|---|---|
| `message` (nullable) | matched originating `Message`, or `null` if no match (unsolicited inbound) |
| `inboxKey` | the inbox key that received it (useful for routing replies to different teams per inbox) |
| `fromAddress` | sender email (lowercased) |
| `subject` / `textBody` / `htmlBody` | content |
| `rawHeaders` | full lowercased header map for advanced consumers |
| `attachments` | manifest only (`filename`, `mime`, `size`) — no payloads, so the event is queueable |

The default `after_process.reply` action is `seen` (flag as read). Override per-inbox via `messenger.imap.after_process` if you want move/delete behavior.

A `move` whose target folder does not exist (or that fails otherwise) is logged and falls back to `seen`, so the message never stays unread in the inbox.

Listeners run synchronously. A listener that consumed the reply says so with `$event->markHandled()` — everything left un-handled is forwarded to a human (see below).

## Forwarding what nobody handled

Set `messenger.imap.forward.unhandled_to` and the processor forwards inbound mail that no code took care of, as a real outgoing email — so a person sees it in a normal mailbox instead of it being dropped with a log line.

| Classification | Forwarded? |
|---|---|
| Reply, no listener called `markHandled()` | yes |
| Reply, a listener called `markHandled()` | no |
| Unknown | always |
| Hard bounce / soft bounce / complaint / auto-reply | never (automated traffic) |

The forwarding mail (`Topoff\Messenger\Mail\ForwardedInboundMail`) carries:

- **From** — `messenger.imap.forward.from`, or the app's global `mail.from.address` when unset (keep it on a verified sending identity so SPF/DKIM/DMARC stay aligned).
- **Reply-To** — the original sender, so "reply" in the mail client reaches them directly.
- **Subject** — `Fwd: <original subject>` (RFC 2047 encoded words are decoded first).
- **Body** — a forwarding header block (from / to / date / subject / inbox / reason) plus the original text body inline.
- **Attachments** — the original attachments, plus the untouched original as `original-message.eml` (`message/rfc822`).
- **`X-Topoff-Forwarded: 1`** — marker header.

Two guards run before every send:

- **Loop protection** — inbound mail carrying `X-Topoff-Forwarded` is never forwarded again (e.g. one of our own forwards bouncing back into the reply-to inbox).
- **Spam guard** — `messenger.imap.forward.spam_headers` maps header names to markers (case-insensitive prefix match on the header value, default `X-Spam-Flag: yes`, `X-Spam-Status: yes`, `X-Spamd-Result: default: true`). A match is logged and never forwarded — forwarding spam over our own sending path would hurt the sender reputation.

Config keys:

| Key | Env | Default | Meaning |
|---|---|---|---|
| `messenger.imap.forward.unhandled_to` | `MESSENGER_IMAP_FORWARD_TO` | `null` | Target address. Empty disables forwarding — unhandled mail is only logged, as before. |
| `messenger.imap.forward.from` | `MESSENGER_IMAP_FORWARD_FROM` | `null` | Sender identity of the forward; falls back to `mail.from.address`. |
| `messenger.imap.forward.bcc` | `MESSENGER_IMAP_FORWARD_BCC` | `null` | Optional blind copy, e.g. for supervision during an introduction phase. |
| `messenger.imap.forward.spam_headers` | — | see above | Header ⇒ marker list for the spam guard. |
| `messenger.mail.forwarded_inbound_view` | — | `messenger::forwardedInbound` | Plain-text view of the forward. |

A failing forward never aborts the sweep: the error is logged and processing continues, so the message stays in the inbox (as long as `after_process.reply` is `seen`).

## Answering instead of forwarding (auto-responder)

Set `messenger.imap.auto_reply.enabled` **and** `messenger.imap.auto_reply.contact_address` and the processor stops forwarding unhandled mail — instead the **sender** gets a short automatic notice (`Topoff\Messenger\Mail\NoReplyAutoResponseMail`, view `messenger::noReplyAutoResponse`): this mailbox is send-only and not read, please write to the contact address. Use this when the goal is that senders learn the monitored address instead of a human triaging the no-reply inbox.

Scope is exactly the two forwarding cases: replies no listener marked handled, and mail classified Unknown. Bounces, complaints and auto-replies are never answered.

The notice quotes **nothing** from the original mail (no backscatter reflection), threads onto the original `Message-ID` via `References`, carries `Reply-To: contact_address`, and is marked as automated (`Auto-Submitted: auto-replied`, `X-Auto-Response-Suppress: All`, `Precedence: auto_reply`, marker `X-Topoff-Auto-Replied: 1`).

Guards — each suppresses the notice with a log line only (`UnhandledMailAutoResponder: ...`); guard-blocked mail is **not** forwarded either, so the human mailbox stays free of unroutable machine mail:

- our own marker headers (`X-Topoff-Auto-Replied`, `X-Topoff-Forwarded`) — loop protection
- the spam guard (same `messenger.imap.forward.spam_headers` config)
- mail from one of our own addresses (forward + auto-reply identities, `mail.from.address`, sending identities)
- automated senders: `Precedence` bulk/junk/list/auto_reply, `List-Id`/`List-Unsubscribe`, `X-Auto-Response-Suppress`, or a `mailer-daemon`/`postmaster`/`no-reply`-style local part
- the per-sender throttle: at most one notice per sender address per `throttle_hours` (cache-based; a failed send releases the slot)

| Config | Env | Default | Meaning |
| --- | --- | --- | --- |
| `messenger.imap.auto_reply.enabled` | `MESSENGER_IMAP_AUTO_REPLY_ENABLED` | `false` | Master switch. Off = forwarding behavior above. |
| `messenger.imap.auto_reply.contact_address` | `MESSENGER_IMAP_AUTO_REPLY_CONTACT` | `null` | Monitored address the notice points to. Required — empty keeps the responder disabled. |
| `messenger.imap.auto_reply.from` | `MESSENGER_IMAP_AUTO_REPLY_FROM` | `null` | Sender identity; falls back to `forward.from`, then `mail.from.address`. |
| `messenger.imap.auto_reply.bcc` | `MESSENGER_IMAP_AUTO_REPLY_BCC` | `null` | Optional blind copy for supervision during an introduction phase. |
| `messenger.imap.auto_reply.throttle_hours` | `MESSENGER_IMAP_AUTO_REPLY_THROTTLE_HOURS` | `24` | Per-sender throttle window; `0` disables the throttle. |
| `messenger.mail.no_reply_auto_response_view` | — | `messenger::noReplyAutoResponse` | Plain-text view of the notice (German wording; override to change it). |

## Cleaning a reply for re-use

`Topoff\Messenger\Services\Imap\ReplyTextExtractor::extract($textBody)` returns just the visible answer — quoted history and signature removed. It is adapted from `willdurand/email-reply-parser` (MIT, see the class docblock) and additionally recognizes the German Outlook separator (`Von: … Gesendet: …`) plus its French (`De : … Envoyé :`) and Italian (`Da: … Inviato:`) equivalents.

## Troubleshooting

- **Bounce arrived but no `MessagePermanentBouncedEvent` fired** → check the log for `"ImapBounceProcessor: no matching tracked message"`; the orphan context shows whether the correlation id was visible and which recipients the DSN named.
- **A bounce was processed but isn't reflected in `messages.bounced_at`** → check `tracking_meta.imap_message_bounce` for the parsed DSN. The `bounced_at` column is only set if the message has not previously been flagged bounced.
- **Duplicate events** → the idempotency table (`messenger_imap_processed`) should prevent this. If you see one, check the unique constraint and the row count for the `(inbox_key, fingerprint)` of the affected message.
- **Reply events with `message === null`** → expected for unsolicited inbound; host application must decide what to do.
- **Nothing arrives at the forwarding address** → check `messenger.imap.forward.unhandled_to` (empty disables forwarding), then the log for `"InboundMailForwarder: ..."` — it names the case: spam-flagged, own forward (loop protection), or a failed send.
