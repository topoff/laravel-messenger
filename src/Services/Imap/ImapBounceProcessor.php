<?php

declare(strict_types=1);

namespace Topoff\Messenger\Services\Imap;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;
use Topoff\Messenger\Events\ImapMessageProcessedEvent;
use Topoff\Messenger\Events\MessageComplaintEvent;
use Topoff\Messenger\Events\MessagePermanentBouncedEvent;
use Topoff\Messenger\Events\MessageReplyReceivedEvent;
use Topoff\Messenger\Events\MessageTransientBouncedEvent;
use Topoff\Messenger\Models\Message;

/**
 * Orchestrates one pass over an inbox. For each message:
 *   1. Reserve a fingerprint (idempotency) — skip on duplicate
 *   2. Parse the raw RFC 822 source
 *   3. Classify (DSN / ARF / AutoReply / Reply / Unknown)
 *   4. Match against tracked Messages
 *   5. Persist bounce / complaint state into Message.tracking_meta
 *   6. Dispatch higher-level events (PermanentBounced / TransientBounced /
 *      Complaint / ReplyReceived) plus the low-level ImapMessageProcessedEvent
 *   7. Forward what nobody handled to a human mailbox (see InboundMailForwarder)
 *   8. Tell the source what classification we landed on so it can move/flag/delete
 *
 * Forwarding decision (step 7): a Reply that no listener marked handled and every
 * Unknown-classified message are forwarded. Bounces, complaints and auto-replies
 * never are — they are automated traffic and would only be noise in a mailbox.
 * Without messenger.imap.forward.unhandled_to nothing is forwarded at all.
 *
 * Bounce handling intentionally mirrors RecordBounceJob's tracking_meta layout
 * (failures[], success flag, sns_message_bounce surrogate as imap_message_bounce)
 * so consumers of the existing events don't see any structural difference.
 *
 * This class never writes to the SES suppression list — see docs.
 *
 * Report mode ($deliveryReportsOnly, used for an inbox's `report_folders`,
 * e.g. the provider's spam folder): only bounces and complaints that match a
 * sent message by id (correlation id or SES message id — never the recipient
 * fallback) are processed. Everything else is left alone: no fingerprint, no
 * event, no auto-response, no forward — it is only flagged seen via
 * markProcessed(Unknown), which the caller maps to 'seen'. Answering spam
 * would create backscatter.
 */
class ImapBounceProcessor
{
    public function __construct(
        private readonly InboundMessageParser $parser,
        private readonly BounceClassifier $classifier,
        private readonly MessageMatcher $matcher,
        private readonly ProcessedMessageTracker $tracker,
        private readonly InboundMailForwarder $forwarder,
        private readonly UnhandledMailAutoResponder $responder,
    ) {}

    public function process(InboundMessageSource $source, int $limit = 200, bool $deliveryReportsOnly = false): ProcessingResult
    {
        $result = new ProcessingResult($source->inboxKey());

        foreach ($source->fetch($limit) as $envelope) {
            $uid = (string) $envelope['uid'];
            $raw = (string) $envelope['raw'];

            if ($raw === '') {
                $result->errors++;

                continue;
            }

            try {
                $this->processOne($source, $uid, $raw, $result, $deliveryReportsOnly);
            } catch (Throwable $e) {
                $result->errors++;
                Log::error('ImapBounceProcessor: failed to process inbound message', [
                    'inbox_key' => $source->inboxKey(),
                    'imap_uid' => $uid,
                    'error' => $e->getMessage(),
                    'file' => $e->getFile().':'.$e->getLine(),
                ]);
            }
        }

        return $result;
    }

