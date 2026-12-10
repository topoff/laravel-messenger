<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Topoff\Messenger\Events\ImapMessageProcessedEvent;
use Topoff\Messenger\Events\MessageComplaintEvent;
use Topoff\Messenger\Events\MessagePermanentBouncedEvent;
use Topoff\Messenger\Events\MessageReplyReceivedEvent;
use Topoff\Messenger\Events\MessageTransientBouncedEvent;
use Topoff\Messenger\Services\Imap\BounceClassification;
use Topoff\Messenger\Services\Imap\BounceClassifier;
use Topoff\Messenger\Services\Imap\ImapBounceProcessor;
use Topoff\Messenger\Services\Imap\InboundMailForwarder;
use Topoff\Messenger\Services\Imap\InboundMessageParser;
use Topoff\Messenger\Services\Imap\InMemoryInboundMessageSource;
use Topoff\Messenger\Services\Imap\MessageMatcher;
use Topoff\Messenger\Services\Imap\ProcessedMessageTracker;
use Topoff\Messenger\Services\Imap\UnhandledMailAutoResponder;

function readFixture(string $name): string
{
    return (string) file_get_contents(__DIR__.'/fixtures/'.$name);
}

function makeProcessor(): ImapBounceProcessor
{
    return new ImapBounceProcessor(
        parser: new InboundMessageParser,
        classifier: new BounceClassifier,
        matcher: new MessageMatcher,
        tracker: new ProcessedMessageTracker,
        forwarder: $forwarder = new InboundMailForwarder,
        responder: new UnhandledMailAutoResponder($forwarder),
    );
}

it('records a hard bounce against the matched message and fires PermanentBouncedEvent', function () {
    Event::fake();

    $tracked = createMessage([
        'tracking_correlation_id' => '01234567-89ab-7cde-8123-456789abcdef',
        'tracking_recipient_contact' => 'broken@example.org',
    ]);

    $source = new InMemoryInboundMessageSource('topoffer_info', [
        'uid-1' => readFixture('postfix_hard_bounce.eml'),
    ]);

    $result = makeProcessor()->process($source);

    expect($result->hardBounces)->toBe(1);
    expect($result->softBounces)->toBe(0);

    $tracked->refresh();
    expect($tracked->bounced_at)->not->toBeNull();
    $meta = $tracked->tracking_meta;
    expect($meta['failures'][0]['source'])->toBe('imap');
    expect($meta['failures'][0]['status'])->toBe('5.1.1');
    expect($meta['failures'][0]['sub_type'])->toBe('NoEmail');
    expect($meta['success'])->toBeFalse();
    expect($meta['imap_message_bounce']['classification'])->toBe('hard_bounce');

    Event::assertDispatched(MessagePermanentBouncedEvent::class, fn ($e) => $e->message->id === $tracked->id);
    Event::assertDispatched(ImapMessageProcessedEvent::class);
});

it('records a soft bounce and fires TransientBouncedEvent with sub-type', function () {
    Event::fake();

    $tracked = createMessage([
        'tracking_correlation_id' => 'aaaaaaaa-bbbb-7ccc-8ddd-eeeeeeeeeeee',
        'tracking_recipient_contact' => 'busy@example.net',
    ]);

    $source = new InMemoryInboundMessageSource('topoffer_info', [
        'uid-2' => readFixture('postfix_soft_bounce.eml'),
    ]);

    $result = makeProcessor()->process($source);

    expect($result->softBounces)->toBe(1);

    Event::assertDispatched(MessageTransientBouncedEvent::class, fn ($e) => $e->message->id === $tracked->id
        && $e->bounceSubType === 'MailboxFull');
});

it('records a complaint and fires ComplaintEvent', function () {
    Event::fake();

    $tracked = createMessage([
        'tracking_correlation_id' => '33334444-5555-7666-8777-888899990000',
        'tracking_recipient_contact' => 'subscriber@isp.example',
    ]);

    $source = new InMemoryInboundMessageSource('topoffer_info', [
        'uid-arf' => readFixture('arf_complaint.eml'),
    ]);

    $result = makeProcessor()->process($source);

    expect($result->complaints)->toBe(1);

    $tracked->refresh();
    expect($tracked->tracking_meta['complaint'])->toBeTrue();
    expect($tracked->tracking_meta['success'])->toBeFalse();
    expect($tracked->tracking_meta['complaint_type'])->toBe('abuse');

    Event::assertDispatched(MessageComplaintEvent::class, fn ($e) => $e->message->id === $tracked->id);
});

