<?php

declare(strict_types=1);

namespace Caredesk\Shopware6\Subscriber;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Caredesk\Shopware6\Service\Reporter;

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

    public function __construct(
        private readonly Reporter $reporter,
        private readonly LoggerInterface $logger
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
        try {
            $this->reporter->send();
        } catch (\Throwable $exception) {
            $this->logger->error('caredesk: ' . $exception->getMessage());
        }
    }
}