    private function processOne(
        InboundMessageSource $source,
        string $uid,
        string $raw,
        ProcessingResult $result,
        bool $deliveryReportsOnly,
    ): void {
        $inboxKey = $source->inboxKey();
        $fingerprint = $this->tracker->fingerprint($raw);

        if ($this->tracker->isProcessed($inboxKey, $fingerprint)) {
            $result->skippedDuplicate++;
            if ($deliveryReportsOnly) {
                // A copy of mail already handled from another folder: flag it
                // seen so it does not stay unread and fill the fetch limit.
                $source->markProcessed($uid, BounceClassification::Unknown);
            }

            return;
        }

        $inbound = $this->parser->parse($raw);
        $report = $this->classifier->classify($inbound);
        $matchOutcome = $this->matcher->matchDetailed($report);
        $matches = $matchOutcome->matches;

        if ($deliveryReportsOnly && ! $this->isTrustedDeliveryReport($report->classification, $matchOutcome)) {
            $result->ignoredInReportFolder++;
            Log::info('ImapBounceProcessor: ignored mail in report folder', [
                'inbox_key' => $inboxKey,
                'imap_uid' => $uid,
                'classification' => $report->classification->value,
                'matched_via' => $matchOutcome->via,
            ]);
            $source->markProcessed($uid, BounceClassification::Unknown);

            return;
        }

        $reserved = $this->tracker->reserve($inboxKey, $fingerprint, $uid, $report->classification);
        if (! $reserved) {
            // Another worker beat us to it — safe to skip.
            $result->skippedDuplicate++;

            return;
        }

        $matchedIds = $matches->pluck('id')->all();
        $this->tracker->recordMatches($inboxKey, $fingerprint, $matchedIds);

        match ($report->classification) {
            BounceClassification::HardBounce,
            BounceClassification::SoftBounce => $this->handleBounce($result, $inbound, $report, $matches),
            BounceClassification::Complaint => $this->handleComplaint($result, $inbound, $report, $matches),
            BounceClassification::Reply => $this->handleReply($result, $inbound, $matchOutcome, $inboxKey, $raw),
            BounceClassification::AutoReply => $result->autoReplies++,
            BounceClassification::Unknown => $this->handleUnknown($result, $inbound, $inboxKey, $raw),
        };

        Event::dispatch(new ImapMessageProcessedEvent(
            inboxKey: $inboxKey,
            imapUid: $uid,
            classification: $report->classification,
            matchedMessageIds: $matchedIds,
        ));

        $source->markProcessed($uid, $report->classification);

        if ($matches->isEmpty()) {
            Log::info('ImapBounceProcessor: no matching tracked message', [
                'inbox_key' => $inboxKey,
                'imap_uid' => $uid,
                'classification' => $report->classification->value,
                'original_correlation_id' => $report->originalCorrelationId,
                'original_message_id' => $report->originalMessageId,
                'recipients' => $report->recipients,
                'subject' => $inbound->subject(),
            ]);
        }
    }

    /**
     * @param  Collection<int, Message>  $matches
     */
    private function handleBounce(
        ProcessingResult $result,
        InboundMessage $inbound,
        BounceReport $report,
        $matches,
    ): void {
        if ($report->classification === BounceClassification::HardBounce) {
            $result->hardBounces++;
        } else {
            $result->softBounces++;
        }

        foreach ($matches as $message) {
            $this->applyBounceToMessage($message, $report, $inbound);

            if ($report->classification === BounceClassification::HardBounce) {
                Event::dispatch(new MessagePermanentBouncedEvent($message));
            } else {
                Event::dispatch(new MessageTransientBouncedEvent(
                    bounceSubType: $report->subType ?? 'General',
                    diagnosticCode: $report->diagnosticCode ?? '',
                    message: $message,
                ));
            }
        }
    }

    private function applyBounceToMessage(Message $message, BounceReport $report, InboundMessage $inbound): void
    {
        $meta = collect($message->tracking_meta ?: []);
        $failures = collect($meta->get('failures', []));

        $failures->push(array_filter([
            'source' => 'imap',
            'status' => $report->statusCode,
            'diagnostic_code' => $report->diagnosticCode,
            'recipient' => $report->recipients[0] ?? null,
            'sub_type' => $report->subType,
            'arrived_at' => $report->bouncedAt?->toIso8601String(),
        ], fn ($v): bool => $v !== null && $v !== ''));

        $meta->put('failures', $failures->toArray());

        // Mirror SNS-path semantics: only flip success to false if no prior delivery confirmation exists.
        if (! $meta->has('success')) {
            $meta->put('success', false);
        }

        $meta->put('imap_message_bounce', [
            'classification' => $report->classification->value,
            'subject' => $inbound->subject(),
            'from' => $inbound->from(),
            'dsn_fields' => $report->rawDsnFields,
        ]);

        $message->tracking_meta = $meta->toArray();
        if ($report->bouncedAt instanceof CarbonImmutable && $message->bounced_at === null) {
            $message->bounced_at = Carbon::instance($report->bouncedAt->toDateTimeImmutable());
        }
        $message->save();
    }

