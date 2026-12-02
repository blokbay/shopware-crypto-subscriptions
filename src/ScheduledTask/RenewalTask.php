<?php declare(strict_types=1);

namespace Blokbay\Subscriptions\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

class RenewalTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'blokbay_subscriptions.renewals';
    }

    public static function getDefaultInterval(): int
    {
        return 3600;
    }
}
