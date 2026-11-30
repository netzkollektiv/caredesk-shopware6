<?php

declare(strict_types=1);

namespace Up2Date\Shopware6\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

class ReportTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'up2date.report';
    }

    public static function getDefaultInterval(): int
    {
        return 21600;
    }
}
