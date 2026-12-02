<?php declare(strict_types=1);

namespace Blokbay\Subscriptions\ScheduledTask;

use Blokbay\Subscriptions\Service\RenewalService;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Hourly renewal check (payment links, reminders, suspension, expiry). */
#[AsMessageHandler(handles: RenewalTask::class)]
class RenewalTaskHandler extends ScheduledTaskHandler
{
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $exceptionLogger,
        private readonly RenewalService $renewals,
    ) {
        parent::__construct($scheduledTaskRepository, $exceptionLogger);
    }

    public function run(): void
    {
        $this->renewals->run();
    }
}
