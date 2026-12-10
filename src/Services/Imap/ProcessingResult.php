<?php

declare(strict_types=1);

namespace Topoff\Messenger\Services\Imap;

/**
 * Aggregate counts from one ImapBounceProcessor run, returned to the caller
 * (typically the queued ProcessImapInboxJob or the fetch-bounces command).
 */
final class ProcessingResult
{
    public int $hardBounces = 0;

    public int $softBounces = 0;

    public int $complaints = 0;

    public int $replies = 0;

    public int $autoReplies = 0;

    public int $unknown = 0;

    public int $skippedDuplicate = 0;

    public int $ignoredInReportFolder = 0;

    public int $errors = 0;

    public function __construct(public readonly string $inboxKey) {}

    /**
     * Adds the counts of another pass over the same inbox (e.g. a report
     * folder) to this result.
     */
    public function merge(self $other): self
    {
        $this->hardBounces += $other->hardBounces;
        $this->softBounces += $other->softBounces;
        $this->complaints += $other->complaints;
        $this->replies += $other->replies;
        $this->autoReplies += $other->autoReplies;
        $this->unknown += $other->unknown;
        $this->skippedDuplicate += $other->skippedDuplicate;
        $this->ignoredInReportFolder += $other->ignoredInReportFolder;
        $this->errors += $other->errors;

        return $this;
    }

    /**
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        return [
            'inbox_key' => $this->inboxKey,
            'hard_bounces' => $this->hardBounces,
            'soft_bounces' => $this->softBounces,
            'complaints' => $this->complaints,
            'replies' => $this->replies,
            'auto_replies' => $this->autoReplies,
            'unknown' => $this->unknown,
            'skipped_duplicate' => $this->skippedDuplicate,
            'ignored_in_report_folder' => $this->ignoredInReportFolder,
            'errors' => $this->errors,
        ];
    }
}
