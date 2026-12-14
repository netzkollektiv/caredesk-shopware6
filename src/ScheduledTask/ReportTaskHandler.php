<?php

declare(strict_types=1);

namespace Caredesk\Shopware6\ScheduledTask;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Caredesk\Shopware6\Service\Reporter;

#[AsMessageHandler(handles: ReportTask::class)]
class ReportTaskHandler extends ScheduledTaskHandler
{
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        private readonly Reporter $reporter,
        LoggerInterface $logger
    ) {
        // Shopware 6.7 requires the exception logger, 6.6 takes it optionally, 6.5 ignores the extra argument.
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
        $this->reporter->send();
    }
}
