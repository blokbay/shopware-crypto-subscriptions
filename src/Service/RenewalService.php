<?php declare(strict_types=1);

namespace Blokbay\Subscriptions\Service;

use Blokbay\Payment\Handler\BlokbayPaymentHandler;
use Blokbay\Payment\Service\BlokbayApi;
use Blokbay\Payment\Service\PaymentUpdater;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Delivery\DeliveryProcessor;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Content\Product\Cart\ProductCartProcessor;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Renewal cycle: subscriptions are created when an order with subscription products is placed and start when it is paid; a renewal
 * order (same product, quantity and price as at sign-up, no shipping cost) is created some days before each due date and the customer
 * receives a "Pay now" link by email; reminders, suspension and expiry follow the settings. Nothing is ever charged automatically: the
 * customer pays each renewal on the Blokbay payment page and the webhook of the gateway plugin marks the renewal order as paid.
 */
class RenewalService
{
    public const CF_PERIOD = 'blokbay_sub_period';
    public const CF_LENGTH = 'blokbay_sub_length';
    public const CF_RENEWAL_OF = 'blokbay_sub_renewal_of';
    public const CONFIG = 'BlokbaySubscriptions.config.';
    private const LOCK = 'BlokbaySubscriptions.state.runLock';

    /** True while this service places a renewal order (the order placed listener and the cart validator leave it alone). */
    private bool $creatingRenewal = false;

    /**
     * @param EntityRepository<OrderTransactionCollection> $transactionRepository
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly SubscriptionStore $store,
        private readonly SystemConfigService $config,
        private readonly PaymentUpdater $updater,
        private readonly EntityRepository $transactionRepository,
        private readonly EntityRepository $orderRepository,
        private readonly CartService $cartService,
        private readonly AbstractSalesChannelContextFactory $contextFactory,
        private readonly StateMachineRegistry $stateMachine,
        private readonly SubscriptionMailer $mailer,
        private readonly LoggerInterface $logger,
        private readonly string $secret,
    ) {
    }

    public function isCreatingRenewal(): bool
    {
        return $this->creatingRenewal;
    }

    /** @return array{invoice_days: int, reminder_days: list<int>, grace_days: int, expire_days: int} */
    public function renewalConfig(): array
    {
        $raw = [];
        foreach (['invoiceDays' => 'invoice_days', 'graceDays' => 'grace_days', 'expireDays' => 'expire_days', 'reminderDays' => 'reminder_days'] as $k => $name) {
            $v = $this->config->get(self::CONFIG . $k);
            if (\is_scalar($v) && (string) $v !== '') {
                $raw[$name] = (string) $v;
            } elseif ($k === 'reminderDays' && $v === '') {
                $raw[$name] = '';
            }
        }

        return Schedule::config($raw);
    }

    public static function period(mixed $v): ?string
    {
        return \is_string($v) && \in_array($v, Schedule::PERIODS, true) ? $v : null;
    }

