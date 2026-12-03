<?php

declare(strict_types=1);

namespace Caredesk\Shopware6\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Caredesk\Shopware6\Service\Reporter;

#[AsCommand(name: 'caredesk:report', description: 'Sendet Versionen an caredesk.')]
class ReportCommand extends Command
{
    public function __construct(private readonly Reporter $reporter)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln($this->reporter->send());
        return Command::SUCCESS;
    }
}
