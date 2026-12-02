<?php declare(strict_types=1);

namespace Blokbay\Subscriptions\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1764633601SubscriptionTable extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1764633601;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('CREATE TABLE IF NOT EXISTS `blokbay_subscription` (
            `id` BINARY(16) NOT NULL,
            `number` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `status` VARCHAR(20) NOT NULL,
            `sales_channel_id` BINARY(16) NULL,
            `language_id` BINARY(16) NULL,
            `currency_id` BINARY(16) NULL,
            `currency` CHAR(3) NOT NULL,
            `customer_id` BINARY(16) NULL,
            `email` VARCHAR(254) NOT NULL DEFAULT \'\',
            `product_id` BINARY(16) NULL,
            `product_name` VARCHAR(255) NOT NULL DEFAULT \'\',
            `quantity` INT NOT NULL DEFAULT 1,
            `unit_price` DECIMAL(20,4) NOT NULL,
            `amount` DECIMAL(20,4) NOT NULL,
            `tax_rate` DECIMAL(10,3) NOT NULL DEFAULT 0,
            `period` VARCHAR(8) NOT NULL,
            `length` INT NOT NULL DEFAULT 0,
            `payments` INT NOT NULL DEFAULT 0,
            `next_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `anchor` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `renewal_order_id` BINARY(16) NULL,
            `renewal_due` INT UNSIGNED NOT NULL DEFAULT 0,
            `reminders` JSON NULL,
            `suspended_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `ended_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `started_at` INT UNSIGNED NOT NULL DEFAULT 0,
            `parent_order_id` BINARY(16) NULL,
            `parent_line_item_id` BINARY(16) NULL,
            `history` JSON NULL,
            `created_at` DATETIME(3) NOT NULL,
            `updated_at` DATETIME(3) NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq.blokbay_subscription.number` (`number`),
            KEY `idx.blokbay_subscription.status` (`status`, `next_at`),
            KEY `idx.blokbay_subscription.customer` (`customer_id`),
            KEY `idx.blokbay_subscription.parent` (`parent_order_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
