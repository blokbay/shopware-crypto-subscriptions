<?php declare(strict_types=1);

use Blokbay\Payment\Service\PaymentUpdater;
use Blokbay\Subscriptions\Cart\SubscriptionCartValidator;
use Blokbay\Subscriptions\Command\RunRenewalsCommand;
use Blokbay\Subscriptions\Controller\SubscriptionAdminController;
use Blokbay\Subscriptions\Controller\SubscriptionStorefrontController;
use Blokbay\Subscriptions\ScheduledTask\RenewalTask;
use Blokbay\Subscriptions\ScheduledTask\RenewalTaskHandler;
use Blokbay\Subscriptions\Service\RenewalService;
use Blokbay\Subscriptions\Service\SubscriptionMailer;
use Blokbay\Subscriptions\Service\SubscriptionStore;
use Blokbay\Subscriptions\Subscriber\OrderSubscriber;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    $services->set(SubscriptionStore::class)->args([service('Doctrine\DBAL\Connection')]);

    $services->set(SubscriptionMailer::class)->args([
        service('Shopware\Core\Content\Mail\Service\MailService'),
        service('Shopware\Core\System\Currency\CurrencyFormatter'),
        service('Shopware\Core\System\SystemConfig\SystemConfigService'),
        service('logger'),
    ]);

    $services->set(RenewalService::class)->args([
        service('Doctrine\DBAL\Connection'),
        service(SubscriptionStore::class),
        service('Shopware\Core\System\SystemConfig\SystemConfigService'),
        service(PaymentUpdater::class),
        service('order_transaction.repository'),
        service('order.repository'),
        service('Shopware\Core\Checkout\Cart\SalesChannel\CartService'),
        service('Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory'),
        service('Shopware\Core\System\StateMachine\StateMachineRegistry'),
        service(SubscriptionMailer::class),
        service('logger'),
        param('kernel.secret'),
    ]);

    $services->set(OrderSubscriber::class)
        ->args([service(RenewalService::class), service('Doctrine\DBAL\Connection'), service('logger')])
        ->tag('kernel.event_subscriber');

    $services->set(SubscriptionCartValidator::class)
        ->args([service(RenewalService::class)])
        ->tag('shopware.cart.validator');

    $services->set(RenewalTask::class)->tag('shopware.scheduled.task');
    $services->set(RenewalTaskHandler::class)
        ->args([service('scheduled_task.repository'), service('logger'), service(RenewalService::class)])
        ->tag('messenger.message_handler');

    $services->set(RunRenewalsCommand::class)
        ->args([service(RenewalService::class)])
        ->tag('console.command');

    $services->set(SubscriptionStorefrontController::class)
        ->public()
        ->args([service(SubscriptionStore::class), service(RenewalService::class), service('Shopware\Storefront\Page\GenericPageLoader')])
        ->call('setContainer', [service('service_container')]);

    $services->set(SubscriptionAdminController::class)
        ->public()
        ->args([service(SubscriptionStore::class), service(RenewalService::class)]);
};
