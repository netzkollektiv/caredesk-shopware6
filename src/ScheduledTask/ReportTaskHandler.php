<?php

declare(strict_types=1);

namespace Caredesk\Shopware6\ScheduledTask;

use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Caredesk\Shopware6\Service\Reporter;

#[AsMessageHandler(handles: ReportTask::class)]
class ReportTaskHandler extends ScheduledTaskHandler
{
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        private readonly Reporter $reporter
    ) {
        parent::__construct($scheduledTaskRepository);
    }

    public function run(): void
    {
        $this->reporter->send();
    }
}
