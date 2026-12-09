<?php

declare(strict_types=1);

namespace Caredesk\Shopware6\MessageQueue;

use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

/**
 * Asks the queue worker for a report after a deploy command, so the command itself does not
 * wait for Composer and the request to caredesk.
 */
class ReportMessage implements AsyncMessageInterface
{
    public function __construct(public readonly int $queuedAt)
    {
    }
}
