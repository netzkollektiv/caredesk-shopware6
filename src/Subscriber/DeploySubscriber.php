<?php

declare(strict_types=1);

namespace Caredesk\Shopware6\Subscriber;

use Caredesk\Shopware6\MessageQueue\ReportMessage;
use Caredesk\Shopware6\Service\Reporter;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;

class DeploySubscriber implements EventSubscriberInterface
{
    private const COMMANDS = [
        'system:update:finish',
        'database:migrate',
        'plugin:install',
        'plugin:update',
        'plugin:uninstall',
        'plugin:activate',
        'plugin:deactivate',
        'plugin:refresh',
    ];

    /**
     * Reporter and logger stay first: right after a plugin update the old container still builds
     * this subscriber with (Reporter, LoggerInterface), and the command must not fail then.
     */
    public function __construct(
        private readonly Reporter $reporter,
        private readonly LoggerInterface $logger,
        private readonly ?MessageBusInterface $bus = null
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [ConsoleEvents::TERMINATE => 'afterCommand'];
    }

    public function afterCommand(ConsoleTerminateEvent $event): void
    {
        if ($event->getExitCode() !== 0) {
            return;
        }
        $name = $event->getCommand()?->getName() ?? '';
        if (!in_array($name, self::COMMANDS, true)) {
            return;
        }
        // Only queued: the report runs Composer and waits for caredesk, which must not hold up the command.
        try {
            if ($this->bus !== null) {
                $this->bus->dispatch(new ReportMessage(time()));
            } else {
                $this->reporter->send();
            }
        } catch (\Throwable $exception) {
            $this->logger->error('caredesk: ' . $exception->getMessage());
        }
    }
}
