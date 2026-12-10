<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Topoff\Messenger\Jobs\ProcessImapInboxJob;
use Topoff\Messenger\Services\Imap\ImapBounceProcessor;
use Topoff\Messenger\Services\Imap\ImapClientFactory;
use Topoff\Messenger\Services\Imap\ProcessingResult;

const HEARTBEAT_URL = 'https://ping.example.test/heartbeat-uuid';

function imapJobClient(?object $folder): object
{
    return new readonly class($folder)
    {
        public function __construct(private ?object $folder) {}

        public function connect(): void {}

        public function disconnect(): void {}

        public function getFolder(string $name): ?object
        {
            return $this->folder;
        }
    };
}

function imapJobFactory(object $client): ImapClientFactory
{
    $factory = Mockery::mock(ImapClientFactory::class)->makePartial();
    $factory->shouldReceive('make')->andReturn($client);

    return $factory;
}

function imapJobProcessor(?Throwable $throws = null): ImapBounceProcessor
{
    $processor = Mockery::mock(ImapBounceProcessor::class);
    $expectation = $processor->shouldReceive('process');
    $throws instanceof Throwable
        ? $expectation->andThrow($throws)
        : $expectation->andReturn(new ProcessingResult('topoffer_info'));

    return $processor;
}

function configureImapJobInbox(?string $pingUrl): void
{
    config()->set('messenger.imap.inboxes', [
        'topoffer_info' => array_filter([
            'host' => 'h',
            'username' => 'u',
            'password' => 'p',
            'ping_url' => $pingUrl,
        ], fn ($value): bool => $value !== null),
    ]);
}

it('pings the heartbeat url after a successful sweep', function () {
    Http::fake([HEARTBEAT_URL => Http::response('', 200)]);
    configureImapJobInbox(HEARTBEAT_URL);

    new ProcessImapInboxJob('topoffer_info')
        ->handle(imapJobFactory(imapJobClient(new stdClass)), imapJobProcessor());

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === HEARTBEAT_URL && $request->method() === 'GET');
});

it('does not ping when no heartbeat url is configured', function () {
    Http::fake();
    configureImapJobInbox(null);

    new ProcessImapInboxJob('topoffer_info')
        ->handle(imapJobFactory(imapJobClient(new stdClass)), imapJobProcessor());

    Http::assertNothingSent();
});

it('does not ping when the sweep fails', function () {
    Http::fake();
    configureImapJobInbox(HEARTBEAT_URL);

    expect(fn () => new ProcessImapInboxJob('topoffer_info')
        ->handle(imapJobFactory(imapJobClient(new stdClass)), imapJobProcessor(new RuntimeException('IMAP login failed'))))
        ->toThrow(RuntimeException::class, 'IMAP login failed');

    Http::assertNothingSent();
});

it('does not ping when the inbox folder is missing', function () {
    Http::fake();
    configureImapJobInbox(HEARTBEAT_URL);

    expect(fn () => new ProcessImapInboxJob('topoffer_info')
        ->handle(imapJobFactory(imapJobClient(null)), imapJobProcessor()))
        ->toThrow(RuntimeException::class);

    Http::assertNothingSent();
});

it('keeps the sweep successful when the heartbeat ping fails', function () {
    Http::fake([HEARTBEAT_URL => Http::response('', 500)]);
    Log::spy();
    configureImapJobInbox(HEARTBEAT_URL);

    $result = new ProcessImapInboxJob('topoffer_info')
        ->handle(imapJobFactory(imapJobClient(new stdClass)), imapJobProcessor());

    expect($result)->toBeInstanceOf(ProcessingResult::class);
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'ProcessImapInboxJob: heartbeat ping failed'
            && $context['status'] === 500
            && ! str_contains((string) json_encode($context), 'heartbeat-uuid'))
        ->once();
});

it('keeps the heartbeat url out of the log when the ping cannot connect', function () {
    Http::fake([HEARTBEAT_URL => fn () => throw new ConnectionException('cURL error 28 for '.HEARTBEAT_URL)]);
    Log::spy();
    configureImapJobInbox(HEARTBEAT_URL);

    new ProcessImapInboxJob('topoffer_info')
        ->handle(imapJobFactory(imapJobClient(new stdClass)), imapJobProcessor());

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'ProcessImapInboxJob: heartbeat ping failed'
            && $context['exception'] === ConnectionException::class
            && ! str_contains((string) json_encode($context), 'heartbeat-uuid'))
        ->once();
});

