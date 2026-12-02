<?php declare(strict_types=1);

namespace Blokbay\Subscriptions\Controller;

use Blokbay\Subscriptions\Service\RenewalService;
use Blokbay\Subscriptions\Service\Schedule;
use Blokbay\Subscriptions\Service\SubscriptionStore;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Administration API of the subscriptions list: list, "Send payment link now", cancel, run the renewal check now.
 */
#[Route(defaults: ['_routeScope' => ['api']])]
class SubscriptionAdminController
{
    public function __construct(
        private readonly SubscriptionStore $store,
        private readonly RenewalService $renewals,
    ) {
    }

    #[Route(path: '/api/_action/blokbay-subscriptions/list', name: 'api.action.blokbay_subscriptions.list', defaults: ['_acl' => ['order:read']], methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $res = $this->store->page((int) $request->query->get('page', '1'), (int) $request->query->get('limit', '25'));
        $rows = [];
        foreach ($res['rows'] as $s) {
            $rows[] = [
                'id' => $s['id'], 'number' => $s['number'], 'status' => $s['status'], 'email' => $s['email'], 'product' => $s['product_name'],
                'quantity' => $s['quantity'], 'amount' => number_format((float) $s['amount'], 2, '.', ''), 'currency' => $s['currency'], 'period' => $s['period'],
                'payments' => $s['payments'], 'length' => $s['length'], 'next' => $s['next'] > 0 ? gmdate('Y-m-d', $s['next']) : '',
                'renewalOrderId' => $s['renewal'], 'renewalNumber' => $s['renewal'] !== '' ? $this->orderNumber($s['renewal']) : '',
                'canSend' => \in_array($s['status'], ['active', 'suspended'], true) && !Schedule::all_paid($s),
                'canCancel' => Schedule::status_after_cancel($s, time()) !== '',
            ];
        }

        return new JsonResponse(['data' => $rows, 'total' => $res['total']]);
    }

    #[Route(path: '/api/_action/blokbay-subscriptions/{id}/send-link', name: 'api.action.blokbay_subscriptions.send_link', defaults: ['_acl' => ['order:update']], methods: ['POST'])]
    public function sendLink(string $id): JsonResponse
    {
        return new JsonResponse(['ok' => $this->renewals->sendLinkNow($id)]);
    }

    #[Route(path: '/api/_action/blokbay-subscriptions/{id}/cancel', name: 'api.action.blokbay_subscriptions.cancel', defaults: ['_acl' => ['order:update']], methods: ['POST'])]
    public function cancel(string $id): JsonResponse
    {
        $status = $this->renewals->cancel($id);

        return new JsonResponse(['ok' => $status !== '', 'status' => $status]);
    }

    #[Route(path: '/api/_action/blokbay-subscriptions/run', name: 'api.action.blokbay_subscriptions.run', defaults: ['_acl' => ['order:update']], methods: ['POST'])]
    public function run(): JsonResponse
    {
        return new JsonResponse(['done' => $this->renewals->run()]);
    }

    private function orderNumber(string $orderId): string
    {
        return $this->renewals->orderNumber($orderId);
    }
}
