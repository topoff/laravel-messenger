<?php

declare(strict_types=1);

namespace Topoff\Messenger\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
use Topoff\Messenger\Services\Imap\ImapBounceProcessor;
use Topoff\Messenger\Services\Imap\ImapClientFactory;
use Topoff\Messenger\Services\Imap\ProcessingResult;
use Topoff\Messenger\Services\Imap\WebklexInboundMessageSource;

/**
 * One inbox-sweep job. Pulled in by the scheduler (registered in
 * MessengerServiceProvider) or run on-demand via messenger:imap:fetch.
 *
 * Marked ShouldBeUnique so the scheduler does not stack overlapping runs
 * against the same inbox when one pass takes longer than the cron interval.
 *
 * After a successful pass the job calls the inbox's optional `ping_url`
 * (heartbeat, e.g. an Oh Dear cron check). It pings from inside the job, not
 * from the scheduler, so the heartbeat proves that the inbox was actually
 * read — a failing IMAP login or a missing scheduler entry both stop it.
 *
 * An inbox may list `report_folders` (e.g. the provider's spam folder). They
 * are read after the main folder, over the same connection and under the same
 * inbox key (shared duplicate protection), in report mode: only id-matched
 * bounces and complaints are processed, everything else is only flagged
 * seen and stays where it is. A report folder that fails is logged, the job
 * fails after all folders were tried — and the heartbeat is not pinged.
 */
class ProcessImapInboxJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $uniqueFor = 3600;

    public function __construct(public string $inboxKey) {}

    public function uniqueId(): string
    {
        return 'messenger.imap.inbox.'.$this->inboxKey;
    }

    public function handle(ImapClientFactory $factory, ImapBounceProcessor $processor): ProcessingResult
    {
        $config = $factory->configFor($this->inboxKey);
        $folderName = (string) ($config['folder'] ?? 'INBOX');
        $limit = (int) ($config['max_messages_per_run'] ?? 200);
        $sinceDays = isset($config['fetch_since_days']) ? (int) $config['fetch_since_days'] : null;

        $client = null;
        try {
            $client = $factory->make($this->inboxKey);
            $client->connect();
            $folder = $client->getFolder($folderName);
            if ($folder === null) {
                throw new \RuntimeException("IMAP folder '{$folderName}' not found on inbox '{$this->inboxKey}'.");
            }

            $source = new WebklexInboundMessageSource(
                inboxKey: $this->inboxKey,
                folder: $folder,
                afterProcess: (array) config('messenger.imap.after_process'),
                folders: (array) config('messenger.imap.folders'),
                sinceDays: $sinceDays,
            );

            $result = $processor->process($source, $limit);

            $failedReportFolders = [];
            foreach ($this->reportFolders($config) as $reportFolderName) {
                try {
                    $result->merge($this->processReportFolder($client, $processor, $reportFolderName, $limit, $sinceDays));
                } catch (Throwable $e) {
                    $failedReportFolders[] = $reportFolderName;
                    Log::error('ProcessImapInboxJob: report folder failed', [
                        'inbox_key' => $this->inboxKey,
                        'folder' => $reportFolderName,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            Log::info('ProcessImapInboxJob: pass complete', $result->toArray());

            if ($failedReportFolders !== []) {
                throw new \RuntimeException("IMAP report folder(s) '".implode("', '", $failedReportFolders)."' failed on inbox '{$this->inboxKey}'.");
            }

            $this->pingHeartbeat($config['ping_url'] ?? null);

            return $result;
        } catch (Throwable $e) {
            Log::error('ProcessImapInboxJob: failed', [
                'inbox_key' => $this->inboxKey,
                'error' => $e->getMessage(),
                'file' => $e->getFile().':'.$e->getLine(),
            ]);
            throw $e;
        } finally {
            try {
                $client?->disconnect();
            } catch (Throwable) {
                // ignore
            }
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private function reportFolders(array $config): array
    {
        $folders = $config['report_folders'] ?? [];
        if (! is_array($folders)) {
            return [];
        }

        return array_values(array_filter(
            array_map(trim(...), array_filter($folders, is_string(...))),
            fn (string $name): bool => $name !== '',
        ));
    }

    /**
     * Report mode: replies, auto-replies and unknown mail are only flagged
     * seen (the processor reports everything it ignores as Unknown).
     */
    private function processReportFolder(
        object $client,
        ImapBounceProcessor $processor,
        string $folderName,
        int $limit,
        ?int $sinceDays,
    ): ProcessingResult {
        $folder = $client->getFolder($folderName);
        if ($folder === null) {
            throw new \RuntimeException("IMAP report folder '{$folderName}' not found on inbox '{$this->inboxKey}'.");
        }

        $afterProcess = array_merge((array) config('messenger.imap.after_process'), [
            'reply' => 'seen',
            'auto_reply' => 'seen',
            'unknown' => 'seen',
        ]);

        $source = new WebklexInboundMessageSource(
            inboxKey: $this->inboxKey,
            folder: $folder,
            afterProcess: $afterProcess,
            folders: (array) config('messenger.imap.folders'),
            sinceDays: $sinceDays,
        );

        return $processor->process($source, $limit, deliveryReportsOnly: true);
    }

    /**
     * A failed ping must never fail the sweep — the missing heartbeat is
     * what raises the alarm. Short timeouts keep the ping well inside the
     * worker timeout; the log carries no exception message, because
     * transport errors repeat the URL and its secret check token.
     */
    private function pingHeartbeat(mixed $url): void
    {
        if (! is_string($url) || trim($url) === '') {
            return;
        }

        try {
            Http::connectTimeout(3)->timeout(5)->get(trim($url))->throw();
        } catch (Throwable $e) {
            Log::warning('ProcessImapInboxJob: heartbeat ping failed', [
                'inbox_key' => $this->inboxKey,
                'exception' => $e::class,
                'status' => $e instanceof RequestException ? $e->response->status() : null,
            ]);
        }
    }
}