    /**
     * A placed order: one pending subscription for each line whose product is a crypto subscription.
     */
    public function createFromOrder(string $orderId): int
    {
        if ($this->creatingRenewal) {
            return 0;
        }
        $o = $this->connection->fetchAssociative(
            'SELECT LOWER(HEX(o.id)) id, LOWER(HEX(o.version_id)) version_id, LOWER(HEX(o.sales_channel_id)) sales_channel_id, LOWER(HEX(o.language_id)) language_id,
                    LOWER(HEX(o.currency_id)) currency_id, c.iso_code, o.custom_fields, LOWER(HEX(oc.customer_id)) customer_id, oc.email
             FROM `order` o JOIN currency c ON c.id = o.currency_id LEFT JOIN order_customer oc ON oc.order_id = o.id AND oc.order_version_id = o.version_id
             WHERE o.id = :id AND o.version_id = :v',
            ['id' => Uuid::fromHexToBytes($orderId), 'v' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]
        );
        if ($o === false) {
            return 0;
        }
        $cf = json_decode((string) $o['custom_fields'], true);
        if (\is_array($cf) && !empty($cf[self::CF_RENEWAL_OF])) {
            return 0;
        }
        if ($this->store->byParentOrder($orderId, 'pending') !== [] || $this->store->byParentOrder($orderId, 'active') !== []) {
            return 0;
        }
        $items = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(id)) id, LOWER(HEX(product_id)) product_id, label, quantity, unit_price, total_price, price, payload FROM order_line_item
             WHERE order_id = :o AND order_version_id = :v AND type = :t AND parent_id IS NULL',
            ['o' => Uuid::fromHexToBytes($orderId), 'v' => Uuid::fromHexToBytes($o['version_id']), 't' => 'product']
        );
        $n = 0;
        foreach ($items as $it) {
            $payload = json_decode((string) $it['payload'], true);
            $fields = \is_array($payload['customFields'] ?? null) ? $payload['customFields'] : [];
            if (!isset($fields[self::CF_PERIOD])) {
                $fields = $this->productFields((string) $it['product_id']);
            }
            $period = self::period($fields[self::CF_PERIOD] ?? null);
            if ($period === null) {
                continue;
            }
            $price = json_decode((string) $it['price'], true);
            $rate = (float) ($price['taxRules'][0]['taxRate'] ?? 0);
            $qty = max(1, (int) $it['quantity']);
            $id = $this->store->create([
                'status' => 'pending',
                'sales_channel_id' => $o['sales_channel_id'],
                'language_id' => $o['language_id'],
                'currency_id' => $o['currency_id'],
                'currency' => strtoupper((string) $o['iso_code']),
                'customer_id' => (string) $o['customer_id'],
                'email' => (string) $o['email'],
                'product_id' => (string) $it['product_id'],
                'product_name' => mb_substr((string) $it['label'], 0, 255),
                'quantity' => $qty,
                'unit_price' => (string) $it['unit_price'],
                'amount' => (string) $it['total_price'],
                'tax_rate' => (string) $rate,
                'period' => $period,
                'length' => max(0, (int) ($fields[self::CF_LENGTH] ?? 0)),
                'payments' => 0,
                'next_at' => 0,
                'anchor' => 0,
                'parent_order_id' => $orderId,
                'parent_line_item_id' => (string) $it['id'],
            ]);
            $this->store->log($id, 'created');
            ++$n;
        }

        return $n;
    }

    /**
     * An order transaction became paid: the first order starts its subscriptions, a renewal order renews its subscription.
     */
    public function orderPaid(string $orderId, ?int $now = null): void
    {
        $now ??= time();
        $cf = $this->connection->fetchOne('SELECT custom_fields FROM `order` WHERE id = :id AND version_id = :v', ['id' => Uuid::fromHexToBytes($orderId), 'v' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]);
        $cf = \is_string($cf) ? json_decode($cf, true) : null;
        $subId = \is_array($cf) && \is_string($cf[self::CF_RENEWAL_OF] ?? null) ? $cf[self::CF_RENEWAL_OF] : '';
        if ($subId !== '') {
            $this->renewalPaid($subId, $orderId, $now);

            return;
        }
        foreach ($this->store->byParentOrder($orderId, 'pending') as $sub) {
            $start = Schedule::start($now, $sub['period']);
            $this->store->update($sub['id'], ['status' => 'active', 'next_at' => $start['next'], 'anchor' => $start['anchor'], 'payments' => $start['payments'], 'started_at' => $now]);
            $this->store->log($sub['id'], 'started', ['order' => $orderId]);
        }
    }

    public function renewalPaid(string $subId, string $orderId, int $now): void
    {
        $sub = $this->store->get($subId);
        if ($sub === null || !\in_array($sub['status'], ['active', 'suspended', 'expired'], true)) {
            return;
        }
        foreach ($sub['history'] as $h) {
            if (($h['event'] ?? '') === 'renewed' && ($h['order'] ?? '') === $orderId) {
                return; // Already applied.
            }
        }
        if ($sub['status'] === 'expired') {
            $sub['status'] = 'suspended'; // Paid late, after the expiry: a new period from the payment.
        }
        $dates = Schedule::after_payment($sub, $now);
        $this->store->update($subId, ['status' => 'active', 'next_at' => $dates['next'], 'anchor' => $dates['anchor'], 'payments' => $dates['payments'], 'renewal_order_id' => null, 'reminders' => [], 'suspended_at' => 0, 'ended_at' => 0]);
        $this->store->log($subId, 'renewed', ['order' => $orderId]);
    }

    /**
     * Hourly check of all live subscriptions (and of the open renewal payments, in case a webhook was missed).
     *
     * @return array<string, int> actions applied
     */
    public function run(?int $now = null, bool $force = false): array
    {
        $now ??= time();
        $lock = (int) $this->config->get(self::LOCK);
        if (!$force && $lock > time()) {
            return ['locked' => 1];
        }
        $this->config->set(self::LOCK, time() + 600);
        $done = [];
        try {
            $cfg = $this->renewalConfig();
            $checks = 0;
            foreach ($this->store->liveIds() as $id) {
                $sub = $this->store->get($id);
                if ($sub === null) {
                    continue;
                }
                if ($sub['renewal'] !== '' && $checks < 20 && $this->checkPayment($sub['renewal'])) {
                    ++$checks;
                    $sub = $this->store->get($id) ?? $sub;
                }
                $decision = Schedule::decide($sub, $now, $cfg);
                if ($decision['action'] !== 'none') {
                    $this->apply($sub, $decision, $now, $cfg);
                    $done[$decision['action']] = ($done[$decision['action']] ?? 0) + 1;
                }
            }
        } finally {
            $this->config->set(self::LOCK, 0);
        }

        return $done;
    }

    /**
     * @param array<string, mixed> $sub
     * @param array<string, mixed> $decision
     * @param array<string, mixed> $cfg
     */
    public function apply(array $sub, array $decision, int $now, array $cfg): void
    {
        $id = $sub['id'];
        switch ($decision['action']) {
            case 'invoice':
                $orderId = $this->createRenewalOrder($sub);
                if ($orderId !== null) {
                    $sub = $this->store->get($id) ?? $sub;
                    $this->mail('invoice', $sub, $orderId, $cfg);
                }
                break;
            case 'remind':
                $this->store->update($id, ['reminders' => array_merge($sub['reminders'], $decision['mark'])]);
                if ($sub['renewal'] !== '' && $this->needsPayment($sub['renewal'])) {
                    $this->mail('reminder', $sub, $sub['renewal'], $cfg);
                }
                break;
            case 'suspend':
                $this->store->update($id, ['status' => 'suspended', 'suspended_at' => $now]);
                $sub['status'] = 'suspended';
                $sub['suspended'] = $sub['suspended_at'] = $now;
                $this->store->log($id, 'suspended');
                $this->mail('suspended', $sub, $sub['renewal'] !== '' && $this->needsPayment($sub['renewal']) ? $sub['renewal'] : null, $cfg);
                break;
            case 'expire':
                $this->close($sub, 'expired', $now);
                $this->mail('expired', $sub, null, $cfg);
                break;
            case 'end':
                $this->close($sub, 'ended', $now);
                break;
            case 'cancel':
                $this->close($sub, 'cancelled', $now);
                break;
        }
    }

    /** @param array<string, mixed> $sub */
    public function close(array $sub, string $status, int $now): void
    {
        if ($sub['renewal'] !== '' && $this->needsPayment($sub['renewal'])) {
            $this->cancelOrder($sub['renewal']);
        }
        $this->store->update($sub['id'], ['status' => $status, 'renewal_order_id' => null, 'ended_at' => $now]);
        $this->store->log($sub['id'], $status);
    }

    /**
     * Customer or store cancels: active until the end of the paid period ("pending-cancel"), or at once when suspended or overdue.
     */
    public function cancel(string $subId, ?int $now = null): string
    {
        $now ??= time();
        $sub = $this->store->get($subId);
        if ($sub === null) {
            return '';
        }
        $status = Schedule::status_after_cancel($sub, $now);
        if ($status === 'cancelled') {
            $this->close($sub, 'cancelled', $now);
        } elseif ($status === 'pending-cancel') {
            if ($sub['renewal'] !== '' && $this->needsPayment($sub['renewal'])) {
                $this->cancelOrder($sub['renewal']);
            }
            $this->store->update($subId, ['status' => 'pending-cancel', 'renewal_order_id' => null]);
            $this->store->log($subId, 'pending-cancel');
        }

        return $status;
    }

    /**
     * "Send payment link now" of the administration: creates the renewal order if there is none, then emails the link.
     */
    public function sendLinkNow(string $subId): bool
    {
        $sub = $this->store->get($subId);
        if ($sub === null || !\in_array($sub['status'], ['active', 'suspended'], true) || Schedule::all_paid($sub)) {
            return false;
        }
        $orderId = $sub['renewal'] !== '' && $this->needsPayment($sub['renewal']) ? $sub['renewal'] : $this->createRenewalOrder($sub);
        if ($orderId === null) {
            return false;
        }

        return $this->mail('invoice', $this->store->get($subId) ?? $sub, $orderId, $this->renewalConfig());
    }

    /**
     * Renewal order of the next period: same product, quantity and unit price as at sign-up, taxes calculated again, no shipping cost.
     *
     * @param array<string, mixed> $sub
     */
    public function createRenewalOrder(array $sub): ?string
    {
        if ($sub['renewal'] !== '' && $this->needsPayment($sub['renewal'])) {
            return $sub['renewal'];
        }
        $methodId = $this->paymentMethodId();
        if ($methodId === null || $sub['product_id'] === '' || $sub['customer_id'] === '') {
            $this->logger->warning('Blokbay Crypto Subscriptions: renewal order not created (missing payment method, product or customer).');

            return null;
        }
        $token = Uuid::randomHex();
        $this->creatingRenewal = true;
        try {
            $ctx = $this->contextFactory->create($token, $sub['sales_channel_id'], [
                SalesChannelContextService::CUSTOMER_ID => $sub['customer_id'],
                SalesChannelContextService::CURRENCY_ID => $sub['currency_id'],
                SalesChannelContextService::LANGUAGE_ID => $sub['language_id'],
                SalesChannelContextService::PAYMENT_METHOD_ID => $methodId,
                // Cart permissions (CheckoutPermissions in recent 6.7 versions, same values since 6.7.0).
                SalesChannelContextService::PERMISSIONS => ['allowProductPriceOverwrites' => true, 'skipProductStockValidation' => true, 'skipPromotion' => true],
            ]);
            $qty = max(1, (int) $sub['quantity']);
            $item = new LineItem(Uuid::randomHex(), LineItem::PRODUCT_LINE_ITEM_TYPE, $sub['product_id'], $qty);
            $item->setStackable(true);
            $item->setRemovable(true);
            $item->setPriceDefinition(new QuantityPriceDefinition((float) $sub['unit_price'], new TaxRuleCollection([new TaxRule((float) $sub['tax_rate'])]), $qty));
            $item->addExtension(ProductCartProcessor::CUSTOM_PRICE, new ArrayStruct());
            $cart = $this->cartService->createNew($token);
            $cart->addExtension(DeliveryProcessor::MANUAL_SHIPPING_COSTS, new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection()));
            $cart = $this->cartService->add($cart, $item, $ctx);
            $orderId = $this->cartService->order($cart, $ctx, new RequestDataBag());
        } catch (\Throwable $e) {
            $this->logger->error('Blokbay Crypto Subscriptions: renewal order not created: ' . $e->getMessage());

            return null;
        } finally {
            $this->creatingRenewal = false;
        }
        $context = Context::createCLIContext();
        $this->orderRepository->update([['id' => $orderId, 'customFields' => [self::CF_RENEWAL_OF => $sub['id'], 'blokbay_sub_due' => (int) $sub['next']]]], $context);
        $this->store->update($sub['id'], ['renewal_order_id' => $orderId, 'renewal_due' => (int) $sub['next'], 'reminders' => []]);
        $this->store->log($sub['id'], 'renewal-order', ['order' => $orderId]);

        return $orderId;
    }

    public function needsPayment(string $orderId): bool
    {
        $tx = $this->transaction($orderId);
        if ($tx === null) {
            return false;
        }
        $state = $tx->getStateMachineState()?->getTechnicalName() ?? '';
        $orderState = $tx->getOrder()?->getStateMachineState()?->getTechnicalName() ?? '';

        return !\in_array($state, [OrderTransactionStates::STATE_PAID, OrderTransactionStates::STATE_REFUNDED, OrderTransactionStates::STATE_PARTIALLY_REFUNDED], true) && $orderState !== 'cancelled';
    }

    public function isPaid(string $orderId): bool
    {
        return ($this->transaction($orderId)?->getStateMachineState()?->getTechnicalName() ?? '') === OrderTransactionStates::STATE_PAID;
    }

    /**
     * Asks Blokbay for the status of the current payment of an unpaid order; a paid payment is applied by the gateway plugin.
     * Returns true when the API was asked.
     */
    public function checkPayment(string $orderId): bool
    {
        $tx = $this->transaction($orderId);
        $id = (string) (($tx?->getCustomFields() ?? [])[PaymentUpdater::CF_ID] ?? '');
        if ($tx === null || $id === '' || !$this->needsPayment($orderId)) {
            return false;
        }
        $p = $this->updater->api($tx->getOrder()?->getSalesChannelId())->getPayment($id);
        if (($p['id'] ?? '') === $id && ($p['status'] ?? '') === 'paid') {
            $this->updater->apply($p, Context::createCLIContext());
        }

        return true;
    }

    /**
     * URL of a valid Blokbay payment page for an unpaid order: the current payment while it is open, otherwise a new one (same request
     * as the gateway plugin, so the gateway webhook finds the order). ['paid' => true] when the order is already paid.
     *
     * @return array{paid?: bool, url?: string, error?: string}
     */
    public function paymentUrl(string $orderId, string $returnUrl): array
    {
        $tx = $this->transaction($orderId);
        $order = $tx?->getOrder();
        if ($tx === null || $order === null) {
            return ['error' => 'not_found'];
        }
        if (($tx->getStateMachineState()?->getTechnicalName() ?? '') === OrderTransactionStates::STATE_PAID) {
            return ['paid' => true];
        }
        if (($order->getStateMachineState()?->getTechnicalName() ?? '') === 'cancelled') {
            return ['error' => 'cancelled'];
        }
        $api = $this->updater->api($order->getSalesChannelId());
        $iso = strtoupper($order->getCurrency()?->getIsoCode() ?? '');
        if (!BlokbayApi::supported($iso)) {
            return ['error' => 'currency'];
        }
        $amount = BlokbayApi::amount($tx->getAmount()->getTotalPrice(), $iso);
        $cf = $tx->getCustomFields() ?? [];
        $current = (string) ($cf[PaymentUpdater::CF_ID] ?? '');
        if ($current !== '') {
            $p = $api->getPayment($current);
            if (($p['id'] ?? '') === $current) {
                if (($p['status'] ?? '') === 'paid') {
                    $this->updater->apply($p, Context::createCLIContext());

                    return ['paid' => true];
                }
                $exp = \is_string($p['expires_at'] ?? null) ? (int) strtotime($p['expires_at']) : 0;
                if (($p['status'] ?? '') === 'pending' && $exp > time() + 900 && ($cf[PaymentUpdater::CF_AMOUNT] ?? '') === $amount && \is_string($p['url'] ?? null)) {
                    return ['url' => $p['url']];
                }
            }
        }
        // New attempt, recorded exactly like the gateway plugin does (earlier attempts stay valid for the webhook).
        $prev = trim((string) ($cf[PaymentUpdater::CF_PREV] ?? ''), ',');
        if ($current !== '') {
            $prev = ltrim($prev . ',' . $current . '=' . ($cf[PaymentUpdater::CF_AMOUNT] ?? ''), ',');
        }
        $attempt = $prev === '' ? 0 : \count(explode(',', $prev));
        $number = (string) $order->getOrderNumber();
        $res = $api->createPayment([
            'amount' => $amount,
            'currency' => $iso,
            'reference' => $number,
            'description' => 'Order ' . $number,
            'customer_email' => (string) $order->getOrderCustomer()?->getEmail(),
            'url_success' => $returnUrl,
            'url_cancel' => $returnUrl . (str_contains($returnUrl, '?') ? '&' : '?') . 'blokbay_cancel=1',
        ], 'sw-' . $tx->getId() . '-' . $amount . ($iso === 'USD' ? '' : '-' . $iso) . '-' . $attempt);
        if (!\is_string($res['id'] ?? null) || !\is_string($res['url'] ?? null)) {
            $this->logger->error('Blokbay Crypto Subscriptions: payment not created (' . (\is_string($res['error'] ?? null) ? $res['error'] : 'error') . ')');

            return ['error' => 'create'];
        }
        $this->transactionRepository->update([[
            'id' => $tx->getId(),
            'customFields' => array_merge($cf, [PaymentUpdater::CF_ID => $res['id'], PaymentUpdater::CF_AMOUNT => $amount, PaymentUpdater::CF_CURRENCY => $iso, PaymentUpdater::CF_PREV => $prev]),
        ]], Context::createCLIContext());

        return ['url' => $res['url']];
    }

    public function token(string $orderId): string
    {
        return substr(hash_hmac('sha256', 'blokbay-subscription-pay|' . strtolower($orderId), $this->secret), 0, 32);
    }

    public function checkToken(string $orderId, string $token): bool
    {
        return Uuid::isValid($orderId) && hash_equals($this->token($orderId), $token);
    }

    /** Storefront address of the sales channel for a language (first https domain, else the first one). */
    public function domainUrl(string $salesChannelId, string $languageId): string
    {
        $url = $this->connection->fetchOne(
            'SELECT url FROM sales_channel_domain WHERE sales_channel_id = :s AND url LIKE :http ORDER BY (language_id = :l) DESC, (url LIKE :https) DESC, created_at LIMIT 1',
            ['s' => Uuid::fromHexToBytes($salesChannelId), 'l' => Uuid::isValid($languageId) ? Uuid::fromHexToBytes($languageId) : '', 'http' => 'http%', 'https' => 'https:%']
        );

        return \is_string($url) ? rtrim($url, '/') : '';
    }

    public function payUrl(string $base, string $orderId): string
    {
        return $base . '/blokbay/subscription/pay/' . $orderId . '/' . $this->token($orderId);
    }

    public function returnUrl(string $base, string $orderId): string
    {
        return $base . '/blokbay/subscription/return/' . $orderId . '/' . $this->token($orderId);
    }

    public function paymentMethodId(): ?string
    {
        $id = $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM payment_method WHERE handler_identifier = :h', ['h' => BlokbayPaymentHandler::class]);

        return \is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * @param array<string, mixed> $sub
     * @param array<string, mixed> $cfg
     */
    private function mail(string $type, array $sub, ?string $orderId, array $cfg): bool
    {
        $base = $this->domainUrl($sub['sales_channel_id'], $sub['language_id']);
        $amount = $orderId !== null ? $this->orderAmount($orderId) : (float) $sub['amount'];
        $ok = $this->mailer->send($type, $sub, [
            'payUrl' => $orderId !== null && $base !== '' ? $this->payUrl($base, $orderId) : '',
            'accountUrl' => $base !== '' ? $base . '/account/blokbay-subscriptions' : '',
            'amount' => $amount,
            'date' => gmdate('Y-m-d', (int) $sub['next']),
            'payBy' => gmdate('Y-m-d', Schedule::pay_by($sub, $cfg)),
            'expiresOn' => gmdate('Y-m-d', Schedule::expires_at($sub, $cfg)),
        ]);
        $this->store->log($sub['id'], 'mail-' . $type, ['sent' => $ok, 'subject' => $this->mailer->lastSubject()]);

        return $ok;
    }

    /**
     * Subscription fields of a product (or of its parent), in the default language, when the line item does not carry them.
     *
     * @return array<string, mixed>
     */
    public function productFields(string $productId): array
    {
        if (!Uuid::isValid($productId)) {
            return [];
        }
        $rows = $this->connection->fetchFirstColumn(
            'SELECT t.custom_fields FROM product p
             LEFT JOIN product_translation t ON t.product_version_id = p.version_id AND t.language_id = :l AND (t.product_id = p.id OR t.product_id = p.parent_id)
             WHERE p.id = :id AND p.version_id = :v ORDER BY (t.product_id = p.id) DESC',
            ['id' => Uuid::fromHexToBytes($productId), 'v' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION), 'l' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]
        );
        foreach ($rows as $json) {
            $f = \is_string($json) ? json_decode($json, true) : null;
            if (\is_array($f) && isset($f[self::CF_PERIOD])) {
                return $f;
            }
        }

        return [];
    }

    public function orderNumber(string $orderId): string
    {
        $v = Uuid::isValid($orderId) ? $this->connection->fetchOne('SELECT order_number FROM `order` WHERE id = :id AND version_id = :v', ['id' => Uuid::fromHexToBytes($orderId), 'v' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]) : false;

        return \is_string($v) ? $v : '';
    }

    private function orderAmount(string $orderId): float
    {
        $v = $this->connection->fetchOne('SELECT amount_total FROM `order` WHERE id = :id AND version_id = :v', ['id' => Uuid::fromHexToBytes($orderId), 'v' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]);

        return (float) $v;
    }

    private function cancelOrder(string $orderId): void
    {
        try {
            $this->stateMachine->transition(new Transition('order', $orderId, 'cancel', 'stateId'), Context::createCLIContext());
        } catch (\Throwable $e) {
            $this->logger->warning('Blokbay Crypto Subscriptions: renewal order not cancelled: ' . $e->getMessage());
        }
    }

    private function transaction(string $orderId): ?OrderTransactionEntity
    {
        if (!Uuid::isValid($orderId)) {
            return null;
        }
        $c = (new Criteria())
            ->addFilter(new \Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter('orderId', $orderId))
            ->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING))
            ->addAssociation('stateMachineState')
            ->addAssociation('order.stateMachineState')
            ->addAssociation('order.currency')
            ->addAssociation('order.orderCustomer')
            ->setLimit(1);
        $tx = $this->transactionRepository->search($c, Context::createCLIContext())->getEntities()->first();

        return $tx instanceof OrderTransactionEntity ? $tx : null;
    }
}
