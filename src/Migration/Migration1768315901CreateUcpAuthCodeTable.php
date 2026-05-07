<?php

declare(strict_types=1);

namespace SwagUcp\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1768315901CreateUcpAuthCodeTable extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1768315901;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `ucp_authorization_code` (
                `code` VARCHAR(255) NOT NULL PRIMARY KEY,
                `client_id` VARCHAR(255) NOT NULL,
                `redirect_uri` TEXT NOT NULL,
                `scope` TEXT NOT NULL,
                `code_challenge` VARCHAR(255) NOT NULL,
                `customer_id` VARCHAR(255) NOT NULL,
                `expires_at` DATETIME NOT NULL,
                `created_at` DATETIME NOT NULL,
                INDEX `idx_customer_id` (`customer_id`),
                INDEX `idx_expires_at` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }

    public function updateDestructive(Connection $connection): void
    {
        $connection->executeStatement('DROP TABLE IF EXISTS `ucp_authorization_code`');
    }
}
