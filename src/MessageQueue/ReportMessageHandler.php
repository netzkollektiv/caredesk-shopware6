<?php

declare(strict_types=1);

namespace Caredesk\Shopware6\MessageQueue;

use Caredesk\Shopware6\Service\Reporter;

class ReportMessageHandler
{
    public function __construct(private readonly Reporter $reporter)
    {
    }

    public function __invoke(ReportMessage $message): void
    {
        // A deploy runs several commands in a row and queues one message for each. A report
        // that started after a message was queued already contains its changes.
        $lastStarted = $this->reporter->lastStartedAt();
        if ($lastStarted !== null && $lastStarted >= $message->queuedAt) {
            return;
        }
        $this->reporter->send();
    }
}
