<?php declare(strict_types=1);

namespace Blokbay\Subscriptions;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;

/**
 * Blokbay Crypto Subscriptions: subscription products (week, month, year, optional number of payments) paid in crypto, renewals
 * paid with a "Pay now" link sent by email. Uses the Blokbay crypto payment method (plugin BlokbayPayment, same keys and webhook URL).
 */
class BlokbaySubscriptions extends Plugin
{
    public const SET_ID = 'b10cba7a5b5c4e2f9a1d00000000a5e7';

    public function install(InstallContext $installContext): void
    {
        parent::install($installContext);
        $this->customFields($installContext->getContext());
    }

    public function update(UpdateContext $updateContext): void
    {
        parent::update($updateContext);
        $this->customFields($updateContext->getContext());
    }

    public function activate(ActivateContext $activateContext): void
    {
        parent::activate($activateContext);
        $this->customFields($activateContext->getContext());
    }

    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);
        if ($uninstallContext->keepUserData()) {
            return;
        }
        $sets = $this->container?->get('custom_field_set.repository');
        if ($sets instanceof EntityRepository) {
            $sets->delete([['id' => self::SET_ID]], $uninstallContext->getContext());
        }
        $connection = $this->container?->get(Connection::class);
        if ($connection instanceof Connection) {
            $connection->executeStatement('DROP TABLE IF EXISTS `blokbay_subscription`');
            $connection->executeStatement("DELETE FROM system_config WHERE configuration_key LIKE 'BlokbaySubscriptions.state.%'");
        }
    }

    /** Custom fields of the product ("Crypto subscription": billing period and number of payments), labels in 16 languages. */
    private function customFields(Context $context): void
    {
        $sets = $this->container?->get('custom_field_set.repository');
        $file = __DIR__ . '/Resources/config/custom-fields.json';
        if (!$sets instanceof EntityRepository || !is_file($file)) {
            return;
        }
        $t = json_decode((string) file_get_contents($file), true);
        if (!\is_array($t)) {
            return;
        }
        $sets->upsert([[
            'id' => self::SET_ID,
            'name' => 'blokbay_subscription',
            'config' => ['label' => $t['cfSet'], 'translated' => true],
            'relations' => [['id' => md5('blokbay_subscription_set_product'), 'entityName' => 'product']],
            'customFields' => [
                [
                    'id' => md5('blokbay_sub_period'),
                    'name' => 'blokbay_sub_period',
                    'type' => 'select',
                    'allowCartExpose' => true,
                    'config' => [
                        'label' => $t['cfPeriod'], 'helpText' => $t['cfPeriodHelp'], 'componentName' => 'sw-single-select', 'customFieldType' => 'select', 'customFieldPosition' => 1,
                        'options' => [['value' => 'week', 'label' => $t['cfWeek']], ['value' => 'month', 'label' => $t['cfMonth']], ['value' => 'year', 'label' => $t['cfYear']]],
                    ],
                ],
                [
                    'id' => md5('blokbay_sub_length'),
                    'name' => 'blokbay_sub_length',
                    'type' => 'int',
                    'allowCartExpose' => true,
                    'config' => ['label' => $t['cfLength'], 'helpText' => $t['cfLengthHelp'], 'componentName' => 'sw-field', 'type' => 'number', 'numberType' => 'int', 'customFieldType' => 'number', 'min' => 0, 'customFieldPosition' => 2],
                ],
            ],
        ]], $context);
    }
}
