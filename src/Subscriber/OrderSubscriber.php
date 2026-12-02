<?php declare(strict_types=1);

namespace Blokbay\Subscriptions\Subscriber;

use Blokbay\Subscriptions\Service\RenewalService;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Event\StateMachineTransitionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Placed order: pending subscriptions for its subscription products. Paid transaction (webhook or return of the gateway plugin, or
 * marked paid by hand in the administration): the subscriptions start, or the renewal is applied.
 */
class OrderSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly RenewalService $renewals,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CheckoutOrderPlacedEvent::class => 'onOrderPlaced',
            StateMachineTransitionEvent::class => 'onTransition',
        ];
    }

    public function onOrderPlaced(CheckoutOrderPlacedEvent $event): void
    {
        try {
            $this->renewals->createFromOrder($event->getOrderId());
        } catch (\Throwable $e) {
            $this->logger->error('Blokbay Crypto Subscriptions: subscriptions not created: ' . $e->getMessage());
        }
    }

    public function onTransition(StateMachineTransitionEvent $event): void
    {
        if ($event->getEntityName() !== OrderTransactionDefinition::ENTITY_NAME || $event->getToPlace()->getTechnicalName() !== OrderTransactionStates::STATE_PAID) {
            return;
        }
        $orderId = $this->connection->fetchOne(
            'SELECT LOWER(HEX(order_id)) FROM order_transaction WHERE id = :id AND version_id = :v',
            ['id' => Uuid::fromHexToBytes($event->getEntityId()), 'v' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]
        );
        if (!\is_string($orderId) || $orderId === '') {
            return;
        }
        try {
            $this->renewals->orderPaid($orderId);
        } catch (\Throwable $e) {
            $this->logger->error('Blokbay Crypto Subscriptions: paid order not applied: ' . $e->getMessage());
        }
    }
}
