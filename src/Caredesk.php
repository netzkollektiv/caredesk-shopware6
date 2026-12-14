<?php

declare(strict_types=1);

namespace Caredesk\Shopware6;

use Shopware\Core\Framework\Plugin;

/**
 * The report task is registered through its shopware.scheduled.task tag: Shopware creates it
 * when the plugin is activated or updated and keeps it through system updates.
 */
class Caredesk extends Plugin
{
}
