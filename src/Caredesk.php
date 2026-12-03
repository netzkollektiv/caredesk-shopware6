<?php

declare(strict_types=1);

namespace Caredesk\Shopware6;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Uuid\Uuid;
use Caredesk\Shopware6\ScheduledTask\ReportTask;

class Caredesk extends Plugin
{
    public function activate(ActivateContext $activateContext): void
    {
        parent::activate($activateContext);
        $this->ensureTask($activateContext->getContext());
    }

    private function ensureTask(Context $context): void
    {
        if ($this->container === null) {
            return;
        }
        /** @var EntityRepository $repository */
        $repository = $this->container->get('scheduled_task.repository');
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('name', ReportTask::getTaskName()));
        if ($repository->searchIds($criteria, $context)->getTotal() > 0) {
            return;
        }
        $repository->create([[
            'id' => Uuid::randomHex(),
            'name' => ReportTask::getTaskName(),
            'scheduledTaskClass' => ReportTask::class,
            'runInterval' => ReportTask::getDefaultInterval(),
            'defaultRunInterval' => ReportTask::getDefaultInterval(),
            'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
            'nextExecutionTime' => new \DateTimeImmutable(),
        ]], $context);
    }
}