    /**
     * @param  Collection<int, Message>  $matches
     */
    private function handleComplaint(
        ProcessingResult $result,
        InboundMessage $inbound,
        BounceReport $report,
        $matches,
    ): void {
        $result->complaints++;

        foreach ($matches as $message) {
            $meta = collect($message->tracking_meta ?: []);
            $meta->put('complaint', true);
            $meta->put('success', false);
            $meta->put('complaint_type', $report->subType);
            $meta->put('imap_message_complaint', [
                'subject' => $inbound->subject(),
                'from' => $inbound->from(),
                'arf_fields' => $report->rawDsnFields,
            ]);

            $message->tracking_meta = $meta->toArray();
            $message->save();

            Event::dispatch(new MessageComplaintEvent($message));
        }
    }

    private function handleReply(
        ProcessingResult $result,
        InboundMessage $inbound,
        MatchOutcome $matchOutcome,
        string $inboxKey,
        string $raw,
    ): void {
        $result->replies++;

        $matched = $matchOutcome->matches->first();

        $event = new MessageReplyReceivedEvent(
            message: $matched,
            inboxKey: $inboxKey,
            fromAddress: $this->extractEmailAddress($inbound->from()),
            subject: $inbound->subject(),
            textBody: $this->extractTextBody($inbound),
            htmlBody: $inbound->firstPartByType('text/html')?->body,
            rawHeaders: $inbound->headers,
            attachments: $this->extractAttachmentManifest($inbound),
            matchedVia: $matched === null ? null : $matchOutcome->via,
        );

        try {
            Event::dispatch($event);
        } catch (Throwable $e) {
            // The fingerprint is already reserved, so a rethrown listener error
            // would drop this mail for good. A failing listener is treated like
            // one that declined: the reply stays un-handled and goes to a human.
            Log::error('ImapBounceProcessor: reply listener threw, treating reply as un-handled', [
                'inbox_key' => $inboxKey,
                'error' => $e->getMessage(),
                'file' => $e->getFile().':'.$e->getLine(),
            ]);
        }

        if (! $event->isHandled()) {
            $this->dispatchUnhandled($inbound, $raw, $inboxKey, 'unhandled_reply');
        }
    }

    private function isTrustedDeliveryReport(BounceClassification $classification, MatchOutcome $matchOutcome): bool
    {
        $isReport = in_array($classification, [
            BounceClassification::HardBounce,
            BounceClassification::SoftBounce,
            BounceClassification::Complaint,
        ], true);

        return $isReport && $matchOutcome->isIdBased();
    }

    /**
     * Unknown inbound mail is never automated traffic we understand, so it always
     * goes to a human — there is no listener that could have handled it.
     */
    private function handleUnknown(
        ProcessingResult $result,
        InboundMessage $inbound,
        string $inboxKey,
        string $raw,
    ): void {
        $result->unknown++;

        $this->dispatchUnhandled($inbound, $raw, $inboxKey, 'unknown_classification');
    }

    /**
     * What happens to mail nobody handled: with the auto-responder enabled the
     * sender gets an automatic "this mailbox is not read" notice and NOTHING is
     * forwarded — mail its guards refuse (spam, automated senders, throttle) is
     * logged only, so the human mailbox stays free of unroutable machine mail.
     * With the responder disabled the previous behavior stands: forward to the
     * human mailbox.
     */
    private function dispatchUnhandled(
        InboundMessage $inbound,
        string $raw,
        string $inboxKey,
        string $reason,
    ): void {
        if ($this->responder->isEnabled()) {
            $this->responder->respond($inbound, $inboxKey, $reason);

            return;
        }

        $this->forwarder->forward($inbound, $raw, $inboxKey, $reason);
    }

    private function extractEmailAddress(string $value): string
    {
        if (preg_match('/<([^>]+)>/', $value, $m)) {
            return mb_strtolower(trim($m[1]));
        }

        return mb_strtolower(trim($value));
    }

    private function extractTextBody(InboundMessage $inbound): string
    {
        $part = $inbound->firstPartByType('text/plain');

        return $part instanceof InboundMimePart ? $part->body : '';
    }

    /**
     * @return list<array{filename: string, mime: string, size: int}>
     */
    private function extractAttachmentManifest(InboundMessage $inbound): array
    {
        $attachments = [];
        foreach ($inbound->parts as $part) {
            $disposition = (string) $part->header('content-disposition');
            if (! str_contains(mb_strtolower($disposition), 'attachment')) {
                continue;
            }
            $filename = null;
            if (preg_match('/filename="?([^";]+)"?/i', $disposition, $m)) {
                $filename = $m[1];
            }
            $attachments[] = [
                'filename' => $filename ?? 'unknown',
                'mime' => $part->contentType,
                'size' => strlen($part->body),
            ];
        }

        return $attachments;
    }
}
