<?php declare(strict_types=1);

namespace Blokbay\Subscriptions\Service;

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Mail\Service\AbstractMailService;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\Currency\CurrencyFormatter;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Renewal emails (payment link, reminder, suspension, expiry), sent by the shop through the Shopware mail service in the language of
 * the customer: the texts are the storefront snippets of this plugin (blokbaySubscriptions.mail.*), in 16 languages.
 */
class SubscriptionMailer
{
    private string $lastSubject = '';

    public function __construct(
        private readonly AbstractMailService $mailService,
        private readonly CurrencyFormatter $currencyFormatter,
        private readonly SystemConfigService $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function lastSubject(): string
    {
        return $this->lastSubject;
    }

    /**
     * @param array<string, mixed> $sub
     * @param array{payUrl: string, accountUrl: string, amount: float, date: string, payBy: string, expiresOn: string} $v
     */
    public function send(string $type, array $sub, array $v): bool
    {
        $this->lastSubject = '';
        if (!\in_array($type, ['invoice', 'reminder', 'suspended', 'expired'], true) || !filter_var($sub['email'], \FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $languageId = $sub['language_id'] !== '' ? $sub['language_id'] : Defaults::LANGUAGE_SYSTEM;
        $context = new Context(new SystemSource(), [], $sub['currency_id'] !== '' ? $sub['currency_id'] : Defaults::CURRENCY, array_values(array_unique([$languageId, Defaults::LANGUAGE_SYSTEM])));
        try {
            $amount = $this->currencyFormatter->formatCurrencyByLanguage($v['amount'], (string) $sub['currency'], $languageId, $context);
        } catch (\Throwable) {
            $amount = number_format($v['amount'], 2, '.', '') . ' ' . $sub['currency'];
        }
        $k = 'blokbaySubscriptions.mail.' . $type . '.';
        $params = "{'%product%': bb.product, '%date%': bb.date, '%amount%': bb.amount, '%payBy%': bb.payBy}";
        if ($type === 'suspended') {
            $params = "{'%product%': bb.product, '%date%': bb.expiresOn}";
        }
        $button = $v['payUrl'] !== '' && $type !== 'expired'
            ? '<p style="margin:24px 0"><a href="{{ bb.payUrl }}" style="background:#111;color:#fff;padding:12px 22px;border-radius:6px;text-decoration:none;font-weight:600">{{ "blokbaySubscriptions.payNow"|trans }}</a></p>'
            : '';
        $account = $v['accountUrl'] !== '' ? '<p style="color:#555;font-size:13px">{{ "blokbaySubscriptions.mail.account"|trans }} <a href="{{ bb.accountUrl }}">{{ bb.accountUrl }}</a></p>' : '';
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#111;max-width:560px">'
            . '<h2 style="font-size:20px">{{ "' . $k . 'title"|trans }}</h2>'
            . '<p>{{ "' . $k . 'body"|trans(' . $params . ') }}</p>' . $button . $account . '</div>';
        $plain = '{{ "' . $k . 'title"|trans }}' . "\n\n" . '{{ "' . $k . 'body"|trans(' . $params . ') }}' . "\n\n"
            . ($v['payUrl'] !== '' && $type !== 'expired' ? '{{ "blokbaySubscriptions.payNow"|trans }}: {{ bb.payUrl }}' . "\n\n" : '')
            . ($v['accountUrl'] !== '' ? '{{ "blokbaySubscriptions.mail.account"|trans }} {{ bb.accountUrl }}' . "\n" : '');
        $shop = $this->config->getString('core.basicInformation.shopName', $sub['sales_channel_id'] !== '' ? $sub['sales_channel_id'] : null);
        try {
            $mail = $this->mailService->send([
                'recipients' => [$sub['email'] => $sub['email']],
                'salesChannelId' => $sub['sales_channel_id'],
                'senderName' => $shop !== '' ? $shop : 'Shop',
                'subject' => '{{ "' . $k . 'subject"|trans({\'%product%\': bb.product}) }}',
                'contentHtml' => $html,
                'contentPlain' => $plain,
            ], $context, ['bb' => [
                'product' => (string) $sub['product_name'],
                'date' => $v['date'],
                'payBy' => $v['payBy'],
                'expiresOn' => $v['expiresOn'],
                'amount' => $amount,
                'payUrl' => $v['payUrl'],
                'accountUrl' => $v['accountUrl'],
            ], 'eventName' => 'blokbay.subscription.' . $type]);
        } catch (\Throwable $e) {
            $this->logger->error('Blokbay Crypto Subscriptions: email not sent: ' . $e->getMessage());

            return false;
        }
        $this->lastSubject = $mail !== null ? (string) $mail->getSubject() : '';

        return $mail !== null;
    }
}
