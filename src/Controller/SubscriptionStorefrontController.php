<?php declare(strict_types=1);

namespace Blokbay\Subscriptions\Controller;

use Blokbay\Subscriptions\Service\RenewalService;
use Blokbay\Subscriptions\Service\Schedule;
use Blokbay\Subscriptions\Service\SubscriptionStore;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Page\GenericPageLoaderInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Crypto subscriptions" page of the customer account, cancel, and the "Pay now" link of the renewal emails: the link never expires,
 * each visit leads to a valid Blokbay payment page of the renewal order (authenticated by a signed token, no login needed).
 */
#[Route(defaults: ['_routeScope' => ['storefront']])]
class SubscriptionStorefrontController extends StorefrontController
{
    public function __construct(
        private readonly SubscriptionStore $store,
        private readonly RenewalService $renewals,
        private readonly GenericPageLoaderInterface $pageLoader,
    ) {
    }

    #[Route(path: '/account/blokbay-subscriptions', name: 'frontend.account.blokbay.subscriptions', defaults: ['_loginRequired' => true, '_noStore' => true], methods: ['GET'])]
    public function list(Request $request, SalesChannelContext $context): Response
    {
        $customer = $context->getCustomer();
        $rows = [];
        foreach ($customer !== null ? $this->store->forCustomer($customer->getId()) : [] as $sub) {
            $rows[] = $sub + [
                'payUrl' => $sub['renewal'] !== '' && \in_array($sub['status'], ['active', 'suspended'], true) && $this->renewals->needsPayment($sub['renewal'])
                    ? $this->generateUrl('frontend.blokbay.subscription.pay', ['orderId' => $sub['renewal'], 'token' => $this->renewals->token($sub['renewal'])])
                    : '',
                'amountValue' => (float) $sub['amount'],
                'nextDate' => $sub['next'] > 0 ? gmdate('Y-m-d', $sub['next']) : '',
                'cancellable' => Schedule::status_after_cancel($sub, time()) !== '',
            ];
        }

        return $this->renderStorefront('@BlokbaySubscriptions/storefront/page/account/blokbay-subscriptions.html.twig', [
            'page' => $this->pageLoader->load($request, $context),
            'blokbaySubscriptions' => $rows,
        ]);
    }

    #[Route(path: '/account/blokbay-subscriptions/cancel/{id}', name: 'frontend.account.blokbay.subscriptions.cancel', defaults: ['_loginRequired' => true], methods: ['POST'])]
    public function cancel(string $id, SalesChannelContext $context): Response
    {
        $sub = $this->store->get($id);
        if ($sub === null || $context->getCustomer() === null || $sub['customer_id'] !== $context->getCustomer()->getId()) {
            $this->addFlash(self::DANGER, $this->trans('blokbaySubscriptions.cannotChange'));

            return $this->redirectToRoute('frontend.account.blokbay.subscriptions');
        }
        $status = $this->renewals->cancel($id);
        if ($status === 'pending-cancel') {
            $this->addFlash(self::SUCCESS, $this->trans('blokbaySubscriptions.cancelledUntil', ['%date%' => gmdate('Y-m-d', $sub['next'])]));
        } elseif ($status === 'cancelled') {
            $this->addFlash(self::SUCCESS, $this->trans('blokbaySubscriptions.cancelled'));
        } else {
            $this->addFlash(self::DANGER, $this->trans('blokbaySubscriptions.cannotChange'));
        }

        return $this->redirectToRoute('frontend.account.blokbay.subscriptions');
    }

    #[Route(path: '/blokbay/subscription/pay/{orderId}/{token}', name: 'frontend.blokbay.subscription.pay', defaults: ['_noStore' => true], methods: ['GET'])]
    public function pay(string $orderId, string $token, Request $request, SalesChannelContext $context): Response
    {
        if (!$this->renewals->checkToken($orderId, $token)) {
            return $this->status($request, $context, 'linkInvalid', 404);
        }
        $res = $this->renewals->paymentUrl($orderId, $this->generateUrl('frontend.blokbay.subscription.return', ['orderId' => $orderId, 'token' => $token], 0));
        if (!empty($res['paid'])) {
            return $this->status($request, $context, 'return.paid');
        }
        if (!isset($res['url'])) {
            return $this->status($request, $context, ($res['error'] ?? '') === 'cancelled' ? 'cannotChange' : 'createFailed', 503);
        }

        return new RedirectResponse($res['url']);
    }

    #[Route(path: '/blokbay/subscription/return/{orderId}/{token}', name: 'frontend.blokbay.subscription.return', defaults: ['_noStore' => true], methods: ['GET'])]
    public function back(string $orderId, string $token, Request $request, SalesChannelContext $context): Response
    {
        if (!$this->renewals->checkToken($orderId, $token)) {
            return $this->status($request, $context, 'linkInvalid', 404);
        }
        $this->renewals->checkPayment($orderId);
        if ($this->renewals->isPaid($orderId)) {
            return $this->status($request, $context, 'return.paid');
        }

        return $this->status($request, $context, $request->query->getBoolean('blokbay_cancel') ? 'return.cancelled' : 'return.pending', 200, $orderId, $token);
    }

    private function status(Request $request, SalesChannelContext $context, string $key, int $code = 200, string $orderId = '', string $token = ''): Response
    {
        $response = $this->renderStorefront('@BlokbaySubscriptions/storefront/page/blokbay-subscription-status.html.twig', [
            'page' => $this->pageLoader->load($request, $context),
            'blokbayMessage' => 'blokbaySubscriptions.' . $key,
            'blokbayPayUrl' => $orderId !== '' ? $this->generateUrl('frontend.blokbay.subscription.pay', ['orderId' => $orderId, 'token' => $token]) : '',
            'blokbayAccount' => $context->getCustomer() !== null && !$context->getCustomer()->getGuest(),
        ]);
        $response->setStatusCode($code);

        return $response;
    }
}