it('fires MessageReplyReceivedEvent for genuine replies', function () {
    Event::fake();

    $tracked = createMessage([
        'tracking_correlation_id' => '77778888-9999-7aaa-8bbb-cccccccccccc',
        'tracking_recipient_contact' => 'bob@customer.example',
    ]);

    $source = new InMemoryInboundMessageSource('topoffer_info', [
        'uid-reply' => readFixture('genuine_reply.eml'),
    ]);

    $result = makeProcessor()->process($source);

    expect($result->replies)->toBe(1);

    Event::assertDispatched(MessageReplyReceivedEvent::class, fn ($e) => $e->message?->id === $tracked->id
        && $e->inboxKey === 'topoffer_info'
        && $e->fromAddress === 'bob@customer.example'
        && $e->subject === 'Re: Welcome to our service'
        && str_contains((string) $e->textBody, 'billing address'));
});

it('matches a SES-rewritten reply via tracking_message_id', function () {
    Event::fake();

    $tracked = createMessage([
        'tracking_correlation_id' => 'aaaaaaaa-bbbb-7ccc-8ddd-eeeeeeeeeeee',
        'tracking_message_id' => '0102030405060708-aabbccdd-1122-3344-5566-778899aabbcc-000000',
        'tracking_recipient_contact' => 'jane.doe@example.com',
    ]);

    $source = new InMemoryInboundMessageSource('topoffer_info', [
        'uid-reply' => readFixture('ses_rewritten_reply.eml'),
    ]);

    $result = makeProcessor()->process($source);

    expect($result->replies)->toBe(1);

    Event::assertDispatched(MessageReplyReceivedEvent::class, fn ($e) => $e->message?->id === $tracked->id
        && $e->inboxKey === 'topoffer_info'
        && $e->fromAddress === 'jane.doe@example.com');
});

it('fires MessageReplyReceivedEvent with null message when no match', function () {
    Event::fake();

    // No tracked message created — reply has nothing to match against.
    $source = new InMemoryInboundMessageSource('topoffer_info', [
        'uid-reply' => readFixture('genuine_reply.eml'),
    ]);

    $result = makeProcessor()->process($source);

    expect($result->replies)->toBe(1);

    Event::assertDispatched(MessageReplyReceivedEvent::class, fn ($e) => $e->message === null);
});

it('skips a duplicate message on a second processor pass', function () {
    createMessage([
        'tracking_correlation_id' => '01234567-89ab-7cde-8123-456789abcdef',
        'tracking_recipient_contact' => 'broken@example.org',
    ]);

    $sourceA = new InMemoryInboundMessageSource('topoffer_info', [
        'uid-1' => readFixture('postfix_hard_bounce.eml'),
    ]);
    $first = makeProcessor()->process($sourceA);

    $sourceB = new InMemoryInboundMessageSource('topoffer_info', [
        'uid-1' => readFixture('postfix_hard_bounce.eml'),
    ]);
    $second = makeProcessor()->process($sourceB);

    expect($first->hardBounces)->toBe(1)
        ->and($first->skippedDuplicate)->toBe(0);
    expect($second->hardBounces)->toBe(0)
        ->and($second->skippedDuplicate)->toBe(1);
});

it('does not flip success to false when a prior delivery confirmation exists', function () {
    Event::fake();

    $tracked = createMessage([
        'tracking_correlation_id' => '01234567-89ab-7cde-8123-456789abcdef',
        'tracking_recipient_contact' => 'broken@example.org',
        'tracking_meta' => ['success' => true, 'sns_message_delivery' => ['ok' => true]],
    ]);

    $source = new InMemoryInboundMessageSource('topoffer_info', [
        'uid-1' => readFixture('postfix_hard_bounce.eml'),
    ]);
    makeProcessor()->process($source);

    $tracked->refresh();
    expect($tracked->tracking_meta['success'])->toBeTrue();
});

it('calls markProcessed with the right classification', function () {
    createMessage([
        'tracking_correlation_id' => '01234567-89ab-7cde-8123-456789abcdef',
        'tracking_recipient_contact' => 'broken@example.org',
    ]);

    $source = new InMemoryInboundMessageSource('topoffer_info', [
        'uid-1' => readFixture('postfix_hard_bounce.eml'),
        'uid-2' => readFixture('genuine_reply.eml'),
    ]);
    makeProcessor()->process($source);

    expect($source->marked)->toBe([
        ['uid' => 'uid-1', 'classification' => BounceClassification::HardBounce],
        ['uid' => 'uid-2', 'classification' => BounceClassification::Reply],
    ]);
});

