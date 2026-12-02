<?php declare(strict_types=1);

namespace Blokbay\Subscriptions\Command;

use Blokbay\Subscriptions\Service\RenewalService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Runs the renewal check at once (the scheduled task runs it every hour). --now=<unix time> simulates a date, for tests. */
#[AsCommand(name: 'blokbay:subscriptions:run', description: 'Run the Blokbay crypto subscriptions renewal check now')]
class RunRenewalsCommand extends Command
{
    public function __construct(private readonly RenewalService $renewals)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('now', null, InputOption::VALUE_REQUIRED, 'Unix time to use as "now" (tests)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $now = $input->getOption('now');
        $done = $this->renewals->run(\is_string($now) && ctype_digit($now) ? (int) $now : null, true);
        $output->writeln((string) json_encode($done === [] ? new \stdClass() : $done));

        return self::SUCCESS;
    }
}
