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