describe('report mode (deliveryReportsOnly)', function () {
    it('processes an id-matched hard bounce like the main folder', function () {
        Event::fake();

        $tracked = createMessage([
            'tracking_correlation_id' => '01234567-89ab-7cde-8123-456789abcdef',
            'tracking_recipient_contact' => 'broken@example.org',
        ]);

        $source = new InMemoryInboundMessageSource('topoffer_info', [
            'uid-1' => readFixture('postfix_hard_bounce.eml'),
        ]);

        $result = makeProcessor()->process($source, deliveryReportsOnly: true);

        expect($result->hardBounces)->toBe(1)
            ->and($result->ignoredInReportFolder)->toBe(0)
            ->and($source->marked[0]['classification'])->toBe(BounceClassification::HardBounce);
        Event::assertDispatched(MessagePermanentBouncedEvent::class, fn ($e) => $e->message->id === $tracked->id);
    });

    it('processes an id-matched complaint like the main folder', function () {
        Event::fake();

        $tracked = createMessage([
            'tracking_correlation_id' => '33334444-5555-7666-8777-888899990000',
            'tracking_recipient_contact' => 'subscriber@isp.example',
        ]);

        $source = new InMemoryInboundMessageSource('topoffer_info', [
            'uid-arf' => readFixture('arf_complaint.eml'),
        ]);

        $result = makeProcessor()->process($source, deliveryReportsOnly: true);

        expect($result->complaints)->toBe(1);
        Event::assertDispatched(MessageComplaintEvent::class, fn ($e) => $e->message->id === $tracked->id);
    });

    it('ignores a bounce that only matches via the recipient fallback', function () {
        Event::fake();

        $tracked = createMessage([
            'tracking_correlation_id' => 'ffffffff-0000-7000-8000-000000000000',
            'tracking_recipient_contact' => 'broken@example.org',
        ]);

        $source = new InMemoryInboundMessageSource('topoffer_info', [
            'uid-1' => readFixture('postfix_hard_bounce.eml'),
        ]);

        $result = makeProcessor()->process($source, deliveryReportsOnly: true);

        expect($result->hardBounces)->toBe(0)
            ->and($result->ignoredInReportFolder)->toBe(1)
            ->and($source->marked[0]['classification'])->toBe(BounceClassification::Unknown);
        expect($tracked->refresh()->bounced_at)->toBeNull();
        Event::assertNotDispatched(MessagePermanentBouncedEvent::class);
        Event::assertNotDispatched(ImapMessageProcessedEvent::class);
    });

    it('never reacts to replies, auto-replies or unknown mail', function (string $fixture) {
        Event::fake();
        config()->set('messenger.imap.forward.unhandled_to', 'humans@example.test');
        config()->set('messenger.imap.auto_reply.enabled', true);
        config()->set('messenger.imap.auto_reply.contact_address', 'info@example.test');
        Mail::fake();

        createMessage([
            'tracking_correlation_id' => '77778888-9999-7aaa-8bbb-cccccccccccc',
            'tracking_recipient_contact' => 'bob@customer.example',
        ]);

        $source = new InMemoryInboundMessageSource('topoffer_info', [
            'uid-x' => readFixture($fixture),
        ]);

        $result = makeProcessor()->process($source, deliveryReportsOnly: true);

        expect($result->ignoredInReportFolder)->toBe(1)
            ->and($result->replies + $result->autoReplies + $result->unknown)->toBe(0)
            ->and($source->marked)->toHaveCount(1)
            ->and($source->marked[0]['classification'])->toBe(BounceClassification::Unknown);
        Event::assertNotDispatched(MessageReplyReceivedEvent::class);
        Event::assertNotDispatched(ImapMessageProcessedEvent::class);
        Mail::assertNothingOutgoing();
    })->with(['genuine_reply.eml', 'auto_reply_vacation.eml', 'unsolicited_with_attachment.eml']);

    it('leaves no fingerprint for ignored mail, so the main folder can still process it', function () {
        Event::fake();

        createMessage([
            'tracking_correlation_id' => '77778888-9999-7aaa-8bbb-cccccccccccc',
            'tracking_recipient_contact' => 'bob@customer.example',
        ]);
        $raw = readFixture('genuine_reply.eml');

        makeProcessor()->process(new InMemoryInboundMessageSource('topoffer_info', ['uid-spam' => $raw]), deliveryReportsOnly: true);
        $result = makeProcessor()->process(new InMemoryInboundMessageSource('topoffer_info', ['uid-inbox' => $raw]));

        expect($result->replies)->toBe(1)
            ->and($result->skippedDuplicate)->toBe(0);
        Event::assertDispatched(MessageReplyReceivedEvent::class);
    });

    it('flags a copy of already processed mail seen', function () {
        Event::fake();

        createMessage([
            'tracking_correlation_id' => '01234567-89ab-7cde-8123-456789abcdef',
            'tracking_recipient_contact' => 'broken@example.org',
        ]);
        $raw = readFixture('postfix_hard_bounce.eml');

        makeProcessor()->process(new InMemoryInboundMessageSource('topoffer_info', ['uid-inbox' => $raw]));
        $spam = new InMemoryInboundMessageSource('topoffer_info', ['uid-spam' => $raw]);
        $result = makeProcessor()->process($spam, deliveryReportsOnly: true);

        expect($result->skippedDuplicate)->toBe(1)
            ->and($result->hardBounces)->toBe(0)
            ->and($spam->marked[0]['classification'])->toBe(BounceClassification::Unknown);
    });
});
