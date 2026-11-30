<?php

declare(strict_types=1);

namespace Up2Date\Shopware6\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Up2Date\Shopware6\Service\Reporter;

#[AsCommand(name: 'up2date:report', description: 'Sendet Versionen an up2date.')]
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
