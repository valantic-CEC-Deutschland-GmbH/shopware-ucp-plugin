<?php

declare(strict_types=1);

namespace SwagUcp\Repository;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use SwagUcp\Entity\UcpCart;

class UcpCartRepository
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function save(UcpCart $cart, Context $context): void
    {
        $data = [
            'id' => $cart->id,
            'cart_token' => $cart->cartToken,
            'cart_data' => json_encode($cart->cartData, \JSON_THROW_ON_ERROR),
            'expires_at' => $cart->expiresAt->format('Y-m-d H:i:s'),
            'created_at' => $cart->createdAt->format('Y-m-d H:i:s'),
        ];

        $existing = $this->findById($cart->id, $context);

        if ($existing) {
            $this->connection->update('ucp_cart', $data, ['id' => $cart->id]);
        } else {
            $this->connection->insert('ucp_cart', $data);
        }
    }

    public function findById(string $id, Context $context): ?UcpCart
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM ucp_cart WHERE id = ?',
            [$id]
        );

        if (!$row) {
            return null;
        }

        return $this->hydrate($row);
    }

    public function delete(string $id, Context $context): void
    {
        $this->connection->delete('ucp_cart', ['id' => $id]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): UcpCart
    {
        return new UcpCart(
            id: $row['id'],
            cartToken: $row['cart_token'],
            cartData: json_decode($row['cart_data'], true, 512, \JSON_THROW_ON_ERROR),
            expiresAt: new \DateTimeImmutable($row['expires_at']),
            createdAt: new \DateTimeImmutable($row['created_at']),
        );
    }
}
