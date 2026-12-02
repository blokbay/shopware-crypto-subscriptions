<?php declare(strict_types=1);

namespace Blokbay\Subscriptions\Cart;

use Blokbay\Payment\Handler\BlokbayPaymentHandler;
use Blokbay\Subscriptions\Service\RenewalService;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartValidatorInterface;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * A cart with a crypto subscription needs a customer account (renewal emails and the "Crypto subscriptions" page) and the Blokbay
 * crypto payment method (every renewal is paid on Blokbay).
 */
class SubscriptionCartValidator implements CartValidatorInterface
{
    public function __construct(private readonly RenewalService $renewals)
    {
    }

    public function validate(Cart $cart, ErrorCollection $errors, SalesChannelContext $context): void
    {
        if ($this->renewals->isCreatingRenewal()) {
            return;
        }
        $has = false;
        foreach ($cart->getLineItems()->filterFlatByType(LineItem::PRODUCT_LINE_ITEM_TYPE) as $item) {
            $fields = $item->getPayloadValue('customFields');
            if (\is_array($fields) && RenewalService::period($fields[RenewalService::CF_PERIOD] ?? null) !== null) {
                $has = true;
                break;
            }
        }
        if (!$has) {
            return;
        }
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            $errors->add(new SubscriptionCartError('blokbay-subscription-account', $customer !== null));
        }
        if ($context->getPaymentMethod()->getHandlerIdentifier() !== BlokbayPaymentHandler::class) {
            $errors->add(new SubscriptionCartError('blokbay-subscription-payment', true));
        }
    }
}