/**
 * @param  array<string, object>  $folders  folder name → folder double
 */
function imapJobClientWithFolders(array $folders): object
{
    return new readonly class($folders)
    {
        /** @param array<string, object> $folders */
        public function __construct(private array $folders) {}

        public function connect(): void {}

        public function disconnect(): void {}

        public function getFolder(string $name): ?object
        {
            return $this->folders[$name] ?? null;
        }
    };
}

/**
 * Records every process() call as [folder double, deliveryReportsOnly, afterProcess map].
 *
 * @param  ArrayObject<int, array{0: object, 1: bool, 2: array<string, string>}>  $calls
 */
function recordingImapJobProcessor(ArrayObject $calls): ImapBounceProcessor
{
    $processor = Mockery::mock(ImapBounceProcessor::class);
    $processor->shouldReceive('process')->andReturnUsing(function (object $source, int $limit, bool $deliveryReportsOnly = false) use ($calls): ProcessingResult {
        $read = fn (string $property): mixed => new ReflectionProperty($source, $property)->getValue($source);
        $calls[] = [$read('folder'), $deliveryReportsOnly, $read('afterProcess')];

        $result = new ProcessingResult('topoffer_info');
        $deliveryReportsOnly ? $result->ignoredInReportFolder = 2 : $result->replies = 1;

        return $result;
    });

    return $processor;
}

function configureImapJobInboxWithReportFolders(mixed $reportFolders): void
{
    configureImapJobInbox(HEARTBEAT_URL);
    config()->set('messenger.imap.inboxes.topoffer_info.report_folders', $reportFolders);
    config()->set('messenger.imap.after_process', [
        'bounce' => 'move', 'complaint' => 'move', 'reply' => 'move', 'auto_reply' => 'move', 'unknown' => 'move',
    ]);
}

it('reads the report folders after the main folder in report mode', function () {
    Http::fake([HEARTBEAT_URL => Http::response('', 200)]);
    configureImapJobInboxWithReportFolders(['Spam']);
    $inbox = new stdClass;
    $spam = new stdClass;
    $calls = new ArrayObject;

    $result = new ProcessImapInboxJob('topoffer_info')
        ->handle(imapJobFactory(imapJobClientWithFolders(['INBOX' => $inbox, 'Spam' => $spam])), recordingImapJobProcessor($calls));

    expect($calls)->toHaveCount(2)
        ->and($calls[0][0])->toBe($inbox)
        ->and($calls[0][1])->toBeFalse()
        ->and($calls[0][2]['reply'])->toBe('move')
        ->and($calls[1][0])->toBe($spam)
        ->and($calls[1][1])->toBeTrue()
        ->and($calls[1][2])->toMatchArray(['bounce' => 'move', 'complaint' => 'move', 'reply' => 'seen', 'auto_reply' => 'seen', 'unknown' => 'seen'])
        ->and($result->replies)->toBe(1)
        ->and($result->ignoredInReportFolder)->toBe(2);
    Http::assertSentCount(1);
});

it('reads only the main folder without report folders', function (mixed $reportFolders) {
    Http::fake([HEARTBEAT_URL => Http::response('', 200)]);
    configureImapJobInboxWithReportFolders($reportFolders);
    $calls = new ArrayObject;

    new ProcessImapInboxJob('topoffer_info')
        ->handle(imapJobFactory(imapJobClientWithFolders(['INBOX' => new stdClass])), recordingImapJobProcessor($calls));

    expect($calls)->toHaveCount(1)
        ->and($calls[0][1])->toBeFalse();
})->with([[[]], [null], ['Spam'], [[' ', 42]]]);

it('fails without a heartbeat when a report folder is missing, after processing the main folder', function () {
    Http::fake();
    configureImapJobInboxWithReportFolders(['Spam']);
    $calls = new ArrayObject;

    expect(fn () => new ProcessImapInboxJob('topoffer_info')
        ->handle(imapJobFactory(imapJobClientWithFolders(['INBOX' => new stdClass])), recordingImapJobProcessor($calls)))
        ->toThrow(RuntimeException::class, "report folder(s) 'Spam' failed");

    expect($calls)->toHaveCount(1);
    Http::assertNothingSent();
});
