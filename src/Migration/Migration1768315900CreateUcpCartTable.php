<?php

declare(strict_types=1);

namespace SwagUcp\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1768315900CreateUcpCartTable extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1768315900;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `ucp_cart` (
                `id` VARCHAR(255) NOT NULL PRIMARY KEY,
                `cart_token` VARCHAR(255) NOT NULL,
                `cart_data` JSON NOT NULL,
                `expires_at` DATETIME NOT NULL,
                `created_at` DATETIME NOT NULL,
                INDEX `idx_cart_token` (`cart_token`),
                INDEX `idx_expires_at` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }

    public function updateDestructive(Connection $connection): void
    {
        $connection->executeStatement('DROP TABLE IF EXISTS `ucp_cart`');
    }
}
